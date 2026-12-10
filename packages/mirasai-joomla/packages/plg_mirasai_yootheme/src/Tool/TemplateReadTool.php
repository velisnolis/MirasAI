<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

use Mirasai\Library\Tool\AbstractTool;
use Mirasai\Library\Tool\LayoutDiff;
use Mirasai\Library\Tool\LayoutSnapshots;
use Mirasai\Library\Tool\YooThemeElementNavigator;
use Mirasai\Library\Tool\YooThemeHelper;

class TemplateReadTool extends AbstractTool
{
    use TemplateElementSourceSupportTrait;

    private YooThemeHelper $yooHelper;

    public function __construct()
    {
        parent::__construct();
        $this->yooHelper = new YooThemeHelper($this->db);
    }

    public function getName(): string
    {
        return 'template/read';
    }

    public function getDescription(): string
    {
        return 'Reads a single YOOtheme Builder page template by key. Returns its assignment metadata, full layout JSON, '
            . 'and an array of translatable_nodes with replacement_key (same format as content/read\'s yootheme_translatable_nodes). '
            . 'Use the replacement_key values in template/translate\'s yootheme_text_replacements. '
            . 'mode=outline returns a nested type/path/title tree with no props; mode=bindings_only returns Dynamic Source bindings only. Both carry status on an element the Builder keeps but does not output, so a disabled row is visible without reading its props; bindings_only adds disabled_by for a binding sitting inside a disabled ancestor. The etag is always the full layout. since takes an earlier etag and answers what changed, element by element, instead of the layout.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'key' => [
                    'type' => 'string',
                    'description' => 'Template storage key as returned by template/list.',
                ],
                'mode' => YooThemeElementNavigator::readModeSchemaProperty(),
                'since' => LayoutDiff::sinceSchemaProperty(),
            ],
            'required' => ['key'],
        ];
    }

    public function handle(array $arguments): array
    {
        $key = trim((string) ($arguments['key'] ?? ''));

        if ($key === '') {
            return ['error' => 'Template key is required.'];
        }

        $mode = YooThemeElementNavigator::normalizeReadMode($arguments['mode'] ?? null);

        if (isset($mode['error'])) {
            return $mode;
        }

        $since = LayoutDiff::sinceArgument($arguments);

        if (is_array($since)) {
            return $since;
        }

        $templates = $this->yooHelper->loadTemplates();
        $template = $templates[$key] ?? null;

        if (!is_array($template)) {
            return ['error' => "Template {$key} not found."];
        }

        $layout = $this->yooHelper->getTemplateLayout($template);
        $etag = $this->yooHelper->buildTemplateEtag($template);

        if ($since !== null) {
            $atSince = hash_equals($etag, $since)
                ? null
                : (new LayoutSnapshots($this->db, $this->yooHelper))->layoutAtEtag('template', $key, $since);
            $changes = LayoutDiff::changesSince($since, $etag, $atSince, is_array($layout) ? $layout : ['type' => 'layout']);

            if ($changes !== null) {
                return ['key' => $key, 'name' => $this->yooHelper->getTemplateName($template), 'etag' => $etag] + $changes;
            }
        }
        $translatableNodes = $this->yooHelper->findTemplateTranslatableNodes($template);

        $response = [
            'key' => $key,
            'name' => $this->yooHelper->getTemplateName($template),
            'type' => is_string($template['type'] ?? null) ? $template['type'] : '',
            'language' => $this->yooHelper->getTemplateLanguage($template) ?: '*',
            'etag' => $etag,
            'mode' => $mode['mode'],
            'dynamic_only' => $translatableNodes === [],
            'has_static_text' => $translatableNodes !== [],
            'assignment_fingerprint' => $this->yooHelper->buildTemplateAssignmentFingerprint($template),
            'query' => is_array($template['query'] ?? null) ? $template['query'] : [],
            'params' => is_array($template['params'] ?? null) ? $template['params'] : [],
            'layout' => $layout,
            'translatable_nodes' => $translatableNodes,
            'translation_coverage_warnings' => (new \Mirasai\Library\Tool\YooThemeLayoutProcessor())->getTranslationCoverageWarnings($layout ?? []),
            'raw_template' => $template,
        ];

        if ($since !== null) {
            $response['since'] = LayoutDiff::sinceNotFound($since);
        }

        if ($mode['mode'] === 'full') {
            return $response;
        }

        unset($response['layout'], $response['translatable_nodes'], $response['raw_template'], $response['params']);

        if ($mode['mode'] === 'outline') {
            $response['tree'] = (new YooThemeElementNavigator())->outlineTree(is_array($layout) ? $layout : ['type' => 'layout']);

            return $response;
        }

        $response['bindings'] = $this->bindingsOnlyFromLayout(
            new YooThemeElementNavigator(),
            is_array($layout) ? $layout : ['type' => 'layout'],
        );

        return $response;
    }
}
