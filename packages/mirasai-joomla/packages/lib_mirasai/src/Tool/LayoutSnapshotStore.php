<?php

declare(strict_types=1);

namespace Mirasai\Library\Tool;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Mirasai\Library\Mcp\McpActionLog;
use Mirasai\Library\Mcp\McpActionRecord;

/**
 * The table that keeps layout snapshots: rows and retention. com_mirasai creates it on install and update
 * (sql/install, sql/updates/mysql/0.18.0.sql) and drops it on uninstall. See docs/layout-snapshots.md.
 */
final class LayoutSnapshotStore
{
    public const TABLE = '#__mirasai_layout_snapshots';

    private const COLUMNS = [
        'id', 'storage', 'target_id', 'kind', 'tool', 'client', 'user_id', 'outcome',
        'etag_before', 'etag_after', 'rest_fingerprint', 'payload', 'bytes', 'created_at',
    ];

    private static ?bool $available = null;

    private static ?int $payloadLimit = null;

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    public function isAvailable(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }

        try {
            $columns = array_keys($this->db->getTableColumns(self::TABLE, false));
        } catch (\Throwable) {
            return self::$available = false;
        }

        return self::$available = array_diff(self::COLUMNS, $columns) === [];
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
        if (!$this->isAvailable()) {
            return [
                'error' => 'The layout snapshot table is missing, so this write cannot be undone and was not made.',
                'code' => 'snapshot_failed',
                'fix' => 'Reinstall or update the MirasAI package so com_mirasai creates the table, then retry.',
            ];
        }

        if (!LayoutSnapshotMath::validTargetId($targetId)) {
            return ['error' => "Target id {$targetId} cannot be stored in a snapshot.", 'code' => 'snapshot_failed'];
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        if (!is_string($encoded)) {
            return ['error' => 'The layout could not be encoded for its snapshot.', 'code' => 'snapshot_failed'];
        }

        // A value JSON cannot hold exactly (an object, 1.0 read back as 1) would not restore as it was.
        if (json_decode($encoded, true) !== $payload) {
            return ['error' => 'The layout holds values a snapshot cannot keep exactly, so the write was not made.', 'code' => 'snapshot_failed'];
        }

        $limit = $this->payloadLimit();

        if (strlen($encoded) > $limit) {
            return [
                'error' => sprintf('The layout is %d bytes; a snapshot holds at most %d on this server, so the write was not made.', strlen($encoded), $limit),
                'code' => 'snapshot_too_large',
            ];
        }

        $row = (object) [
            'storage' => $storage,
            'target_id' => $targetId,
            'kind' => $kind,
            'tool' => mb_substr($tool, 0, 100, 'UTF-8'),
            'client' => mb_substr(McpActionRecord::client(McpActionLog::requestHeaders()), 0, 191, 'UTF-8'),
            'user_id' => McpActionLog::userId(),
            'outcome' => LayoutSnapshotMath::OUTCOME_PENDING,
            'etag_before' => $etagBefore,
            'etag_after' => null,
            'rest_fingerprint' => $restFingerprint,
            'payload' => $encoded,
            'bytes' => strlen($encoded),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ];

        try {
            $this->db->insertObject(self::TABLE, $row, 'id');
        } catch (\Throwable $exception) {
            return [
                'error' => 'The layout snapshot could not be saved, so the write was not made: ' . $exception->getMessage(),
                'code' => 'snapshot_failed',
            ];
        }

        if ((int) ($row->id ?? 0) <= 0) {
            return ['error' => 'The layout snapshot could not be saved, so the write was not made.', 'code' => 'snapshot_failed'];
        }

        return ['id' => (int) $row->id];
    }

    /**
     * @param array<string, mixed> $payloadChanges merged into the payload, e.g. a confirmed source scoping
     */
    public function finish(int $id, string $outcome, ?string $etagAfter, array $payloadChanges = []): void
    {
        $row = (object) ['id' => $id, 'outcome' => $outcome, 'etag_after' => $etagAfter];

        if ($payloadChanges !== []) {
            $current = $this->get($id, true);
            $encoded = $current === null ? false : json_encode(array_replace_recursive($current['payload'], $payloadChanges), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

            if (is_string($encoded)) {
                $row->payload = $encoded;
                $row->bytes = strlen($encoded);
            }
        }

        $this->db->updateObject(self::TABLE, $row, 'id', true);
    }

    /**
     * @return array<string, mixed>|null the row with payload decoded and created_at as Unix time
     */
    public function get(int $id, bool $includeExpired = false): ?array
    {
        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $this->db->setQuery($query)->loadAssoc();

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
     * Snapshots that have not expired, newest first, without their payload.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(?string $storage, ?string $targetId, int $limit): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', LayoutSnapshotMath::expiryCutoff(time()));
        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName([
                'id', 'storage', 'target_id', 'kind', 'tool', 'client', 'user_id', 'outcome',
                'etag_before', 'etag_after', 'rest_fingerprint', 'bytes', 'created_at',
            ]))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('created_at') . ' >= :cutoff')
            ->bind(':cutoff', $cutoff)
            ->order($this->db->quoteName('id') . ' DESC')
            ->setLimit(max(1, $limit));

        if ($storage !== null) {
            $query->where($this->db->quoteName('storage') . ' = :storage')->bind(':storage', $storage);
        }

        if ($targetId !== null) {
            $query->where($this->db->quoteName('target_id') . ' = :target')->bind(':target', $targetId);
        }

        $rows = $this->db->setQuery($query)->loadAssocList() ?: [];

        return array_map(fn (array $row): array => $this->hydrate($row), $rows);
    }

    /**
     * Drop the snapshots of a target beyond the newest MAX_PER_TARGET, and every snapshot past MAX_AGE_DAYS.
     */
    public function purge(?string $storage = null, ?string $targetId = null): void
    {
        if ($storage !== null && $targetId !== null) {
            $query = $this->db->getQuery(true)
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName(self::TABLE))
                ->where($this->db->quoteName('storage') . ' = :storage')
                ->where($this->db->quoteName('target_id') . ' = :target')
                ->bind(':storage', $storage)
                ->bind(':target', $targetId)
                ->order($this->db->quoteName('id') . ' DESC')
                ->setLimit(1, LayoutSnapshotMath::MAX_PER_TARGET - 1);
            $threshold = $this->db->setQuery($query)->loadResult();

            if ($threshold !== null) {
                $threshold = (int) $threshold;
                $delete = $this->db->getQuery(true)
                    ->delete($this->db->quoteName(self::TABLE))
                    ->where($this->db->quoteName('storage') . ' = :storage')
                    ->where($this->db->quoteName('target_id') . ' = :target')
                    ->where($this->db->quoteName('id') . ' < :threshold')
                    ->bind(':storage', $storage)
                    ->bind(':target', $targetId)
                    ->bind(':threshold', $threshold, ParameterType::INTEGER);
                $this->db->setQuery($delete)->execute();
            }
        }

        $cutoff = gmdate('Y-m-d H:i:s', LayoutSnapshotMath::expiryCutoff(time()));
        $delete = $this->db->getQuery(true)
            ->delete($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('created_at') . ' < :cutoff')
            ->bind(':cutoff', $cutoff);
        $this->db->setQuery($delete)->execute();
    }

    private function payloadLimit(): int
    {
        if (self::$payloadLimit === null) {
            try {
                $packet = (int) $this->db->setQuery('SELECT @@max_allowed_packet')->loadResult();
            } catch (\Throwable) {
                $packet = 0;
            }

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

        if (array_key_exists('payload', $row)) {
            $decoded = json_decode((string) $row['payload'], true);
            $row['payload'] = is_array($decoded) ? $decoded : [];
        }

        return $row;
    }
}
