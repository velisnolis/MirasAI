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
     * Kinds whose raw fields WordPress keeps with serialize(): post meta and the widget option. Their values compare
     * by serialize(), which keeps types, key order and objects as the storage does; through JSON, 1.0 and 1, -0.0
     * and 0, or two key orders would look the same where the stored value is not. -0.0 and 0.0 alone compare
     * equal, as update_option() and update_metadata() see them (===) when they skip a write that changes nothing.
     */
    private const SERIALIZED_KINDS = ['post_meta', 'widget'];

    /**
     * JSON with the keys of every object sorted, so the same value always gives the same text; an object stays an
     * object after sorting, so it never matches a list. The value is first taken through JSON as every layout writer
     * of both hosts (and YOOtheme's own) stores it, so 1.0 and 1, or -0.0 and 0, give the same text: comparing them
     * apart would call a faithful JSON write a failure. For a value stored with serialize(), see SERIALIZED_KINDS.
     * The snapshot payload itself always keeps the exact value.
     *
     * @param mixed $value
     */
    public static function canonical($value): string
    {
        $stored = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $value = is_string($stored) ? json_decode($stored, true) : $value;
        $encoded = json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * Whether the decoded layout itself is stored with its PHP types: WordPress post meta held as an array is
     * written as it is and serialized. Every other layout is JSON text.
     *
     * @param array<string, array{exists: bool, value: mixed}> $fields
     */
    public static function keepsTypes(string $kind, array $fields): bool
    {
        if ($kind !== 'post_meta') {
            return false;
        }

        foreach ($fields as $field) {
            if (is_array($field) && is_array($field['value'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A decoded layout as its storage keeps it, for comparing two of them (see keepsTypes()).
     *
     * @param array<string, mixed> $layout
     */
    public static function layoutKey(array $layout, bool $keepsTypes): string
    {
        return $keepsTypes ? self::serialized($layout) : self::canonical($layout);
    }

    /**
     * The if_match of template/snapshot-restore: the raw fields the restore would overwrite, as they are now.
     *
     * @param array<string, array{exists: bool, value: mixed}> $fields
     */
    public static function restoreEtag(string $kind, array $fields): string
    {
        return hash('sha256', self::canonical([$kind, self::comparable($kind, $fields)]));
    }

    /**
     * What a template or widget record holds besides its layout: name, conditions, language, status.
     *
     * @param array<string, mixed> $record
     */
    public static function restFingerprint(array $record, string $layoutField, string $kind = ''): string
    {
        unset($record[$layoutField]);

        return hash('sha256', in_array($kind, self::SERIALIZED_KINDS, true) ? self::serialized($record) : self::canonical($record));
    }

    /**
     * @param array<string, array{exists: bool, value: mixed}> $a
     * @param array<string, array{exists: bool, value: mixed}> $b
     */
    public static function sameFields(array $a, array $b, string $kind = ''): bool
    {
        return self::canonical(self::comparable($kind, $a)) === self::canonical(self::comparable($kind, $b));
    }

    /**
     * Raw fields with each value of a serialized kind replaced by its serialize() text; the wrapper still sorts.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function comparable(string $kind, array $fields): array
    {
        if (!in_array($kind, self::SERIALIZED_KINDS, true)) {
            return $fields;
        }

        foreach ($fields as $name => $field) {
            if (is_array($field) && array_key_exists('value', $field)) {
                $fields[$name]['value'] = self::serialized($field['value']);
            }
        }

        return $fields;
    }

    /**
     * serialize() with every -0.0 written as 0.0 (see SERIALIZED_KINDS).
     *
     * @param mixed $value
     */
    private static function serialized($value): string
    {
        return serialize(self::unsignedZero($value));
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function unsignedZero($value)
    {
        if (is_float($value) && $value === 0.0) {
            return 0.0;
        }

        if (!is_array($value)) {
            return $value;
        }

        // A new array: writing into $value could reach the caller's data through a PHP reference.
        $copy = [];

        foreach ($value as $key => $item) {
            $copy[$key] = self::unsignedZero($item);
        }

        return $copy;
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

        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }

        if (array_is_list($value)) {
            return $value;
        }

        ksort($value, SORT_STRING);

        return (object) $value;
    }
}
