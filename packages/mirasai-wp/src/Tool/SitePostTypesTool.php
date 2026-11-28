<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

class SitePostTypesTool extends AbstractTool
{
    public function getName(): string
    {
        return 'site/post-types';
    }

    public function getDescription(): string
    {
        return 'Lists all registered WordPress post types and taxonomies (including those registered in PHP code or mu-plugins, not only ACF UI), with labels, public/REST visibility, rewrite slugs, archive settings, and linked taxonomies/object types. Read-only.';
    }

    /**
     * @return array<string, mixed>
     */
    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'custom_only' => [
                    'type' => 'boolean',
                    'description' => 'When true, exclude WordPress built-in post types and taxonomies (_builtin=true). Defaults to false.',
                ],
                'include_internal' => [
                    'type' => 'boolean',
                    'description' => 'When true, include internal non-public plumbing types (revisions, nav_menu_item, wp_template, acf-field, etc.). Defaults to false.',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array
    {
        $customOnly = !empty($arguments['custom_only']);
        $includeInternal = !empty($arguments['include_internal']);

        $postTypes = $this->collectPostTypes($customOnly, $includeInternal);
        $taxonomies = $this->collectTaxonomies($customOnly, $includeInternal);

        return [
            'ok' => true,
            'filters' => [
                'custom_only' => $customOnly,
                'include_internal' => $includeInternal,
            ],
            'post_types_count' => count($postTypes),
            'post_types' => $postTypes,
            'taxonomies_count' => count($taxonomies),
            'taxonomies' => $taxonomies,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectPostTypes(bool $customOnly, bool $includeInternal): array
    {
        if (!function_exists('get_post_types')) {
            return [];
        }

        $objects = get_post_types([], 'objects');
        if (!is_array($objects)) {
            return [];
        }

        $items = [];
        foreach ($objects as $key => $type) {
            if (!is_object($type)) {
                continue;
            }

            $name = is_string($type->name ?? null) && $type->name !== '' ? $type->name : (string) $key;
            $builtin = !empty($type->_builtin);
            $public = !empty($type->public);
            $publiclyQueryable = !empty($type->publicly_queryable);
            $showUi = !empty($type->show_ui);
            $showInRest = !empty($type->show_in_rest);

            if ($customOnly && $builtin) {
                continue;
            }

            if (!$includeInternal && !$this->isVisibleByDefault($builtin, $public, $publiclyQueryable, $showUi, $showInRest)) {
                continue;
            }

            $hasArchive = is_string($type->has_archive ?? null) && $type->has_archive !== ''
                ? $type->has_archive
                : !empty($type->has_archive);

            $archiveUrl = null;
            if ($hasArchive !== false && function_exists('get_post_type_archive_link')) {
                $link = get_post_type_archive_link($name);
                if (is_string($link) && $link !== '') {
                    $archiveUrl = $link;
                }
            }

            $taxonomies = [];
            if (function_exists('get_object_taxonomies')) {
                $rawTaxonomies = get_object_taxonomies($name, 'names');
                if (is_array($rawTaxonomies)) {
                    $taxonomies = array_values(array_filter($rawTaxonomies, static fn($tax): bool => is_string($tax) && $tax !== ''));
                }
            } elseif (isset($type->taxonomies) && is_array($type->taxonomies)) {
                $taxonomies = array_values(array_filter($type->taxonomies, static fn($tax): bool => is_string($tax) && $tax !== ''));
            }
            sort($taxonomies);

            $items[] = [
                'name' => $name,
                'label' => is_string($type->label ?? null) && $type->label !== '' ? $type->label : $name,
                'builtin' => $builtin,
                'public' => $public,
                'publicly_queryable' => $publiclyQueryable,
                'show_ui' => $showUi,
                'show_in_rest' => $showInRest,
                'rest_base' => is_string($type->rest_base ?? null) && $type->rest_base !== '' ? $type->rest_base : null,
                'hierarchical' => !empty($type->hierarchical),
                'has_archive' => $hasArchive,
                'archive_url' => $archiveUrl,
                'rewrite' => $this->normalizeRewrite($type->rewrite ?? false),
                'taxonomies' => $taxonomies,
            ];
        }

        usort($items, static fn(array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectTaxonomies(bool $customOnly, bool $includeInternal): array
    {
        if (!function_exists('get_taxonomies')) {
            return [];
        }

        $objects = get_taxonomies([], 'objects');
        if (!is_array($objects)) {
            return [];
        }

        $items = [];
        foreach ($objects as $key => $taxonomy) {
            if (!is_object($taxonomy)) {
                continue;
            }

            $name = is_string($taxonomy->name ?? null) && $taxonomy->name !== '' ? $taxonomy->name : (string) $key;
            $builtin = !empty($taxonomy->_builtin);
            $public = !empty($taxonomy->public);
            $publiclyQueryable = !empty($taxonomy->publicly_queryable);
            $showUi = !empty($taxonomy->show_ui);
            $showInRest = !empty($taxonomy->show_in_rest);

            if ($customOnly && $builtin) {
                continue;
            }

            if (!$includeInternal && !$this->isVisibleByDefault($builtin, $public, $publiclyQueryable, $showUi, $showInRest)) {
                continue;
            }

            $objectTypes = [];
            if (isset($taxonomy->object_type) && is_array($taxonomy->object_type)) {
                $objectTypes = array_values(array_filter(
                    $taxonomy->object_type,
                    static fn($objectType): bool => is_string($objectType) && $objectType !== ''
                ));
            }
            sort($objectTypes);

            $items[] = [
                'name' => $name,
                'label' => is_string($taxonomy->label ?? null) && $taxonomy->label !== '' ? $taxonomy->label : $name,
                'builtin' => $builtin,
                'public' => $public,
                'publicly_queryable' => $publiclyQueryable,
                'show_ui' => $showUi,
                'show_in_rest' => $showInRest,
                'rest_base' => is_string($taxonomy->rest_base ?? null) && $taxonomy->rest_base !== '' ? $taxonomy->rest_base : null,
                'hierarchical' => !empty($taxonomy->hierarchical),
                'object_types' => $objectTypes,
                'rewrite' => $this->normalizeRewrite($taxonomy->rewrite ?? false),
            ];
        }

        usort($items, static fn(array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $items;
    }

    private function isVisibleByDefault(
        bool $builtin,
        bool $public,
        bool $publiclyQueryable,
        bool $showUi,
        bool $showInRest
    ): bool {
        if ($public) {
            return true;
        }

        return !$builtin && ($showUi || $publiclyQueryable || $showInRest);
    }

    /**
     * @return bool|array<string, mixed>
     */
    private function normalizeRewrite(mixed $rewrite): bool|array
    {
        if (is_bool($rewrite)) {
            return $rewrite;
        }

        if (!is_array($rewrite)) {
            return false;
        }

        $normalized = [];
        foreach (['slug', 'with_front', 'feeds', 'pages', 'hierarchical'] as $field) {
            if (array_key_exists($field, $rewrite) && (is_scalar($rewrite[$field]) || $rewrite[$field] === null)) {
                $normalized[$field] = $rewrite[$field];
            }
        }

        return $normalized !== [] ? $normalized : true;
    }
}
