<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

use Mirasai\Library\Tool\AbstractTool;
use Mirasai\Library\Tool\LayoutSnapshots;
use Mirasai\Library\Tool\YooThemeElementNavigator;
use Mirasai\Library\Tool\YooThemeHelper;

use Mirasai\Library\Mcp\PreviewToken;

abstract class AbstractTemplateElementWriteTool extends AbstractTool
{
    protected YooThemeHelper $yooHelper;

    /** @var array<string, mixed>|null the layout applyToLayout() is working on */
    private ?array $layoutInMemory = null;

    public function __construct()
    {
        parent::__construct();
        $this->yooHelper = new YooThemeHelper($this->db);
    }

    /**
     * Run this tool's change on a layout in memory: no target, no etag and no write. The result is
     * what the tool's mutation returns, with the changed layout under layout, or an error.
     * template/element-batch chains tools through here so that each one keeps its own checks.
     *
     * @param array<string, mixed> $layout
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function applyToLayout(array $layout, array $arguments): array
    {
        $this->layoutInMemory = $layout;

        try {
            return $this->handle($arguments);
        } finally {
            $this->layoutInMemory = null;
        }
    }

    // Only the most recent, verified write can acknowledge a lost reply.
    protected function replay(array $args, string $storage, string $id, string $current): ?array
    {
        if (($args['dry_run'] ?? false) || ($args['confirm_guarded_write'] ?? false) !== true) {
            return null;
        }

        $store = (new LayoutSnapshots($this->db, $this->yooHelper))->store();
        if (!$store->isAvailable()) {
            return null;
        }
        $last = $store->listFor($storage, $id, 1)[0] ?? null;
        if (!$last || $last['outcome'] !== 'written' || $last['tool'] !== $this->getName()
            || $last['etag_before'] !== $args['if_match'] || $last['etag_after'] !== $current) {
            return null;
        }
        $row = $store->get((int) $last['id']);
        if (($row['payload']['request_hash'] ?? null) !== PreviewToken::for($this->getName(), $args)) {
            return null;
        }

        return [
            'already_applied' => true, 'would_change' => false, 'dry_run' => false,
            'old_etag' => $last['etag_before'], 'new_etag' => $current,
            'snapshot_id' => (int) $last['id'],
        ];
    }

    public function getPermissions(): array
    {
        return [
            'risk_level' => self::RISK_GUARDED_WRITE,
            'idempotent' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function targetSelectorSchema(): array
    {
        return [
            'key' => [
                'type' => 'string',
                'description' => 'Template storage key as returned by template/list. Use one of key, article_id, or module_id.',
            ],
            'article_id' => [
                'type' => 'integer',
                'description' => 'Optional Joomla article ID with a YOOtheme Builder layout in fulltext. Use one of key, article_id, or module_id.',
            ],
            'module_id' => [
                'type' => 'integer',
                'description' => 'Optional YOOtheme Builder module ID with a layout in #__modules.content. Use one of key, article_id, or module_id.',
            ],
        ];
    }

    /**
     * Refuse prop values the installed element does not offer.
     *
     * Silence is not an option here, but neither is guessing: when the element
     * definition cannot be loaded — a third-party element, a type YOOtheme no
     * longer ships — there is nothing to check against, and the write proceeds
     * exactly as it did before.
     *
     * @param array<string, mixed> $props
     * @return array<string, mixed>|null
     */
    protected function rejectInvalidProps(string $elementType, array $props): ?array
    {
        if ($elementType === '' || $props === []) {
            return null;
        }

        $definition = YoothemeElementDefinitionLoader::load($elementType);

        if (isset($definition['error']) || !is_array($definition['fields'] ?? null)) {
            return null;
        }

        return YoothemePropsValidator::validate($elementType, $definition['fields'], $props);
    }


    /**
     * rejectInvalidProps() on every node of an element tree, so a section added with its rows,
     * columns and elements is checked as a whole. at is the node's place inside the added element.
     *
     * @param array<string, mixed> $element
     * @return array<string, mixed>|null
     */
    protected function rejectInvalidTree(array $element, string $at = 'element'): ?array
    {
        $rejection = $this->rejectInvalidProps(
            (string) ($element['type'] ?? ''),
            is_array($element['props'] ?? null) ? $element['props'] : []
        );

        if ($rejection !== null) {
            return $rejection + ['at' => $at];
        }

        foreach (is_array($element['children'] ?? null) ? $element['children'] : [] as $index => $child) {
            if (is_array($child)) {
                $type = is_string($child['type'] ?? null) && $child['type'] !== '' ? $child['type'] : 'unknown';
                $rejection = $this->rejectInvalidTree($child, $at . '>' . $type . '[' . $index . ']');

                if ($rejection !== null) {
                    return $rejection;
                }
            }
        }

        return null;
    }

    /**
     * The layouts the installed Builder offers for a row, null when its definition cannot be read.
     *
     * @return list<string>|null
     */
    protected function rowLayoutOptions(): ?array
    {
        $definition = YoothemeElementDefinitionLoader::load('row');

        return isset($definition['error']) ? null : YoothemeRowLayout::options($definition);
    }

    /**
     * Set layout on every row of an added element that has columns and no layout, when the widths
     * match one Builder layout (F-044). Rows that cannot be filled come back as warnings.
     *
     * @param array<string, mixed> $element
     * @param list<string>|null $options
     * @param list<array<string, mixed>> $filled
     * @param list<array<string, mixed>> $warnings
     * @return array<string, mixed>
     */
    protected function fillRowLayouts(array $element, ?array $options, array &$filled, array &$warnings, string $at = 'element'): array
    {
        if (($element['type'] ?? null) === 'row') {
            $row = YoothemeRowLayout::filled($element, $options);

            if ($row !== null) {
                $element = $row;
                $filled[] = ['at' => $at, 'layout' => $row['props']['layout']];
            } else {
                $issue = YoothemeRowLayout::check($element, $options);

                if ($issue !== null) {
                    $warnings[] = self::rowLayoutWarning($issue, 'at', $at);
                }
            }
        }

        if (is_array($element['children'] ?? null)) {
            foreach ($element['children'] as $index => $child) {
                if (is_array($child)) {
                    $type = is_string($child['type'] ?? null) && $child['type'] !== '' ? $child['type'] : 'unknown';
                    $element['children'][$index] = $this->fillRowLayouts($child, $options, $filled, $warnings, $at . '>' . $type . '[' . $index . ']');
                }
            }
        }

        return $element;
    }

    /**
     * @param array<string, mixed> $issue from YoothemeRowLayout::check()
     * @return array<string, mixed>
     */
    protected static function rowLayoutWarning(array $issue, string $key, string $place): array
    {
        return [
            'code' => 'row_layout_mismatch',
            $key => $place,
            'message' => YoothemeRowLayout::message($issue),
            'fix' => YoothemeRowLayout::fix($issue),
            'suggested_layout' => $issue['suggested_layout'],
        ];
    }

    /**
     * After a write to a row's layout or to a column's width_*, the row whose layout no longer
     * describes its columns, as a warning (F-044). null when the write touched neither.
     *
     * @param array<string, mixed> $layout the layout after the write
     * @param array<string, mixed> $props the props written
     * @return array<string, mixed>|null
     */
    protected function rowLayoutWarningAfterUpdate(array $layout, string $path, string $type, array $props, bool $merge): ?array
    {
        $keys = array_map('strval', array_keys($props));

        if ($type === 'row' && (!$merge || in_array('layout', $keys, true))) {
            $rowPath = $path;
        } elseif ($type === 'column' && (!$merge || preg_grep('/^width_/', $keys) !== [])) {
            $separator = strrpos($path, '>');
            $rowPath = $separator === false ? '' : substr($path, 0, $separator);
        } else {
            return null;
        }

        $row = (new YooThemeElementNavigator())->findElement($layout, $rowPath);

        if (($row['element']['type'] ?? null) !== 'row') {
            return null;
        }

        $issue = YoothemeRowLayout::check($row['element'], $this->rowLayoutOptions());

        return $issue === null ? null : self::rowLayoutWarning($issue, 'path', $rowPath);
    }

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    protected function mutateTemplateElement(array $arguments, callable $mutator): array
    {
        if ($this->layoutInMemory !== null) {
            return $mutator($this->layoutInMemory, $arguments);
        }

        $mutator = self::withPlacementCheck($mutator);
        $key = trim((string) ($arguments['key'] ?? ''));
        $articleId = (int) ($arguments['article_id'] ?? 0);
        $moduleId = (int) ($arguments['module_id'] ?? 0);
        $ifMatch = trim((string) ($arguments['if_match'] ?? ''));
        $dryRun = ($arguments['dry_run'] ?? null) === true;
        $confirmed = ($arguments['confirm_guarded_write'] ?? null) === true;
        $selectorCount = ($key !== '' ? 1 : 0) + ($articleId > 0 ? 1 : 0) + ($moduleId > 0 ? 1 : 0);

        if ($selectorCount === 0 || $ifMatch === '') {
            return [
                'error' => 'key, article_id, or module_id, and if_match are required.',
                'code' => 'missing_if_match',
            ];
        }

        if ($selectorCount > 1) {
            return [
                'error' => 'Provide only one of key, article_id, or module_id.',
                'code' => 'ambiguous_storage',
            ];
        }

        if (!$dryRun && !$confirmed) {
            return [
                'error' => 'This is a guarded write. Retry with dry_run=true first, then confirm_guarded_write=true if the preview is correct.',
                'code' => 'guarded_write_confirmation_required',
            ];
        }

        if ($moduleId > 0) {
            return $this->mutateModuleElement($moduleId, $ifMatch, $dryRun, $arguments, $mutator);
        }

        if ($articleId > 0) {
            return $this->mutateArticleElement($articleId, $ifMatch, $dryRun, $arguments, $mutator);
        }

        return $this->mutateStoredTemplateElement($key, $ifMatch, $dryRun, $arguments, $mutator);
    }

    /**
     * The mutator, refusing a result that puts an element where the installed Builder does not allow it, e.g. a
     * headline straight inside a row. Checked once on the final layout, so template/element-batch is judged as a
     * whole. Without YOOtheme 5.1's element schemas nothing is checked.
     *
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $mutator
     * @return callable(array<string, mixed>, array<string, mixed>): array<string, mixed>
     */
    private static function withPlacementCheck(callable $mutator): callable
    {
        return static function (array $layout, array $arguments) use ($mutator): array {
            $mutation = $mutator($layout, $arguments);

            if (isset($mutation['error']) || !is_array($mutation['layout'] ?? null)) {
                return $mutation;
            }

            $placement = YoothemeElementPlacement::fromInstalledBuilder();
            $rejection = $placement === null ? null : $placement->check($layout, $mutation['layout']);

            return $rejection ?? $mutation;
        };
    }

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    private function mutateStoredTemplateElement(string $key, string $ifMatch, bool $dryRun, array $arguments, callable $mutator): array
    {
        $templates = $this->yooHelper->loadTemplates();
        $template = $templates[$key] ?? null;

        if (!is_array($template)) {
            return ['error' => "Template {$key} not found."];
        }

        $currentEtag = $this->yooHelper->buildTemplateEtag($template);

        if (!hash_equals($currentEtag, $ifMatch)) {
            return $this->replay($arguments, 'template', $key, $currentEtag) ?? [
                'error' => 'Template etag mismatch. Re-read the template and retry with the fresh etag.',
                'code' => 'stale_etag',
                'expected_etag' => $currentEtag,
                'provided_etag' => $ifMatch,
            ];
        }

        $layout = $this->yooHelper->getTemplateLayout($template);

        if ($layout === null) {
            return ['error' => "Template {$key} has no layout."];
        }

        $mutation = $mutator($layout, $arguments);

        if (isset($mutation['error'])) {
            return $mutation;
        }

        if (!isset($mutation['layout']) || !is_array($mutation['layout'])) {
            return [
                'error' => 'Internal error: mutation did not return a layout.',
                'code' => 'missing_mutation_layout',
            ];
        }

        $this->yooHelper->setTemplateLayout($template, $mutation['layout']);
        $newEtag = $this->yooHelper->buildTemplateEtag($template);
        $wouldChange = !hash_equals($currentEtag, $newEtag);
        $responseTemplates = $templates;
        $responseTemplates[$key] = $template;
        $snapshotId = null;

        if ($dryRun) {
            $cache = ['cleared' => false, 'groups' => [], 'failures' => [], 'reason' => 'dry_run'];
        } else {
            $freshTemplates = $this->yooHelper->loadTemplates();
            $freshTemplate = $freshTemplates[$key] ?? null;

            if (!is_array($freshTemplate)) {
                return [
                    'error' => "Template {$key} no longer exists. Re-read templates and retry.",
                    'code' => 'template_missing_before_write',
                ];
            }

            $freshEtag = $this->yooHelper->buildTemplateEtag($freshTemplate);

            if (!hash_equals($freshEtag, $ifMatch)) {
                return [
                    'error' => 'Template changed before write. Re-read the template and retry with the fresh etag.',
                    'code' => 'stale_etag',
                    'expected_etag' => $freshEtag,
                    'provided_etag' => $ifMatch,
                ];
            }

            $freshTemplates[$key] = $template;
            $responseTemplates = $freshTemplates;
            $written = $this->writeWithSnapshot('template', $key, $arguments, $mutation['layout'], fn (): array => [
                'cache' => $this->yooHelper->writeTemplates($freshTemplates),
            ]);

            if (isset($written['error'])) {
                return $written;
            }

            ['cache' => $cache, 'new_etag' => $newEtag, 'snapshot_id' => $snapshotId] = $written;
        }

        unset($mutation['layout']);

        $response = array_merge([
            'key' => $key,
            'dry_run' => $dryRun,
            'would_change' => $wouldChange,
            'old_etag' => $currentEtag,
            'new_etag' => $newEtag,
            'collection_etag' => $this->yooHelper->buildTemplatesEtag($responseTemplates),
            'cache' => $cache,
        ], $mutation);

        if ($snapshotId !== null) {
            $response['snapshot_id'] = $snapshotId;
        }

        if ($dryRun) {
            $response['action'] = 'preview';
            $response['note'] = 'No changes were written. Retry with confirm_guarded_write=true and the same if_match if the preview is still current.';
        } else {
            $response['action'] = 'updated';
        }

        return $response;
    }

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    private function mutateArticleElement(int $articleId, string $ifMatch, bool $dryRun, array $arguments, callable $mutator): array
    {
        $article = $this->yooHelper->loadArticle($articleId);

        if ($article === null) {
            return ['error' => "Article {$articleId} not found.", 'code' => 'article_not_found'];
        }

        $currentEtag = $this->yooHelper->buildArticleLayoutEtag($article);

        if (!hash_equals($currentEtag, $ifMatch)) {
            return $this->replay($arguments, 'article', (string) $articleId, $currentEtag) ?? [
                'error' => 'Article layout etag mismatch. Re-read the article layout and retry with the fresh etag.',
                'code' => 'stale_etag',
                'expected_etag' => $currentEtag,
                'provided_etag' => $ifMatch,
            ];
        }

        $layout = $this->yooHelper->getArticleLayout($article);

        if ($layout === null) {
            return [
                'error' => "Article {$articleId} has no YOOtheme layout in fulltext. If it is a new, empty article, template/layout-init gives it one.",
                'code' => 'article_layout_missing',
            ];
        }

        $mutation = $mutator($layout, $arguments);

        if (isset($mutation['error'])) {
            return $mutation;
        }

        if (!isset($mutation['layout']) || !is_array($mutation['layout'])) {
            return [
                'error' => 'Internal error: mutation did not return a layout.',
                'code' => 'missing_mutation_layout',
            ];
        }

        $this->yooHelper->setArticleLayout($article, $mutation['layout']);
        $newEtag = $this->yooHelper->buildArticleLayoutEtag($article);
        $wouldChange = !hash_equals($currentEtag, $newEtag);
        $cache = ['cleared' => false, 'groups' => [], 'failures' => [], 'reason' => 'dry_run'];
        $fallbackContent = null;
        $snapshotId = null;

        if (!$dryRun) {
            $written = $this->writeWithSnapshot('article', (string) $articleId, $arguments, $mutation['layout'], fn (): array => [
                'cache' => $this->yooHelper->writeArticleLayout($article),
                // An article keeps plain HTML in introtext; the write says whether it still matches.
                'fallback_content' => $this->yooHelper->regenerateArticleIntrotext($article),
            ]);

            if (isset($written['error'])) {
                return $written;
            }

            ['cache' => $cache, 'fallback_content' => $fallbackContent, 'new_etag' => $newEtag, 'snapshot_id' => $snapshotId] = $written;
        }

        unset($mutation['layout']);

        $response = array_merge([
            'storage' => 'article',
            'article_id' => $articleId,
            'article_title' => (string) ($article['title'] ?? ''),
            'article_state' => (int) ($article['state'] ?? 0),
            'dry_run' => $dryRun,
            'would_change' => $wouldChange,
            'old_etag' => $currentEtag,
            'new_etag' => $newEtag,
            'cache' => $cache,
        ], $mutation);

        if ($fallbackContent !== null) {
            $response['fallback_content'] = $fallbackContent;
        }

        if ($snapshotId !== null) {
            $response['snapshot_id'] = $snapshotId;
        }

        if ($dryRun) {
            $response['action'] = 'preview';
            $response['note'] = 'No changes were written. Retry with confirm_guarded_write=true and the same if_match if the preview is still current.';
        } else {
            $response['action'] = 'updated';
        }

        return $response;
    }

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    private function mutateModuleElement(int $moduleId, string $ifMatch, bool $dryRun, array $arguments, callable $mutator): array
    {
        $module = $this->yooHelper->loadModule($moduleId);

        if ($module === null) {
            return ['error' => "Module {$moduleId} not found.", 'code' => 'module_not_found'];
        }

        if ((string) ($module['module'] ?? '') !== 'mod_yootheme_builder') {
            return [
                'error' => "Module {$moduleId} is not a YOOtheme Builder module.",
                'code' => 'module_not_yootheme_builder',
                'module_type' => (string) ($module['module'] ?? ''),
            ];
        }

        $currentEtag = $this->yooHelper->buildModuleLayoutEtag($module);

        if (!hash_equals($currentEtag, $ifMatch)) {
            return $this->replay($arguments, 'module', (string) $moduleId, $currentEtag) ?? [
                'error' => 'Module layout etag mismatch. Re-read the module layout and retry with the fresh etag.',
                'code' => 'stale_etag',
                'expected_etag' => $currentEtag,
                'provided_etag' => $ifMatch,
            ];
        }

        $layout = $this->yooHelper->getModuleLayout($module);

        if ($layout === null) {
            return ['error' => "Module {$moduleId} has no YOOtheme layout in content.", 'code' => 'module_layout_missing'];
        }

        $mutation = $mutator($layout, $arguments);

        if (isset($mutation['error'])) {
            return $mutation;
        }

        if (!isset($mutation['layout']) || !is_array($mutation['layout'])) {
            return [
                'error' => 'Internal error: mutation did not return a layout.',
                'code' => 'missing_mutation_layout',
            ];
        }

        $this->yooHelper->setModuleLayout($module, $mutation['layout']);
        $newEtag = $this->yooHelper->buildModuleLayoutEtag($module);
        $wouldChange = !hash_equals($currentEtag, $newEtag);
        $cache = ['cleared' => false, 'groups' => [], 'failures' => [], 'reason' => 'dry_run'];
        $snapshotId = null;

        if (!$dryRun) {
            $written = $this->writeWithSnapshot('module', (string) $moduleId, $arguments, $mutation['layout'], fn (): array => [
                'cache' => $this->yooHelper->writeModuleLayout($module),
            ]);

            if (isset($written['error'])) {
                return $written;
            }

            ['cache' => $cache, 'new_etag' => $newEtag, 'snapshot_id' => $snapshotId] = $written;
        }

        unset($mutation['layout']);

        $response = array_merge([
            'storage' => 'module',
            'module_id' => $moduleId,
            'module_title' => (string) ($module['title'] ?? ''),
            'module_type' => (string) ($module['module'] ?? ''),
            'module_published' => (int) ($module['published'] ?? 0),
            'dry_run' => $dryRun,
            'would_change' => $wouldChange,
            'old_etag' => $currentEtag,
            'new_etag' => $newEtag,
            'cache' => $cache,
        ], $mutation);

        if ($snapshotId !== null) {
            $response['snapshot_id'] = $snapshotId;
        }

        if ($dryRun) {
            $response['action'] = 'preview';
            $response['note'] = 'No changes were written. Retry with confirm_guarded_write=true and the same if_match if the preview is still current.';
        } else {
            $response['action'] = 'updated';
        }

        return $response;
    }

    /**
     * Save the raw fields this write overwrites, make the write, and check that it landed: no snapshot, no
     * write. $write makes the write and returns at least its cache report under cache.
     *
     * @param array<string, mixed> $layout the layout $write saves
     * @param callable(): array<string, mixed> $write
     * @return array<string, mixed> what $write returned plus new_etag (what was saved) and snapshot_id, or an error
     */
    private function writeWithSnapshot(string $storage, string $targetId, array $arguments, array $layout, callable $write): array
    {
        $snapshots = new LayoutSnapshots($this->db, $this->yooHelper);
        $begun = $snapshots->begin($storage, $targetId, $this->getName(), [
            'request_hash' => PreviewToken::for($this->getName(), $arguments),
        ]);

        if (isset($begun['error'])) {
            return $begun;
        }
        if ($begun['etag_before'] !== trim((string) $arguments['if_match'])) {
            $snapshots->abandon($begun);
            return ['error' => 'Layout changed during snapshot. Re-read before retrying.', 'code' => 'stale_etag'];
        }

        try {
            $written = $write();
            $check = $snapshots->finishWrite($begun, $layout);
        } catch (\Throwable $exception) {
            $snapshots->abandon($begun);

            return [
                'error' => 'The layout write failed: ' . $exception->getMessage() . ' It may be partly saved; template/snapshot-restore with this snapshot_id puts the previous layout back.',
                'code' => 'write_failed',
                'snapshot_id' => $begun['snapshot_id'],
            ];
        }

        if (!$check['written']) {
            return [
                'error' => 'The layout did not read back as written. It may be partly saved; template/snapshot-list and template/snapshot-restore with this snapshot_id put the previous layout back.',
                'code' => 'write_not_persisted',
                'snapshot_id' => $begun['snapshot_id'],
                'cache' => $written['cache'] ?? null,
            ];
        }

        // The etag of what was saved: the next if_match.
        return $written + ['new_etag' => (string) $check['etag_after'], 'snapshot_id' => $begun['snapshot_id']];
    }
}
