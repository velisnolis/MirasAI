<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

/**
 * Finds element types by what they are for, in the catalog of YOOtheme 5.1's element schemas
 * (YoothemeElementSchemaSource): type, title, description and synonyms, e.g. "faq" finds the accordion.
 *
 * Identical in the WordPress plugin (Mirasai\WordPress\Tool\YoothemeElementCatalog).
 */
final class YoothemeElementCatalog
{
    public const DEFAULT_LIMIT = 20;

    /**
     * @param array<string, array<string, mixed>> $components type => type, title, description, synonyms
     */
    public function __construct(private array $components, private YoothemeElementPlacement $placement)
    {
    }

    public static function fromInstalledBuilder(): ?self
    {
        $schemas = YoothemeElementSchemaSource::load();

        return $schemas === null
            ? null
            : new self($schemas['components'], new YoothemeElementPlacement($schemas['allowed_children']));
    }

    /**
     * The components matching the most words of search, best first, each with the parents it goes inside.
     * A word matches a type or title (3), a synonym (2) or the description (1), as a whole word or its start.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $search, int $limit = self::DEFAULT_LIMIT): array
    {
        $words = self::words($search);

        if ($words === []) {
            return [];
        }

        $scored = [];

        foreach ($this->components as $type => $component) {
            $score = 0;
            $haystacks = [
                3 => self::words($type . ' ' . (string) ($component['title'] ?? '')),
                2 => self::words(implode(' ', is_array($component['synonyms'] ?? null) ? $component['synonyms'] : [])),
                1 => self::words((string) ($component['description'] ?? '')),
            ];

            foreach ($words as $word) {
                foreach ($haystacks as $weight => $haystack) {
                    if (self::matches($word, $haystack)) {
                        $score += $weight;
                        break;
                    }
                }
            }

            if ($score > 0) {
                $scored[] = ['score' => $score, 'type' => (string) $type, 'component' => $component];
            }
        }

        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['type']] <=> [$a['score'], $b['type']]);

        return array_map(function (array $hit): array {
            $component = $hit['component'];
            $parents = $this->placement->parentsOf($hit['type']);

            if ($parents !== []) {
                $component['allowed_parents'] = $parents;
            }

            return $component;
        }, array_slice($scored, 0, max(1, $limit)));
    }

    /**
     * @param list<string> $haystack
     */
    private static function matches(string $word, array $haystack): bool
    {
        foreach ($haystack as $candidate) {
            if ($candidate === $word || (strlen($word) >= 3 && str_starts_with($candidate, $word))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lowercase words; underscores and hyphens split, so grid_item matches "item".
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_unique(array_filter($parts, static fn (string $part): bool => $part !== '')));
    }
}
