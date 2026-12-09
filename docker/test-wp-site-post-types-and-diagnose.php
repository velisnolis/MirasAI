<?php
/**
 * Test: WordPress TODO-022 read tools:
 * - system/diagnose warns when environment_type=production and blog_public=0
 * - site/post-types lists registered post types & taxonomies (including code/mu-plugin CPTs)
 * - acf/field-groups/list reports source (local|db|json)
 *
 * Run from the repo root:
 *   php docker/test-wp-site-post-types-and-diagnose.php
 */

declare(strict_types=1);

define('MIRASAI_WP_VERSION', '0.16.0');
define('MIRASAI_WP_CONTRACT_VERSION', '1');
define('ARRAY_A', 'ARRAY_A');
define('ABSPATH', sys_get_temp_dir() . '/');
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/wp-content');

class WP_Query
{
    /** @var list<mixed> */
    public array $posts = [];

    /**
     * @param array<string, mixed> $args
     */
    public function __construct(array $args = [])
    {
    }
}

function wp_get_theme(string $stylesheet = ''): object
{
    return new class {
        public function exists(): bool
        {
            return true;
        }

        public function get(string $header): string
        {
            return $header === 'Version' ? '5.0.56' : '';
        }
    };
}

function wp_normalize_path(string $path): string
{
    return str_replace('\\', '/', $path);
}

function has_filter(string $hookName, mixed $callback = false): bool
{
    return false;
}

function apply_filters(string $hookName, mixed $value, mixed ...$args): mixed
{
    return $value;
}

$GLOBALS['wpdb'] = new class {
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $prefix = 'wp_';

    public function prepare(string $query, mixed ...$args): string
    {
        return $query;
    }

    public function esc_like(string $text): string
    {
        return $text;
    }

    // No layout snapshot table on this fake site.
    public function get_var(string $query): mixed
    {
        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_results(string $query, mixed $output = null): array
    {
        return [];
    }
};

$GLOBALS['test_wp_options'] = ['blog_public' => '1'];
$GLOBALS['test_wp_env_type'] = 'production';
$GLOBALS['test_wp_is_ssl'] = true;
$GLOBALS['test_wp_post_types'] = [];
$GLOBALS['test_wp_taxonomies'] = [];
$GLOBALS['test_wp_object_taxonomies'] = [];
$GLOBALS['test_acf_groups'] = [];
$GLOBALS['test_acf_local_keys'] = [];

function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['test_wp_options'][$name] ?? $default;
}

function get_bloginfo(string $show = ''): string
{
    return $show === 'version' ? '6.8.1' : 'Test Site';
}

function wp_get_environment_type(): string
{
    return (string) $GLOBALS['test_wp_env_type'];
}

function is_multisite(): bool
{
    return false;
}

function is_ssl(): bool
{
    return (bool) $GLOBALS['test_wp_is_ssl'];
}

function wp_is_application_passwords_available(): bool
{
    return true;
}

function get_post_types(array $args = [], string $output = 'names'): array
{
    return $GLOBALS['test_wp_post_types'];
}

function get_taxonomies(array $args = [], string $output = 'names'): array
{
    return $GLOBALS['test_wp_taxonomies'];
}

function get_object_taxonomies(string $objectType, string $output = 'names'): array
{
    return $GLOBALS['test_wp_object_taxonomies'][$objectType] ?? [];
}

function get_post_type_archive_link(string $postType): string|false
{
    $obj = $GLOBALS['test_wp_post_types'][$postType] ?? null;
    if (!is_object($obj) || empty($obj->has_archive)) {
        return false;
    }

    $slug = is_string($obj->has_archive) ? $obj->has_archive : ($obj->rewrite['slug'] ?? $postType);

    return 'https://example.test/' . ltrim((string) $slug, '/') . '/';
}

function acf_get_field_groups(): array
{
    return $GLOBALS['test_acf_groups'];
}

function acf_is_local_field_group(string $key): bool
{
    return in_array($key, $GLOBALS['test_acf_local_keys'], true);
}

function wp_json_encode(mixed $value, int $flags = 0): string|false
{
    return json_encode($value, $flags);
}

function home_url(string $path = ''): string
{
    return 'https://example.test' . $path;
}

function wp_parse_url(string $url, int $component = -1): mixed
{
    return parse_url($url, $component);
}

function get_stylesheet(): string
{
    return 'yootheme';
}

function get_template(): string
{
    return 'yootheme';
}

function get_theme_mod(string $name, mixed $default = false): mixed
{
    return $default;
}

function get_posts(array $args = []): array
{
    return [];
}

function wp_upload_dir(): array
{
    return ['basedir' => '/tmp', 'baseurl' => 'https://example.test/wp-content/uploads'];
}

require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/ToolInterface.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/AbstractTool.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/RuntimeSettings.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/AgentPlaybook.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/WordPressTranslationHelper.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/AcfHelper.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/YoothemeWpHelper.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/LayoutSnapshotMath.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/LayoutSnapshotStore.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/WordPressAbilityPolicy.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/ToolRegistry.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/SystemDiagnoseTool.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/SitePostTypesTool.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/AcfFieldGroupsListTool.php';

use Mirasai\WordPress\Tool\AcfFieldGroupsListTool;
use Mirasai\WordPress\Tool\SitePostTypesTool;
use Mirasai\WordPress\Tool\SystemDiagnoseTool;
use Mirasai\WordPress\Tool\ToolRegistry;

$passed = 0;
$failed = 0;

function expectWpModel(string $label, mixed $actual, mixed $expected): void
{
    global $passed, $failed;

    if ($actual === $expected) {
        echo "[PASS] {$label}\n";
        $passed++;

        return;
    }

    echo "[FAIL] {$label}\n";
    echo "       Expected: " . var_export($expected, true) . "\n";
    echo "       Actual:   " . var_export($actual, true) . "\n";
    $failed++;
}

// 1. system/diagnose staging warning when production + blog_public=0
$registry = new ToolRegistry();
$diagnose = new SystemDiagnoseTool($registry);

$GLOBALS['test_wp_env_type'] = 'production';
$GLOBALS['test_wp_options']['blog_public'] = '1';
$prodPublic = $diagnose->handle([]);
expectWpModel('production with blog_public=1 reports blog_public=true', $prodPublic['wordpress']['blog_public'] ?? null, true);
$hasStagingWarning = static fn(array $warnings): bool => count(array_filter(
    $warnings,
    static fn(string $w): bool => str_contains($w, 'blog_public=0')
)) > 0;
expectWpModel('production with blog_public=1 has no staging warning', $hasStagingWarning($prodPublic['warnings']), false);
expectWpModel('diagnose says the layout snapshot table is missing', $prodPublic['services']['yootheme']['layout_snapshots']['available'] ?? null, false);

$GLOBALS['test_wp_options']['blog_public'] = '0';
$prodNoindex = $diagnose->handle([]);
expectWpModel('production with blog_public=0 reports blog_public=false', $prodNoindex['wordpress']['blog_public'] ?? null, false);
expectWpModel('production with blog_public=0 emits staging warning', $hasStagingWarning($prodNoindex['warnings']), true);

$GLOBALS['test_wp_env_type'] = 'staging';
$stagingNoindex = $diagnose->handle([]);
expectWpModel('staging with blog_public=0 emits no false staging warning', $hasStagingWarning($stagingNoindex['warnings']), false);

// 2. site/post-types lists registered post types and taxonomies
$GLOBALS['test_wp_post_types'] = [
    'post' => (object) [
        'name' => 'post',
        'label' => 'Posts',
        '_builtin' => true,
        'public' => true,
        'publicly_queryable' => true,
        'show_ui' => true,
        'show_in_rest' => true,
        'rest_base' => 'posts',
        'hierarchical' => false,
        'has_archive' => false,
        'rewrite' => false,
    ],
    'revision' => (object) [
        'name' => 'revision',
        'label' => 'Revisions',
        '_builtin' => true,
        'public' => false,
        'publicly_queryable' => false,
        'show_ui' => false,
        'show_in_rest' => false,
        'hierarchical' => false,
        'has_archive' => false,
        'rewrite' => false,
    ],
    'member' => (object) [
        'name' => 'member',
        'label' => 'Members',
        '_builtin' => false,
        'public' => true,
        'publicly_queryable' => true,
        'show_ui' => true,
        'show_in_rest' => true,
        'rest_base' => 'members',
        'hierarchical' => false,
        'has_archive' => 'members-directory',
        'rewrite' => ['slug' => 'member', 'with_front' => false],
    ],
    'sponsor' => (object) [
        'name' => 'sponsor',
        'label' => 'Sponsors',
        '_builtin' => false,
        'public' => false,
        'publicly_queryable' => false,
        'show_ui' => true,
        'show_in_rest' => false,
        'hierarchical' => false,
        'has_archive' => false,
        'rewrite' => false,
    ],
    'acf-field' => (object) [
        'name' => 'acf-field',
        'label' => 'ACF Fields',
        '_builtin' => false,
        'public' => false,
        'publicly_queryable' => false,
        'show_ui' => false,
        'show_in_rest' => false,
        'hierarchical' => false,
        'has_archive' => false,
        'rewrite' => false,
    ],
];
$GLOBALS['test_wp_object_taxonomies'] = [
    'post' => ['post_tag', 'category'],
    'member' => ['sector'],
];
$GLOBALS['test_wp_taxonomies'] = [
    'category' => (object) [
        'name' => 'category',
        'label' => 'Categories',
        '_builtin' => true,
        'public' => true,
        'publicly_queryable' => true,
        'show_ui' => true,
        'show_in_rest' => true,
        'rest_base' => 'categories',
        'hierarchical' => true,
        'object_type' => ['post'],
        'rewrite' => ['slug' => 'category', 'with_front' => true, 'hierarchical' => true],
    ],
    'nav_menu' => (object) [
        'name' => 'nav_menu',
        'label' => 'Navigation Menus',
        '_builtin' => true,
        'public' => false,
        'publicly_queryable' => false,
        'show_ui' => false,
        'show_in_rest' => false,
        'hierarchical' => false,
        'object_type' => ['nav_menu_item'],
        'rewrite' => false,
    ],
    'sector' => (object) [
        'name' => 'sector',
        'label' => 'Sectors',
        '_builtin' => false,
        'public' => true,
        'publicly_queryable' => true,
        'show_ui' => true,
        'show_in_rest' => true,
        'rest_base' => 'sectors',
        'hierarchical' => true,
        'object_type' => ['member'],
        'rewrite' => ['slug' => 'sector', 'with_front' => false],
    ],
];

$sitePostTypes = new SitePostTypesTool();
$defaultList = $sitePostTypes->handle([]);
expectWpModel('site/post-types default excludes internal plumbing but keeps public and show_ui CPTs', array_column($defaultList['post_types'], 'name'), ['member', 'post', 'sponsor']);
expectWpModel('site/post-types default taxonomies exclude internal nav_menu', array_column($defaultList['taxonomies'], 'name'), ['category', 'sector']);

$memberEntry = $defaultList['post_types'][0];
expectWpModel('member archive slug is preserved', $memberEntry['has_archive'], 'members-directory');
expectWpModel('member archive_url is resolved', $memberEntry['archive_url'], 'https://example.test/members-directory/');
expectWpModel('member rewrite slug is preserved', $memberEntry['rewrite'], ['slug' => 'member', 'with_front' => false]);
expectWpModel('member linked taxonomies are included', $memberEntry['taxonomies'], ['sector']);

$customOnly = $sitePostTypes->handle(['custom_only' => true]);
expectWpModel('custom_only excludes builtin post types', array_column($customOnly['post_types'], 'name'), ['member', 'sponsor']);
expectWpModel('custom_only excludes builtin taxonomies', array_column($customOnly['taxonomies'], 'name'), ['sector']);

$withInternal = $sitePostTypes->handle(['include_internal' => true]);
expectWpModel('include_internal returns every registered post type', array_column($withInternal['post_types'], 'name'), ['acf-field', 'member', 'post', 'revision', 'sponsor']);
expectWpModel('include_internal returns every registered taxonomy', array_column($withInternal['taxonomies'], 'name'), ['category', 'nav_menu', 'sector']);

// 3. acf/field-groups/list reports source: local | db | json
$GLOBALS['test_acf_groups'] = [
    ['ID' => 0, 'key' => 'group_local_php', 'title' => 'Local PHP Group', 'active' => true, 'local' => 'php'],
    ['ID' => 0, 'key' => 'group_local_zero', 'title' => 'Local Zero ID Group', 'active' => true],
    ['ID' => 42, 'key' => 'group_db', 'title' => 'Database Group', 'active' => true],
    ['ID' => 55, 'key' => 'group_json', 'title' => 'JSON Synced Group', 'active' => true, 'local' => 'json', 'local_file' => '/tmp/group_json.json'],
];
$acfListTool = new AcfFieldGroupsListTool();
$acfList = $acfListTool->handle([]);
$sourcesByKey = [];
foreach ($acfList['field_groups'] as $group) {
    $sourcesByKey[$group['key']] = $group['source'];
}
expectWpModel('ACF local=php reports source=local', $sourcesByKey['group_local_php'] ?? null, 'local');
expectWpModel('ACF ID=0 without local flag reports source=local', $sourcesByKey['group_local_zero'] ?? null, 'local');
expectWpModel('ACF DB group reports source=db', $sourcesByKey['group_db'] ?? null, 'db');
expectWpModel('ACF JSON group reports source=json', $sourcesByKey['group_json'] ?? null, 'json');

if ($failed > 0) {
    echo "\n{$failed} WordPress model/diagnose test(s) failed.\n";
    exit(1);
}

echo "\nAll {$passed} WordPress model/diagnose tests passed.\n";
