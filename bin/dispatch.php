<?php

declare(strict_types=1);

/**
 * CLI worker — run once per minute from a Cloudways Cron Job:
 *
 *   * * * * * /usr/bin/php /home/master/applications/APPNAME/public_html/bin/dispatch.php >> /home/master/applications/APPNAME/logs/dispatch.log 2>&1
 *
 * Each run:
 *   1. Takes a MySQL advisory lock so overlapping runs don't fight over the DB.
 *   2. Reclaims rows abandoned by a crashed previous run.
 *   3. Atomically claims a batch of due 'pending' rows (see QueueRepository).
 *   4. Renders each message (tag replacement + unsubscribe headers) and sends it
 *      through the Elastic Email REST API v4.
 *   5. Marks each row sent / retryable-failed / permanently-failed.
 *
 * Because work is chunked into small per-minute batches, a large list is drained
 * over many runs and no single PHP process risks a max-execution-time timeout.
 */

use ElasticSender\CampaignRepository;
use ElasticSender\ElasticEmailClient;
use ElasticSender\QueueRepository;
use ElasticSender\TemplateRenderer;
use ElasticSender\Unsubscribe;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

// Give the batch generous headroom but never run unbounded.
set_time_limit(0);

/** @var array{0: \ElasticSender\Config, 1: \PDO} $boot */
$boot = require __DIR__ . '/../bootstrap.php';
[$config, $pdo] = $boot;

$log = static function (string $message): void {
    // gmdate keeps log timestamps in UTC, matching the DB.
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . " UTC] {$message}\n");
};

// --- Advisory lock: ensure only one dispatcher runs at a time --------------
$lockName = 'elastic_sender_dispatch';
$lockStmt = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
$lockStmt->execute([':name' => $lockName]);
if ((int) $lockStmt->fetchColumn() !== 1) {
    $log('Another dispatch run holds the lock; exiting.');
    exit(0);
}

try {
    $batchSize    = $config->getInt('DISPATCH_BATCH_SIZE', 100);
    $lockTimeout  = $config->getInt('LOCK_TIMEOUT_MINUTES', 15);
    $backoffBase  = $config->getInt('RETRY_BACKOFF_SECONDS', 60);

    $queue     = new QueueRepository($pdo);
    $campaigns = new CampaignRepository($pdo);
    $client    = ElasticEmailClient::fromConfig($config);
    $unsub     = Unsubscribe::fromConfig($config);

    // Step 1: crash recovery.
    $reclaimed = $queue->reclaimStale($lockTimeout);
    if ($reclaimed > 0) {
        $log("Reclaimed {$reclaimed} stale row(s) from a previous run.");
    }

    // Step 2: atomically claim this run's batch. The run token doubles as the
    // worker id used to fetch exactly our rows.
    $runToken = bin2hex(random_bytes(16));
    $rows = $queue->claimBatch($runToken, $batchSize);

    if ($rows === []) {
        $log('No messages due. Nothing to do.');
    } else {
        $log('Claimed ' . count($rows) . ' message(s) for this run.');
        dispatchRows($rows, $queue, $campaigns, $client, $unsub, $backoffBase, $log);
    }
} finally {
    // Always release the advisory lock, even on a fatal error.
    $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
    $release->execute([':name' => $lockName]);
}

/**
 * Render and send each claimed row, updating its queue status.
 *
 * @param array<int,array<string,mixed>> $rows
 */
function dispatchRows(
    array $rows,
    QueueRepository $queue,
    CampaignRepository $campaigns,
    ElasticEmailClient $client,
    Unsubscribe $unsub,
    int $backoffBase,
    callable $log
): void {
    /** @var array<int,array<string,mixed>|null> $campaignCache */
    $campaignCache = [];
    $touchedCampaigns = [];
    $sent = 0;
    $failed = 0;
    $cancelled = 0;

    foreach ($rows as $row) {
        $id          = (int) $row['id'];
        $campaignId  = (int) $row['campaign_id'];
        $email       = (string) $row['recipient_email'];
        $recipName   = $row['recipient_name'] !== null ? (string) $row['recipient_name'] : null;
        $attempts    = (int) $row['attempts'];
        $maxAttempts = (int) $row['max_attempts'];
        $touchedCampaigns[$campaignId] = true;

        // Defensive suppression re-check: someone may have unsubscribed between
        // enqueue and send.
        if ($queue->isSuppressed($email)) {
            $queue->markCancelled($id, 'suppressed before send');
            $cancelled++;
            continue;
        }

        // Load & cache the campaign template (CSS already inlined at creation).
        if (!array_key_exists($campaignId, $campaignCache)) {
            $campaignCache[$campaignId] = $campaigns->find($campaignId);
        }
        $campaign = $campaignCache[$campaignId];
        if ($campaign === null) {
            $queue->markCancelled($id, "campaign #{$campaignId} no longer exists");
            $cancelled++;
            continue;
        }

        // Build the per-recipient merge-field set:
        //   CSV fields  +  {email}/{name}  +  {unsubscribe_url}/{unsubscribe_email}
        $fields = [];
        if (!empty($row['fields'])) {
            $decoded = json_decode((string) $row['fields'], true);
            if (is_array($decoded)) {
                $fields = $decoded;
            }
        }
        $fields['email'] = $email;
        $fields['name']  = $recipName ?? '';
        $fields += $unsub->mergeFieldsFor($email);

        $subject  = TemplateRenderer::render((string) $campaign['subject'], $fields);
        $htmlBody = TemplateRenderer::render((string) $campaign['html_template'], $fields);
        $textTpl  = $campaign['text_template'] !== null ? (string) $campaign['text_template'] : null;
        $textBody = $textTpl !== null ? TemplateRenderer::render($textTpl, $fields) : null;

        $headers = $unsub->headersFor($email);

        try {
            $messageId = $client->send(
                $email,
                $recipName,
                $subject,
                $htmlBody,
                $textBody,
                (string) $campaign['from_email'],
                $campaign['from_name'] !== null ? (string) $campaign['from_name'] : null,
                $campaign['reply_to'] !== null ? (string) $campaign['reply_to'] : null,
                $headers
            );
            $queue->markSent($id, $messageId);
            $sent++;
        } catch (\Throwable $e) {
            $queue->markFailedAttempt($id, $attempts, $maxAttempts, $e->getMessage(), $backoffBase);
            $failed++;
            $log("  send failed for {$email} (attempt " . ($attempts + 1) . "/{$maxAttempts}): " . $e->getMessage());
        }
    }

    // Step 5: flip drained campaigns to 'done'.
    foreach (array_keys($touchedCampaigns) as $campaignId) {
        $campaigns->markDoneIfDrained($campaignId);
    }

    $log("Done. sent={$sent} failed={$failed} cancelled={$cancelled}.");
}
