<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

/**
 * Which element types may sit inside which, as the installed Builder says: the allowedChildren of YOOtheme 5.1's
 * element schemas (YoothemeElementSchemaSource). Before 5.1 there are no rules and nothing is checked.
 *
 * Identical in the WordPress plugin (Mirasai\WordPress\Tool\YoothemeElementPlacement).
 */
final class YoothemeElementPlacement
{
    private const MAX_REPORTED = 10;

    /**
     * @param array<string, array<string, mixed>|true|null> $allowedChildren type => allowedChildren of its schema:
     *        null (no rule), true (anything), ['enum' => types] or ['not' => ['enum' => types]]
     */
    public function __construct(private array $allowedChildren)
    {
    }

    /**
     * The rules of the installed Builder, null when it has none to give.
     */
    public static function fromInstalledBuilder(): ?self
    {
        $schemas = YoothemeElementSchemaSource::load();

        return $schemas === null ? null : new self($schemas['allowed_children']);
    }

    /**
     * The first new misplacements of after: those of a parent and child type pair that occurs misplaced more
     * often in after than in before, so a write never fails on what the layout already had. null when none.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, mixed>|null
     */
    public function check(array $before, array $after): ?array
    {
        $old = [];
        $this->collect($before, 'root', $old);
        $new = [];
        $this->collect($after, 'root', $new);

        $counts = [];
        foreach ($old as $issue) {
            $counts[$issue['pair']] = ($counts[$issue['pair']] ?? 0) + 1;
        }

        $added = [];
        $seen = [];
        foreach ($new as $issue) {
            $seen[$issue['pair']] = ($seen[$issue['pair']] ?? 0) + 1;

            if ($seen[$issue['pair']] > ($counts[$issue['pair']] ?? 0)) {
                unset($issue['pair']);
                $added[] = $issue;
            }
        }

        if ($added === []) {
            return null;
        }

        $first = $added[0];

        return [
            'error' => $first['message'],
            'code' => 'invalid_placement',
            'at' => $first['path'],
            'misplaced' => array_slice($added, 0, self::MAX_REPORTED),
            'misplaced_count' => count($added),
            'rules_source' => 'YOOtheme\\Builder\\ElementSchemas',
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param list<array<string, mixed>> $issues
     */
    private function collect(array $node, string $path, array &$issues): void
    {
        $parent = is_string($node['type'] ?? null) ? $node['type'] : '';

        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $index => $child) {
            if (!is_array($child)) {
                continue;
            }

            $type = is_string($child['type'] ?? null) && $child['type'] !== '' ? $child['type'] : '';
            $childPath = $path . '>' . ($type !== '' ? $type : 'unknown') . '[' . $index . ']';

            if ($type !== '' && !$this->accepts($parent, $type)) {
                $issues[] = $this->issue($parent, $type, $childPath);
            }

            $this->collect($child, $childPath, $issues);
        }
    }

    /**
     * A parent without rules, e.g. a third-party container, accepts anything: there is nothing to judge by.
     */
    private function accepts(string $parent, string $child): bool
    {
        $rule = $this->allowedChildren[$parent] ?? null;

        if (!is_array($rule)) {
            return true;
        }

        if (is_array($rule['enum'] ?? null)) {
            return in_array($child, $rule['enum'], true);
        }

        if (is_array($rule['not']['enum'] ?? null)) {
            return !in_array($child, $rule['not']['enum'], true);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function issue(string $parent, string $child, string $path): array
    {
        $parents = $this->parentsOf($child);
        $message = "An element of type \"{$child}\" is not allowed inside \"{$parent}\" at {$path}.";

        if ($parents !== []) {
            $message .= ' It goes inside: ' . implode(', ', $parents) . '.';
        }

        $issue = [
            'pair' => $parent . '>' . $child,
            'path' => $path,
            'type' => $child,
            'parent_type' => $parent,
            'message' => $message,
        ];

        if ($parents !== []) {
            $issue['allowed_parents'] = $parents;
        }

        $rule = $this->allowedChildren[$parent] ?? null;
        if (is_array($rule) && is_array($rule['enum'] ?? null)) {
            $issue['parent_accepts'] = $rule['enum'];
        }

        return $issue;
    }

    /**
     * The types that list child among theirs. Open containers (a column) are left out unless nothing else takes it,
     * because they accept every element and would say nothing.
     *
     * @return list<string>
     */
    public function parentsOf(string $child): array
    {
        $listed = [];
        $open = [];

        foreach ($this->allowedChildren as $type => $rule) {
            if (is_array($rule) && is_array($rule['enum'] ?? null) && in_array($child, $rule['enum'], true)) {
                $listed[] = (string) $type;
            } elseif (is_array($rule) && is_array($rule['not']['enum'] ?? null) && !in_array($child, $rule['not']['enum'], true)) {
                $open[] = (string) $type;
            }
        }

        $parents = $listed !== [] ? $listed : $open;
        sort($parents, SORT_STRING);

        return $parents;
    }
}
