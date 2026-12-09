<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

/**
 * Which published content languages can show a site template style. A tool that changes what a style renders for
 * every language (its theme menu assignment, a theme area) must cover each of them, or the ones left out lose that
 * content.
 *
 * Follows how Joomla picks the style of a page: a published menu item that names a style gets it (one scheduled to
 * start later counts too, as it will); otherwise
 * the default among the styles of enabled templates, which is the language's own default (home = the language code)
 * when the language filter plugin is enabled and that default exists, and the site default (home = '1') otherwise.
 * Expects $this->db, getPublishedLanguages() and detectLikelySourceLanguage() from AbstractTool.
 */
trait StyleLanguagesTrait
{
    /**
     * The language a style's own content (its theme areas, its theme menu) is written in: the one language the style
     * serves when it serves just one, otherwise the site's likely source language.
     */
    protected function styleSourceLanguage(int $styleId): string
    {
        $served = $this->languagesServedByStyle($styleId);

        return count($served) === 1 ? $served[0] : $this->detectLikelySourceLanguage();
    }

    /**
     * @return list<string>
     */
    protected function languagesServedByStyle(int $styleId): array
    {
        $db = $this->db;
        $published = array_values(array_map('strval', array_column($this->getPublishedLanguages(), 'lang_code')));

        $styles = $db->setQuery(
            $db->getQuery(true)
                ->select([$db->quoteName('s.id'), $db->quoteName('s.home')])
                ->from($db->quoteName('#__template_styles', 's'))
                ->join(
                    'INNER',
                    $db->quoteName('#__extensions', 'e'),
                    $db->quoteName('e.element') . ' = ' . $db->quoteName('s.template')
                    . ' AND ' . $db->quoteName('e.client_id') . ' = ' . $db->quoteName('s.client_id')
                    . ' AND ' . $db->quoteName('e.type') . ' = ' . $db->quote('template')
                )
                ->where($db->quoteName('s.client_id') . ' = 0')
                ->where($db->quoteName('e.enabled') . ' = 1')
        )->loadAssocList();

        $siteDefault = null;
        $languageDefaults = [];

        foreach ($styles as $row) {
            $home = (string) ($row['home'] ?? '0');

            if ($home === '1') {
                $siteDefault = (int) $row['id'];
            } elseif ($home !== '0') {
                $languageDefaults[$home] = (int) $row['id'];
            }
        }

        $filterEnabled = $this->languageFilterEnabled();
        $served = [];

        foreach ($published as $language) {
            $default = $filterEnabled && isset($languageDefaults[$language]) ? $languageDefaults[$language] : $siteDefault;

            if ($default === $styleId) {
                $served[$language] = true;
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $itemLanguages = $db->setQuery(
            $db->getQuery(true)
                ->select('DISTINCT ' . $db->quoteName('language'))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('published') . ' = 1')
                ->where('(' . $db->quoteName('publish_down') . ' IS NULL OR ' . $db->quoteName('publish_down') . ' >= :down)')
                ->where($db->quoteName('template_style_id') . ' = :style')
                ->bind(':style', $styleId)
                ->bind(':down', $now)
        )->loadColumn();

        foreach ($itemLanguages as $language) {
            foreach ($language === '*' ? $published : [(string) $language] as $servedLanguage) {
                $served[$servedLanguage] = true;
            }
        }

        return array_values(array_filter($published, static fn (string $language): bool => isset($served[$language])));
    }

    /**
     * Whether the System - Language Filter plugin is enabled. Without it Joomla shows a module of any language on every
     * page, so modules split per language would all show together.
     */
    protected function languageFilterEnabled(): bool
    {
        $db = $this->db;

        return (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('languagefilter'))
                ->where($db->quoteName('enabled') . ' = 1')
        )->loadResult() > 0;
    }

    /**
     * Why an existing site module does not show to every visitor on every page of its language, or null when it does:
     * the theme content it would stand in for shows to all of them. Public access only; Guest hides it from users
     * who log in.
     */
    protected function moduleVisibilityGap(int $moduleId): ?string
    {
        $db = $this->db;
        $row = $db->setQuery(
            $db->getQuery(true)
                ->select([$db->quoteName('published'), $db->quoteName('access'), $db->quoteName('publish_up'), $db->quoteName('publish_down')])
                ->from($db->quoteName('#__modules'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $moduleId)
        )->loadAssoc();

        if (!is_array($row)) {
            return 'it no longer exists';
        }

        $now = gmdate('Y-m-d H:i:s');

        if ((int) $row['published'] !== 1) {
            return 'it is not published';
        }

        if ((int) $row['access'] !== 1) {
            return 'its access level is not Public';
        }

        if (($row['publish_up'] ?? null) !== null && (string) $row['publish_up'] > $now) {
            return 'its publishing has not started';
        }

        // The theme content it replaces has no end date.
        if (($row['publish_down'] ?? null) !== null) {
            return 'it has a publishing end date';
        }

        $allPages = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__modules_menu'))
                ->where($db->quoteName('moduleid') . ' = :id')
                ->where($db->quoteName('menuid') . ' = 0')
                ->bind(':id', $moduleId)
        )->loadResult() > 0;

        return $allPages ? null : 'it is not assigned to all pages';
    }
}
