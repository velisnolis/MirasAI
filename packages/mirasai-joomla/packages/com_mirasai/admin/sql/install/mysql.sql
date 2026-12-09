--
-- MirasAI — Smart Sudo elevation tables and layout snapshots
-- Fresh install DDL
--

CREATE TABLE IF NOT EXISTS `#__mirasai_elevation_grants` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_by` INT UNSIGNED NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `scopes_json` TEXT NOT NULL,
    `issued_at` DATETIME NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `revoked_at` DATETIME DEFAULT NULL,
    `use_count` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    INDEX `idx_expires` (`expires_at`),
    INDEX `idx_active` (`revoked_at`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__mirasai_elevation_audit` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `grant_id` INT UNSIGNED NOT NULL,
    `tool_name` VARCHAR(100) NOT NULL,
    `arguments_summary` TEXT NOT NULL,
    `result_summary` VARCHAR(50) NOT NULL DEFAULT 'pending',
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_grant` (`grant_id`),
    CONSTRAINT `fk_audit_grant` FOREIGN KEY (`grant_id`)
        REFERENCES `#__mirasai_elevation_grants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The raw layout fields a Builder write overwrote, saved before the write (template/snapshot-restore).
CREATE TABLE IF NOT EXISTS `#__mirasai_layout_snapshots` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `storage` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `target_id` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `kind` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `tool` VARCHAR(100) NOT NULL,
    `client` VARCHAR(191) NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `outcome` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `etag_before` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `etag_after` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `rest_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `payload` LONGTEXT NOT NULL,
    `bytes` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_target` (`storage`, `target_id`, `id`),
    INDEX `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
