<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/**
 * What changed between two YOOtheme layouts, element by element, in the paths the element tools take.
 *
 * template/read since uses it through the since* helpers below.
 *
 * Children are matched in order: first the ones that are identical, then, between those, ones of the same type,
 * which are compared prop by prop. Between two identical ones, the pairing kept is the one with the most pairs and,
 * among those, the most children keeping their props.id. An element that moved shows as removed where it was and
 * added where it is.
 * path is a path in the newer layout, old_path one in the older.
 *
 * Mirrored in lib_mirasai. Both copies must stay free of WordPress and Joomla calls and identical apart from
 * the namespace and this line, so docker/test-layout-diff.php can run them as plain PHP.
 */
final class LayoutDiff
{
    public const MAX_CHANGES = 100;

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array{changes: list<array<string, mixed>>, change_count: int, truncated: bool}
     */
    public static function compare(array $old, array $new): array
    {
        $changes = [];
        self::walk($old, $new, 'root', 'root', $changes);

        return [
            'changes' => array_slice($changes, 0, self::MAX_CHANGES),
            'change_count' => count($changes),
            'truncated' => count($changes) > self::MAX_CHANGES,
        ];
    }

    /** @return array<string, string> */
    public static function sinceSchemaProperty(): array
    {
        return [
            'type' => 'string',
            'description' => 'An etag this layout had before, from an earlier read or write. The answer then lists what changed since, element by element (changes: update with the props that changed, add with the element, remove), instead of the layout; mode is ignored. It works when that etag is the current one, or the state right before a MirasAI write or restore still kept as a snapshot. Otherwise, as after a save in the Builder, the answer is the normal read with since.found false.',
        ];
    }

    /**
     * The since argument: null when absent, its etag, or an error.
     *
     * @param array<string, mixed> $arguments
     * @return string|array<string, string>|null
     */
    public static function sinceArgument(array $arguments): string|array|null
    {
        if (!array_key_exists('since', $arguments) || $arguments['since'] === null) {
            return null;
        }

        $since = is_string($arguments['since']) ? trim($arguments['since']) : '';

        return $since === ''
            ? ['error' => 'since must be an etag from an earlier read or write.', 'code' => 'invalid_since']
            : $since;
    }

    /**
     * What changed since $since, or null when the layout at that etag is not known here.
     *
     * @param array{layout: array<string, mixed>, snapshot_id: int, created_at: int, rest_changed: bool|null}|null $atSince
     * @param array<string, mixed> $current
     * @return array<string, mixed>|null
     */
    public static function changesSince(string $since, string $currentEtag, ?array $atSince, array $current): ?array
    {
        if (hash_equals($currentEtag, $since)) {
            return ['since' => ['etag' => $since, 'found' => true, 'unchanged' => true], 'changes' => [], 'change_count' => 0];
        }

        if ($atSince === null) {
            return null;
        }

        $diff = LayoutDiff::compare($atSince['layout'], $current);
        $sinceBlock = [
            'etag' => $since,
            'found' => true,
            'unchanged' => false,
            'snapshot_id' => $atSince['snapshot_id'],
            'snapshot_created_at' => gmdate('Y-m-d\TH:i:s\Z', $atSince['created_at']),
        ];

        if ($atSince['rest_changed'] !== null) {
            $sinceBlock['rest_changed'] = $atSince['rest_changed'];
        }

        return ['since' => $sinceBlock] + $diff;
    }

    /** @return array<string, mixed> */
    public static function sinceNotFound(string $since): array
    {
        return [
            'etag' => $since,
            'found' => false,
            'note' => 'No kept snapshot holds the layout at that etag, so this is the full read. A save in the Builder, or a snapshot older than 30 days or beyond the newest 20, leaves no trace here.',
        ];
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param list<array<string, mixed>> $changes
     */
    private static function node(array $old, array $new, string $oldPath, string $newPath, array &$changes): void
    {
        $update = [];
        $oldProps = is_array($old['props'] ?? null) ? $old['props'] : [];
        $newProps = is_array($new['props'] ?? null) ? $new['props'] : [];
        $props = self::fieldChanges($oldProps, $newProps);

        if ($props !== []) {
            $update['props'] = $props;
        }

        unset($old['props'], $old['children'], $new['props'], $new['children']);
        $fields = self::fieldChanges($old, $new);

        if ($fields !== []) {
            $update['fields'] = $fields;
        }

        if ($update !== []) {
            $changes[] = ['op' => 'update', 'path' => $newPath]
                + ($oldPath !== $newPath ? ['old_path' => $oldPath] : [])
                + ['type' => self::type($new)]
                + $update;
        }
    }

    /**
     * The children of two matched elements, as changes.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param list<array<string, mixed>> $changes
     */
    private static function children(array $old, array $new, string $oldPath, string $newPath, array &$changes): void
    {
        $a = self::childList($old);
        $b = self::childList($new);
        $keysA = array_map([self::class, 'key'], $a);
        $keysB = array_map([self::class, 'key'], $b);
        $i = 0;
        $j = 0;

        foreach ([...self::identicalPairs($keysA, $keysB), [count($a), count($b)]] as [$anchorA, $anchorB]) {
            self::gap($a, $b, $i, $anchorA, $j, $anchorB, $oldPath, $newPath, $changes);
            $i = $anchorA + 1;
            $j = $anchorB + 1;
        }
    }

    /**
     * Children between two identical pairs: paired ones are the same element, changed; the rest were removed or
     * added.
     *
     * @param list<array<string, mixed>> $a
     * @param list<array<string, mixed>> $b
     * @param list<array<string, mixed>> $changes
     */
    private static function gap(array $a, array $b, int $fromA, int $toA, int $fromB, int $toB, string $oldPath, string $newPath, array &$changes): void
    {
        $oldIds = [];

        for ($i = $fromA; $i < $toA; $i++) {
            if (self::id($a[$i]) !== null) {
                $oldIds[self::id($a[$i])] = true;
            }
        }

        // The ordered pairing with the most matches; among those, the one that keeps the most props.id.
        $n = $toA - $fromA;
        $m = $toB - $fromB;
        $match = $n + $m + 1;
        $best = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $weight = self::pairWeight($a[$fromA + $i], $b[$fromB + $j], $oldIds, $match);
                $best[$i][$j] = max($best[$i + 1][$j], $best[$i][$j + 1], $weight > 0 ? $best[$i + 1][$j + 1] + $weight : 0);
            }
        }

        $i = 0;
        $j = 0;

        while ($i < $n || $j < $m) {
            $weight = $i < $n && $j < $m ? self::pairWeight($a[$fromA + $i], $b[$fromB + $j], $oldIds, $match) : 0;

            if ($weight > 0 && $best[$i][$j] === $best[$i + 1][$j + 1] + $weight) {
                $ai = $fromA + $i++;
                $bj = $fromB + $j++;
                self::walk($a[$ai], $b[$bj], self::childPath($oldPath, $a[$ai], $ai), self::childPath($newPath, $b[$bj], $bj), $changes);
            } elseif ($j >= $m || ($i < $n && $best[$i][$j] === $best[$i + 1][$j])) {
                $ai = $fromA + $i++;
                $changes[] = ['op' => 'remove', 'old_path' => self::childPath($oldPath, $a[$ai], $ai), 'type' => self::type($a[$ai])];
            } else {
                $bj = $fromB + $j++;
                $changes[] = self::added($newPath, $b[$bj], $bj);
            }
        }
    }

    /**
     * How much pairing an old child with a new one is worth: 0 when they cannot be the same element (another type, or
     * the new one keeps another old child's id), $match for a pair, one more when it keeps its props.id.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param array<string, true> $oldIds
     */
    private static function pairWeight(array $old, array $new, array $oldIds, int $match): int
    {
        $oldId = self::id($old);
        $newId = self::id($new);

        if (self::type($old) !== self::type($new) || ($newId !== null && $newId !== $oldId && isset($oldIds[$newId]))) {
            return 0;
        }

        return $match + ($oldId !== null && $oldId === $newId ? 1 : 0);
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param list<array<string, mixed>> $changes
     */
    private static function walk(array $old, array $new, string $oldPath, string $newPath, array &$changes): void
    {
        self::node($old, $new, $oldPath, $newPath, $changes);
        self::children($old, $new, $oldPath, $newPath, $changes);
    }

    /**
     * Longest run of identical children kept in order, as index pairs.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{int, int}>
     */
    private static function identicalPairs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $length = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $length[$i][$j] = $a[$i] === $b[$j]
                    ? $length[$i + 1][$j + 1] + 1
                    : max($length[$i + 1][$j], $length[$i][$j + 1]);
            }
        }

        $pairs = [];
        $i = 0;
        $j = 0;

        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $pairs[] = [$i, $j];
                $i++;
                $j++;
            } elseif ($length[$i + 1][$j] >= $length[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $pairs;
    }

    /**
     * Keys whose value differs: from is left out for a key that was not there, to for one that is gone.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array<string, array<string, mixed>>
     */
    private static function fieldChanges(array $old, array $new): array
    {
        $changes = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $name) {
            $had = array_key_exists($name, $old);
            $has = array_key_exists($name, $new);

            if ($had && $has && self::key($old[$name]) === self::key($new[$name])) {
                continue;
            }

            $changes[(string) $name] = ($had ? ['from' => $old[$name]] : []) + ($has ? ['to' => $new[$name]] : []);
        }

        ksort($changes, SORT_STRING);

        return $changes;
    }

    /**
     * @param array<string, mixed> $element
     * @return array<string, mixed>
     */
    private static function added(string $parentPath, array $element, int $index): array
    {
        return ['op' => 'add', 'path' => self::childPath($parentPath, $element, $index), 'type' => self::type($element), 'element' => $element];
    }

    /**
     * @param array<string, mixed> $node
     * @return list<array<string, mixed>>
     */
    private static function childList(array $node): array
    {
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];

        return array_map(static fn ($child): array => is_array($child) ? $child : [], $children);
    }

    /** @param array<string, mixed> $element */
    private static function childPath(string $parentPath, array $element, int $index): string
    {
        return $parentPath . '>' . self::type($element) . '[' . $index . ']';
    }

    /** @param array<string, mixed> $node */
    private static function id(array $node): ?string
    {
        $id = $node['props']['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @param array<string, mixed> $node */
    private static function type(array $node): string
    {
        return is_string($node['type'] ?? null) && trim($node['type']) !== '' ? trim($node['type']) : 'unknown';
    }

    /**
     * The same text for the same value, whatever the key order of its objects.
     *
     * @param mixed $value
     */
    private static function key($value): string
    {
        $encoded = json_encode(self::sorted($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($encoded) ? $encoded : serialize($value);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sorted($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        $value = array_map([self::class, 'sorted'], $value);

        if (array_is_list($value)) {
            return $value;
        }

        ksort($value, SORT_STRING);

        return (object) $value;
    }
}
