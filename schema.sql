-- ===========================================================================
-- Elastic Sender — MySQL schema
-- Apply once:  mysql -u USER -p DB_NAME < schema.sql
-- Engine InnoDB is required for row-level locking used by the dispatcher.
-- ===========================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ---------------------------------------------------------------------------
-- Campaigns: the template is stored ONCE with CSS already inlined at creation
-- time, so the per-minute dispatcher only has to do cheap tag replacement.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `email_campaigns` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(255)    NOT NULL,
    `subject`        VARCHAR(998)    NOT NULL,               -- may contain {tags}
    `from_email`     VARCHAR(320)    NOT NULL,
    `from_name`      VARCHAR(255)    NULL,
    `reply_to`       VARCHAR(320)    NULL,
    `html_template`  MEDIUMTEXT      NOT NULL,               -- CSS already inlined
    `text_template`  MEDIUMTEXT      NULL,                   -- auto-generated if NULL
    `status`         ENUM('draft','queued','sending','done','paused') NOT NULL DEFAULT 'draft',
    `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Queue: one row per recipient. Lightweight — holds only recipient + merge
-- fields; the body is rendered from the campaign template at send time.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `email_queue` (
    `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_id`         BIGINT UNSIGNED NOT NULL,
    `recipient_email`     VARCHAR(320)    NOT NULL,
    `recipient_name`      VARCHAR(255)    NULL,
    `fields`              JSON            NULL,               -- {"first_name":"Ann", ...}
    `status`              ENUM('pending','processing','sent','failed','cancelled')
                                          NOT NULL DEFAULT 'pending',
    `attempts`            INT UNSIGNED    NOT NULL DEFAULT 0,
    `max_attempts`        INT UNSIGNED    NOT NULL DEFAULT 3,
    `available_at`        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP, -- backoff / scheduling
    `locked_by`           CHAR(36)        NULL,               -- worker run token (UUID)
    `locked_at`           DATETIME        NULL,
    `provider_message_id` VARCHAR(255)    NULL,               -- Elastic Email MessageID/TransactionID
    `last_error`          TEXT            NULL,
    `created_at`          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `sent_at`             DATETIME        NULL,
    PRIMARY KEY (`id`),
    -- Prevent the same address being queued twice for the same campaign.
    UNIQUE KEY `uniq_campaign_recipient` (`campaign_id`, `recipient_email`),
    -- Drives the claim query: pick pending rows that are due, oldest first.
    KEY `idx_claim` (`status`, `available_at`, `id`),
    KEY `idx_locked_by` (`locked_by`),
    CONSTRAINT `fk_queue_campaign` FOREIGN KEY (`campaign_id`)
        REFERENCES `email_campaigns` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Suppression list: addresses that must never be mailed (unsubscribes, bounces,
-- complaints). Checked at enqueue time and (defensively) at send time.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `email_suppressions` (
    `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email`      VARCHAR(320)    NOT NULL,
    `reason`     ENUM('unsubscribe','bounce','complaint','manual') NOT NULL DEFAULT 'unsubscribe',
    `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
