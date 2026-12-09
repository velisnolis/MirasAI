<?php
/**
 * Contract test: every guarded_write tool declares confirm_guarded_write.
 *
 * The MCP handler refuses a guarded write without confirm_guarded_write=true, and ToolArgumentValidator refuses
 * an argument the tool's schema does not declare. A guarded_write tool whose schema leaves the argument out can
 * therefore never apply anything over MCP: theme/extract-to-modules and menu/migrate-theme-to-modules were in
 * that state on Joomla from 0.7.0 to 0.17.0.
 *
 * Every tool class of both hosts is loaded and asked for its permissions and schema, so a new tool is covered
 * without being listed here.
 *
 * Run from the repo root:
 *   php docker/test-guarded-write-schemas.php
 */

declare(strict_types=1);

$packages = dirname(__DIR__) . '/packages';
$namespaces = [
    'Mirasai\\WordPress\\' => $packages . '/mirasai-wp/src/',
    'Mirasai\\Library\\' => $packages . '/mirasai-joomla/packages/lib_mirasai/src/',
    'Mirasai\\Plugin\\Mirasai\\Yootheme\\' => $packages . '/mirasai-joomla/packages/plg_mirasai_yootheme/src/',
    'Mirasai\\Plugin\\Mirasai\\Rereplacer\\' => $packages . '/mirasai-joomla/packages/plg_mirasai_rereplacer/src/',
];

spl_autoload_register(static function (string $class) use ($namespaces): void {
    foreach ($namespaces as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});

$toolDirectories = [
    'Mirasai\\WordPress\\Tool\\' => $packages . '/mirasai-wp/src/Tool',
    'Mirasai\\Library\\Tool\\' => $packages . '/mirasai-joomla/packages/lib_mirasai/src/Tool',
    'Mirasai\\Plugin\\Mirasai\\Yootheme\\Tool\\' => $packages . '/mirasai-joomla/packages/plg_mirasai_yootheme/src/Tool',
    'Mirasai\\Plugin\\Mirasai\\Rereplacer\\Tool\\' => $packages . '/mirasai-joomla/packages/plg_mirasai_rereplacer/src/Tool',
];

$passed = 0;
$failed = 0;

function check(string $label, mixed $actual, mixed $expected): void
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

$guarded = [];
$missing = [];
$unreadable = [];

foreach ($toolDirectories as $namespace => $directory) {
    foreach (glob($directory . '/*Tool.php') ?: [] as $file) {
        $class = $namespace . basename($file, '.php');

        if (!class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isAbstract() || !$reflection->hasMethod('getPermissions') || !$reflection->hasMethod('getInputSchema')) {
            continue;
        }

        try {
            $tool = $reflection->newInstanceWithoutConstructor();
            $risk = $tool->getPermissions()['risk_level'] ?? null;

            if ($risk !== 'guarded_write') {
                continue;
            }

            $schema = $tool->getInputSchema();
        } catch (Throwable $exception) {
            $unreadable[] = $class . ': ' . $exception->getMessage();
            continue;
        }

        $name = $tool->getName();
        $guarded[] = $name;

        if (!array_key_exists('confirm_guarded_write', $schema['properties'] ?? [])) {
            $missing[] = "{$name} ({$class})";
        }
    }
}

check('every guarded_write tool could be read without a CMS', $unreadable, []);
check('the scan found the guarded_write tools of both hosts', count($guarded) >= 20, true);
check('the Joomla theme-area tools are among them', array_values(array_intersect(['theme/extract-to-modules', 'menu/migrate-theme-to-modules'], $guarded)), ['theme/extract-to-modules', 'menu/migrate-theme-to-modules']);
check('every guarded_write tool declares confirm_guarded_write', $missing, []);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
