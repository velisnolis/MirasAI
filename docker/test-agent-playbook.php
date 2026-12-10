<?php
/**
 * Test: agent playbook is present on both hosts and initialize points at it.
 *
 * Run from the repo root:
 *   php docker/test-agent-playbook.php
 */

declare(strict_types=1);

putenv('MIRASAI_ENV=staging');
$_SERVER['MIRASAI_ENV'] = 'staging';

$package = json_decode((string) file_get_contents(dirname(__DIR__) . '/package.json'), true, flags: JSON_THROW_ON_ERROR);
define('MIRASAI_WP_VERSION', (string) $package['version']);
define('MIRASAI_WP_CONTRACT_VERSION', '1');

require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/ToolInterface.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/AbstractTool.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/AgentPlaybook.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Tool/ToolRegistry.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Mcp/McpActionRecord.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Mcp/PreviewToken.php';
require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Mcp/McpHandler.php';

require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Mirasai.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/ToolInterface.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/AbstractTool.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/AgentPlaybook.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/ToolRegistry.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Sandbox/EnvironmentGuard.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Mcp/McpActionRecord.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Mcp/PreviewToken.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Mcp/McpActionLog.php';
require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/lib_mirasai/src/Mcp/McpHandler.php';

use Mirasai\Library\Mcp\McpHandler as JoomlaMcpHandler;
use Mirasai\Library\Tool\AgentPlaybook as JoomlaPlaybook;
use Mirasai\Library\Tool\ToolRegistry as JoomlaToolRegistry;
use Mirasai\WordPress\Mcp\McpHandler as WordPressMcpHandler;
use Mirasai\WordPress\Tool\AgentPlaybook as WordPressPlaybook;
use Mirasai\WordPress\Tool\ToolRegistry as WordPressToolRegistry;

$passed = 0;
$failed = 0;

function expectPlaybook(string $label, mixed $actual, mixed $expected): void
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

function expectPlaybookContains(string $label, string $haystack, string $needle): void
{
    expectPlaybook($label, str_contains($haystack, $needle), true);
}

$requiredJobs = [
    'inspect_site',
    'content',
    'yootheme_builder',
    'verify_visitor_view',
    'yootheme_style_read',
    'yootheme_style_write',
    'verify_css_on_disk',
    'purge_page_cache',
    'files_db_sandbox',
];
$requiredLoops = [
    'style_preview_import_not_final',
    'customizer_stale_less_in_open_tab',
    'customizer_save_noop',
    'host_style_update_missing_css',
    'stale_sources_false_negative',
    'mcp2cli_host_is_not_router',
    'router_wrong_site_or_unpinned_worker',
    'mcp2cli_dry_run_omitted',
    'hex_minify_same_css_bytes',
    'unauthenticated_host',
    'builder_save_drops_write',
];

$playbooks = [
    'wordpress' => WordPressPlaybook::build(),
    'joomla' => JoomlaPlaybook::build(),
];

foreach ($playbooks as $platform => $playbook) {
    expectPlaybook("{$platform} playbook version is 6", $playbook['version'] ?? null, 6);
    expectPlaybook(
        "{$platform} playbook names host auth as a dependency",
        is_array($playbook['depends_on']['host_http'] ?? null),
        true
    );
    expectPlaybookContains(
        "{$platform} router depends on site_id",
        json_encode($playbook['depends_on']['router'] ?? []),
        'site_id'
    );
    expectPlaybook("{$platform} host does not compile LESS", $playbook['compiler_on_this_endpoint'] ?? true, false);
    expectPlaybook(
        "{$platform} tells agents to inspect tools/list for the compiler",
        str_contains((string) ($playbook['compiler_present_iff'] ?? ''), 'mirasai/style-preview'),
        true
    );

    $jobIds = array_values(array_map(
        static fn (array $job): string => (string) ($job['id'] ?? ''),
        is_array($playbook['jobs'] ?? null) ? $playbook['jobs'] : []
    ));
    foreach ($requiredJobs as $jobId) {
        expectPlaybook("{$platform} playbook has job {$jobId}", in_array($jobId, $jobIds, true), true);
    }

    $styleWrite = null;
    foreach ($playbook['jobs'] as $job) {
        if (($job['id'] ?? '') === 'yootheme_style_write') {
            $styleWrite = $job;
            break;
        }
    }
    expectPlaybookContains(
        "{$platform} style write stops on host-only",
        (string) ($styleWrite['if_only_this_host'] ?? ''),
        'STOP'
    );
    expectPlaybookContains(
        "{$platform} style write prefers router update",
        (string) ($styleWrite['best_if_router_tools_listed'] ?? ''),
        'mirasai/style-update'
    );
    expectPlaybookContains(
        "{$platform} style write names site_id",
        (string) ($styleWrite['best_if_router_tools_listed'] ?? ''),
        'site_id'
    );
    expectPlaybookContains(
        "{$platform} style write says hex minify is not failure",
        (string) ($styleWrite['proof'] ?? ''),
        'compiled on'
    );

    $loopIds = array_values(array_map(
        static fn (array $loop): string => (string) ($loop['id'] ?? ''),
        is_array($playbook['anti_loops'] ?? null) ? $playbook['anti_loops'] : []
    ));
    foreach ($requiredLoops as $loopId) {
        expectPlaybook("{$platform} playbook has anti-loop {$loopId}", in_array($loopId, $loopIds, true), true);
    }
}

// An open Builder saves its own copy: the playbook says so, per host, and where YOOtheme's MCP fits.
foreach ($playbooks as $platform => $playbook) {
    $builderJob = [];
    foreach ($playbook['jobs'] as $job) {
        if (($job['id'] ?? '') === 'yootheme_builder') {
            $builderJob = $job;
        }
    }
    expectPlaybookContains("{$platform} builder job warns about an open Builder", (string) ($builderJob['open_builder'] ?? ''), 'builder_save_drops_write');
    expectPlaybookContains("{$platform} builder job points at mcp_supported", (string) ($builderJob['open_builder'] ?? ''), 'yootheme.mcp_supported');
    expectPlaybookContains("{$platform} builder job names template/read since", (string) ($builderJob['what_changed'] ?? ''), 'template/read with');
}
$saveLoopCause = static function (array $playbook): string {
    foreach ($playbook['anti_loops'] as $loop) {
        if (($loop['id'] ?? '') === 'builder_save_drops_write') {
            return (string) ($loop['cause'] ?? '');
        }
    }
    return '';
};
expectPlaybookContains('wordpress open-Builder cause names the widget save', $saveLoopCause($playbooks['wordpress']), 'template or widget it never asks');
expectPlaybookContains('wordpress open-Builder cause names fallback_content stale', $saveLoopCause($playbooks['wordpress']), 'fallback_content stale');
expectPlaybookContains('joomla open-Builder cause names the module save', $saveLoopCause($playbooks['joomla']), 'template or module it never asks');
foreach ($playbooks as $platform => $playbook) {
    $saveLoopFix = '';
    foreach ($playbook['anti_loops'] as $loop) {
        if (($loop['id'] ?? '') === 'builder_save_drops_write') {
            $saveLoopFix = (string) ($loop['fix'] ?? '');
        }
    }
    expectPlaybookContains("{$platform} open-Builder fix checks the change is gone before writing again", $saveLoopFix, 'check that your change is gone');
}

$wpInstructions = WordPressPlaybook::initializeInstructions();
expectPlaybook('WordPress initialize is exactly four invariants', explode("\n", $wpInstructions), [
    'MirasAI WordPress host. This HTTP endpoint does not compile YOOtheme LESS.',
    'Call system/diagnose first and follow playbook. Do not use Customizer, WP-CLI, or SQL for YOOtheme Style writes.',
    'Builder layouts: use template/element-* on this host with if_match, dry_run, then confirm_guarded_write.',
    'Style CSS: only compile when your tools/list includes mirasai/style-preview; then use mirasai/style-update on the local router. Its preview shows a raw Google Fonts @import; the save localizes it, so never infer a write result from a preview.',
]);

$wpLoops = array_values(array_map(
    static fn (array $loop): string => (string) ($loop['id'] ?? ''),
    is_array($playbooks['wordpress']['anti_loops'] ?? null) ? $playbooks['wordpress']['anti_loops'] : []
));
expectPlaybook('wordpress playbook has anti-loop child_theme_parent_mods', in_array('child_theme_parent_mods', $wpLoops, true), true);
expectPlaybook('wordpress playbook has anti-loop child_theme_uninitialized', in_array('child_theme_uninitialized', $wpLoops, true), true);
expectPlaybookContains(
    'wordpress host storage names child theme_mods',
    (string) ($playbooks['wordpress']['channels']['this_host']['storage'] ?? ''),
    'theme_mods_{get_stylesheet()}'
);
expectPlaybookContains(
    'wordpress host storage blocks an uninitialized child config',
    (string) ($playbooks['wordpress']['channels']['this_host']['storage'] ?? ''),
    'write_safe=false'
);

$joomlaInstructions = JoomlaPlaybook::initializeInstructions();
expectPlaybook('Joomla initialize is exactly four invariants', explode("\n", $joomlaInstructions), [
    'MirasAI Joomla host. This HTTP endpoint does not compile YOOtheme LESS.',
    'Call system/diagnose first and follow playbook. Do not use Customizer, WP-CLI, or SQL for YOOtheme Style writes.',
    'Builder layouts: use template/element-* on this host with if_match, dry_run, then confirm_guarded_write.',
    'Style CSS: only compile when your tools/list includes mirasai/style-preview; then use mirasai/style-update on the local router. Its preview shows a raw Google Fonts @import; the save localizes it, so never infer a write result from a preview.',
]);

$wp = new WordPressMcpHandler(new WordPressToolRegistry());
$wpInit = $wp->handleRequest([
    'jsonrpc' => '2.0',
    'method' => 'initialize',
    'id' => 1,
]);
expectPlaybookContains(
    'WordPress initialize payload includes playbook pointer',
    (string) ($wpInit['result']['instructions'] ?? ''),
    'system/diagnose'
);

$joomla = new JoomlaMcpHandler(new JoomlaToolRegistry());
$joomlaInit = $joomla->handleRequest([
    'jsonrpc' => '2.0',
    'method' => 'initialize',
    'id' => 2,
]);
expectPlaybookContains(
    'Joomla initialize payload starts with playbook pointer',
    (string) ($joomlaInit['result']['instructions'] ?? ''),
    'does not compile YOOtheme LESS'
);

if ($failed > 0) {
    echo "\n{$failed} agent playbook test(s) failed.\n";
    exit(1);
}

echo "\nAll {$passed} agent playbook tests passed.\n";
