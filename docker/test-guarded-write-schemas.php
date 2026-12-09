<?php
/**
 * Contract test: every guarded_write tool declares confirm_guarded_write.
 *
 * The MCP handler refuses a guarded write without confirm_guarded_write=true, and ToolArgumentValidator refuses
 * an argument the tool's schema does not declare. A guarded_write tool whose schema leaves the argument out can
 * therefore never apply anything over MCP: theme/extract-to-modules and menu/migrate-theme-to-modules were in
 * that state on Joomla from 0.7.0 to 0.17.0.
 *
 * Every class file in the tool directories of both hosts is loaded and asked for its permissions and schema, so
 * a new tool is covered without being listed here, whatever its file is called. Each directory must yield
 * guarded_write tools, so the scan cannot pass by finding nothing.
 *
 * KNOWN_BLOCKED lists the guarded tools that stay unreachable on purpose, with the reason. It must match exactly:
 * a tool fixed later has to leave the list, and a new blocked tool fails until it is listed.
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
    'Mirasai\\Plugin\\Mirasai\\Example\\' => $packages . '/mirasai-joomla/packages/plg_mirasai_example/src/',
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
    'Mirasai\\Plugin\\Mirasai\\Example\\Tool\\' => $packages . '/mirasai-joomla/packages/plg_mirasai_example/src/Tool',
];

// The example plugin is a template for new providers and has no write tool. ReReplacer's write tools are all
// dangerous_exec, behind elevation on production; its schemas are still read here for the elevation checks below.
const NO_GUARDED_TOOLS = ['Mirasai\\Plugin\\Mirasai\\Rereplacer\\Tool\\', 'Mirasai\\Plugin\\Mirasai\\Example\\Tool\\'];

// None at the moment. The four ReReplacer write tools, unreachable from 0.7.0, are dangerous_exec instead (below).
const KNOWN_BLOCKED = [];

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
$joomlaDangerous = [];
$guardedPerDirectory = [];
$missing = [];
$unreadable = [];

foreach ($toolDirectories as $namespace => $directory) {
    $guardedPerDirectory[$namespace] = 0;

    foreach (glob($directory . '/*.php') ?: [] as $file) {
        $class = $namespace . basename($file, '.php');

        if (!class_exists($class) && !trait_exists($class) && !interface_exists($class)) {
            $unreadable[] = basename($file) . ' does not declare ' . $class;
            continue;
        }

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

            if ($risk === 'dangerous_exec' && !str_starts_with($namespace, 'Mirasai\\WordPress\\')) {
                $joomlaDangerous[] = $tool->getName();
            }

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
        $guardedPerDirectory[$namespace]++;

        if (!array_key_exists('confirm_guarded_write', $schema['properties'] ?? [])) {
            $missing[] = $name;
        }
    }
}

sort($missing);

$toolDirectoriesInRepo = array_merge(
    glob($packages . '/*/src/Tool', GLOB_ONLYDIR) ?: [],
    glob($packages . '/mirasai-joomla/packages/*/src/Tool', GLOB_ONLYDIR) ?: [],
);
$scanned = array_map('realpath', array_values($toolDirectories));
$unscanned = array_values(array_filter($toolDirectoriesInRepo, static fn (string $dir): bool => !in_array(realpath($dir), $scanned, true)));

check('every tool directory in the repo is scanned', $unscanned, []);

check('every file in the tool directories declares its class and could be read without a CMS', $unreadable, []);
check('every tool directory but the example plugin yields guarded_write tools', array_keys(array_filter($guardedPerDirectory, static fn (int $count): bool => $count === 0)), NO_GUARDED_TOOLS);
check('the Joomla theme-area tools are among them', array_values(array_intersect(['theme/extract-to-modules', 'menu/migrate-theme-to-modules'], $guarded)), ['theme/extract-to-modules', 'menu/migrate-theme-to-modules']);
check('every guarded_write tool declares confirm_guarded_write, except the ones blocked on purpose', $missing, KNOWN_BLOCKED);


// On production a Joomla dangerous_exec tool runs only under an elevation grant, and the admin can only grant the
// scopes the Elevation view lists: one missing from it could never run there.
preg_match('/TOOL_SCOPES = \[(.*?)\n    \];/s', (string) file_get_contents($packages . '/mirasai-joomla/packages/com_mirasai/admin/src/View/Elevation/HtmlView.php'), $scopesBlock);
preg_match_all("/^        '([a-z0-9\/-]+)' => \[/m", $scopesBlock[1] ?? '', $scopeNames);
sort($joomlaDangerous);
$rereplacerWrites = ['rereplacer/attach-condition', 'rereplacer/create-item-simple', 'rereplacer/publish-item', 'rereplacer/update-item-simple'];
check('the four ReReplacer write tools are dangerous_exec', array_values(array_intersect($rereplacerWrites, $joomlaDangerous)), $rereplacerWrites);
check('every Joomla dangerous_exec tool can be granted in the Elevation view', array_values(array_diff($joomlaDangerous, $scopeNames[1])), []);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
