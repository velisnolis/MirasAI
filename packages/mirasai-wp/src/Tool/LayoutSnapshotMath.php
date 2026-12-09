<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/**
 * The parts of layout snapshots that do not touch the CMS: the etag a restore must quote, the fingerprint of a
 * record without its layout, when a snapshot still matches the target, retention and size limits.
 * See docs/layout-snapshots.md.
 *
 * Mirrored in lib_mirasai. Both copies must stay free of WordPress and Joomla calls and identical apart from
 * the namespace and this line, so docker/test-layout-snapshots.php can run them as plain PHP.
 */
final class LayoutSnapshotMath
{
    public const MAX_PER_TARGET = 20;

    public const MAX_AGE_DAYS = 30;

    public const MAX_BYTES = 2097152;

    /** Room left in max_allowed_packet for the rest of the INSERT. */
    public const PACKET_MARGIN = 65536;

    public const OUTCOME_PENDING = 'pending';

    public const OUTCOME_WRITTEN = 'written';

    public const OUTCOME_UNCERTAIN = 'uncertain';

    /**
     * JSON with the keys of every object sorted, so the same value always gives the same text. 1.0 and 1 give the
     * same text, as every JSON layout writer of both hosts (and YOOtheme's own) stores them: comparing them apart
     * would call a faithful JSON write a failure. The snapshot payload itself keeps the exact value.
     *
     * @param mixed $value
     */
    public static function canonical($value): string
    {
        $encoded = json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * The if_match of template/snapshot-restore: the raw fields the restore would overwrite, as they are now.
     *
     * @param array<string, array{exists: bool, value: mixed}> $fields
     */
    public static function restoreEtag(string $kind, array $fields): string
    {
        return hash('sha256', self::canonical([$kind, $fields]));
    }

    /**
     * What a template or widget record holds besides its layout: name, conditions, language, status.
     *
     * @param array<string, mixed> $record
     */
    public static function restFingerprint(array $record, string $layoutField): string
    {
        unset($record[$layoutField]);

        return hash('sha256', self::canonical($record));
    }

    /**
     * @param array<string, array{exists: bool, value: mixed}> $a
     * @param array<string, array{exists: bool, value: mixed}> $b
     */
    public static function sameFields(array $a, array $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    /**
     * True only when the snapshot's write is known to have landed and the target reads back as what it left.
     * Equal state, not proof that nothing else touched the target in between.
     */
    public static function matchesCurrentState(?string $outcome, ?string $etagAfter, ?string $currentEtag): bool
    {
        return $outcome === self::OUTCOME_WRITTEN
            && is_string($etagAfter) && $etagAfter !== ''
            && is_string($currentEtag) && $currentEtag !== ''
            && hash_equals($etagAfter, $currentEtag);
    }

    /**
     * @param int $createdAt Unix time of the snapshot
     */
    public static function isExpired(int $createdAt, int $now): bool
    {
        return $createdAt < self::expiryCutoff($now);
    }

    public static function expiryCutoff(int $now): int
    {
        return $now - self::MAX_AGE_DAYS * 86400;
    }

    /**
     * The largest payload one snapshot may hold on this server.
     */
    public static function payloadLimit(int $maxAllowedPacket): int
    {
        if ($maxAllowedPacket <= 0) {
            return self::MAX_BYTES;
        }

        return max(0, min(self::MAX_BYTES, $maxAllowedPacket - self::PACKET_MARGIN));
    }

    /**
     * Target ids are stored as ASCII in an indexed column of 100 characters.
     */
    public static function validTargetId(string $id): bool
    {
        return $id !== '' && strlen($id) <= 100 && preg_match('/^[\x21-\x7e]+$/', $id) === 1;
    }

    /**
     * Elements by type, for the before and after of a restore preview.
     *
     * @param array<string, mixed>|null $layout
     * @return array<string, int>
     */
    public static function countByType(?array $layout): array
    {
        $counts = [];

        if ($layout !== null) {
            self::count($layout, $counts);
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, int> $counts
     */
    private static function count(array $node, array &$counts): void
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : null;

        if ($type !== null && $type !== 'layout') {
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            if (is_array($child)) {
                self::count($child, $counts);
            }
        }
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }

        return $value;
    }
}
