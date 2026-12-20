<?php

/**
 * Plugin Name: MirasAI
 * Plugin URI: https://miras.pro
 * Description: MirasAI host endpoint for WordPress. Exposes a small MCP-compatible HTTP surface for the local MirasAI router.
 * Version: 0.27.0
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Author: Miras
 * Text Domain: mirasai
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('MIRASAI_WP_VERSION', '0.27.0');
define('MIRASAI_WP_CONTRACT_VERSION', '1');
define('MIRASAI_WP_PLUGIN_FILE', __FILE__);
define('MIRASAI_WP_PLUGIN_DIR', __DIR__);
define('MIRASAI_WP_UPDATE_FEED_URL', 'https://raw.githubusercontent.com/velisnolis/MirasAI/main/updates/mirasai-wp.json');

require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ToolInterface.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AbstractTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ToolArgumentValidator.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/WordPressTranslationHelper.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfHelper.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeWpHelper.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeStyleHelper.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeLayoutSummarizer.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeLayoutProcessor.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeElementNavigator.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemePropsValidator.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeElementSchemaSource.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeElementPlacement.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeElementCatalog.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/RuntimeSettings.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AgentPlaybook.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SystemInfoTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SystemDiagnoseTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentTranslateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentTranslateBatchTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentUpdateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentCheckLinksTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ContentAuditMultilingualTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/PublicPageInspector.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SitePublicFetchTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SearchConsole.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SearchConsolePanel.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SeoTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SiteCachePurgeTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SitePostTypesTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TaxonomyTermListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TaxonomyTermTranslateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/DbSchemaTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/DbQueryTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/FilePathValidator.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/FileListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/FileReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SandboxStatusTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SandboxExecutePhpTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ElevationStatusTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/WordPressAbilityPolicy.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/WpAbilitiesListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/WpAbilityCallTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementSourceSupportTrait.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateSummaryTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateRenderCheckTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeRowLayout.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/YoothemeLayoutAuditor.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateAuditTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementTypesTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementSchemaTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateSourceTypesTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementSourceReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/LayoutSnapshotMath.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/LayoutSnapshotStore.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/LayoutSnapshots.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/LayoutDiff.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AbstractTemplateElementWriteTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/EditorialCopies.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/SourceListPaths.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementSourcePreviewTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementSourceSetTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementSourceDeleteTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementAddTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementUpdatePropsTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementMoveTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementTransferTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementCloneTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementDeleteTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementReplaceChildrenTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateElementBatchTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateTranslateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateCreateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateLayoutInitTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateOrder.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AbstractTemplateOrderTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateSetStatusTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateMoveTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateDuplicateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateWidgetTranslateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateSnapshotListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateSnapshotRestoreTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateStyleReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateStyleSourcesTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateStyleCreateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/TemplateStyleUpdateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/MenuItemListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/MenuItemSaveTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/FieldsListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/FieldsUpdateTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/MenuPositionListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/MenuPositionAssignTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfStatusTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfFieldGroupsListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfFieldGroupReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfPostFieldsReadTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfCptListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/AcfTaxonomyListTool.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Tool/ToolRegistry.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Mcp/McpActionRecord.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Mcp/PreviewToken.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Mcp/McpHandler.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Mcp/RestController.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Admin/DashboardPage.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Updater/GitHubFeedUpdater.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Checks/LogReader.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Checks/CachePurger.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Checks/ChecksController.php';
require_once MIRASAI_WP_PLUGIN_DIR . '/src/Cli/MirasaiCliCommand.php';

\Mirasai\WordPress\Admin\DashboardPage::register();
\Mirasai\WordPress\Updater\GitHubFeedUpdater::register();
\Mirasai\WordPress\Cli\MirasaiCliCommand::register();

// The layout snapshot table. Automatic updates do not run the activation hook, so plugins_loaded checks the
// schema version too; maybeInstall() returns at once when it matches.
register_activation_hook(__FILE__, static function (bool $networkWide = false): void {
    if ($networkWide && is_multisite()) {
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            \Mirasai\WordPress\Tool\LayoutSnapshotStore::maybeInstall(true);
            restore_current_blog();
        }

        return;
    }

    \Mirasai\WordPress\Tool\LayoutSnapshotStore::maybeInstall(true);
});
add_action('plugins_loaded', static function (): void {
    \Mirasai\WordPress\Tool\LayoutSnapshotStore::maybeInstall();
});

add_action('rest_api_init', static function (): void {
    $registry = \Mirasai\WordPress\Tool\ToolRegistry::buildDefault();
    $handler = new \Mirasai\WordPress\Mcp\McpHandler($registry);
    $controller = new \Mirasai\WordPress\Mcp\RestController($handler);
    $controller->registerRoutes();
    (new \Mirasai\WordPress\Checks\ChecksController())->registerRoutes();
});

add_action('init', static function (): void {
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '')[0];
    if (!str_starts_with($path,'/mirasai/') && !str_starts_with($path,'/.well-known/oauth-')) return;
    require_once MIRASAI_WP_PLUGIN_DIR.'/src/Mcp/OAuthHttp.php';
    if (!\Mirasai\WordPress\Mcp\OAuthHttp::matches($path)) return;
    $endpoint = new \Mirasai\WordPress\Mcp\OAuthHttp(rtrim(home_url(),'/'),wp_salt('auth'));
    $endpoint->serve($path,wp_unslash($_GET),wp_unslash($_POST),static function (string $url): array {
        if (!is_user_logged_in()) {
            wp_safe_redirect(wp_login_url($url));
            exit;
        }
        return [get_current_user_id(),wp_get_session_token(),wp_get_current_user()->display_name];
    },static function ($request,$grant,$user) {
        $previous = get_current_user_id();
        try {
            wp_set_current_user($user->ID);
            $handler = new \Mirasai\WordPress\Mcp\McpHandler(\Mirasai\WordPress\Tool\ToolRegistry::buildDefault());
            return $handler->handleRequest($request,$grant);
        } finally {
            wp_set_current_user($previous);
        }
    });
}, 20);
