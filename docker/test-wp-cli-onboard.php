<?php
/**
 * Test: WordPress WP-CLI onboarding helpers (`wp mirasai worker-hash` and `wp mirasai onboard`).
 *
 * Run from the repo root:
 *   php docker/test-wp-cli-onboard.php
 */

declare(strict_types=1);

$GLOBALS['test_cli_users'] = [];
$GLOBALS['test_cli_app_passwords_available'] = true;
$GLOBALS['test_cli_created_passwords'] = [];
$GLOBALS['test_cli_current_user'] = null;
$GLOBALS['test_cli_global_config'] = [];
$GLOBALS['test_cli_output'] = [];
$GLOBALS['test_cli_errors'] = [];

class WP_CLI
{
    public static function get_runner(): object
    {
        return (object) ['config' => $GLOBALS['test_cli_global_config']];
    }

    public static function line(string $message = ''): void
    {
        $GLOBALS['test_cli_output'][] = $message;
    }

    public static function error(string $message): void
    {
        $GLOBALS['test_cli_errors'][] = $message;
        throw new \RuntimeException('WP_CLI::error: ' . $message);
    }
}

function wp_get_current_user(): object
{
    return $GLOBALS['test_cli_current_user'] ?? (object) ['ID' => 0, 'user_login' => '', 'caps' => []];
}

function wp_json_encode(mixed $value, int $flags = 0): string|false
{
    return json_encode($value, $flags);
}

class WP_Application_Passwords
{
    /**
     * @param array<string, mixed> $args
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function create_new_application_password(int $userId, array $args = []): array
    {
        $record = [
            'user_id' => $userId,
            'name' => (string) ($args['name'] ?? ''),
            'uuid' => '11111111-2222-3333-4444-555555555555',
        ];
        $GLOBALS['test_cli_created_passwords'][] = $record;

        return ['abcd efgh ijkl mnop', $record];
    }
}

function get_user_by(string $field, int|string $value): object|false
{
    foreach ($GLOBALS['test_cli_users'] as $user) {
        if ($field === 'id' && $user->ID === (int) $value) {
            return $user;
        }
        if ($field === 'login' && $user->user_login === (string) $value) {
            return $user;
        }
        if ($field === 'email' && $user->user_email === (string) $value) {
            return $user;
        }
    }

    return false;
}

function user_can(object $user, string $cap): bool
{
    return in_array($cap, $user->caps, true);
}

function wp_is_application_passwords_available(): bool
{
    return (bool) $GLOBALS['test_cli_app_passwords_available'];
}

function rest_url(string $path = ''): string
{
    return 'https://demo.example.test/wp-json/' . ltrim($path, '/');
}

function home_url(string $path = ''): string
{
    return 'https://demo.example.test' . $path;
}

function get_bloginfo(string $show = ''): string
{
    return $show === 'name' ? 'Demo Site' : '';
}

function is_wp_error(mixed $thing): bool
{
    return false;
}

require_once dirname(__DIR__) . '/packages/mirasai-wp/src/Cli/MirasaiCliCommand.php';

use Mirasai\WordPress\Cli\MirasaiCliCommand;

$passed = 0;
$failed = 0;

function expectCli(string $label, mixed $actual, mixed $expected): void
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

$tmpTheme = sys_get_temp_dir() . '/mirasai-cli-theme-' . bin2hex(random_bytes(4));
mkdir($tmpTheme . '/assets/admin/js', 0700, true);
$workerContent = "/* worker stub */\n";
file_put_contents($tmpTheme . '/assets/admin/js/worker.js', $workerContent);
$expectedSha = hash('sha256', $workerContent);

$GLOBALS['test_cli_users'] = [
    (object) ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test', 'caps' => ['manage_options']],
    (object) ['ID' => 2, 'user_login' => 'editor', 'user_email' => 'editor@example.test', 'caps' => ['edit_posts']],
];

// 1. workerHashInfo reads SHA-256 and version cleanly
$workerInfo = MirasaiCliCommand::workerHashInfo($tmpTheme, '5.0.56');
expectCli('workerHashInfo marks available=true', $workerInfo['available'], true);
expectCli('workerHashInfo computes exact sha256', $workerInfo['style_worker_sha256'], $expectedSha);
expectCli('workerHashInfo reports yootheme version', $workerInfo['yootheme_version'], '5.0.56');

// 2. Non-admin user is rejected
$denied = MirasaiCliCommand::runOnboard(['user' => 'editor', 'dry-run' => true, '_theme_dir' => $tmpTheme]);
expectCli('non-admin user is rejected', $denied['code'] ?? null, 'insufficient_capability');

// 3. Dry-run does not create an Application Password
$dry = MirasaiCliCommand::runOnboard([
    'user' => 'admin',
    'site-id' => 'demo-wp',
    'basic-ref' => 'op://Clients/Demo/mirasai_basic',
    'dry-run' => true,
    '_theme_dir' => $tmpTheme,
    '_yootheme_version' => '5.0.56',
]);
expectCli('dry-run succeeds', $dry['ok'] ?? null, true);
expectCli('dry-run creates no password', count($GLOBALS['test_cli_created_passwords']), 0);
expectCli('dry-run add_site_command contains worker sha256', str_contains((string) $dry['add_site_command'], $expectedSha), true);
expectCli('dry-run add_site_command contains --verify', str_contains((string) $dry['add_site_command'], '--verify'), true);

// 4. Live onboard creates Application Password and returns basic_value + revoke_command (without leaking secret into add_site_command)
$live = MirasaiCliCommand::runOnboard([
    'user' => 'admin',
    'site-id' => 'demo-wp',
    'basic-ref' => 'op://Clients/Demo/mirasai_basic',
    '_theme_dir' => $tmpTheme,
    '_yootheme_version' => '5.0.56',
]);
expectCli('live onboard succeeds', $live['ok'] ?? null, true);
expectCli('live onboard creates 1 password', count($GLOBALS['test_cli_created_passwords']), 1);
expectCli('live onboard formats compact basic_value', $live['basic_value'] ?? null, 'admin:abcdefghijklmnop');
expectCli('live onboard add_site_command never embeds password', str_contains((string) $live['add_site_command'], 'abcdefghijklmnop'), false);
expectCli('live onboard provides revoke_command with uuid', $live['revoke_command'] ?? null, 'wp user application-password delete 1 11111111-2222-3333-4444-555555555555');

// 5. WP-CLI entry point onboard() handles global --user stripped from $assocArgs
$cmd = new MirasaiCliCommand();

// 5a. WP-CLI stripped --user=admin into runner->config['user'], leaving $assocArgs without 'user'
$GLOBALS['test_cli_output'] = [];
$GLOBALS['test_cli_errors'] = [];
$GLOBALS['test_cli_global_config'] = ['user' => 'admin'];
$GLOBALS['test_cli_current_user'] = null;
$cmd->onboard([], ['dry-run' => true, 'site-id' => 'global-wp', '_theme_dir' => $tmpTheme]);
$fromGlobalConfig = json_decode((string) ($GLOBALS['test_cli_output'][0] ?? '{}'), true);
expectCli('onboard() resolves WP-CLI global runner config user when stripped from assocArgs', $fromGlobalConfig['user_login'] ?? null, 'admin');
expectCli('onboard() with global user succeeds in dry-run', $fromGlobalConfig['ok'] ?? null, true);

// 5b. WP-CLI set current WP user via wp_set_current_user() even without runner config
$GLOBALS['test_cli_output'] = [];
$GLOBALS['test_cli_global_config'] = [];
$GLOBALS['test_cli_current_user'] = $GLOBALS['test_cli_users'][0];
$cmd->onboard([], ['dry-run' => true, 'site-id' => 'current-wp', '_theme_dir' => $tmpTheme]);
$fromCurrentUser = json_decode((string) ($GLOBALS['test_cli_output'][0] ?? '{}'), true);
expectCli('onboard() resolves current WordPress user when WP-CLI initialized it', $fromCurrentUser['user_login'] ?? null, 'admin');

// 5c. Explicit --account overrides global --user and works as non-global option
$GLOBALS['test_cli_output'] = [];
$GLOBALS['test_cli_global_config'] = ['user' => 'editor'];
$GLOBALS['test_cli_current_user'] = $GLOBALS['test_cli_users'][1];
$cmd->onboard([], ['account' => 'admin', 'dry-run' => true, '_theme_dir' => $tmpTheme]);
$fromAccount = json_decode((string) ($GLOBALS['test_cli_output'][0] ?? '{}'), true);
expectCli('onboard() honors explicit --account over global user', $fromAccount['user_login'] ?? null, 'admin');

// 5d. Missing both global --user / current user and --account errors cleanly
$GLOBALS['test_cli_output'] = [];
$GLOBALS['test_cli_errors'] = [];
$GLOBALS['test_cli_global_config'] = [];
$GLOBALS['test_cli_current_user'] = null;
$missingCaught = false;
try {
    $cmd->onboard([], ['dry-run' => true, '_theme_dir' => $tmpTheme]);
} catch (\RuntimeException) {
    $missingCaught = true;
}
expectCli('onboard() fails cleanly when no user is configured', $missingCaught, true);
expectCli('onboard() missing user error mentions --user and --account', str_contains((string) ($GLOBALS['test_cli_errors'][0] ?? ''), '--account'), true);

// 5e. Docblock synopsis must not declare required --user (WP-CLI strips global --user before synopsis validation)
$onboardReflection = new \ReflectionMethod(MirasaiCliCommand::class, 'onboard');
$docComment = (string) $onboardReflection->getDocComment();
expectCli('onboard() docblock does not declare required --user option', preg_match('/^\s*\*\s+--user=/m', $docComment) === 0, true);
expectCli('onboard() docblock declares optional --account option', str_contains($docComment, '[--account='), true);

@unlink($tmpTheme . '/assets/admin/js/worker.js');
@rmdir($tmpTheme . '/assets/admin/js');
@rmdir($tmpTheme . '/assets/admin');
@rmdir($tmpTheme . '/assets');
@rmdir($tmpTheme);

if ($failed > 0) {
    echo "\n{$failed} WP-CLI onboard test(s) failed.\n";
    exit(1);
}

echo "\nAll {$passed} WP-CLI onboard tests passed.\n";
