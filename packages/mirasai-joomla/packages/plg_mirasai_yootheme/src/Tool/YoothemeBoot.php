<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

/**
 * YOOtheme does not boot in the Joomla API application: templates/yootheme/template_bootstrap.php only runs for
 * the site client. Tools that need the Builder at runtime load it here the same way.
 */
final class YoothemeBoot
{
    /**
     * What template_bootstrap.php does for the site client. null when YOOtheme is loaded.
     *
     * @return array{error: string, code: string}|null
     */
    public static function ensure(): ?array
    {
        if (function_exists('YOOtheme\\app')) {
            return null;
        }

        $root = JPATH_ROOT . '/templates/yootheme';

        if (!is_file($root . '/bootstrap.php')) {
            return ['error' => 'YOOtheme Pro is not installed, so nothing can be rendered.', 'code' => 'yootheme_unavailable'];
        }

        try {
            $app = require $root . '/bootstrap.php';
            $app->load($root . '/{packages/{platform-joomla,theme{,-consent,-highlight,-settings},builder{,-source*,-templates,-newsletter},styler,theme-joomla*,builder-joomla*}/bootstrap.php,config.php}');
        } catch (\Throwable $exception) {
            return ['error' => 'YOOtheme could not be loaded: ' . $exception->getMessage(), 'code' => 'yootheme_boot_failed'];
        }

        return null;
    }
}
