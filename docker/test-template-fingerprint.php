<?php
/**
 * Test: a template and its translation share an assignment fingerprint, so
 * template/translate with overwrite finds the translation instead of adding a duplicate.
 *
 * Run from the repo root:
 *   php docker/test-template-fingerprint.php
 */

declare(strict_types=1);

namespace {
    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags);
    }
}

namespace Joomla\Database {
    interface DatabaseInterface {}
}

namespace {
    $root = dirname(__DIR__);
    require_once $root . '/packages/mirasai-wp/src/Tool/YoothemeWpHelper.php';
    require_once $root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/YooThemeHelper.php';

    $passed = 0;
    $failed = 0;

    function check(string $label, mixed $actual, mixed $expected): void
    {
        global $passed, $failed;
        if ($actual === $expected) {
            $passed++;
            echo "[PASS] {$label}\n";
            return;
        }
        $failed++;
        echo "[FAIL] {$label}\n   expected: " . var_export($expected, true) . "\n   actual:   " . var_export($actual, true) . "\n";
    }

    $helpers = [
        'wordpress' => new \Mirasai\WordPress\Tool\YoothemeWpHelper(),
        'joomla' => (new \ReflectionClass(\Mirasai\Library\Tool\YooThemeHelper::class))->newInstanceWithoutConstructor(),
    ];
    $layout = ['type' => 'layout', 'children' => []];

    foreach ($helpers as $host => $helper) {
        // A source template that never had a query key, as YOOtheme saves one without conditions.
        $source = ['name' => 'Single post', 'type' => 'single-post', 'layout' => $layout];
        $translation = $source;
        $helper->setTemplateLanguage($translation, 'es');
        $translation['name'] = 'Single post (es)';

        check(
            "{$host}: a source without query and its translation share a fingerprint",
            $helper->buildTemplateAssignmentFingerprint($translation),
            $helper->buildTemplateAssignmentFingerprint($source),
        );
        check(
            "{$host}: an empty query is no condition either",
            $helper->buildTemplateAssignmentFingerprint($source + ['query' => []]),
            $helper->buildTemplateAssignmentFingerprint($source),
        );

        $withTerms = $source + ['query' => ['terms' => ['5']]];
        $termsTranslation = $withTerms;
        $helper->setTemplateLanguage($termsTranslation, 'es');
        check(
            "{$host}: a translation keeps the conditions of its source",
            $helper->buildTemplateAssignmentFingerprint($termsTranslation),
            $helper->buildTemplateAssignmentFingerprint($withTerms),
        );
        check(
            "{$host}: different conditions still differ",
            $helper->buildTemplateAssignmentFingerprint($withTerms) === $helper->buildTemplateAssignmentFingerprint($source),
            false,
        );
    }

    echo "\n{$passed} passed, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}
