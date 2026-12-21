<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

/**
 * The element schemas of the installed Builder, read once per request.
 *
 * YOOtheme Pro 5.1 ships YOOtheme\Builder\ElementSchemas, the JSON Schemas of its element types for its own MCP
 * server: each type's title, description, synonyms and allowedChildren. We read them at runtime from the site's
 * theme through the class's public API, as its ElementSchemaController does; nothing of it is copied here. Before
 * 5.1, or when the Builder cannot be loaded, there are none.
 *
 * Mirrored from the WordPress plugin (Mirasai\WordPress\Tool\YoothemeElementSchemaSource): only read() differs,
 * because the Joomla API application has to boot YOOtheme first (YoothemeBoot).
 */
final class YoothemeElementSchemaSource
{
    /** @var array<string, mixed>|false|null false: not loaded yet; null: unavailable */
    private static $cache = false;

    /**
     * components: type => title, description and synonyms; allowed_children: type => the allowedChildren of its
     * schema (null, true, ['enum' => types] or ['not' => ['enum' => types]]). null when there are no schemas.
     *
     * @return array{components: array<string, array<string, mixed>>, allowed_children: array<string, mixed>, props: array<string, array>}|null
     */
    public static function load(): ?array
    {
        if (self::$cache === false) {
            self::$cache = self::read();
        }

        return self::$cache;
    }

    /**
     * @param object $schemas a YOOtheme\Builder\ElementSchemas
     * @return array{components: array<string, array<string, mixed>>, allowed_children: array<string, mixed>, props: array<string, array>}|null
     */
    public static function fromSchemas(object $schemas): ?array
    {
        $manifestHash = $schemas->manifestHash();
        $manifest = json_decode((string) ($schemas->blobs([$manifestHash])[$manifestHash] ?? ''), true);
        $catalog = is_array($manifest['components'] ?? null) ? $manifest['components'] : [];
        $hashes = [];
        $components = [];

        foreach ($catalog as $type => $entry) {
            if (!is_array($entry) || !is_string($entry['hash'] ?? null)) {
                continue;
            }

            $type = (string) $type;
            $hashes[$type] = $entry['hash'];
            $components[$type] = ['type' => $type, 'title' => is_string($entry['title'] ?? null) ? $entry['title'] : $type];

            if (is_string($entry['description'] ?? null) && $entry['description'] !== '') {
                $components[$type]['description'] = $entry['description'];
            }

            $synonyms = array_values(array_filter(is_array($entry['synonyms'] ?? null) ? $entry['synonyms'] : [], 'is_string'));
            if ($synonyms !== []) {
                $components[$type]['synonyms'] = $synonyms;
            }
        }

        if ($hashes === []) {
            return null;
        }

        $blobs = $schemas->blobs(array_values($hashes));
        $allowedChildren = [];
        $props = [];

        foreach ($hashes as $type => $hash) {
            $schema = json_decode((string) ($blobs[$hash] ?? ''), true);
            if (is_array($schema['properties']['props']['properties'] ?? null)) {
                $props[$type] = $schema['properties']['props']['properties'];
            }
            $allowedChildren[$type] = is_array($schema) ? ($schema['allowedChildren'] ?? null) : null;
        }

        return ['components' => $components, 'allowed_children' => $allowedChildren, 'props' => $props];
    }

    /**
     * @return array{components: array<string, array<string, mixed>>, allowed_children: array<string, mixed>, props: array<string, array>}|null
     */
    private static function read(): ?array
    {
        if (!class_exists(\YOOtheme\Builder\ElementSchemas::class) && YoothemeBoot::ensure() !== null) {
            return null;
        }

        if (
            !class_exists(\YOOtheme\Builder\ElementSchemas::class)
            || !class_exists(\YOOtheme\Builder::class)
            || !function_exists('YOOtheme\\app')
        ) {
            return null;
        }

        try {
            $builder = \YOOtheme\app(\YOOtheme\Builder::class);
            $config = \YOOtheme\app(\YOOtheme\Config::class);
            // As YOOtheme's own ElementSchemaController builds them: the types as serialized for the customizer
            $types = json_decode((string) json_encode($builder->getTypes()), true);

            $args = [is_array($types) ? $types : [], (string) $config('app.platform')];
            if (is_callable([\YOOtheme\Builder\ElementSchemas::class, 'customizerPanels'])) {
                $args[] = \YOOtheme\Builder\ElementSchemas::customizerPanels($config);
            }

            return self::fromSchemas(new \YOOtheme\Builder\ElementSchemas(...$args));
        } catch (\Throwable $exception) {
            return null;
        }
    }
}
