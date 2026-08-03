<?php

declare(strict_types=1);

namespace ElasticSender;

use PDO;

/**
 * Persistence for email_campaigns. Inlines CSS once at creation time so the
 * dispatcher never has to re-parse the DOM per recipient.
 */
final class CampaignRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Create a campaign from a raw HTML template. CSS is inlined here, once.
     *
     * @return int New campaign id.
     */
    public function create(
        string $name,
        string $subject,
        string $rawHtml,
        string $fromEmail,
        ?string $fromName,
        ?string $replyTo,
        ?string $textTemplate = null
    ): int {
        $inlinedHtml = TemplateRenderer::inlineCss($rawHtml);
        $text = $textTemplate ?? TemplateRenderer::htmlToText($inlinedHtml);

        $stmt = $this->pdo->prepare(
            'INSERT INTO email_campaigns
                (name, subject, from_email, from_name, reply_to, html_template, text_template, status)
             VALUES
                (:name, :subject, :from_email, :from_name, :reply_to, :html, :text, :status)'
        );
        $stmt->execute([
            ':name'       => $name,
            ':subject'    => $subject,
            ':from_email' => $fromEmail,
            ':from_name'  => $fromName,
            ':reply_to'   => $replyTo,
            ':html'       => $inlinedHtml,
            ':text'       => $text,
            ':status'     => 'queued',
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM email_campaigns WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function updateStatus(int $id, string $status): void
    {
        $stmt = $this->pdo->prepare('UPDATE email_campaigns SET status = :status WHERE id = :id');
        $stmt->execute([':status' => $status, ':id' => $id]);
    }

    /**
     * Mark a campaign "done" once it has no more pending/processing rows.
     * Called opportunistically by the dispatcher after each batch.
     */
    public function markDoneIfDrained(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM email_queue
             WHERE campaign_id = :id AND status IN ('pending', 'processing')"
        );
        $stmt->execute([':id' => $id]);
        if ((int) $stmt->fetchColumn() === 0) {
            $this->updateStatus($id, 'done');
        }
    }
}
