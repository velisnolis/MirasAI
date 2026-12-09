<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

/**
 * Which published content languages can show a site template style. A tool that changes what a style renders for
 * every language (its theme menu assignment, a theme area) must cover each of them, or the ones left out lose that
 * content.
 *
 * Follows how Joomla picks the style of a page: a menu item that names a style gets it; otherwise the default, which
 * is the language's own default (home = the language code) when the language filter plugin is enabled and that
 * default exists, and the site default (home = '1') otherwise. Expects $this->db and getPublishedLanguages() from
 * AbstractTool.
 */
trait StyleLanguagesTrait
{
    /**
     * @return list<string>
     */
    protected function languagesServedByStyle(int $styleId): array
    {
        $db = $this->db;
        $published = array_values(array_map('strval', array_column($this->getPublishedLanguages(), 'lang_code')));

        $styles = $db->setQuery(
            $db->getQuery(true)
                ->select([$db->quoteName('id'), $db->quoteName('home')])
                ->from($db->quoteName('#__template_styles'))
                ->where($db->quoteName('client_id') . ' = 0')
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

        $filterEnabled = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('languagefilter'))
                ->where($db->quoteName('enabled') . ' = 1')
        )->loadResult() > 0;

        $served = [];

        foreach ($published as $language) {
            $default = $filterEnabled && isset($languageDefaults[$language]) ? $languageDefaults[$language] : $siteDefault;

            if ($default === $styleId) {
                $served[$language] = true;
            }
        }

        $itemLanguages = $db->setQuery(
            $db->getQuery(true)
                ->select('DISTINCT ' . $db->quoteName('language'))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('template_style_id') . ' = :style')
                ->bind(':style', $styleId)
        )->loadColumn();

        foreach ($itemLanguages as $language) {
            foreach ($language === '*' ? $published : [(string) $language] as $servedLanguage) {
                $served[$servedLanguage] = true;
            }
        }

        return array_values(array_filter($published, static fn (string $language): bool => isset($served[$language])));
    }
}
