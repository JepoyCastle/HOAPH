-- ════════════════════════════════════════════════════════════════════════════
-- 036: Configurable Workflow Engine (opt-in)
-- ════════════════════════════════════════════════════════════════════════════
-- Generic step-based approval engine. Existing hardcoded approval modules
-- (discount applications, construction permits, gate passes) are NOT
-- refactored in this migration — that is a follow-up. This schema lets new
-- (or refactored) modules read step config from the DB instead of code.
--
-- Tables:
--   workflows          : top-level definition (name, entity_type)
--   workflow_steps     : ordered steps with role/action gates
--   workflow_instances : a running execution against an entity_id
--   workflow_history   : append-only audit of step transitions
--
-- Idempotent.
-- ════════════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS workflows (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(120)   NOT NULL,
    entity_type  VARCHAR(60)    NOT NULL,
    description  VARCHAR(500)   DEFAULT NULL,
    is_active    TINYINT(1)     NOT NULL DEFAULT 1,
    created_by   INT            DEFAULT NULL,
    created_at   DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_wf_name_entity (name, entity_type),
    INDEX idx_wf_entity (entity_type, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workflow_steps (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id        INT UNSIGNED NOT NULL,
    step_order         INT UNSIGNED NOT NULL,
    name               VARCHAR(120) NOT NULL,
    action_required    VARCHAR(60)  NOT NULL DEFAULT 'approve',
    allowed_roles_json VARCHAR(500) NOT NULL DEFAULT '["admin"]',
    is_terminal        TINYINT(1)   NOT NULL DEFAULT 0,
    INDEX idx_ws_wf (workflow_id, step_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workflow_instances (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id     INT UNSIGNED NOT NULL,
    entity_type     VARCHAR(60)  NOT NULL,
    entity_id       INT UNSIGNED NOT NULL,
    current_step_id INT UNSIGNED DEFAULT NULL,
    status          VARCHAR(20)  NOT NULL DEFAULT 'pending',
    started_by      INT          DEFAULT NULL,
    started_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at    DATETIME     DEFAULT NULL,
    UNIQUE KEY uniq_wfi_entity (workflow_id, entity_type, entity_id),
    INDEX idx_wfi_status (status, workflow_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workflow_history (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    instance_id   INT UNSIGNED NOT NULL,
    step_id       INT UNSIGNED DEFAULT NULL,
    action        VARCHAR(40)  NOT NULL,
    actor_id      INT          DEFAULT NULL,
    notes         VARCHAR(500) DEFAULT NULL,
    occurred_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_wfh_instance (instance_id, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value)
VALUES ('mod_workflow_engine_enabled', '0')   -- OPT-IN: off by default
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('036_workflows.sql', SHA2('036_workflows', 256));
