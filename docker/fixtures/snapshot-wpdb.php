<?php
/**
 * An in-memory $wpdb for the layout snapshot table, for tests that run WordPress tools without WordPress.
 *
 * It understands the statements LayoutSnapshotStore sends and no others: SHOW TABLES / SHOW COLUMNS, the
 * max_allowed_packet read, insert(), update(), and SELECT / DELETE with a WHERE of ANDed comparisons,
 * ORDER BY id DESC, LIMIT and OFFSET. prepare() keeps the values apart instead of quoting them into the text.
 */

declare(strict_types=1);

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

final class SnapshotFakeSql
{
    /** @param list<mixed> $args */
    public function __construct(public string $sql, public array $args)
    {
    }
}

final class SnapshotFakeWpdb
{
    public string $prefix = 'wp_';

    public string $options = 'wp_options';

    public string $posts = 'wp_posts';

    public string $postmeta = 'wp_postmeta';

    public int $insert_id = 0;

    public string $last_error = '';

    public bool $installed = true;

    public bool $failInsert = false;

    public int $maxAllowedPacket = 67108864;

    /** Runs once, before the next get_results(): an edit made by another request during that read. */
    public ?\Closure $beforeResults = null;

    /** @var array<int, array<string, string|null>> */
    public array $rows = [];

    /** @var list<string> */
    public array $columns = [
        'id', 'storage', 'target_id', 'kind', 'tool', 'client', 'user_id', 'outcome',
        'etag_before', 'etag_after', 'rest_fingerprint', 'payload', 'bytes', 'created_at',
    ];

    public function table(): string
    {
        return $this->prefix . 'mirasai_layout_snapshots';
    }

    public function get_charset_collate(): string
    {
        return '';
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare(string $sql, mixed ...$args): SnapshotFakeSql
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        return new SnapshotFakeSql($sql, array_values($args));
    }

    public function get_var(string|SnapshotFakeSql $query): mixed
    {
        [$sql, $args] = $this->unpack($query);

        if (str_starts_with($sql, 'SHOW TABLES LIKE')) {
            return $this->installed ? stripslashes((string) $args[0]) : null;
        }

        if (str_contains($sql, '@@max_allowed_packet')) {
            return (string) $this->maxAllowedPacket;
        }

        // The stubbed options and posts, as the database stores them (arrays serialized).
        if (str_contains($sql, "FROM {$this->options} ")) {
            $name = (string) $args[0];

            return array_key_exists($name, $GLOBALS['test_options']) ? self::stored($GLOBALS['test_options'][$name]) : null;
        }

        // As wpdb does, an empty value comes back as null.
        if (str_contains($sql, "FROM {$this->posts} ")) {
            $post = $GLOBALS['test_posts'][(int) $args[0]] ?? null;

            return $post === null || (string) $post->post_content === '' ? null : (string) $post->post_content;
        }

        $rows = $this->select($sql, $args);

        return $rows === [] ? null : reset($rows[0]);
    }

    /** @return list<string> */
    public function get_col(string|SnapshotFakeSql $query): array
    {
        [$sql, $args] = $this->unpack($query);

        if (str_contains($sql, "FROM {$this->postmeta} ")) {
            $meta = $GLOBALS['test_meta'][(int) $args[0]] ?? [];
            $rows = [];

            foreach (array_slice($args, 1) as $id => $key) {
                if (array_key_exists($key, $meta)) {
                    $rows[] = "{$id}:{$key}:" . self::stored($meta[$key]);
                }
            }

            return $rows;
        }

        return str_starts_with($sql, 'SHOW COLUMNS') && $this->installed ? $this->columns : [];
    }

    /** @return array<string, mixed>|null */
    public function get_row(string|SnapshotFakeSql $query, string $output = ARRAY_A): ?array
    {
        [$sql, $args] = $this->unpack($query);

        if (str_contains($sql, "FROM {$this->posts} ")) {
            $post = $GLOBALS['test_posts'][(int) $args[0]] ?? null;

            return $post === null ? null : ['post_content' => (string) $post->post_content, 'post_modified_gmt' => (string) ($post->post_modified_gmt ?? '')];
        }

        return $this->select($sql, $args)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function get_results(string|SnapshotFakeSql $query, string $output = ARRAY_A): array
    {
        if ($this->beforeResults !== null) {
            $edit = $this->beforeResults;
            $this->beforeResults = null;
            $edit();
        }

        [$sql, $args] = $this->unpack($query);

        return $this->select($sql, $args);
    }

    public function query(string|SnapshotFakeSql $query): int|bool
    {
        [$sql, $args] = $this->unpack($query);

        if (str_starts_with($sql, 'DROP TABLE')) {
            $this->installed = false;
            $this->rows = [];

            return true;
        }

        if (!str_starts_with($sql, 'DELETE FROM')) {
            return true;
        }

        $before = count($this->rows);
        $conditions = $this->conditions($sql, $args);
        $this->rows = array_filter($this->rows, fn (array $row): bool => !$this->matches($row, $conditions));

        return $before - count($this->rows);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>|null $formats
     */
    public function insert(string $table, array $data, ?array $formats = null): int|false
    {
        if ($this->failInsert || !$this->installed) {
            $this->last_error = 'insert refused';

            return false;
        }

        $this->insert_id++;
        $row = ['id' => (string) $this->insert_id];

        foreach ($data as $column => $value) {
            $row[$column] = $value === null ? null : (string) $value;
        }

        $this->rows[$this->insert_id] = $row;

        return 1;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where, ?array $formats = null, ?array $whereFormats = null): int
    {
        $id = (int) $where['id'];

        if (!isset($this->rows[$id])) {
            return 0;
        }

        foreach ($data as $column => $value) {
            $this->rows[$id][$column] = $value === null ? null : (string) $value;
        }

        return 1;
    }

    /** Move a snapshot back in time, to test expiry. */
    public function age(int $id, int $seconds): void
    {
        $this->rows[$id]['created_at'] = gmdate('Y-m-d H:i:s', (int) strtotime($this->rows[$id]['created_at'] . ' UTC') - $seconds);
    }

    /** @return array{0: string, 1: list<mixed>} */
    private static function stored(mixed $value): string
    {
        return is_array($value) || is_object($value) ? serialize($value) : (string) $value;
    }

    private function unpack(string|SnapshotFakeSql $query): array
    {
        return is_string($query) ? [$query, []] : [$query->sql, $query->args];
    }

    /**
     * @param list<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function select(string $sql, array $args): array
    {
        if (!$this->installed || preg_match('/^SELECT (.+?) FROM /', $sql, $match) !== 1) {
            return [];
        }

        $conditions = $this->conditions($sql, $args);
        $rows = array_values(array_filter($this->rows, fn (array $row): bool => $this->matches($row, $conditions)));

        if (str_contains($sql, 'ORDER BY id DESC')) {
            usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        }

        $tail = $this->tailArgs($sql, $args);

        if (preg_match('/LIMIT (%d|\d+)(?: OFFSET (%d|\d+))?$/', $sql, $limit) === 1) {
            $value = static function (string $token) use (&$tail): int {
                return $token === '%d' ? (int) array_shift($tail) : (int) $token;
            };
            $count = $value($limit[1]);
            $rows = array_slice($rows, isset($limit[2]) ? $value($limit[2]) : 0, $count);
        }

        if (trim($match[1]) === '*') {
            return $rows;
        }

        return array_map(static function (array $row) use ($match): array {
            $out = [];

            foreach (array_map('trim', explode(',', $match[1])) as $column) {
                if (preg_match('/^LEFT\((\w+)\s*$/', $column) === 1) {
                    continue;
                }

                if (preg_match('/^(\d+)\) AS (\w+)$/', $column, $left) === 1) {
                    $out[$left[2]] = substr((string) $row['payload'], 0, (int) $left[1]);
                    continue;
                }

                $out[$column] = $row[$column] ?? null;
            }

            return $out;
        }, $rows);
    }

    /**
     * @param list<mixed> $args
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    private function conditions(string $sql, array $args): array
    {
        if (preg_match('/ WHERE (.+?)( ORDER BY .*| LIMIT .*)?$/', $sql, $where) !== 1) {
            return [];
        }

        $conditions = [];
        $i = 0;

        foreach (explode(' AND ', $where[1]) as $part) {
            if (preg_match('/^(\w+) (=|>=|<=|<|>) %[sd]$/', trim($part), $c) !== 1) {
                throw new RuntimeException("Fake wpdb cannot read condition: {$part}");
            }

            $conditions[] = [$c[1], $c[2], $args[$i++]];
        }

        return $conditions;
    }

    /**
     * The values after the WHERE placeholders: LIMIT and OFFSET.
     *
     * @param list<mixed> $args
     * @return list<mixed>
     */
    private function tailArgs(string $sql, array $args): array
    {
        $whereCount = count($this->conditions($sql, $args));

        return array_slice($args, $whereCount);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{0: string, 1: string, 2: mixed}> $conditions
     */
    private function matches(array $row, array $conditions): bool
    {
        foreach ($conditions as [$column, $op, $value]) {
            $actual = $row[$column] ?? null;
            $cmp = is_numeric($actual) && is_numeric($value) ? ((float) $actual <=> (float) $value) : strcmp((string) $actual, (string) $value);
            $ok = match ($op) {
                '=' => $cmp === 0,
                '>=' => $cmp >= 0,
                '<=' => $cmp <= 0,
                '<' => $cmp < 0,
                '>' => $cmp > 0,
            };

            if (!$ok) {
                return false;
            }
        }

        return true;
    }
}
