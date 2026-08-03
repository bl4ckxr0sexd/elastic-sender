<?php

declare(strict_types=1);

/**
 * CLI: create a campaign and load its recipients into the queue.
 *
 * Usage:
 *   php bin/enqueue.php \
 *     --name="August Newsletter" \
 *     --subject="Hi {first_name}, your August update" \
 *     --html=path/to/template.html \
 *     --recipients=path/to/recipients.csv \
 *     [--from=news@yourdomain.com] [--from-name="Your Company"] [--reply-to=support@yourdomain.com] \
 *     [--text=path/to/template.txt]
 *
 * The recipients CSV must have a header row. An "email" column is required; any
 * other columns become merge fields available to {tags} (e.g. a "first_name"
 * column powers {first_name}). An optional "name" column sets the display name.
 *
 * CSS in the HTML template is inlined once, here, at creation time.
 */

use ElasticSender\CampaignRepository;
use ElasticSender\QueueRepository;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

/** @var array{0: \ElasticSender\Config, 1: \PDO} $boot */
$boot = require __DIR__ . '/../bootstrap.php';
[$config, $pdo] = $boot;

$opts = getopt('', [
    'name:', 'subject:', 'html:', 'recipients:',
    'from::', 'from-name::', 'reply-to::', 'text::',
]);

foreach (['name', 'subject', 'html', 'recipients'] as $required) {
    if (empty($opts[$required])) {
        fwrite(STDERR, "Missing required option: --{$required}\n");
        fwrite(STDERR, "Run with --name --subject --html --recipients (see file header for details).\n");
        exit(1);
    }
}

$htmlPath = (string) $opts['html'];
if (!is_file($htmlPath)) {
    fwrite(STDERR, "HTML template not found: {$htmlPath}\n");
    exit(1);
}
$rawHtml = file_get_contents($htmlPath);
if ($rawHtml === false) {
    fwrite(STDERR, "Could not read HTML template: {$htmlPath}\n");
    exit(1);
}

$textTemplate = null;
if (!empty($opts['text'])) {
    $textPath = (string) $opts['text'];
    if (!is_file($textPath)) {
        fwrite(STDERR, "Text template not found: {$textPath}\n");
        exit(1);
    }
    $textTemplate = (string) file_get_contents($textPath);
}

$recipientsPath = (string) $opts['recipients'];
if (!is_file($recipientsPath)) {
    fwrite(STDERR, "Recipients CSV not found: {$recipientsPath}\n");
    exit(1);
}

$fromEmail = (string) ($opts['from'] ?? $config->require('MAIL_FROM_EMAIL'));
$fromName  = (string) ($opts['from-name'] ?? $config->get('MAIL_FROM_NAME', ''));
$replyTo   = (string) ($opts['reply-to'] ?? $config->get('MAIL_REPLY_TO', ''));
$maxAttempts = $config->getInt('MAX_ATTEMPTS', 3);

$campaigns = new CampaignRepository($pdo);
$queue     = new QueueRepository($pdo);

$campaignId = $campaigns->create(
    (string) $opts['name'],
    (string) $opts['subject'],
    $rawHtml,
    $fromEmail,
    $fromName !== '' ? $fromName : null,
    $replyTo !== '' ? $replyTo : null,
    $textTemplate
);

echo "Created campaign #{$campaignId} (CSS inlined).\n";

// --- Stream the CSV and enqueue recipients ---------------------------------
$handle = fopen($recipientsPath, 'rb');
if ($handle === false) {
    fwrite(STDERR, "Could not open recipients CSV: {$recipientsPath}\n");
    exit(1);
}

$header = fgetcsv($handle);
if ($header === false || $header === [null]) {
    fwrite(STDERR, "Recipients CSV appears to be empty.\n");
    exit(1);
}
$header = array_map(static fn ($h) => strtolower(trim((string) $h)), $header);

$emailIdx = array_search('email', $header, true);
if ($emailIdx === false) {
    fwrite(STDERR, "Recipients CSV must contain an 'email' column.\n");
    exit(1);
}
$nameIdx = array_search('name', $header, true);

$queued = 0;
$skipped = 0;
$lineNo = 1;

while (($row = fgetcsv($handle)) !== false) {
    $lineNo++;
    if ($row === [null]) {
        continue; // blank line
    }

    $email = trim((string) ($row[$emailIdx] ?? ''));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        fwrite(STDERR, "  line {$lineNo}: invalid/blank email, skipped.\n");
        $skipped++;
        continue;
    }

    // Every named column (except email) becomes a merge field.
    $fields = [];
    foreach ($header as $i => $col) {
        if ($col === 'email' || $col === '') {
            continue;
        }
        $fields[$col] = isset($row[$i]) ? (string) $row[$i] : '';
    }

    $name = $nameIdx !== false && isset($row[$nameIdx]) ? trim((string) $row[$nameIdx]) : null;

    if ($queue->enqueue($campaignId, $email, $name !== '' ? $name : null, $fields, $maxAttempts)) {
        $queued++;
    } else {
        $skipped++; // suppressed or duplicate
    }
}
fclose($handle);

echo "Queued {$queued} recipient(s); skipped {$skipped} (suppressed/duplicate/invalid).\n";
echo "Dispatch will begin on the next cron run.\n";
