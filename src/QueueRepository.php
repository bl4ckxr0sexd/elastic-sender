<?php

declare(strict_types=1);

namespace ElasticSender;

use PDO;

/**
 * Persistence + claim logic for email_queue.
 *
 * The claim strategy is designed so that overlapping cron runs (a slow run
 * still going when the next minute fires) never send the same message twice:
 *
 *   1. reclaimStale()  — return rows abandoned by a crashed worker to 'pending'.
 *   2. claimBatch()    — a SINGLE atomic UPDATE stamps a unique run token onto
 *      the next N due 'pending' rows and flips them to 'processing'. Because the
 *      UPDATE is atomic and filtered on status='pending', two workers can never
 *      claim the same row. We then SELECT the rows we just stamped.
 *
 * This avoids requiring MySQL 8's SKIP LOCKED, so it also runs on MariaDB.
 */
final class QueueRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Insert one recipient row. Skips silently (returns false) if the address
     * is suppressed or already queued for this campaign.
     *
     * @param array<string,scalar|null> $fields
     */
    public function enqueue(
        int $campaignId,
        string $email,
        ?string $name,
        array $fields,
        int $maxAttempts
    ): bool {
        if ($this->isSuppressed($email)) {
            return false;
        }

        $fieldsJson = json_encode($fields, JSON_UNESCAPED_UNICODE) ?: '{}';

        // INSERT IGNORE relies on the (campaign_id, recipient_email) unique key
        // to make re-runs idempotent.
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO email_queue
                (campaign_id, recipient_email, recipient_name, fields, max_attempts)
             VALUES
                (:campaign_id, :email, :name, :fields, :max_attempts)'
        );
        $stmt->execute([
            ':campaign_id'  => $campaignId,
            ':email'        => $email,
            ':name'         => $name,
            ':fields'       => $fieldsJson,
            ':max_attempts' => $maxAttempts,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function isSuppressed(string $email): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM email_suppressions WHERE email = :email LIMIT 1'
        );
        $stmt->execute([':email' => strtolower(trim($email))]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Return rows stuck in 'processing' longer than $timeoutMinutes back to the
     * pending pool so a later run retries them (crash recovery).
     */
    public function reclaimStale(int $timeoutMinutes): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE email_queue
                SET status = 'pending', locked_by = NULL, locked_at = NULL
              WHERE status = 'processing'
                AND locked_at < (UTC_TIMESTAMP() - INTERVAL :mins MINUTE)"
        );
        $stmt->bindValue(':mins', $timeoutMinutes, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Atomically claim up to $batchSize due pending rows for this worker run.
     *
     * @return array<int,array<string,mixed>> The claimed rows (may be empty).
     */
    public function claimBatch(string $runToken, int $batchSize): array
    {
        // Step 1: stamp our token onto the next due rows. One atomic statement.
        $claim = $this->pdo->prepare(
            "UPDATE email_queue
                SET status = 'processing', locked_by = :token, locked_at = UTC_TIMESTAMP()
              WHERE status = 'pending'
                AND available_at <= UTC_TIMESTAMP()
              ORDER BY id ASC
              LIMIT :limit"
        );
        $claim->bindValue(':token', $runToken);
        $claim->bindValue(':limit', $batchSize, PDO::PARAM_INT);
        $claim->execute();

        if ($claim->rowCount() === 0) {
            return [];
        }

        // Step 2: fetch exactly the rows we just claimed.
        $select = $this->pdo->prepare(
            'SELECT * FROM email_queue WHERE locked_by = :token ORDER BY id ASC'
        );
        $select->execute([':token' => $runToken]);
        return $select->fetchAll();
    }

    public function markSent(int $id, string $providerMessageId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE email_queue
                SET status = 'sent',
                    provider_message_id = :pmid,
                    attempts = attempts + 1,
                    last_error = NULL,
                    locked_by = NULL,
                    locked_at = NULL,
                    sent_at = UTC_TIMESTAMP()
              WHERE id = :id"
        );
        $stmt->execute([':pmid' => $providerMessageId, ':id' => $id]);
    }

    /**
     * Record a failed attempt. If attempts remain, reschedule with exponential
     * backoff; otherwise mark permanently failed.
     */
    public function markFailedAttempt(
        int $id,
        int $currentAttempts,
        int $maxAttempts,
        string $error,
        int $backoffBaseSeconds
    ): void {
        $nextAttempt = $currentAttempts + 1;

        if ($nextAttempt >= $maxAttempts) {
            $stmt = $this->pdo->prepare(
                "UPDATE email_queue
                    SET status = 'failed',
                        attempts = :attempts,
                        last_error = :error,
                        locked_by = NULL,
                        locked_at = NULL
                  WHERE id = :id"
            );
            $stmt->execute([
                ':attempts' => $nextAttempt,
                ':error'    => $this->truncateError($error),
                ':id'       => $id,
            ]);
            return;
        }

        // Exponential backoff: delay = base * attempt^2.
        $delaySeconds = $backoffBaseSeconds * $nextAttempt * $nextAttempt;
        $stmt = $this->pdo->prepare(
            "UPDATE email_queue
                SET status = 'pending',
                    attempts = :attempts,
                    last_error = :error,
                    available_at = UTC_TIMESTAMP() + INTERVAL :delay SECOND,
                    locked_by = NULL,
                    locked_at = NULL
              WHERE id = :id"
        );
        $stmt->bindValue(':attempts', $nextAttempt, PDO::PARAM_INT);
        $stmt->bindValue(':error', $this->truncateError($error));
        $stmt->bindValue(':delay', $delaySeconds, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Mark a claimed row cancelled without sending (e.g. suppressed at send time). */
    public function markCancelled(int $id, string $reason): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE email_queue
                SET status = 'cancelled', last_error = :reason,
                    locked_by = NULL, locked_at = NULL
              WHERE id = :id"
        );
        $stmt->execute([':reason' => $this->truncateError($reason), ':id' => $id]);
    }

    /**
     * @return array<string,int> counts keyed by status
     */
    public function statusCounts(int $campaignId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT status, COUNT(*) AS c FROM email_queue
              WHERE campaign_id = :id GROUP BY status'
        );
        $stmt->execute([':id' => $campaignId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['status']] = (int) $row['c'];
        }
        return $out;
    }

    private function truncateError(string $error): string
    {
        return mb_substr($error, 0, 2000);
    }
}
