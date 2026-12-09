--
-- MirasAI 0.18.0 — layout snapshots
-- The raw layout fields a Builder write overwrote, saved before the write (template/snapshot-restore).
--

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
