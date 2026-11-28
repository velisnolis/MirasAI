<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Cli;

class MirasaiCliCommand
{
    private const DEFAULT_APP_NAME = 'MirasAI';

    public static function register(): void
    {
        if (!defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI')) {
            return;
        }

        \WP_CLI::add_command('mirasai', self::class);
    }

    /**
     * Prints YOOtheme Pro's installed worker.js SHA-256 and version.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format (json or text). Defaults to json.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assocArgs
     * @subcommand worker-hash
     */
    public function workerHash(array $args, array $assocArgs): void
    {
        $info = self::workerHashInfo();
        $format = isset($assocArgs['format']) && is_string($assocArgs['format']) ? strtolower($assocArgs['format']) : 'json';

        if (!$info['available']) {
            \WP_CLI::error((string) ($info['error'] ?? 'YOOtheme style worker is not available on this site.'));
        }

        if ($format === 'text') {
            \WP_CLI::line('yootheme_version: ' . (string) ($info['yootheme_version'] ?? 'unknown'));
            \WP_CLI::line('worker_path: ' . (string) $info['worker_path']);
            \WP_CLI::line('style_worker_sha256: ' . (string) $info['style_worker_sha256']);

            return;
        }

        \WP_CLI::line((string) wp_json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Prepares a MirasAI WordPress Application Password and router add-site command.
     *
     * Run with --dry-run first and make sure your password manager (e.g. 1Password)
     * is unlocked before creating the password so no orphan credential is left behind.
     *
     * Pass the administrator via WP-CLI's global `--user=<id|login|email>` option
     * or via `--account=<id|login|email>`.
     *
     * ## OPTIONS
     *
     * [--account=<id|login|email>]
     * : WordPress administrator (must have manage_options) that owns the Application Password.
     *   Optional when WP-CLI's global `--user=<id|login|email>` option is supplied.
     *
     * [--app-name=<name>]
     * : Label for the Application Password. Defaults to "MirasAI".
     *
     * [--site-id=<slug>]
     * : Site ID to use in the generated mirasai-router add-site command.
     *
     * [--label=<label>]
     * : Human label for the router registry entry. Defaults to the WordPress site name.
     *
     * [--basic-ref=<op-ref>]
     * : 1Password op:// reference to place in the add-site command.
     *
     * [--dry-run]
     * : Validate user, Application Passwords availability, endpoint, and worker hash without creating a password.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assocArgs
     */
    public function onboard(array $args, array $assocArgs): void
    {
        $options = $assocArgs;
        if (!isset($options['account']) && !isset($options['user'])) {
            $globalUser = self::resolveWpCliGlobalUser();
            if ($globalUser !== null) {
                $options['user'] = $globalUser;
            }
        }

        $result = self::runOnboard($options);
        if (empty($result['ok'])) {
            \WP_CLI::error((string) ($result['error'] ?? 'MirasAI onboarding failed.'));
        }

        \WP_CLI::line((string) wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string, mixed>
     */
    public static function workerHashInfo(?string $themeDir = null, ?string $yoothemeVersion = null): array
    {
        $resolvedDir = $themeDir;
        $version = $yoothemeVersion;

        if ($resolvedDir === null && function_exists('wp_get_theme')) {
            $theme = wp_get_theme('yootheme');
            if (is_object($theme) && method_exists($theme, 'exists') && $theme->exists()) {
                if (method_exists($theme, 'get_stylesheet_directory')) {
                    $resolvedDir = (string) $theme->get_stylesheet_directory();
                }
                if ($version === null && method_exists($theme, 'get')) {
                    $rawVersion = $theme->get('Version');
                    if (is_string($rawVersion) && trim($rawVersion) !== '') {
                        $version = trim($rawVersion);
                    }
                }
            }
        }

        if ($resolvedDir === null || $resolvedDir === '') {
            return [
                'available' => false,
                'yootheme_version' => $version,
                'worker_path' => 'wp-content/themes/yootheme/assets/admin/js/worker.js',
                'style_worker_sha256' => null,
                'error' => 'YOOtheme Pro theme is not installed.',
            ];
        }

        $workerFile = rtrim($resolvedDir, '/\\') . '/assets/admin/js/worker.js';
        if (!is_file($workerFile) || !is_readable($workerFile)) {
            return [
                'available' => false,
                'yootheme_version' => $version,
                'worker_path' => 'wp-content/themes/yootheme/assets/admin/js/worker.js',
                'style_worker_sha256' => null,
                'error' => 'YOOtheme style worker file not found or unreadable.',
            ];
        }

        $hash = hash_file('sha256', $workerFile);
        $size = filesize($workerFile);

        return [
            'available' => is_string($hash) && $hash !== '',
            'yootheme_version' => $version,
            'worker_path' => 'wp-content/themes/yootheme/assets/admin/js/worker.js',
            'style_worker_sha256' => is_string($hash) ? strtolower($hash) : null,
            'bytes' => is_int($size) ? $size : null,
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function runOnboard(array $options): array
    {
        $userSelector = '';
        if (isset($options['account']) && trim((string) $options['account']) !== '') {
            $userSelector = trim((string) $options['account']);
        } elseif (isset($options['user']) && trim((string) $options['user']) !== '') {
            $userSelector = trim((string) $options['user']);
        }

        $user = $userSelector !== ''
            ? self::resolveUser($userSelector)
            : self::resolveCurrentWordPressUser();

        if ($user === null && $userSelector === '') {
            return [
                'ok' => false,
                'code' => 'missing_user',
                'error' => 'Missing administrator user. Pass WP-CLI global --user=<id|login|email> or --account=<id|login|email>.',
            ];
        }

        if ($user === null) {
            return [
                'ok' => false,
                'code' => 'user_not_found',
                'error' => sprintf('WordPress user "%s" was not found.', $userSelector),
            ];
        }

        if (!self::userCanManageOptions($user)) {
            return [
                'ok' => false,
                'code' => 'insufficient_capability',
                'error' => sprintf('User "%s" does not have the manage_options capability required by MirasAI.', (string) $user->user_login),
            ];
        }

        if (function_exists('wp_is_application_passwords_available') && !wp_is_application_passwords_available()) {
            return [
                'ok' => false,
                'code' => 'application_passwords_unavailable',
                'error' => 'WordPress Application Passwords are not available (HTTPS or WP_ENVIRONMENT_TYPE=local is required).',
            ];
        }

        $dryRun = !empty($options['dry-run']) || !empty($options['dry_run']);
        $appName = isset($options['app-name']) && trim((string) $options['app-name']) !== ''
            ? trim((string) $options['app-name'])
            : self::DEFAULT_APP_NAME;
        $mcpUrl = function_exists('rest_url') ? (string) rest_url('mirasai/v1/mcp') : rtrim((string) home_url('/'), '/') . '/wp-json/mirasai/v1/mcp';
        $siteId = isset($options['site-id']) && trim((string) $options['site-id']) !== ''
            ? trim((string) $options['site-id'])
            : self::defaultSiteId($mcpUrl);
        $label = isset($options['label']) && trim((string) $options['label']) !== ''
            ? trim((string) $options['label'])
            : (function_exists('get_bloginfo') && trim((string) get_bloginfo('name')) !== '' ? trim((string) get_bloginfo('name')) : $siteId);
        $basicRef = isset($options['basic-ref']) && trim((string) $options['basic-ref']) !== ''
            ? trim((string) $options['basic-ref'])
            : 'op://<VAULT>/<ITEM>/mirasai_basic';

        $worker = self::workerHashInfo(
            isset($options['_theme_dir']) && is_string($options['_theme_dir']) ? $options['_theme_dir'] : null,
            isset($options['_yootheme_version']) && is_string($options['_yootheme_version']) ? $options['_yootheme_version'] : null
        );
        $addSiteCommand = self::buildAddSiteCommand($siteId, $label, $mcpUrl, $basicRef, $worker['style_worker_sha256'] ?? null);

        if ($dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'created' => false,
                'user_id' => (int) $user->ID,
                'user_login' => (string) $user->user_login,
                'app_name' => $appName,
                'site_id' => $siteId,
                'label' => $label,
                'mcp_url' => $mcpUrl,
                'worker' => $worker,
                'add_site_command' => $addSiteCommand,
                'next_step' => 'Verify 1Password authorization is ready before re-running without --dry-run so no orphan Application Password is left behind.',
            ];
        }

        if (!class_exists('\WP_Application_Passwords')) {
            return [
                'ok' => false,
                'code' => 'application_passwords_class_missing',
                'error' => 'WP_Application_Passwords class is unavailable.',
            ];
        }

        $created = \WP_Application_Passwords::create_new_application_password((int) $user->ID, ['name' => $appName]);
        if (function_exists('is_wp_error') && is_wp_error($created)) {
            return [
                'ok' => false,
                'code' => 'create_failed',
                'error' => (string) $created->get_error_message(),
            ];
        }

        if (!is_array($created) || !isset($created[0], $created[1]) || !is_string($created[0]) || !is_array($created[1])) {
            return [
                'ok' => false,
                'code' => 'create_unexpected_response',
                'error' => 'WP_Application_Passwords returned an unexpected result.',
            ];
        }

        $rawPassword = $created[0];
        $item = $created[1];
        $uuid = is_string($item['uuid'] ?? null) ? $item['uuid'] : null;
        $compactPassword = preg_replace('/\s+/', '', $rawPassword);
        $basicValue = (string) $user->user_login . ':' . (is_string($compactPassword) ? $compactPassword : $rawPassword);

        return [
            'ok' => true,
            'dry_run' => false,
            'created' => true,
            'user_id' => (int) $user->ID,
            'user_login' => (string) $user->user_login,
            'app_name' => $appName,
            'app_password_uuid' => $uuid,
            'basic_value' => $basicValue,
            'site_id' => $siteId,
            'label' => $label,
            'mcp_url' => $mcpUrl,
            'worker' => $worker,
            'add_site_command' => $addSiteCommand,
            'revoke_command' => $uuid !== null
                ? sprintf('wp user application-password delete %d %s', (int) $user->ID, $uuid)
                : null,
        ];
    }

    private static function resolveWpCliGlobalUser(): ?string
    {
        if (class_exists('WP_CLI') && method_exists('WP_CLI', 'get_runner')) {
            $runner = \WP_CLI::get_runner();
            if (is_object($runner) && isset($runner->config) && is_array($runner->config)) {
                $configured = $runner->config['user'] ?? null;
                if ((is_string($configured) || is_int($configured)) && trim((string) $configured) !== '') {
                    return trim((string) $configured);
                }
            }
        }

        return null;
    }

    private static function resolveCurrentWordPressUser(): ?object
    {
        if (function_exists('wp_get_current_user')) {
            $current = wp_get_current_user();
            if (is_object($current) && isset($current->ID) && (int) $current->ID > 0) {
                return $current;
            }
        }

        if (function_exists('get_current_user_id') && function_exists('get_user_by')) {
            $id = (int) get_current_user_id();
            if ($id > 0) {
                $byId = get_user_by('id', $id);
                if (is_object($byId)) {
                    return $byId;
                }
            }
        }

        return null;
    }

    private static function resolveUser(string $selector): ?object
    {
        if (!function_exists('get_user_by')) {
            return null;
        }

        if (ctype_digit($selector)) {
            $byId = get_user_by('id', (int) $selector);
            if (is_object($byId)) {
                return $byId;
            }
        }

        $byLogin = get_user_by('login', $selector);
        if (is_object($byLogin)) {
            return $byLogin;
        }

        if (str_contains($selector, '@')) {
            $byEmail = get_user_by('email', $selector);
            if (is_object($byEmail)) {
                return $byEmail;
            }
        }

        return null;
    }

    private static function userCanManageOptions(object $user): bool
    {
        if (function_exists('user_can')) {
            return (bool) user_can($user, 'manage_options');
        }

        if (method_exists($user, 'has_cap')) {
            return (bool) $user->has_cap('manage_options');
        }

        return false;
    }

    private static function defaultSiteId(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return 'site-wp';
        }

        $host = preg_replace('/^www\./i', '', strtolower($host));
        $base = preg_replace('/[^a-z0-9]+/', '-', (string) $host);
        $base = trim((string) $base, '-');

        return ($base !== '' ? $base : 'site') . '-wp';
    }

    private static function buildAddSiteCommand(
        string $siteId,
        string $label,
        string $mcpUrl,
        string $basicRef,
        ?string $workerSha256
    ): string {
        $parts = [
            'mirasai-router add-site',
            '--site-id ' . escapeshellarg($siteId),
            '--label ' . escapeshellarg($label),
            '--platform wordpress',
            '--url ' . escapeshellarg($mcpUrl),
            '--basic-ref ' . escapeshellarg($basicRef),
        ];

        if (is_string($workerSha256) && preg_match('/^[a-f0-9]{64}$/i', $workerSha256) === 1) {
            $parts[] = '--style-worker-sha256 ' . escapeshellarg(strtolower($workerSha256));
        }

        $parts[] = '--verify';

        return implode(' ', $parts);
    }
}
