<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

class TemplateElementTypesTool extends TemplateReadTool
{
    public function getName(): string
    {
        return 'template/element-types';
    }

    public function getDescription(): string
    {
        return 'Summarizes observed YOOtheme Builder element types and the installed runtime element registry. Can target all layouts or one key, post_id, or widget_id. '
            . 'With search, finds element types by what they are for instead (e.g. "faq" finds accordion), with their description, synonyms and allowed_parents; needs YOOtheme Pro 5.1 or later.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => array_merge($this->targetSelectorSchema(), [
                'include_runtime' => [
                    'type' => 'boolean',
                    'description' => 'Include installed YOOtheme runtime element types. Defaults to true.',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Words describing the element you need, e.g. "faq", "carousel" or "pricing table". Returns only the matching components of the installed Builder, best first (at most ' . YoothemeElementCatalog::DEFAULT_LIMIT . '). Not combined with a target.',
                ],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array
    {
        if (array_key_exists('search', $arguments)) {
            return self::searchCatalog($arguments, YoothemeElementCatalog::fromInstalledBuilder());
        }

        $helper = new YoothemeWpHelper();
        $navigator = new YoothemeElementNavigator();
        $hasTarget = trim((string) ($arguments['key'] ?? '')) !== ''
            || (int) ($arguments['post_id'] ?? 0) > 0
            || trim((string) ($arguments['widget_id'] ?? '')) !== '';

        if ($hasTarget) {
            $target = $helper->resolveTarget($arguments);
            if (isset($target['error'])) {
                return $target;
            }

            $layouts = [$target['layout']];
            $targetMeta = [
                'storage' => $target['storage'],
                'id' => $target['id'],
                'label' => $target['label'],
                'etag' => $target['etag'],
            ];
        } else {
            $layouts = [];
            foreach ($helper->listLayouts(['template', 'post', 'widget']) as $row) {
                if (($row['storage'] ?? '') === 'template' && is_string($row['key'] ?? null)) {
                    $target = $helper->resolveTarget(['key' => $row['key']]);
                } elseif (($row['storage'] ?? '') === 'post' && isset($row['post_id'])) {
                    $target = $helper->resolveTarget(['post_id' => (int) $row['post_id']]);
                } elseif (($row['storage'] ?? '') === 'widget' && is_string($row['widget_id'] ?? null)) {
                    $target = $helper->resolveTarget(['widget_id' => $row['widget_id']]);
                } else {
                    continue;
                }

                if (!isset($target['error'])) {
                    $layouts[] = $target['layout'];
                }
            }

            $targetMeta = null;
        }

        $includeRuntime = !array_key_exists('include_runtime', $arguments) || (bool) $arguments['include_runtime'];
        $observed = $navigator->summarizeTypes($layouts);

        return [
            'target' => $targetMeta,
            'layout_count' => count($layouts),
            'observed_type_count' => count($observed),
            'observed_types' => $observed,
            'runtime_source' => $helper->elementsRuntimeSource(),
            'runtime_type_count' => $includeRuntime ? count($helper->listRuntimeElementTypes()) : null,
            'runtime_types' => $includeRuntime ? $helper->listRuntimeElementTypes() : null,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function searchCatalog(array $arguments, ?YoothemeElementCatalog $catalog): array
    {
        $search = is_string($arguments['search'] ?? null) ? trim($arguments['search']) : '';

        if ($search === '') {
            return ['error' => 'search must be a non-empty string.', 'code' => 'invalid_search'];
        }

        foreach (['key', 'post_id', 'widget_id'] as $selector) {
            if (isset($arguments[$selector])) {
                return ['error' => "search finds element types of the installed Builder; it does not take {$selector}.", 'code' => 'search_with_target'];
            }
        }

        if ($catalog === null) {
            return [
                'error' => 'Searching element types needs the element schemas of YOOtheme Pro 5.1 or later. Without them, use template/element-types without search and template/element-schema.',
                'code' => 'element_catalog_unavailable',
            ];
        }

        $components = $catalog->search($search);

        return [
            'search' => $search,
            'count' => count($components),
            'components' => $components,
            'source' => 'YOOtheme\\Builder\\ElementSchemas',
            'next' => 'template/element-schema with a type gives its fields.',
        ];
    }
}
