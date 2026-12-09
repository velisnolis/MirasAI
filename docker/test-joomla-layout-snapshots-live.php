<?php
/**
 * Layout snapshots on a real Joomla: LayoutSnapshots, its store and template/snapshot-restore against the
 * site's own database, with the MirasAI package installed. docker/test-layout-snapshots.php covers WordPress with
 * stubs; Joomla has no such harness, so this runs on a test site instead.
 *
 * Everything it writes (an article, three modules, two templates, snapshot rows, and the retention purges those
 * writes run) happens inside one database transaction that is always rolled back, so it leaves nothing behind
 * and removes nothing that was there. It needs the tables it touches on InnoDB and refuses to run otherwise.
 * What a rollback does not undo: the inserts use up auto-increment ids, and every write (and the end of the run)
 * empties the Builder's cache groups, page cache included, as any MirasAI write does. While it runs (a few
 * seconds) the rows it writes are locked. Use a test site.
 *
 * Run as the site's user, with the PHP CLI the site uses:
 *   php docker/test-joomla-layout-snapshots-live.php /path/to/joomla
 */

declare(strict_types=1);

$root = rtrim((string) ($argv[1] ?? ''), '/');

if ($root === '' || !is_file($root . '/configuration.php')) {
    fwrite(STDERR, "Usage: php test-joomla-layout-snapshots-live.php /path/to/joomla\n");
    exit(2);
}

$_SERVER['HTTP_HOST'] ??= 'localhost';
$_SERVER['REQUEST_URI'] ??= '/';
$_SERVER['REQUEST_METHOD'] ??= 'GET';
$_SERVER['SCRIPT_NAME'] ??= '/index.php';

const _JEXEC = 1;
define('JPATH_BASE', $root);
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Mirasai\Library\Tool\LayoutSnapshotMath;
use Mirasai\Library\Tool\LayoutSnapshots;
use Mirasai\Library\Tool\LayoutSnapshotStore;
use Mirasai\Library\Tool\YooThemeHelper;
use Mirasai\Plugin\Mirasai\Yootheme\Tool\TemplateReadTool;
use Mirasai\Plugin\Mirasai\Yootheme\Tool\TemplateSnapshotRestoreTool;

$container = Factory::getContainer();
$container->alias('session.web', 'session.web.site')
    ->alias('session', 'session.web.site')
    ->alias('JSession', 'session.web.site')
    ->alias(Joomla\CMS\Session\Session::class, 'session.web.site')
    ->alias(Joomla\Session\Session::class, 'session.web.site')
    ->alias(Joomla\Session\SessionInterface::class, 'session.web.site');
Factory::$application = $container->get(Joomla\CMS\Application\SiteApplication::class);

// Outside the CMS request the namespace map is not loaded, and the YOOtheme plugin declares no namespace.
JLoader::registerNamespace('Mirasai\\Library', JPATH_LIBRARIES . '/mirasai/src');
JLoader::registerNamespace('Mirasai\\Plugin\\Mirasai\\Yootheme', JPATH_PLUGINS . '/mirasai/yootheme/src');

$db = $container->get(DatabaseInterface::class);
$helper = new YooThemeHelper($db);
$store = new LayoutSnapshotStore($db);
$snapshots = new LayoutSnapshots($db, $helper, $store);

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

    echo "[FAIL] {$label}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
    $failed++;
}

/** @return array<string, mixed> */
function page(string $text): array
{
    return ['type' => 'layout', 'version' => '5.0.54', 'children' => [
        ['type' => 'section', 'props' => [], 'children' => [['type' => 'row', 'props' => [], 'children' => [['type' => 'column', 'props' => [], 'children' => [
            ['type' => 'text', 'props' => ['content' => $text]],
            ['type' => 'headline', 'props' => ['content' => 'Snapshot test']],
        ]]]]]],
    ]];
}

function scalar(string $sql): mixed
{
    global $db;

    return $db->setQuery(str_replace('#__', $db->getPrefix(), $sql))->loadResult();
}

/** A copy of an existing row with new values: the site's own columns and defaults, whatever its version. */
function cloneRow(string $table, array $changes): int
{
    global $db;

    $row = $db->setQuery($db->getQuery(true)->select('*')->from($db->quoteName($table))->order('id ASC'), 0, 1)->loadAssoc();

    if (!is_array($row)) {
        throw new RuntimeException("{$table} has no row to copy.");
    }

    unset($row['id']);
    $object = (object) array_replace($row, ['asset_id' => 0, 'checked_out' => null, 'checked_out_time' => null], $changes);
    $db->insertObject($table, $object, 'id');

    return (int) $object->id;
}

function restoreTool(array $arguments): array
{
    return (new TemplateSnapshotRestoreTool())->handle($arguments);
}

if (!$store->isAvailable()) {
    fwrite(STDERR, "The layout snapshot table is missing: install MirasAI 0.18.0 or later first.\n");
    exit(2);
}

$tables = array_map(static fn (string $table): string => str_replace('#__', $db->getPrefix(), $table), ['#__content', '#__modules', '#__extensions', '#__mirasai_layout_snapshots']);
$engines = $db->setQuery(
    'SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('
    . implode(', ', array_map([$db, 'quote'], $tables)) . ')'
)->loadAssocList();

if (count($engines) !== count($tables) || array_filter($engines, static fn (array $row): bool => strcasecmp((string) array_values($row)[1], 'InnoDB') !== 0) !== []) {
    fwrite(STDERR, "Every table this test writes must be InnoDB, so its transaction can be rolled back.\n");
    exit(2);
}

$tricky = '<p class="lead">Price: $10 at C:\\dir</p>' . "\n" . '<a href="x">"quoted"</a>';
$json = json_encode(page($tricky), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$customData = scalar("SELECT custom_data FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'");
$snapshotRows = scalar('SELECT COUNT(*) FROM #__mirasai_layout_snapshots');
$articleId = $rawModule = $commentModule = $otherModule = 0;
$db->transactionStart();

try {
    $articleId = cloneRow('#__content', [
        'title' => 'MirasAI snapshot test', 'alias' => 'mirasai-snapshot-test-' . getmypid(), 'state' => 0,
        'introtext' => '<div>Plain text</div>', 'fulltext' => "<!-- {$json} -->",
    ]);
    $rawModule = cloneRow('#__modules', ['title' => 'MirasAI snapshot test raw', 'module' => 'mod_yootheme_builder', 'published' => 0, 'position' => '', 'content' => $json]);
    $commentModule = cloneRow('#__modules', ['title' => 'MirasAI snapshot test comment', 'module' => 'mod_yootheme_builder', 'published' => 0, 'position' => '', 'content' => "<!-- {$json} -->"]);
    $otherModule = cloneRow('#__modules', ['title' => 'MirasAI snapshot test custom', 'module' => 'mod_custom', 'published' => 0, 'position' => '', 'content' => $json]);

    $templates = $helper->loadTemplates();
    $floatLayout = page('Float');
    $floatLayout['children'][0]['props']['opacity'] = 1.0;
    $templates['mirasaisnaptest'] = ['name' => 'MirasAI snapshot test', 'type' => 'com_content.article', 'query' => [], 'layout' => $floatLayout];
    $templates['mirasaisnapnone'] = ['name' => 'MirasAI snapshot test, no layout', 'type' => 'com_content.article', 'query' => []];
    $helper->writeTemplates($templates);

    echo "=== snapshot fields a restore accepts ===\n";

    check('a template layout of any type is readable, an absent one with a value is not', [
        LayoutSnapshots::validFields('template', 'template', ['layout' => ['exists' => true, 'value' => null]]),
        LayoutSnapshots::validFields('template', 'template', ['layout' => ['exists' => false, 'value' => null]]),
        LayoutSnapshots::validFields('template', 'template', ['layout' => ['exists' => false, 'value' => []]]),
    ], [true, true, false]);
    check('an article needs fulltext and introtext, both present strings', [
        LayoutSnapshots::validFields('article', 'article', ['fulltext' => ['exists' => true, 'value' => 'a'], 'introtext' => ['exists' => true, 'value' => 'b']]),
        LayoutSnapshots::validFields('article', 'article', ['fulltext' => ['exists' => true, 'value' => 'a']]),
        LayoutSnapshots::validFields('article', 'article', ['fulltext' => ['exists' => true, 'value' => 'a'], 'introtext' => ['exists' => true, 'value' => null]]),
    ], [true, false, false]);
    check('a module needs its content as a string, and the kind must be its storage', [
        LayoutSnapshots::validFields('module', 'module', ['content' => ['exists' => true, 'value' => null]]),
        LayoutSnapshots::validFields('module', 'article', ['content' => ['exists' => true, 'value' => 'x']]),
    ], [false, false]);

    $forged = $store->insert('article', (string) $articleId, 'article', 'test', null, null, ['fields' => ['fulltext' => ['exists' => true, 'value' => 'x']]]);
    $introBefore = scalar("SELECT introtext FROM #__content WHERE id = {$articleId}");
    check('an article snapshot without introtext is unreadable', restoreTool(['snapshot_id' => $forged['id'], 'if_match' => 'x', 'confirm_guarded_write' => true])['code'] ?? null, 'snapshot_unreadable');
    check('and introtext is not emptied', scalar("SELECT introtext FROM #__content WHERE id = {$articleId}"), $introBefore);

    echo "\n=== exact values ===\n";

    check('a payload JSON cannot keep exactly is refused', $store->insert('template', 'x', 'template', 'test', null, null, ['fields' => ['layout' => ['exists' => true, 'value' => ['o' => new stdClass()]]]])['code'] ?? null, 'snapshot_failed');
    check('the template writer stores 1.0 as 1, as it always has', preg_match('/"opacity":1[,}]/', (string) scalar("SELECT custom_data FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'")), 1);

    $begun = $snapshots->begin('template', 'mirasaisnaptest', 'test');
    $changed = $helper->loadTemplates();
    $helper->setTemplateLayout($changed['mirasaisnaptest'], page('Changed'));
    $helper->writeTemplates($changed);
    $check = $snapshots->finishWrite($begun, page('Changed'));
    check('a template write is written', $check['written'], true);
    $current = $snapshots->capture('template', 'mirasaisnaptest');
    $done = restoreTool(['snapshot_id' => $begun['snapshot_id'], 'if_match' => LayoutSnapshotMath::restoreEtag('template', $current['fields']), 'confirm_guarded_write' => true]);
    check('its restore is restored, 1 and 1.0 being the same value', [$done['restored'] ?? $done['code'] ?? null, $helper->loadTemplates()['mirasaisnaptest']['layout'] == $floatLayout], [true, true]);

    // -0.0 written straight into the stored JSON, since the writer would already store it as -0.
    $zeroLayout = page('Zero');
    $zeroLayout['children'][0]['props']['margin'] = -0.0;
    $stored = json_decode((string) scalar("SELECT custom_data FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'"), true);
    $stored['templates']['mirasaisnapzero'] = ['name' => 'MirasAI snapshot test, -0.0', 'type' => 'com_content.article', 'query' => [], 'layout' => $zeroLayout];
    $db->setQuery(str_replace('#__', $db->getPrefix(), 'UPDATE #__extensions SET custom_data = '
        . $db->quote(json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION))
        . " WHERE element = 'yootheme' AND folder = 'system'"))->execute();
    check('the stored JSON holds -0.0', str_contains((string) scalar("SELECT custom_data FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'"), '"margin":-0.0'), true);
    $begun = $snapshots->begin('template', 'mirasaisnapzero', 'test');
    $changed = $helper->loadTemplates();
    $helper->setTemplateLayout($changed['mirasaisnapzero'], page('Zero change'));
    $helper->writeTemplates($changed);
    check('a write over it is written', $snapshots->finishWrite($begun, page('Zero change'))['written'], true);
    $current = $snapshots->capture('template', 'mirasaisnapzero');
    $done = restoreTool(['snapshot_id' => $begun['snapshot_id'], 'if_match' => LayoutSnapshotMath::restoreEtag('template', $current['fields']), 'confirm_guarded_write' => true]);
    check('and its restore, which the writer stores as -0, is restored', [$done['restored'] ?? $done['code'] ?? null, $helper->loadTemplates()['mirasaisnapzero']['layout'] == $zeroLayout], [true, true]);

    echo "\n=== read etags ===\n";

    $read = (new TemplateReadTool())->handle(['key' => 'mirasaisnapnone']);
    check('a template without layout keeps the record etag template/read gives', [$snapshots->readEtag('template', 'mirasaisnapnone'), $snapshots->readEtag('template', 'mirasaisnapnone') !== null], [$read['etag'] ?? 'no etag', true]);
    check('a module that is not a Builder module has none', $snapshots->readEtag('module', (string) $otherModule), null);
    $db->setQuery(str_replace('#__', $db->getPrefix(), "UPDATE #__content SET `fulltext` = '<p>No builder</p>' WHERE id = {$articleId}"))->execute();
    check('nor an article without its Builder comment', $snapshots->readEtag('article', (string) $articleId), null);
    $none = $store->insert('template', 'mirasaisnapnone', 'template', 'test', null, null, ['fields' => ['layout' => ['exists' => true, 'value' => page('Back')]]]);
    $noneNow = $snapshots->capture('template', 'mirasaisnapnone');
    $preview = restoreTool(['snapshot_id' => $none['id'], 'if_match' => LayoutSnapshotMath::restoreEtag('template', $noneNow['fields']), 'dry_run' => true]);
    check('the restore preview of a template without layout says so', $preview['target_has_layout'] ?? null, false);

    echo "\n=== what counts as written ===\n";

    $commentBefore = scalar("SELECT content FROM #__modules WHERE id = {$commentModule}");
    $begun = $snapshots->begin('module', (string) $commentModule, 'test');
    $module = $helper->loadModule($commentModule);
    $same = $helper->getModuleLayout($module);
    $helper->setModuleLayout($module, $same);
    $helper->writeModuleLayout($module);
    $check = $snapshots->finishWrite($begun, $same);
    $after = scalar("SELECT content FROM #__modules WHERE id = {$commentModule}");
    check('a comment module re-saved as raw JSON with the same layout is written', [str_starts_with((string) $commentBefore, '<!--'), str_starts_with((string) $after, '{'), $check['written']], [true, true, true]);

    $begun = $snapshots->begin('module', (string) $rawModule, 'test');
    $check = $snapshots->finishWrite($begun, page('Never written'));
    check('a change that did not land is uncertain', [$check['written'], $store->get($begun['snapshot_id'], true)['outcome'] ?? null], [false, 'uncertain']);

    $begun = $snapshots->begin('module', (string) $rawModule, 'test');
    $module = $helper->loadModule($rawModule);
    $helper->setModuleLayout($module, page('Landed'));
    $helper->writeModuleLayout($module);
    $check = $snapshots->finishWrite($begun, page('Landed'), [], false);
    check('a landed layout with the rest of the record not as written is uncertain', [$check['written'], $store->get($begun['snapshot_id'], true)['outcome'] ?? null], [false, 'uncertain']);

    $begun = $snapshots->begin('template', 'mirasaisnaptest', 'test');
    $gone = $helper->loadTemplates();
    $sameLayout = $helper->getTemplateLayout($gone['mirasaisnaptest']);
    unset($gone['mirasaisnaptest']['layout']);
    $helper->writeTemplates($gone);
    check('a template left without its layout is not written, even when the same layout was intended', $snapshots->finishWrite($begun, $sameLayout)['written'], false);

    echo "\n=== failures and retention ===\n";

    for ($i = 0; $i < LayoutSnapshotMath::MAX_PER_TARGET; $i++) {
        $store->insert('module', (string) $rawModule, 'module', 'test', null, null, ['fields' => ['content' => ['exists' => true, 'value' => $json]]]);
    }

    $begun = $snapshots->begin('module', (string) $rawModule, 'test');
    $snapshots->abandon($begun);
    check('abandon() leaves the snapshot uncertain', $store->get($begun['snapshot_id'], true)['outcome'] ?? null, 'uncertain');
    check('and still purges to 20', count($store->listFor('module', (string) $rawModule, 100)), LayoutSnapshotMath::MAX_PER_TARGET);
} catch (Throwable $exception) {
    $failed++;
    echo '[FAIL] exception: ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine() . "\n";
} finally {
    $db->transactionRollback();
    $helper->invalidateBuilderCache();
    check('after the rollback custom_data is as it was, byte for byte', scalar("SELECT custom_data FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'"), $customData);
    check('no fixture is left', [
        (int) scalar('SELECT COUNT(*) FROM #__content WHERE id = ' . (int) $articleId),
        (int) scalar('SELECT COUNT(*) FROM #__modules WHERE id IN (' . (int) $rawModule . ', ' . (int) $commentModule . ', ' . (int) $otherModule . ')'),
    ], [0, 0]);
    check('and the snapshot table holds the rows it held', scalar('SELECT COUNT(*) FROM #__mirasai_layout_snapshots'), $snapshotRows);
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
