-- 024_event_bus.sql
-- Central event bus (outbox pattern) — tenant-scoped only.
-- Two new leaf tables; no ALTER on existing schema; idempotent; non-blocking.

CREATE TABLE IF NOT EXISTS `event_log` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_name`      VARCHAR(80)  NOT NULL,
    `payload_json`    JSON         NOT NULL,
    `source_module`   VARCHAR(50)  NOT NULL,
    `source_action`   VARCHAR(80)  NULL,
    `actor_user_id`   INT UNSIGNED NULL,
    `correlation_id`  CHAR(32)     NOT NULL,
    `emitted_at`      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `dispatch_status` ENUM('pending','dispatched','partial','failed')
                                   NOT NULL DEFAULT 'pending',
    `dispatched_at`   DATETIME(3)  NULL,
    PRIMARY KEY (`id`),
    KEY `idx_evt_name_time`   (`event_name`, `emitted_at`),
    KEY `idx_evt_status`      (`dispatch_status`, `emitted_at`),
    KEY `idx_evt_correlation` (`correlation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `event_subscriber_runs` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_log_id`    BIGINT UNSIGNED NOT NULL,
    `subscriber_key`  VARCHAR(120) NOT NULL,
    `status`          ENUM('ok','skipped','failed') NOT NULL,
    `error_message`   TEXT         NULL,
    `duration_ms`     INT UNSIGNED NOT NULL DEFAULT 0,
    `started_at`      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_evt_sub` (`event_log_id`, `subscriber_key`),
    KEY `idx_sub_status`    (`status`, `started_at`),
    CONSTRAINT `fk_esr_event`
        FOREIGN KEY (`event_log_id`) REFERENCES `event_log`(`id`)
        ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed feature flag (off by default for safe staged rollout per Phase 4)
INSERT INTO `settings` (`setting_key`, `setting_value`)
VALUES ('mod_event_bus_enabled', '0')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;
