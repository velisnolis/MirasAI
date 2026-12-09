<?php

declare(strict_types=1);

namespace Mirasai\Library\Tool;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Template and style-level helpers for YOOtheme Pro.
 *
 * Handles reading/writing #__template_styles params, YOOtheme custom_data
 * (templates), and template metadata (name, language, fingerprint, etc.).
 *
 * NOTE: This file lives temporarily in lib_mirasai while the plugin architecture
 * refactor is in progress. It will move to plg_mirasai_yootheme/src/ in Phase 4.
 */
class YooThemeHelper
{
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    // -------------------------------------------------------------------------
    // Template style helpers
    // -------------------------------------------------------------------------

    /**
     * Resolve the active site-side YOOtheme template style ID.
     */
    public function resolveActiveStyleId(): ?int
    {
        $query = $this->db->getQuery(true)
            ->select('id')
            ->from($this->db->quoteName('#__template_styles'))
            ->where('template = ' . $this->db->quote('yootheme'))
            ->where('client_id = 0')
            ->where('home = 1');

        $result = $this->db->setQuery($query)->loadResult();

        return $result ? (int) $result : null;
    }

    /**
     * Check that a style ID points at a site-side YOOtheme style.
     */
    public function isYoothemeSiteStyle(int $styleId): bool
    {
        $query = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__template_styles'))
            ->where('id = :id')
            ->where('template = ' . $this->db->quote('yootheme'))
            ->where('client_id = 0')
            ->bind(':id', $styleId, ParameterType::INTEGER);

        return (int) $this->db->setQuery($query)->loadResult() > 0;
    }

    /**
     * Load the raw params array for a template style.
     *
     * @return array<string, mixed>|null
     */
    public function loadStyleParams(int $styleId): ?array
    {
        $query = $this->db->getQuery(true)
            ->select('params')
            ->from($this->db->quoteName('#__template_styles'))
            ->where('id = :id')
            ->bind(':id', $styleId, ParameterType::INTEGER);

        $paramsJson = $this->db->setQuery($query)->loadResult();

        if (!is_string($paramsJson) || $paramsJson === '') {
            return null;
        }

        $params = json_decode($paramsJson, true);

        return is_array($params) ? $params : null;
    }

    /**
     * Persist the raw params array for a template style.
     *
     * @param array<string, mixed> $params
     */
    public function writeStyleParams(int $styleId, array $params): void
    {
        $query = $this->db->getQuery(true)
            ->update($this->db->quoteName('#__template_styles'))
            ->set(
                $this->db->quoteName('params') . ' = ' . $this->db->quote(
                    json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                )
            )
            ->where('id = :id')
            ->bind(':id', $styleId, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }

    /**
     * Load the decoded YOOtheme config payload stored inside template style params.
     *
     * @return array<string, mixed>|null
     */
    public function loadStyleConfig(int $styleId): ?array
    {
        $params = $this->loadStyleParams($styleId);

        if ($params === null) {
            return null;
        }

        $configJson = $params['config'] ?? null;

        if (!is_string($configJson) || $configJson === '') {
            return [];
        }

        $config = json_decode($configJson, true);

        return is_array($config) ? $config : [];
    }

    // -------------------------------------------------------------------------
    // System custom_data helpers (templates)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    public function loadSystemCustomData(): ?array
    {
        $query = $this->db->getQuery(true)
            ->select('custom_data')
            ->from($this->db->quoteName('#__extensions'))
            ->where('element = ' . $this->db->quote('yootheme'))
            ->where('folder = ' . $this->db->quote('system'));

        $customDataJson = $this->db->setQuery($query)->loadResult();

        if (!is_string($customDataJson) || $customDataJson === '') {
            return null;
        }

        $data = json_decode($customDataJson, true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function writeSystemCustomData(array $data): void
    {
        $query = $this->db->getQuery(true)
            ->update($this->db->quoteName('#__extensions'))
            ->set(
                $this->db->quoteName('custom_data') . ' = ' . $this->db->quote(
                    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                )
            )
            ->where('element = ' . $this->db->quote('yootheme'))
            ->where('folder = ' . $this->db->quote('system'));

        $this->db->setQuery($query)->execute();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function loadTemplates(): array
    {
        $data = $this->loadSystemCustomData();
        $templates = $data['templates'] ?? [];

        return is_array($templates) ? $templates : [];
    }

    /**
     * @param array<string, array<string, mixed>> $templates
     * @return array{cleared: bool, groups: list<string>, failures: list<array{group: string, error: string}>}
     */
    public function writeTemplates(array $templates): array
    {
        $data = $this->loadSystemCustomData() ?? [];
        $data['templates'] = $templates;
        $this->writeSystemCustomData($data);

        return $this->invalidateBuilderCache();
    }

    // -------------------------------------------------------------------------
    // Article layout helpers
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    public function loadArticle(int $articleId): ?array
    {
        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName(['id', 'title', 'alias', 'state', 'language', 'introtext', 'fulltext']))
            ->from($this->db->quoteName('#__content'))
            ->where('id = :id')
            ->bind(':id', $articleId, ParameterType::INTEGER);

        $article = $this->db->setQuery($query)->loadAssoc();

        return is_array($article) ? $article : null;
    }

    /**
     * @param array<string, mixed> $article
     * @return array<string, mixed>|null
     */
    public function getArticleLayout(array $article): ?array
    {
        $fulltext = is_string($article['fulltext'] ?? null) ? (string) $article['fulltext'] : '';
        $json = (new YooThemeLayoutProcessor())->extractJson($fulltext);

        if ($json === null) {
            return null;
        }

        $layout = json_decode($json, true);

        return is_array($layout) ? $layout : null;
    }

    /**
     * @param array<string, mixed> $article
     * @param array<string, mixed> $layout
     */
    public function setArticleLayout(array &$article, array $layout): void
    {
        $article['fulltext'] = '<!-- ' . json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' -->';
    }

    /**
     * @param array<string, mixed> $article
     * @return array{cleared: bool, groups: list<string>, failures: list<array{group: string, error: string}>}
     */
    public function writeArticleLayout(array $article): array
    {
        $articleId = (int) ($article['id'] ?? 0);
        $fulltext = is_string($article['fulltext'] ?? null) ? (string) $article['fulltext'] : '';

        $query = $this->db->getQuery(true)
            ->update($this->db->quoteName('#__content'))
            ->set($this->db->quoteName('fulltext') . ' = ' . $this->db->quote($fulltext))
            ->where('id = :id')
            ->bind(':id', $articleId, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();

        return $this->invalidateBuilderCache();
    }

    /**
     * Bring the plain HTML Joomla keeps in introtext in line with the layout just written to
     * fulltext, as the Builder does when it saves. Joomla search reads introtext; visitors do not.
     * The layout in fulltext is left exactly as written, so its etag does not move.
     *
     * @param array<string, mixed> $article
     * @return array{status: string, length?: int, reason?: string, fix?: string}
     */
    public function regenerateArticleIntrotext(array $article): array
    {
        $articleId = (int) ($article['id'] ?? 0);
        $language = is_string($article['language'] ?? null) && $article['language'] !== '*' ? (string) $article['language'] : null;
        $stale = static fn (string $reason): array => [
            'status' => 'stale',
            'reason' => $reason,
            'fix' => 'The article renders from the layout, so visitors see the change. The plain HTML in introtext, which Joomla search reads, is the old one until the article is saved once in the YOOtheme Builder.',
        ];

        // The layout is already written. Whatever goes wrong from here is reported, not thrown:
        // an error would tell the caller that nothing was written.
        try {
            $rendered = YooThemeTranslationRenderer::render((string) ($article['fulltext'] ?? ''), $language, true);

            if (($rendered['result']['status'] ?? null) !== 'success' || !is_string($rendered['introtext'] ?? null)) {
                return $stale((string) ($rendered['result']['message'] ?? 'YOOtheme could not render the content.'));
            }

            $query = $this->db->getQuery(true)
                ->update($this->db->quoteName('#__content'))
                ->set($this->db->quoteName('introtext') . ' = ' . $this->db->quote($rendered['introtext']))
                ->where('id = :id')
                ->bind(':id', $articleId, ParameterType::INTEGER);

            $this->db->setQuery($query)->execute();
        } catch (\Throwable $exception) {
            return $stale('The plain HTML could not be saved: ' . $exception->getMessage());
        }

        return ['status' => 'regenerated', 'length' => strlen($rendered['introtext'])];
    }

    // -------------------------------------------------------------------------
    // YOOtheme Builder module helpers
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    public function loadModule(int $moduleId): ?array
    {
        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName(['id', 'title', 'module', 'published', 'position', 'language', 'content', 'params']))
            ->from($this->db->quoteName('#__modules'))
            ->where('id = :id')
            ->bind(':id', $moduleId, ParameterType::INTEGER);

        $module = $this->db->setQuery($query)->loadAssoc();

        return is_array($module) ? $module : null;
    }

    /**
     * @param array<string, mixed> $module
     * @return array<string, mixed>|null
     */
    public function getModuleLayout(array $module): ?array
    {
        $content = is_string($module['content'] ?? null) ? trim((string) $module['content']) : '';

        if ($content === '') {
            return null;
        }

        $json = (new YooThemeLayoutProcessor())->extractJson($content) ?? $content;
        $layout = json_decode($json, true);

        return is_array($layout) ? $layout : null;
    }

    /**
     * @param array<string, mixed> $module
     * @param array<string, mixed> $layout
     */
    public function setModuleLayout(array &$module, array $layout): void
    {
        $module['content'] = json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * @param array<string, mixed> $module
     * @return array{cleared: bool, groups: list<string>, failures: list<array{group: string, error: string}>}
     */
    public function writeModuleLayout(array $module): array
    {
        $moduleId = (int) ($module['id'] ?? 0);
        $content = is_string($module['content'] ?? null) ? (string) $module['content'] : '';

        $query = $this->db->getQuery(true)
            ->update($this->db->quoteName('#__modules'))
            ->set($this->db->quoteName('content') . ' = ' . $this->db->quote($content))
            ->where('id = :id')
            ->bind(':id', $moduleId, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();

        return $this->invalidateBuilderCache();
    }

    /**
     * Best-effort cache cleanup after YOOtheme custom_data writes.
     *
     * @return array{cleared: bool, groups: list<string>, failures: list<array{group: string, error: string}>}
     */
    public function invalidateBuilderCache(): array
    {
        $groups = [
            'com_templates',
            'plg_system_yootheme',
            'yootheme',
            'page',
            '_system',
        ];
        $cleaned = [];
        $failures = [];

        foreach ($groups as $group) {
            try {
                $cache = \Joomla\CMS\Factory::getCache($group);
                $cache->clean();
                $cleaned[] = $group;
            } catch (\Throwable $exception) {
                $failures[] = [
                    'group' => $group,
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return [
            'cleared' => $cleaned !== [] && $failures === [],
            'groups' => $cleaned,
            'failures' => $failures,
        ];
    }

    // -------------------------------------------------------------------------
    // Template metadata helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $template
     */
    public function getTemplateName(array $template): string
    {
        $name = $template['name'] ?? '';

        return is_string($name) ? $name : '';
    }

    /**
     * @param array<string, mixed> $template
     */
    public function getTemplateLanguage(array $template): string
    {
        $query = $template['query'] ?? null;

        if (!is_array($query)) {
            return '';
        }

        $lang = $query['lang'] ?? '';

        return is_string($lang) ? trim($lang) : '';
    }

    /**
     * @param array<string, mixed> $template
     */
    public function setTemplateLanguage(array &$template, string $language): void
    {
        if (!isset($template['query']) || !is_array($template['query'])) {
            $template['query'] = [];
        }

        $template['query']['lang'] = $language;
    }

    /**
     * @param array<string, mixed> $template
     * @return array<string, mixed>|null
     */
    public function getTemplateLayout(array $template): ?array
    {
        $layout = $template['layout'] ?? null;

        return is_array($layout) ? $layout : null;
    }

    /**
     * @param array<string, mixed> $template
     * @param array<string, mixed> $layout
     */
    public function setTemplateLayout(array &$template, array $layout): void
    {
        $template['layout'] = $layout;
    }

    /**
     * Return all translatable text nodes in a template layout.
     *
     * @param array<string, mixed> $template
     * @return list<array{path: string, node_type: string, field: string, text: string, format: string}>
     */
    public function findTemplateTranslatableNodes(array $template): array
    {
        $layout = $this->getTemplateLayout($template);

        if ($layout === null) {
            return [];
        }

        return (new YooThemeLayoutProcessor())->findTranslatableNodes($layout);
    }

    /**
     * @param array<string, mixed> $template
     */
    public function templateHasStaticText(array $template): bool
    {
        return $this->findTemplateTranslatableNodes($template) !== [];
    }

    /**
     * Build a stable fingerprint of a template's assignment criteria,
     * excluding mutable fields (name, layout, status, language).
     *
     * @param array<string, mixed> $template
     */
    public function buildTemplateAssignmentFingerprint(array $template): string
    {
        $copy = $template;
        unset($copy['name'], $copy['layout'], $copy['status']);

        if (isset($copy['query']) && is_array($copy['query'])) {
            unset($copy['query']['lang']);

            // setTemplateLanguage() adds a query to a template that had none: without
            // the language, an empty query and a missing one are the same assignment.
            if ($copy['query'] === []) {
                unset($copy['query']);
            }
        }

        $copy = $this->sortRecursive($copy);

        return hash(
            'sha256',
            json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
        );
    }

    /**
     * Build a stable content ETag for a single template payload.
     *
     * @param array<string, mixed> $template
     */
    public function buildTemplateEtag(array $template): string
    {
        $copy = $this->sortRecursive($template);

        return hash(
            'sha256',
            json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
        );
    }

    /**
     * @param array<string, mixed> $article
     */
    public function buildArticleLayoutEtag(array $article): string
    {
        return hash('sha256', (string) ($article['fulltext'] ?? ''));
    }

    /**
     * @param array<string, mixed> $module
     */
    public function buildModuleLayoutEtag(array $module): string
    {
        return hash('sha256', (string) ($module['content'] ?? ''));
    }

    /**
     * Build a stable ETag for the full YOOtheme templates collection.
     *
     * Each template is key-sorted so the hash does not depend on how its own fields are stored, but the
     * templates keep their order: YOOtheme applies the first enabled one that fits a page, so a reorder
     * is a change and must break an if_match taken before it.
     *
     * @param array<string, array<string, mixed>> $templates
     */
    public function buildTemplatesEtag(array $templates): string
    {
        $copy = [];

        foreach ($templates as $key => $template) {
            $copy[] = [(string) $key, is_array($template) ? $this->sortRecursive($template) : $template];
        }

        return hash(
            'sha256',
            json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
        );
    }

    public function generateStorageKey(int $length = 8): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $max = strlen($alphabet) - 1;
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[random_int(0, $max)];
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function sortRecursive(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortRecursive($item);
            }
        }

        ksort($value);

        return $value;
    }
}
