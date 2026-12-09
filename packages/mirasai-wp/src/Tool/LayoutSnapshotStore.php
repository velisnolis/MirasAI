<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/**
 * The table that keeps layout snapshots: schema, rows and retention. It never creates the table during a write;
 * maybeInstall() runs on activation and on plugins_loaded. See docs/layout-snapshots.md.
 */
final class LayoutSnapshotStore
{
    public const SCHEMA_VERSION = '1';

    public const SCHEMA_OPTION = 'mirasai_snapshots_schema';

    private const COLUMNS = [
        'id', 'storage', 'target_id', 'kind', 'tool', 'client', 'user_id', 'outcome',
        'etag_before', 'etag_after', 'rest_fingerprint', 'payload', 'bytes', 'created_at',
    ];

    private static string $client = 'unknown';

    /** @var array<string, bool> per table name: a network activation switches sites within one request */
    private static array $available = [];

    private static ?int $payloadLimit = null;

    /** The MCP client of this request, set by the handler before a tool runs. */
    public static function setClient(string $client): void
    {
        $client = trim($client);
        self::$client = $client === '' ? 'unknown' : mb_substr($client, 0, 191, 'UTF-8');
    }

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'mirasai_layout_snapshots';
    }

    /**
     * The DDL in the form dbDelta() parses: the name right after CREATE TABLE, one column per line, no comments.
     */
    public static function createTableSql(): string
    {
        global $wpdb;

        $table = self::table();
        $collate = method_exists($wpdb, 'get_charset_collate') ? $wpdb->get_charset_collate() : '';

        return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  storage varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_id varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tool varchar(100) NOT NULL,
  client varchar(191) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  outcome varchar(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  etag_before char(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  etag_after char(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  rest_fingerprint char(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  payload longtext NOT NULL,
  bytes int(10) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY target (storage,target_id,id),
  KEY created (created_at)
) ENGINE=InnoDB {$collate};";
    }

    /**
     * Create or upgrade the table when the stored schema version differs. The version is saved only once the
     * table answers with every column, so a failed dbDelta() is retried later; $force (activation) retries now,
     * and also repairs a table that is missing while the version option says it is there (a partial migration).
     */
    public static function maybeInstall(bool $force = false): void
    {
        if (!function_exists('get_option')) {
            return;
        }

        if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION && (!$force || self::isAvailable())) {
            return;
        }

        // A dbDelta() that keeps failing is retried every ten minutes, not on every request.
        if (!$force && get_transient(self::SCHEMA_OPTION . '_attempt') !== false) {
            return;
        }

        set_transient(self::SCHEMA_OPTION . '_attempt', 1, 600);

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        dbDelta(self::createTableSql());
        unset(self::$available[self::table()]);

        if (self::isAvailable()) {
            // Autoloaded: plugins_loaded reads it on every request.
            update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, true);
            delete_transient(self::SCHEMA_OPTION . '_attempt');
        }
    }

    /** Drop the table and its version option on the current site. */
    public static function uninstallSite(): void
    {
        global $wpdb;

        $wpdb->query('DROP TABLE IF EXISTS ' . self::table());
        delete_option(self::SCHEMA_OPTION);
        delete_transient(self::SCHEMA_OPTION . '_attempt');
    }

    public static function isAvailable(): bool
    {
        global $wpdb;

        $table = self::table();

        if (isset(self::$available[$table])) {
            return self::$available[$table];
        }

        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        if ($found !== $table) {
            return self::$available[$table] = false;
        }

        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . $table);

        return self::$available[$table] = is_array($columns) && array_diff(self::COLUMNS, $columns) === [];
    }

    /**
     * Insert a snapshot as pending, before the write it protects.
     *
     * @param array<string, mixed> $payload
     * @return array{id: int}|array{error: string, code: string, fix?: string}
     */
    public function insert(
        string $storage,
        string $targetId,
        string $kind,
        string $tool,
        ?string $etagBefore,
        ?string $restFingerprint,
        array $payload
    ): array {
        global $wpdb;

        if (!self::isAvailable()) {
            return [
                'error' => 'The layout snapshot table is missing, so this write cannot be undone and was not made.',
                'code' => 'snapshot_failed',
                'fix' => 'Reinstall or update the MirasAI plugin so it creates the table, then retry.',
            ];
        }

        if (!LayoutSnapshotMath::validTargetId($targetId)) {
            return ['error' => "Target id {$targetId} cannot be stored in a snapshot.", 'code' => 'snapshot_failed'];
        }

        $encoded = wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        if (!is_string($encoded)) {
            return ['error' => 'The layout could not be encoded for its snapshot.', 'code' => 'snapshot_failed'];
        }

        // A value JSON cannot hold exactly (an object, 1.0 read back as 1) would not restore as it was; nor would PHP
        // references inside serialized post meta, which === does not see and serialize() does.
        $decoded = json_decode($encoded, true);

        if ($decoded !== $payload || serialize($decoded) !== serialize($payload)) {
            return ['error' => 'The layout holds values a snapshot cannot keep exactly, so the write was not made.', 'code' => 'snapshot_failed'];
        }

        $limit = $this->payloadLimit();

        if (strlen($encoded) > $limit) {
            return [
                'error' => sprintf('The layout is %d bytes; a snapshot holds at most %d on this server, so the write was not made.', strlen($encoded), $limit),
                'code' => 'snapshot_too_large',
            ];
        }

        $inserted = $wpdb->insert(self::table(), [
            'storage' => $storage,
            'target_id' => $targetId,
            'kind' => $kind,
            'tool' => mb_substr($tool, 0, 100, 'UTF-8'),
            'client' => self::$client,
            'user_id' => function_exists('get_current_user_id') ? (int) get_current_user_id() : 0,
            'outcome' => LayoutSnapshotMath::OUTCOME_PENDING,
            'etag_before' => $etagBefore,
            'etag_after' => null,
            'rest_fingerprint' => $restFingerprint,
            'payload' => $encoded,
            'bytes' => strlen($encoded),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ], ['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s']);

        if ($inserted !== 1) {
            return [
                'error' => 'The layout snapshot could not be saved, so the write was not made: ' . (string) $wpdb->last_error,
                'code' => 'snapshot_failed',
            ];
        }

        return ['id' => (int) $wpdb->insert_id];
    }

    /**
     * @param array<string, mixed> $payloadChanges merged into the payload, e.g. a confirmed source scoping
     */
    public function finish(int $id, string $outcome, ?string $etagAfter, array $payloadChanges = []): void
    {
        global $wpdb;

        $data = ['outcome' => $outcome, 'etag_after' => $etagAfter];
        $formats = ['%s', '%s'];

        if ($payloadChanges !== []) {
            $row = $this->get($id, true);

            if ($row !== null) {
                $encoded = wp_json_encode(array_replace_recursive($row['payload'], $payloadChanges), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

                if (is_string($encoded)) {
                    $data['payload'] = $encoded;
                    $data['bytes'] = strlen($encoded);
                    $formats[] = '%s';
                    $formats[] = '%d';
                }
            }
        }

        $wpdb->update(self::table(), $data, ['id' => $id], $formats, ['%d']);
    }

    /**
     * @return array<string, mixed>|null the row with payload decoded and created_at as Unix time
     */
    public function get(int $id, bool $includeExpired = false): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A);

        if (!is_array($row)) {
            return null;
        }

        $row = $this->hydrate($row);

        if (!$includeExpired && LayoutSnapshotMath::isExpired($row['created_at'], time())) {
            return null;
        }

        return $row;
    }

    /**
     * Snapshots that have not expired, newest first, without their payload. first_field is the first field the
     * payload holds (its meta key for a post_meta snapshot), read from the start of the JSON so the payload
     * itself is not loaded.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(?string $storage, ?string $targetId, int $limit, int $afterId = 0): array
    {
        global $wpdb;

        $where = ['created_at >= %s'];
        $args = [gmdate('Y-m-d H:i:s', LayoutSnapshotMath::expiryCutoff(time()))];

        if ($storage !== null) {
            $where[] = 'storage = %s';
            $args[] = $storage;
        }

        if ($targetId !== null) {
            $where[] = 'target_id = %s';
            $args[] = $targetId;
        }

        if ($afterId > 0) {
            $where[] = 'id > %d';
            $args[] = $afterId;
        }

        $args[] = max(1, $limit);
        $sql = 'SELECT id, storage, target_id, kind, tool, client, user_id, outcome, etag_before, etag_after, rest_fingerprint, bytes, created_at, LEFT(payload, 100) AS payload_head FROM '
            . self::table() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT %d';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);

        return array_map(fn (array $row): array => $this->hydrate($row), is_array($rows) ? $rows : []);
    }

    /**
     * Drop the snapshots of a target beyond the newest MAX_PER_TARGET, and every snapshot past MAX_AGE_DAYS.
     */
    public function purge(?string $storage = null, ?string $targetId = null): void
    {
        global $wpdb;

        $table = self::table();

        if ($storage !== null && $targetId !== null) {
            $threshold = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE storage = %s AND target_id = %s ORDER BY id DESC LIMIT 1 OFFSET %d",
                $storage,
                $targetId,
                LayoutSnapshotMath::MAX_PER_TARGET - 1,
            ));

            if ($threshold !== null) {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$table} WHERE storage = %s AND target_id = %s AND id < %d",
                    $storage,
                    $targetId,
                    (int) $threshold,
                ));
            }
        }

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE created_at < %s",
            gmdate('Y-m-d H:i:s', LayoutSnapshotMath::expiryCutoff(time())),
        ));
    }

    private function payloadLimit(): int
    {
        global $wpdb;

        if (self::$payloadLimit === null) {
            $packet = (int) $wpdb->get_var('SELECT @@max_allowed_packet');
            self::$payloadLimit = LayoutSnapshotMath::payloadLimit($packet);
        }

        return self::$payloadLimit;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) ($row['user_id'] ?? 0);
        $row['bytes'] = (int) ($row['bytes'] ?? 0);
        $row['created_at'] = (int) strtotime((string) $row['created_at'] . ' UTC');

        if (array_key_exists('payload_head', $row)) {
            // The payload starts {"fields":{"<first field>": as begin() builds it.
            $row['first_field'] = preg_match('/^\{"fields":\{"([^"\\\\]+)"/', (string) $row['payload_head'], $match) === 1 ? $match[1] : null;
            unset($row['payload_head']);
        }

        if (array_key_exists('payload', $row)) {
            $decoded = json_decode((string) $row['payload'], true);
            $row['payload'] = is_array($decoded) ? $decoded : [];
        }

        return $row;
    }
}
