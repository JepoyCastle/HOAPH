-- Migration 022: HOA Officers / Board of Directors
--
-- Stores the elected board officers for the HOA. Used by:
--   • DHSUD financial reports (require Pres / Treas / Sec / Auditor signatures)
--   • SOA & official receipt signature blocks
--   • Public portal "About / Board" section
--   • Setup Wizard Step 2 (Who runs your HOA?)
--
-- Matches existing codebase conventions:
--   • utf8mb4_general_ci collation (matches users / properties)
--   • No hard FOREIGN KEY constraints (codebase-wide convention; integrity
--     is enforced at the application layer to allow cross-DB operations
--     in the multi-tenant runtime)
--   • TINYINT(1) booleans, snake_case columns, idx_<abbrev>_<col> indexes
--
-- Idempotent: CREATE TABLE IF NOT EXISTS so re-running is safe.

CREATE TABLE IF NOT EXISTS `hoa_officers` (
    `id`               INT NOT NULL AUTO_INCREMENT,
    `position`         ENUM('president','vice_president','treasurer','secretary','auditor','board_member','other')
                       CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    `position_label`   VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL
                       COMMENT 'Custom label when position = other (e.g. "PRO", "Sgt-at-Arms").',
    `full_name`        VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    `email`            VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
    `phone`            VARCHAR(50)  CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
    `term_start`       DATE         DEFAULT NULL,
    `term_end`         DATE         DEFAULT NULL,
    `signature_path`   VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL
                       COMMENT 'Relative upload path for signature image used on official documents.',
    `linked_user_id`   INT          DEFAULT NULL
                       COMMENT 'Optional reference to users.id when this officer is also a system user.',
    `notes`            TEXT         CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
    `is_active`        TINYINT(1)   NOT NULL DEFAULT 1,
    `sort_order`       INT          NOT NULL DEFAULT 0,
    `created_by`       INT          DEFAULT NULL,
    `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_hofc_position`  (`position`),
    KEY `idx_hofc_active`    (`is_active`),
    KEY `idx_hofc_sort`      (`sort_order`),
    KEY `idx_hofc_user`      (`linked_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
