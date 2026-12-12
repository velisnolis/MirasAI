<?php
/**
 * Layout snapshots: the pure rules in LayoutSnapshotMath, retention in the store, and on WordPress the whole
 * round trip of an element write, template/snapshot-list and template/snapshot-restore over stubbed options,
 * posts and post meta. The snapshot table is the in-memory fake in fixtures/snapshot-wpdb.php.
 * See docs/layout-snapshots.md.
 *
 * Run from the repo root:
 *   php docker/test-layout-snapshots.php
 */

declare(strict_types=1);

namespace YOOtheme {
    // Stands in for the Builder's `content` context: one line per text element.
    final class Builder
    {
        public function withParams(array $params): self
        {
            return $this;
        }

        public function render(string $json): ?string
        {
            $html = '';
            $walk = static function (array $node) use (&$walk, &$html): void {
                if (($node['type'] ?? '') === 'text') {
                    $html .= '<div>' . ($node['props']['content'] ?? '') . "</div>\n";
                }

                foreach ($node['children'] ?? [] as $child) {
                    $walk($child);
                }
            };
            $walk(json_decode($json, true));

            return $html;
        }
    }

    function app(string $class): object
    {
        return new $class();
    }
}

namespace {
    use Mirasai\WordPress\Tool\LayoutSnapshotMath;
    use Mirasai\WordPress\Tool\LayoutSnapshots;
    use Mirasai\WordPress\Tool\LayoutSnapshotStore;
    use Mirasai\WordPress\Tool\TemplateElementListTool;
    use Mirasai\WordPress\Tool\TemplateElementUpdatePropsTool;
    use Mirasai\WordPress\Tool\TemplateReadTool;
    use Mirasai\WordPress\Tool\TemplateSummaryTool;
    use Mirasai\WordPress\Tool\TemplateSnapshotListTool;
    use Mirasai\WordPress\Tool\TemplateSnapshotRestoreTool;
    use Mirasai\WordPress\Tool\YoothemeWpHelper;

    $GLOBALS['test_options'] = [];
    $GLOBALS['test_posts'] = [];
    $GLOBALS['test_meta'] = [];
    // update_post_meta() calls that WordPress accepts but does not save, as a filter could.
    $GLOBALS['test_meta_dropped'] = false;
    // update_post_meta() calls that throw, as a failing database layer could.
    $GLOBALS['test_meta_throw'] = false;
    // update_option() calls that WordPress accepts but does not save, as a filter could.
    $GLOBALS['test_option_dropped'] = false;
    // An array turns on a per-request option cache, as WordPress keeps one: null reads $GLOBALS['test_options'] each time.
    $GLOBALS['test_option_cache'] = null;
    $GLOBALS['test_transients'] = [];

    function get_transient(string $name): mixed
    {
        return $GLOBALS['test_transients'][$name] ?? false;
    }

    function set_transient(string $name, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['test_transients'][$name] = $value;

        return true;
    }

    function delete_transient(string $name): bool
    {
        unset($GLOBALS['test_transients'][$name]);

        return true;
    }

    /** Stands in for WordPress: creates the fake snapshot table. */
    function dbDelta(string $sql): array
    {
        $GLOBALS['wpdb']->installed = true;

        return [];
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        if (is_array($GLOBALS['test_option_cache']) && array_key_exists($name, $GLOBALS['test_option_cache'])) {
            return $GLOBALS['test_option_cache'][$name];
        }

        $value = array_key_exists($name, $GLOBALS['test_options']) ? $GLOBALS['test_options'][$name] : $default;

        if (is_array($GLOBALS['test_option_cache'])) {
            $GLOBALS['test_option_cache'][$name] = $value;
        }

        return $value;
    }

    function update_option(string $name, mixed $value, mixed $autoload = null): bool
    {
        if (($GLOBALS['test_options'][$name] ?? null) === $value) {
            return false;
        }

        if ($GLOBALS['test_option_dropped']) {
            return true;
        }

        $GLOBALS['test_options'][$name] = $value;

        if (is_array($GLOBALS['test_option_cache'])) {
            $GLOBALS['test_option_cache'][$name] = $value;
        }

        return true;
    }

    function get_post(int $postId): ?object
    {
        return $GLOBALS['test_posts'][$postId] ?? null;
    }

    function get_the_title(int $postId): string
    {
        return (string) ($GLOBALS['test_posts'][$postId]->post_title ?? '');
    }

    function metadata_exists(string $type, int $postId, string $key): bool
    {
        return array_key_exists($key, $GLOBALS['test_meta'][$postId] ?? []);
    }

    function get_post_meta(int $postId, string $key, bool $single = false): mixed
    {
        $value = $GLOBALS['test_meta'][$postId][$key] ?? null;

        return $single ? ($value ?? '') : ($value === null ? [] : [$value]);
    }

    function update_post_meta(int $postId, string $key, mixed $value): bool
    {
        if ($GLOBALS['test_meta_throw']) {
            throw new RuntimeException('Database gone');
        }

        if ($GLOBALS['test_meta_dropped']) {
            return true;
        }

        // WordPress expects slashed input and removes one escaping layer.
        $GLOBALS['test_meta'][$postId][$key] = stripslashes_deep($value);

        return true;
    }

    function delete_post_meta(int $postId, string $key): bool
    {
        unset($GLOBALS['test_meta'][$postId][$key]);

        return true;
    }

    function stripslashes_deep(mixed $value): mixed
    {
        return is_array($value) ? array_map('stripslashes_deep', $value) : (is_string($value) ? stripslashes($value) : $value);
    }

    function wp_update_post(array $postarr, bool $wpError = false): int
    {
        $postId = (int) ($postarr['ID'] ?? 0);
        $GLOBALS['test_posts'][$postId]->post_content = stripslashes((string) $postarr['post_content']);

        return $postId;
    }

    function maybe_unserialize(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $data = @unserialize($value);

        return $data !== false || $value === 'b:0;' ? $data : $value;
    }

    function wp_slash(mixed $value): mixed
    {
        return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
    }

    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags);
    }

    function wp_strip_all_tags(string $text): string
    {
        return strip_tags($text);
    }

    function is_wp_error(mixed $value): bool
    {
        return false;
    }

    // Calls that reach the shared store of a persistent cache, which a restore must not make.
    $GLOBALS['test_shared_cache_calls'] = [];

    function wp_cache_delete(string $key, string $group = ''): bool
    {
        $GLOBALS['test_shared_cache_calls'][] = "delete {$group}:{$key}";

        return true;
    }

    function wp_cache_flush(): bool
    {
        $GLOBALS['test_shared_cache_calls'][] = 'flush';

        return true;
    }

    function get_current_user_id(): int
    {
        return 3;
    }

    $root = dirname(__DIR__);
    $wp = $root . '/packages/mirasai-wp/src/Tool';

    foreach ([
        'ToolInterface', 'AbstractTool', 'ToolArgumentValidator', 'YoothemeWpHelper', 'YoothemeElementNavigator',
        'YoothemePropsValidator', 'YoothemeElementSchemaSource', 'YoothemeElementPlacement', 'YoothemeRowLayout', 'SourceListPaths', 'TemplateElementSourceSupportTrait',
        'YoothemeLayoutProcessor', 'TemplateReadTool', 'TemplateElementListTool', 'TemplateSummaryTool', 'LayoutSnapshotMath', 'LayoutSnapshotStore', 'LayoutSnapshots', 'LayoutDiff',
        'AbstractTemplateElementWriteTool', 'TemplateElementUpdatePropsTool', 'TemplateElementReadTool',
        'TemplateElementDeleteTool', 'TemplateElementTransferTool', 'TemplateSnapshotListTool', 'TemplateSnapshotRestoreTool',
    ] as $file) {
        require_once "{$wp}/{$file}.php";
    }

    require_once __DIR__ . '/fixtures/snapshot-wpdb.php';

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

    /** A fresh snapshot table, and the store's per-request caches forgotten. */
    function freshTable(): SnapshotFakeWpdb
    {
        $GLOBALS['wpdb'] = new SnapshotFakeWpdb();

        (new ReflectionProperty(LayoutSnapshotStore::class, 'available'))->setValue(null, []);
        (new ReflectionProperty(LayoutSnapshotStore::class, 'payloadLimit'))->setValue(null, null);

        return $GLOBALS['wpdb'];
    }

    /** @return array<string, mixed> */
    function page(string $text): array
    {
        return [
            'type' => 'layout',
            'children' => [
                ['type' => 'section', 'props' => [], 'children' => [
                    ['type' => 'row', 'props' => [], 'children' => [
                        ['type' => 'column', 'props' => [], 'children' => [
                            ['type' => 'text', 'props' => ['content' => $text]],
                            ['type' => 'headline', 'props' => ['content' => 'Title']],
                        ]],
                    ]],
                ]],
            ],
            'version' => '5.0.54',
        ];
    }

    const TEXT = 'root>section[0]>row[0]>column[0]>text[0]';

    // A layout with what breaks a careless write: an escaped quote and a \n inside HTML, a backslash, a price.
    $tricky = '<p class=\"lead\">Price: $10 at C:\\dir</p>\n<a href="x">"quoted"</a>';

    /** @param array<string, mixed> $target */
    function updateText(array $target, string $etag, string $text): array
    {
        return (new TemplateElementUpdatePropsTool())->handle($target + [
            'if_match' => $etag,
            'path' => TEXT,
            'props' => ['content' => $text],
            'confirm_guarded_write' => true,
        ]);
    }

    function snapshotsFor(array $target): array
    {
        return (new TemplateSnapshotListTool())->handle($target)['snapshots'] ?? [];
    }

    function restore(int $id, string $ifMatch, bool $dryRun): array
    {
        return (new TemplateSnapshotRestoreTool())->handle(['snapshot_id' => $id, 'if_match' => $ifMatch] + ($dryRun ? ['dry_run' => true] : ['confirm_guarded_write' => true]));
    }

    echo "=== LayoutSnapshotMath ===\n";

    check('canonical sorts object keys at every depth', LayoutSnapshotMath::canonical(['b' => 1, 'a' => ['d' => 1, 'c' => 2]]), '{"a":{"c":2,"d":1},"b":1}');
    check('canonical keeps list order', LayoutSnapshotMath::canonical([3, 1, 2]), '[3,1,2]');
    check('canonical gives 1.0 and 1, or -0.0 and 0, the same text, as the JSON writers store them', [
        LayoutSnapshotMath::canonical([1.0]) === LayoutSnapshotMath::canonical([1]),
        LayoutSnapshotMath::canonical([-0.0]) === LayoutSnapshotMath::canonical([0]),
    ], [true, true]);
    check('a layout kept with its types keeps them apart, and its key order', [
        LayoutSnapshotMath::layoutKey([1.0], true) === LayoutSnapshotMath::layoutKey([1], true),
        LayoutSnapshotMath::layoutKey([-0.0], true) === LayoutSnapshotMath::layoutKey([0], true),
        LayoutSnapshotMath::layoutKey(['a' => 1, 'b' => 2], true) === LayoutSnapshotMath::layoutKey(['b' => 2, 'a' => 1], true),
        LayoutSnapshotMath::layoutKey([1.0], false) === LayoutSnapshotMath::layoutKey([1], false),
    ], [false, false, false, true]);
    check('raw fields of a serialized kind compare as serialized, others through JSON', [
        LayoutSnapshotMath::sameFields(['content' => ['exists' => true, 'value' => -0.0]], ['content' => ['exists' => true, 'value' => 0]], 'widget'),
        LayoutSnapshotMath::sameFields(['yootheme_page' => ['exists' => true, 'value' => ['a' => 1, 'b' => 2]]], ['yootheme_page' => ['exists' => true, 'value' => ['b' => 2, 'a' => 1]]], 'post_meta'),
        LayoutSnapshotMath::sameFields(['yootheme_page' => ['value' => 'x', 'exists' => true]], ['yootheme_page' => ['exists' => true, 'value' => 'x']], 'post_meta'),
        LayoutSnapshotMath::sameFields(['layout' => ['exists' => true, 'value' => ['a' => 1.0, 'b' => 2]]], ['layout' => ['exists' => true, 'value' => ['b' => 2, 'a' => 1]]], 'template'),
    ], [false, false, true, true]);
    check('but -0.0 and 0.0 compare equal there, as WordPress sees them when it skips a write', [
        LayoutSnapshotMath::sameFields(['content' => ['exists' => true, 'value' => -0.0]], ['content' => ['exists' => true, 'value' => 0.0]], 'widget'),
        LayoutSnapshotMath::layoutKey(['m' => [-0.0]], true) === LayoutSnapshotMath::layoutKey(['m' => [0.0]], true),
    ], [true, true]);
    check('an object with list keys out of order is not the list', [
        LayoutSnapshotMath::canonical(['p' => [1 => 'B', 0 => 'A']]) === LayoutSnapshotMath::canonical(['p' => ['A', 'B']]),
        LayoutSnapshotMath::restoreEtag('template', ['layout' => ['exists' => true, 'value' => ['p' => [1 => 'B', 0 => 'A']]]])
            === LayoutSnapshotMath::restoreEtag('template', ['layout' => ['exists' => true, 'value' => ['p' => ['A', 'B']]]]),
        LayoutSnapshotMath::sameFields(['layout' => ['exists' => true, 'value' => [1 => 'B', 0 => 'A']]], ['layout' => ['exists' => true, 'value' => ['A', 'B']]]),
    ], [false, false, false]);
    check('only post meta held as an array keeps its types', [
        LayoutSnapshotMath::keepsTypes('post_meta', ['yootheme_page' => ['exists' => true, 'value' => []]]),
        LayoutSnapshotMath::keepsTypes('post_meta', ['yootheme_page' => ['exists' => true, 'value' => '{}']]),
        LayoutSnapshotMath::keepsTypes('template', ['layout' => ['exists' => true, 'value' => []]]),
    ], [true, false, false]);
    check(
        'restore_etag does not depend on key order',
        LayoutSnapshotMath::restoreEtag('widget', ['content' => ['value' => 'x', 'exists' => true]]),
        LayoutSnapshotMath::restoreEtag('widget', ['content' => ['exists' => true, 'value' => 'x']]),
    );
    check(
        'restore_etag tells an absent field from an empty one',
        LayoutSnapshotMath::restoreEtag('widget', ['content' => ['exists' => false, 'value' => null]]) === LayoutSnapshotMath::restoreEtag('widget', ['content' => ['exists' => true, 'value' => '']]),
        false,
    );
    check('restore_etag depends on the kind', LayoutSnapshotMath::restoreEtag('a', []) === LayoutSnapshotMath::restoreEtag('b', []), false);
    check('a written snapshot with the current etag matches', LayoutSnapshotMath::matchesCurrentState('written', 'e', 'e'), true);
    check('an uncertain snapshot never matches', LayoutSnapshotMath::matchesCurrentState('uncertain', 'e', 'e'), false);
    check('no etag on either side never matches', [LayoutSnapshotMath::matchesCurrentState('written', null, null), LayoutSnapshotMath::matchesCurrentState('written', 'e', null)], [false, false]);
    check('expiry after 30 days', [LayoutSnapshotMath::isExpired(1000, 1000 + 30 * 86400), LayoutSnapshotMath::isExpired(1000, 1001 + 30 * 86400)], [false, true]);
    check('payload limit without a packet size', LayoutSnapshotMath::payloadLimit(0), LayoutSnapshotMath::MAX_BYTES);
    check('payload limit under a small packet', LayoutSnapshotMath::payloadLimit(1048576), 1048576 - LayoutSnapshotMath::PACKET_MARGIN);
    check('target ids are printable ASCII up to 100', [LayoutSnapshotMath::validTargetId('abc-1'), LayoutSnapshotMath::validTargetId(''), LayoutSnapshotMath::validTargetId('a b'), LayoutSnapshotMath::validTargetId('é'), LayoutSnapshotMath::validTargetId(str_repeat('a', 101))], [true, false, false, false, false]);
    check('elements by type, without the layout root', LayoutSnapshotMath::countByType(page('x')), ['column' => 1, 'headline' => 1, 'row' => 1, 'section' => 1, 'text' => 1]);
    check('the rest fingerprint ignores the layout', LayoutSnapshotMath::restFingerprint(['name' => 'A', 'layout' => [1]], 'layout'), LayoutSnapshotMath::restFingerprint(['layout' => [2], 'name' => 'A'], 'layout'));

    $strip = static fn (string $file): string => (string) preg_replace(['/^namespace .*$/m', '/^ \* Mirrored in .*$/m'], '', (string) file_get_contents($file));
    check(
        'both hosts run the same snapshot rules',
        $strip("{$wp}/LayoutSnapshotMath.php") === $strip($root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/LayoutSnapshotMath.php'),
        true,
    );

    echo "\n=== store: retention ===\n";

    $db = freshTable();
    $store = new LayoutSnapshotStore();

    for ($i = 0; $i < 22; $i++) {
        $store->insert('template', 'a', 'template', 't', null, null, ['fields' => ['layout' => ['exists' => true, 'value' => $i]]]);
    }

    $store->insert('template', 'b', 'template', 't', null, null, ['fields' => []]);
    $store->purge('template', 'a');
    $ids = array_column($store->listFor('template', 'a', 100), 'id');
    check('a target keeps its newest 20 snapshots', [count($ids), max($ids), min($ids)], [20, 22, 3]);
    check('another target is left alone', count($store->listFor('template', 'b', 100)), 1);
    $db->age(22, 31 * 86400);
    check('an expired snapshot is not listed', in_array(22, array_column($store->listFor('template', 'a', 100), 'id'), true), false);
    check('nor returned by get()', [$store->get(22), $store->get(22, true)['id'] ?? null], [null, 22]);
    $store->purge();
    check('and the age purge deletes it', $store->get(22, true), null);
    $store->insert('post', '7', 'post_meta', 't', null, null, ['fields' => ['yootheme_page' => ['exists' => true, 'value' => 'x']]]);
    $listed = $store->listFor(null, null, 100);
    check('the listing reads the first payload field without the payload', [$listed[0]['first_field'], array_key_exists('payload', $listed[0])], ['yootheme_page', false]);
    check('and gives null when there is none', array_column($store->listFor('template', 'b', 1), 'first_field'), [null]);

    $db = freshTable();
    $db->installed = false;
    $missing = $store->insert('template', 'a', 'template', 't', null, null, []);
    check('no table: snapshot_failed with a fix', [$missing['code'] ?? null, isset($missing['fix'])], ['snapshot_failed', true]);

    $db = freshTable();
    $db->maxAllowedPacket = LayoutSnapshotMath::PACKET_MARGIN + 100;
    check('a payload over max_allowed_packet is snapshot_too_large', $store->insert('template', 'a', 'template', 't', null, null, ['fields' => str_repeat('x', 200)])['code'] ?? null, 'snapshot_too_large');

    $db = freshTable();
    $db->failInsert = true;
    check('a refused insert is snapshot_failed', $store->insert('template', 'a', 'template', 't', null, null, [])['code'] ?? null, 'snapshot_failed');

    echo "\n=== template: write, list, restore ===\n";

    $db = freshTable();
    $GLOBALS['test_options']['yootheme'] = json_encode(['templates' => [
        'tpl1' => ['name' => 'Single', 'type' => 'single-post', 'layout' => page($tricky)],
    ]]);
    $helper = new YoothemeWpHelper();
    $read = $helper->resolveTarget(['key' => 'tpl1']);

    $preview = (new TemplateElementUpdatePropsTool())->handle(['key' => 'tpl1', 'if_match' => $read['etag'], 'path' => TEXT, 'props' => ['content' => 'New'], 'dry_run' => true]);
    check('a dry run saves no snapshot', [$db->rows, isset($preview['snapshot_id'])], [[], false]);

    $write = updateText(['key' => 'tpl1'], $read['etag'], 'New');
    $again = updateText(['key' => 'tpl1'], $read['etag'], 'New');
    check('only the exact previous write is acknowledged', [$again['already_applied'] ?? false, $again['snapshot_id'] ?? null, count($db->rows)], [true, 1, 1]);
    check('different arguments conflict', updateText(['key' => 'tpl1'], $read['etag'], 'Changed')['code'] ?? null, 'stale_etag');
    check('an element write answers its snapshot_id', $write['snapshot_id'] ?? null, 1);
    check('the snapshot holds the layout from before', json_decode($db->rows[1]['payload'], true)['fields']['layout']['value'] ?? null, page($tricky));
    check('the snapshot is written, with the etags around the write', [$db->rows[1]['outcome'], $db->rows[1]['etag_before'], $db->rows[1]['etag_after']], ['written', $read['etag'], $write['new_etag']]);
    check('and who made it', [$db->rows[1]['tool'], $db->rows[1]['user_id']], ['template/element-update-props', '3']);

    $list = snapshotsFor(['key' => 'tpl1']);
    check('snapshot-list shows it as the current state', [$list[0]['snapshot_id'] ?? null, $list[0]['matches_current_state'] ?? null], [1, true]);

    $dry = restore(1, (string) $list[0]['restore_etag'], true);
    check('the restore preview is a dry run', [$dry['dry_run'] ?? null, isset($dry['error'])], [true, false]);
    check('it says the restore would change the target', $dry['would_change'] ?? null, true);
    check('the current state is in the history', $dry['current_state_in_history'] ?? null, true);
    check('no later snapshots', $dry['later_snapshots'] ?? null, []);
    check('the record did not change, so the restore is complete', $dry['partial_restore'] ?? null, false);
    check('the dry run writes nothing', count($db->rows), 1);

    $done = restore(1, (string) $list[0]['restore_etag'], false);
    $after = $helper->resolveTarget(['key' => 'tpl1']);
    check('the restore puts the layout back', $after['layout'] ?? null, page($tricky));
    check('it answers the new etag and its own snapshot', [$done['new_etag'] ?? null, $done['snapshot_id'] ?? null], [$after['etag'], 2]);
    check('new_etag is the etag from before the first write', $done['new_etag'] ?? null, $read['etag']);

    $list = snapshotsFor(['key' => 'tpl1']);
    check('the restore snapshot is now the current state', array_column($list, 'matches_current_state', 'snapshot_id'), [2 => true, 1 => false]);
    check('a restore can be restored', restore(2, (string) $list[0]['restore_etag'], false)['new_etag'] ?? null, $write['new_etag']);

    $oldEtag = (string) snapshotsFor(['key' => 'tpl1'])[0]['restore_etag'];
    $read = $helper->resolveTarget(['key' => 'tpl1']);
    updateText(['key' => 'tpl1'], $read['etag'], 'Later');
    $stale = restore(1, $oldEtag, true);
    check('a restore_etag from before a later write is stale', $stale['code'] ?? null, 'stale_etag');
    $dry = restore(1, (string) $stale['expected_etag'], true);
    check('the expected_etag works', isset($dry['error']), false);
    check('the later snapshots are listed oldest first', array_column($dry['later_snapshots'] ?? [], 'snapshot_id'), [2, 3, 4]);

    $state = json_decode($GLOBALS['test_options']['yootheme'], true);
    $state['templates']['tpl1']['name'] = 'Renamed';
    $GLOBALS['test_options']['yootheme'] = json_encode($state);
    $dry = restore(1, (string) snapshotsFor(['key' => 'tpl1'])[0]['restore_etag'], true);
    check('a renamed template is a partial restore', $dry['partial_restore'] ?? null, true);
    check('the Builder change is not in the history', $dry['current_state_in_history'] ?? null, false);
    check('both warnings are given', count($dry['warnings'] ?? []), 2);

    // Another request saves the template while the restore reads its history; this request has the option cached.
    $etag = (string) snapshotsFor(['key' => 'tpl1'])[0]['restore_etag'];
    $rows = count($db->rows);
    $GLOBALS['test_option_cache'] = [];
    $db->beforeResults = static function (): void {
        $state = json_decode($GLOBALS['test_options']['yootheme'], true);
        $state['templates']['tpl1']['layout'] = page('Concurrent');
        $GLOBALS['test_options']['yootheme'] = json_encode($state);
    };
    $GLOBALS['test_shared_cache_calls'] = [];
    $raced = restore(1, $etag, false);
    $sharedCalls = $GLOBALS['test_shared_cache_calls'];
    $GLOBALS['test_option_cache'] = null;
    check('an edit made while the restore reads its history is stale_etag, though this request has the option cached', $raced['code'] ?? null, 'stale_etag');
    check('and the edit is not overwritten', $helper->resolveTarget(['key' => 'tpl1'])['layout'] ?? null, page('Concurrent'));
    check('and no snapshot row is added', count($db->rows), $rows);
    check('and no object cache is cleared or flushed for it', $sharedCalls, []);

    // Another request saved the template after this one read the option and before the restore took its
    // fingerprint: the database and the fingerprint agree, and only this request's cached copy is old.
    $etag = (string) snapshotsFor(['key' => 'tpl1'])[0]['restore_etag'];
    $rows = count($db->rows);
    $GLOBALS['test_option_cache'] = [];
    get_option('yootheme');
    $state = json_decode($GLOBALS['test_options']['yootheme'], true);
    $state['templates']['tpl1']['name'] = 'Saved meanwhile';
    $state['templates']['tpl1']['layout'] = page('Saved meanwhile');
    $GLOBALS['test_options']['yootheme'] = json_encode($state);
    $raced = restore(1, $etag, false);
    $GLOBALS['test_option_cache'] = null;
    check('a save made before the fingerprint, with this request holding the old option, is stale_etag', $raced['code'] ?? null, 'stale_etag');
    check('and that save is kept', [$helper->resolveTarget(['key' => 'tpl1'])['layout'] ?? null, json_decode($GLOBALS['test_options']['yootheme'], true)['templates']['tpl1']['name'] ?? null], [page('Saved meanwhile'), 'Saved meanwhile']);
    check('and no snapshot row is added for it', count($db->rows), $rows);

    $db->age(1, 31 * 86400);
    check('an expired snapshot is refused', restore(1, 'x', true)['code'] ?? null, 'snapshot_expired');
    check('an unknown snapshot is refused', restore(999, 'x', true)['code'] ?? null, 'snapshot_not_found');
    check('the confirm needs confirm_guarded_write', (new TemplateSnapshotRestoreTool())->handle(['snapshot_id' => 2, 'if_match' => 'x'])['code'] ?? null, 'guarded_write_confirmation_required');

    echo "\n=== template/read since ===\n";

    $db = freshTable();
    $GLOBALS['test_options']['yootheme'] = json_encode(['templates' => [
        'tpl2' => ['name' => 'Two', 'type' => 'single-post', 'layout' => page('One')],
    ]]);
    $readSince = static fn (array $arguments): array => (new TemplateReadTool())->handle(['key' => 'tpl2'] + $arguments);
    $etag0 = (string) $helper->resolveTarget(['key' => 'tpl2'])['etag'];
    $etag1 = (string) (updateText(['key' => 'tpl2'], $etag0, 'Two')['new_etag'] ?? '');

    $diff = $readSince(['since' => $etag0]);
    check('since the etag before a write: the change, not the layout', [$diff['since']['found'] ?? null, $diff['since']['unchanged'] ?? null, array_key_exists('layout', $diff), $diff['etag'] ?? null], [true, false, false, $etag1]);
    check('the change is the prop the write set, from and to', $diff['changes'] ?? null, [
        ['op' => 'update', 'path' => TEXT, 'type' => 'text', 'props' => ['content' => ['from' => 'One', 'to' => 'Two']]],
    ]);
    check('it names the snapshot and says the rest of the record did not change', [$diff['since']['snapshot_id'] ?? null, $diff['since']['rest_changed'] ?? null], [1, false]);
    check('since the current etag: unchanged', [$readSince(['since' => $etag1])['since']['unchanged'] ?? null, $readSince(['since' => $etag1])['changes'] ?? null], [true, []]);

    // A save outside MirasAI, as the Builder makes: no snapshot holds the etag the write left.
    $options = json_decode($GLOBALS['test_options']['yootheme'], true);
    $options['templates']['tpl2']['layout'] = page('Builder');
    $GLOBALS['test_options']['yootheme'] = json_encode($options);
    $lost = $readSince(['since' => $etag1]);
    check('since the etag a write left, after a save elsewhere: the full read, found false', [$lost['since']['found'] ?? null, ($lost['layout'] ?? null) === page('Builder')], [false, true]);
    check('the mode still applies to that full read', isset($readSince(['since' => $etag1, 'mode' => 'outline'])['tree']), true);
    check('since the etag before the write still diffs against now', $readSince(['since' => $etag0])['changes'][0]['props']['content'] ?? null, ['from' => 'One', 'to' => 'Builder']);

    $options['templates']['tpl2']['name'] = 'Renamed';
    $GLOBALS['test_options']['yootheme'] = json_encode($options);
    check('a renamed template says rest_changed', $readSince(['since' => $etag0])['since']['rest_changed'] ?? null, true);
    check('an empty since is refused', $readSince(['since' => ' '])['code'] ?? null, 'invalid_since');
    check('element-list does not take since', array_key_exists('since', (new TemplateElementListTool())->getInputSchema()['properties']), false);
    check('summary does not take since', array_key_exists('since', (new TemplateSummaryTool())->getInputSchema()['properties']), false);
    check('template/read does', array_key_exists('since', (new TemplateReadTool())->getInputSchema()['properties']), true);

    $db = freshTable();
    $db->installed = false;
    check('without the snapshot table since is not found, and the read still works', [$readSince(['since' => $etag0])['since']['found'] ?? null, isset($readSince(['since' => $etag0])['layout'])], [false, true]);

    echo "\n=== a stale restore keeps the snapshot it restores ===\n";

    $db = freshTable();
    $GLOBALS['test_options']['yootheme'] = json_encode(['templates' => [
        'tpl9' => ['name' => 'Full', 'type' => 'single-post', 'layout' => page('v0')],
    ]]);

    for ($i = 1; $i <= LayoutSnapshotMath::MAX_PER_TARGET; $i++) {
        updateText(['key' => 'tpl9'], (string) $helper->resolveTarget(['key' => 'tpl9'])['etag'], "v{$i}");
    }

    $etags = array_column(snapshotsFor(['key' => 'tpl9', 'limit' => 100]), 'restore_etag', 'snapshot_id');
    $oldest = min(array_keys($etags));
    $db->beforeResults = static function (): void {
        $state = json_decode($GLOBALS['test_options']['yootheme'], true);
        $state['templates']['tpl9']['layout'] = page('Concurrent');
        $GLOBALS['test_options']['yootheme'] = json_encode($state);
    };
    $raced = restore($oldest, (string) $etags[$oldest], false);
    check('with 20 snapshots, restoring the oldest during an edit is stale_etag', [count($etags), $raced['code'] ?? null], [20, 'stale_etag']);
    $retry = restore($oldest, (string) array_column(snapshotsFor(['key' => 'tpl9', 'limit' => 100]), 'restore_etag', 'snapshot_id')[$oldest], false);
    check('and a retry with a fresh restore_etag still finds that snapshot and restores it', [$retry['code'] ?? null, $retry['restored'] ?? null], [null, true]);
    check('the layout is the oldest one', $helper->resolveTarget(['key' => 'tpl9'])['layout'] ?? null, page('v0'));

    echo "\n=== a page with its layout in meta and an empty post_content ===\n";

    $db = freshTable();
    $GLOBALS['test_posts'][31] = (object) ['ID' => 31, 'post_title' => 'Meta only', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => ''];
    $GLOBALS['test_meta'][31] = ['yootheme_page' => json_encode(page('Meta only'))];
    $write = updateText(['post_id' => 31], (string) $helper->resolveTarget(['post_id' => 31])['etag'], 'Changed');
    $done = restore($write['snapshot_id'], (string) snapshotsFor(['post_id' => 31])[0]['restore_etag'], false);
    check('a page with an empty post_content restores', [$done['code'] ?? null, $done['restored'] ?? null], [null, true]);

    echo "\n=== post meta: byte for byte ===\n";

    $db = freshTable();
    $raw = json_encode(page($tricky), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $GLOBALS['test_posts'][7] = (object) ['ID' => 7, 'post_title' => 'Page', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'Plain text'];
    $GLOBALS['test_meta'][7] = ['yootheme_page' => $raw];
    $read = $helper->resolveTarget(['post_id' => 7]);
    $write = updateText(['post_id' => 7], $read['etag'], 'Meta change');
    check('the write goes to the meta', str_contains($GLOBALS['test_meta'][7]['yootheme_page'], 'Meta change'), true);
    check('the meta written still decodes, so it stays the active storage', (new LayoutSnapshots())->activePostStorage(7), 'yootheme_page');

    $list = snapshotsFor(['post_id' => 7]);
    check('the listing names the meta key', [$list[0]['kind'] ?? null, $list[0]['post_storage'] ?? null], ['post_meta', 'yootheme_page']);
    $done = restore($write['snapshot_id'], (string) $list[0]['restore_etag'], false);
    check('the restored meta is the original bytes', $GLOBALS['test_meta'][7]['yootheme_page'] === $raw, true);
    check('the restore reports it', $done['restored'] ?? null, true);
    check('the restore names the state it replaced, for the action log', $done['old_etag'] ?? null, $write['new_etag']);

    // A storage YOOtheme reads first gets a layout after the snapshot.
    $GLOBALS['test_meta'][7]['_yootheme_page'] = json_encode(page('Elsewhere'));
    check('a higher-priority storage with a layout is storage_changed', restore($write['snapshot_id'], (string) snapshotsFor(['post_id' => 7])[1]['restore_etag'], true)['code'] ?? null, 'storage_changed');
    unset($GLOBALS['test_meta'][7]['_yootheme_page']);
    $GLOBALS['test_meta'][7]['yootheme_builder'] = json_encode(page('Lower'));
    $listed = array_column(snapshotsFor(['post_id' => 7]), 'restore_etag', 'snapshot_id');
    check('a lower-priority one is not', isset(restore($write['snapshot_id'], (string) $listed[$write['snapshot_id']], true)['error']), false);
    unset($GLOBALS['test_meta'][7]['yootheme_builder']);

    $read = $helper->resolveTarget(['post_id' => 7]);
    $GLOBALS['test_meta_dropped'] = true;
    $lost = updateText(['post_id' => 7], $read['etag'], 'Never saved');
    $GLOBALS['test_meta_dropped'] = false;
    check('a meta write WordPress did not save is write_not_persisted', [$lost['code'] ?? null, is_int($lost['snapshot_id'] ?? null)], ['write_not_persisted', true]);
    check('and its snapshot is uncertain', $db->rows[$lost['snapshot_id']]['outcome'] ?? null, 'uncertain');

    echo "\n=== post_content comment ===\n";

    $db = freshTable();
    $GLOBALS['test_meta'][8] = [];
    $content = "<div>Stale text</div>\n<!--more-->\n<!-- " . json_encode(page($tricky), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' -->';
    $GLOBALS['test_posts'][8] = (object) ['ID' => 8, 'post_title' => 'Comment', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $content];
    $read = $helper->resolveTarget(['post_id' => 8]);
    $write = updateText(['post_id' => 8], $read['etag'], 'Comment change');
    check('the comment write regenerates the plain text', str_contains($GLOBALS['test_posts'][8]->post_content, 'Stale text'), false);
    restore($write['snapshot_id'], (string) snapshotsFor(['post_id' => 8])[0]['restore_etag'], false);
    check('the restore puts post_content back byte for byte, plain text included', $GLOBALS['test_posts'][8]->post_content === $content, true);

    echo "\n=== widget ===\n";

    $db = freshTable();
    $widgetContent = json_encode(page($tricky), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $GLOBALS['test_options']['widget_builderwidget'] = ['builderwidget-2' => ['title' => 'Footer', 'content' => $widgetContent], '_multiwidget' => 1];
    $read = $helper->resolveTarget(['widget_id' => 'builderwidget-2']);
    $write = updateText(['widget_id' => 'builderwidget-2'], $read['etag'], 'Widget change');
    restore($write['snapshot_id'], (string) snapshotsFor(['widget_id' => 'builderwidget-2'])[0]['restore_etag'], false);
    check('the widget content comes back byte for byte', $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] === $widgetContent, true);

    $snapshots = new LayoutSnapshots();
    $snapshots->writeFields('widget', 'builderwidget-2', 'widget', ['content' => ['exists' => false, 'value' => null]]);
    check('an absent field is removed again', array_key_exists('content', $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']), false);
    $snapshots->writeFields('widget', 'builderwidget-2', 'widget', ['content' => ['exists' => true, 'value' => '{broken']]);
    check('a broken value is written back as it was', $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'], '{broken');

    // The widget option is serialized: a content of -0.0 is not 0 there, and an empty object is not an empty list.
    $zero = (new LayoutSnapshotStore())->insert('widget', 'builderwidget-2', 'widget', 't', null, null, ['fields' => ['content' => ['exists' => true, 'value' => -0.0]]]);
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = 0;
    $zeroEtag = (string) snapshotsFor(['widget_id' => 'builderwidget-2'])[0]['restore_etag'];
    check('putting a widget content of -0.0 back over 0 would change it', restore($zero['id'], $zeroEtag, true)['would_change'] ?? null, true);
    $GLOBALS['test_option_dropped'] = true;
    $kept = restore($zero['id'], $zeroEtag, false);
    $GLOBALS['test_option_dropped'] = false;
    check('so a restore the option did not take is not restored', [$kept['restored'] ?? null, $kept['code'] ?? null], [null, 'write_not_persisted']);
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = 0.0;
    $zeroEtag = (string) snapshotsFor(['widget_id' => 'builderwidget-2'])[0]['restore_etag'];
    check('over 0.0, which update_option() takes as the same value, it would not change it', restore($zero['id'], $zeroEtag, true)['would_change'] ?? null, false);
    $same = restore($zero['id'], $zeroEtag, false);
    check('and the restore WordPress skips is restored', [$same['restored'] ?? null, $same['code'] ?? null], [true, null]);
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2'] = ['title' => 'Footer', 'extra' => (object) [], 'content' => $widgetContent];
    $write = updateText(['widget_id' => 'builderwidget-2'], $helper->resolveTarget(['widget_id' => 'builderwidget-2'])['etag'], 'Object field');
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['extra'] = [];
    $dry = restore($write['snapshot_id'], (string) snapshotsFor(['widget_id' => 'builderwidget-2'])[0]['restore_etag'], true);
    check('a widget field that turned from an empty object into an empty list is a partial restore', $dry['partial_restore'] ?? null, true);

    echo "\n=== targets and snapshots a restore must not trust ===\n";

    // update_post_meta() on a revision writes the parent post's meta.
    $db = freshTable();
    $revisionMeta = json_encode(page('Revision'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $GLOBALS['test_posts'][20] = (object) ['ID' => 20, 'post_title' => 'Revision', 'post_type' => 'revision', 'post_parent' => 7, 'post_status' => 'inherit', 'post_content' => ''];
    $GLOBALS['test_meta'][20] = ['yootheme_page' => $revisionMeta];
    $read = $helper->resolveTarget(['post_id' => 20]);
    $refused = updateText(['post_id' => 20], (string) ($read['etag'] ?? ''), 'Through the revision');
    check('a write to a revision is refused before any snapshot', [$refused['code'] ?? null, count($db->rows)], ['revision_not_writable', 0]);
    check('and its meta is untouched', $GLOBALS['test_meta'][20]['yootheme_page'], $revisionMeta);
    $forged = (new LayoutSnapshotStore())->insert('post', '20', 'post_meta', 't', null, null, ['fields' => ['yootheme_page' => ['exists' => true, 'value' => 'x']]]);
    check('so is a restore onto one', restore($forged['id'], 'x', true)['code'] ?? null, 'revision_not_writable');

    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = $widgetContent;
    $unreadable = [
        'a field its kind does not hold' => ['widget', 'builderwidget-2', 'widget', ['wrong_field' => ['exists' => true, 'value' => 'x']]],
        'an exists flag that is not a boolean' => ['template', 'tpl1', 'template', ['layout' => ['exists' => 1, 'value' => []]]],
        'post_content marked absent' => ['post', '8', 'post_content', ['post_content' => ['exists' => false, 'value' => null]]],
        'an absent field with a value' => ['widget', 'builderwidget-2', 'widget', ['content' => ['exists' => false, 'value' => 'x']]],
        'a kind that is not its storage' => ['widget', 'builderwidget-2', 'template', ['layout' => ['exists' => true, 'value' => []]]],
        'a meta key YOOtheme does not read' => ['post', '7', 'post_meta', ['other_meta' => ['exists' => true, 'value' => 'x']]],
        'an extra key in a field' => ['widget', 'builderwidget-2', 'widget', ['content' => ['exists' => true, 'value' => 'x', 'more' => 1]]],
    ];

    foreach ($unreadable as $label => [$storage, $targetId, $kind, $fields]) {
        $id = (new LayoutSnapshotStore())->insert($storage, $targetId, $kind, 't', null, null, ['fields' => $fields])['id'];
        check("snapshot_unreadable: {$label}", restore($id, 'x', false)['code'] ?? null, 'snapshot_unreadable');
    }

    check('and the widget was not touched', $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'], $widgetContent);

    echo "\n=== exact values, formatting, failures ===\n";

    // A layout kept in meta as an array, with a float JSON would print as 1.
    $db = freshTable();
    $arrayLayout = page('Array meta');
    $arrayLayout['children'][0]['props']['opacity'] = 1.0;
    $GLOBALS['test_posts'][21] = (object) ['ID' => 21, 'post_title' => 'Array', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => ''];
    $GLOBALS['test_meta'][21] = ['yootheme_page' => $arrayLayout];
    $read = $helper->resolveTarget(['post_id' => 21]);
    $write = updateText(['post_id' => 21], $read['etag'], 'Array change');
    $done = restore($write['snapshot_id'], (string) snapshotsFor(['post_id' => 21])[0]['restore_etag'], false);
    check('a meta array comes back with 1.0 still a float', [$done['restored'] ?? null, $GLOBALS['test_meta'][21]['yootheme_page'] === $arrayLayout], [true, true]);
    $write = updateText(['post_id' => 21], $helper->resolveTarget(['post_id' => 21])['etag'], 'Array again');
    // The meta goes back to the snapshot's layout with 1 where it held 1.0: only the type differs.
    $GLOBALS['test_meta'][21]['yootheme_page'] = $arrayLayout;
    $floatEtag = (string) snapshotsFor(['post_id' => 21])[0]['restore_etag'];
    $intLayout = $arrayLayout;
    $intLayout['children'][0]['props']['opacity'] = 1;
    $GLOBALS['test_meta'][21]['yootheme_page'] = $intLayout;
    $intEtag = (string) snapshotsFor(['post_id' => 21])[0]['restore_etag'];
    check('a meta array that turned 1.0 into 1 has another restore_etag', [$intEtag !== $floatEtag, restore($write['snapshot_id'], $floatEtag, true)['code'] ?? null], [true, 'stale_etag']);
    check('and putting the float back would change it', restore($write['snapshot_id'], $intEtag, true)['would_change'] ?? null, true);
    $GLOBALS['test_meta_dropped'] = true;
    $kept = restore($write['snapshot_id'], $intEtag, false);
    $GLOBALS['test_meta_dropped'] = false;
    check('so a restore the meta did not take is not restored', [$kept['restored'] ?? null, $kept['code'] ?? null], [null, 'write_not_persisted']);
    $GLOBALS['test_meta'][21]['yootheme_page'] = ['children' => $arrayLayout['children'], 'type' => $arrayLayout['type'], 'version' => $arrayLayout['version']];
    $orderEtag = (string) snapshotsFor(['post_id' => 21])[0]['restore_etag'];
    check('the same meta array with its keys in another order has another restore_etag', $orderEtag !== $floatEtag, true);
    check('and putting the snapshot order back would change it', restore($write['snapshot_id'], $orderEtag, true)['would_change'] ?? null, true);
    $GLOBALS['test_meta_dropped'] = true;
    $kept = restore($write['snapshot_id'], $orderEtag, false);
    $GLOBALS['test_meta_dropped'] = false;
    check('and a restore the meta did not take is not restored', $kept['code'] ?? null, 'write_not_persisted');
    $object = (new LayoutSnapshotStore())->insert('post', '21', 'post_meta', 't', null, null, ['fields' => ['yootheme_page' => ['exists' => true, 'value' => ['o' => new stdClass()]]]]);
    check('a value JSON cannot keep exactly is refused, so the write is not made', $object['code'] ?? null, 'snapshot_failed');
    $shared = 'shared';
    $referenced = page('References');
    $referenced['a'] = &$shared;
    $referenced['b'] = &$shared;
    $GLOBALS['test_meta'][23] = ['yootheme_page' => $referenced];
    $GLOBALS['test_posts'][23] = (object) ['ID' => 23, 'post_title' => 'References', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => ''];
    $rows = count($db->rows);
    $refused = updateText(['post_id' => 23], $helper->resolveTarget(['post_id' => 23])['etag'], 'Lost references');
    check('a meta array holding PHP references, which JSON would drop, is refused before the write', [$refused['code'] ?? null, count($db->rows) === $rows, str_contains(serialize($GLOBALS['test_meta'][23]['yootheme_page']), 'R:')], ['snapshot_failed', true, true]);

    // The same layout saved compact where it was indented: written, not a failure.
    $db = freshTable();
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = json_encode(page('Same text'), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $read = $helper->resolveTarget(['widget_id' => 'builderwidget-2']);
    $same = updateText(['widget_id' => 'builderwidget-2'], $read['etag'], 'Same text');
    check('the same layout with other formatting is written', [$same['code'] ?? null, $db->rows[$same['snapshot_id'] ?? 0]['outcome'] ?? null], [null, 'written']);

    // An exception after the snapshot: the caller still gets its id, and the snapshot says uncertain.
    $db = freshTable();
    $GLOBALS['test_meta'][7] = ['yootheme_page' => $raw];
    $read = $helper->resolveTarget(['post_id' => 7]);
    $GLOBALS['test_meta_throw'] = true;
    $thrown = updateText(['post_id' => 7], $read['etag'], 'Never saved');
    $GLOBALS['test_meta_throw'] = false;
    check('an exception in the write returns the snapshot_id', [$thrown['code'] ?? null, is_int($thrown['snapshot_id'] ?? null)], ['write_failed', true]);
    check('and leaves the snapshot uncertain', $db->rows[$thrown['snapshot_id']]['outcome'] ?? null, 'uncertain');
    $GLOBALS['test_meta_throw'] = true;
    $thrownRestore = restore($thrown['snapshot_id'], (string) snapshotsFor(['post_id' => 7])[0]['restore_etag'], false);
    $GLOBALS['test_meta_throw'] = false;
    check('so does an exception in a restore', [$thrownRestore['code'] ?? null, $db->rows[$thrownRestore['snapshot_id'] ?? 0]['outcome'] ?? null], ['write_failed', 'uncertain']);

    // Values capture() takes as they are must restore, whatever their type.
    check('a null widget content or template layout is a readable snapshot', [
        LayoutSnapshots::validFields('widget', 'widget', ['content' => ['exists' => true, 'value' => null]]),
        LayoutSnapshots::validFields('template', 'template', ['layout' => ['exists' => true, 'value' => null]]),
        LayoutSnapshots::validFields('post', 'post_content', ['post_content' => ['exists' => true, 'value' => null]]),
    ], [true, true, false]);
    $db = freshTable();
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = $widgetContent;
    $nullId = (new LayoutSnapshotStore())->insert('widget', 'builderwidget-2', 'widget', 't', null, null, ['fields' => ['content' => ['exists' => true, 'value' => null]]])['id'];
    $current = LayoutSnapshotMath::restoreEtag('widget', ['content' => ['exists' => true, 'value' => $widgetContent]]);
    $nullDone = restore($nullId, $current, false);
    check('and it restores', [$nullDone['restored'] ?? $nullDone['code'] ?? null, array_key_exists('content', $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']), $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content']], [true, true, null]);

    // The JSON writers store 1.0 as 1, as they always have; a restore of such a layout still reads back as restored.
    $db = freshTable();
    $floatLayout = page('Float');
    $floatLayout['children'][0]['props']['opacity'] = 1.0;
    $GLOBALS['test_options']['yootheme'] = json_encode(['templates' => ['tplf' => ['name' => 'Float', 'type' => 'single-post', 'layout' => $floatLayout]]], JSON_PRESERVE_ZERO_FRACTION);
    $read = $helper->resolveTarget(['key' => 'tplf']);
    $write = updateText(['key' => 'tplf'], $read['etag'], 'Float change');
    check('a template write stores 1.0 as before, so etags and preview tokens do not change', [$write['code'] ?? null, preg_match('/"opacity":1[,}]/', $GLOBALS['test_options']['yootheme']) === 1], [null, true]);
    $done = restore($write['snapshot_id'], (string) snapshotsFor(['key' => 'tplf'])[0]['restore_etag'], false);
    check('and the template restore of a layout with 1.0 is restored', [$done['restored'] ?? $done['code'] ?? null, json_decode($GLOBALS['test_options']['yootheme'], true)['templates']['tplf']['layout'] == $floatLayout], [true, true]);
    // -0.0 is stored by the JSON writer as -0, which reads back as 0: still restored.
    $zeroLayout = page('Zero');
    $zeroLayout['children'][0]['props']['margin'] = -0.0;
    $GLOBALS['test_options']['yootheme'] = json_encode(['templates' => ['tplz' => ['name' => 'Zero', 'type' => 'single-post', 'layout' => $zeroLayout]]], JSON_PRESERVE_ZERO_FRACTION);
    $write = updateText(['key' => 'tplz'], $helper->resolveTarget(['key' => 'tplz'])['etag'], 'Zero change');
    $done = restore($write['snapshot_id'], (string) snapshotsFor(['key' => 'tplz'])[0]['restore_etag'], false);
    check('a template restore of a layout with -0.0 is restored', [$done['restored'] ?? $done['code'] ?? null, json_decode($GLOBALS['test_options']['yootheme'], true)['templates']['tplz']['layout'] == $zeroLayout], [true, true]);
    $floatWidget = json_encode($floatLayout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = $floatWidget;
    $read = $helper->resolveTarget(['widget_id' => 'builderwidget-2']);
    $write = updateText(['widget_id' => 'builderwidget-2'], $read['etag'], 'Float widget');
    check('a widget write of a layout with 1.0 is written', [$write['code'] ?? null, $db->rows[$write['snapshot_id'] ?? 0]['outcome'] ?? null], [null, 'written']);

    // Post meta other than text or an array comes back from WordPress as text: never snapshot it.
    $db = freshTable();
    $GLOBALS['test_posts'][22] = (object) ['ID' => 22, 'post_title' => 'Scalar', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => ''];
    $GLOBALS['test_meta'][22] = ['yootheme_page' => 7];
    check('a scalar meta value is not a readable snapshot', LayoutSnapshots::validFields('post', 'post_meta', ['yootheme_page' => ['exists' => true, 'value' => 7]]), false);
    check('and is not snapshotted, so nothing is written over it', [(new LayoutSnapshots())->begin('post', '22', 't', 'yootheme_page')['code'] ?? null, count($db->rows), $GLOBALS['test_meta'][22]['yootheme_page']], ['snapshot_failed', 0, 7]);

    // A failed write still purges: retention holds on the exception path.
    $db = freshTable();
    $GLOBALS['test_meta'][7] = ['yootheme_page' => $raw];

    for ($i = 0; $i < LayoutSnapshotMath::MAX_PER_TARGET; $i++) {
        (new LayoutSnapshotStore())->insert('post', '7', 'post_meta', 't', null, null, ['fields' => ['yootheme_page' => ['exists' => true, 'value' => $raw]]]);
    }

    $read = $helper->resolveTarget(['post_id' => 7]);
    $GLOBALS['test_meta_throw'] = true;
    updateText(['post_id' => 7], $read['etag'], 'Never saved');
    $GLOBALS['test_meta_throw'] = false;
    check('a write that throws still purges to 20', count((new LayoutSnapshotStore())->listFor('post', '7', 100)), LayoutSnapshotMath::MAX_PER_TARGET);

    echo "\n=== cross-layout transfer ===\n";
    $db = freshTable();
    $source = page('Source');
    $source['children'][0]['props']['id'] = 'moved-id';
    $source['children'][0]['source'] = ['query' => ['name' => 'article']];
    $GLOBALS['test_options']['yootheme'] = json_encode(['templates' => [
        'from' => ['name' => 'From', 'layout' => $source],
        'to' => ['name' => 'To', 'layout' => page('Destination')],
    ]]);
    $transfer = new \Mirasai\WordPress\Tool\TemplateElementTransferTool();
    $args = [
        'key' => 'from', 'path' => 'root>section[0]', 'destination' => ['key' => 'to'],
        'parent_path' => 'root', 'operation' => 'move',
        'if_match' => $helper->resolveTarget(['key' => 'from'])['etag'],
        'destination_if_match' => $helper->resolveTarget(['key' => 'to'])['etag'],
    ];
    $dry = $transfer->handle($args + ['dry_run' => true]);
    check('transfer preview writes nothing', [$dry['dry_run'] ?? false, count($db->rows)], [true, 0]);
    $apply = $args + ['confirm_guarded_write' => true];
    foreach (['if_match', 'destination_if_match'] as $field) {
        $stale = $transfer->handle([$field => 'wrong'] + $apply);
        check('stale ' . $field . ' blocks both writes', [$stale['code'] ?? null, count($db->rows)], ['stale_etag', 0]);
    }
    $copy = $transfer->handle(['operation' => 'copy'] + $apply);
    check('copy writes one target', [isset($copy['error']), count($db->rows)], [false, 1]);
    check('copy preserves the source', $helper->resolveTarget(['key' => 'from'])['layout'], $source);
    $apply['destination_if_match'] = $helper->resolveTarget(['key' => 'to'])['etag'];
    check('duplicate HTML id refused', $transfer->handle($apply)['code'] ?? null, 'id_collision');
    $copyRow = snapshotsFor(['key' => 'to'])[0];
    restore($copyRow['snapshot_id'], $copyRow['restore_etag'], false);
    $apply['destination_if_match'] = $helper->resolveTarget(['key' => 'to'])['etag'];
    $move = $transfer->handle($apply);
    check('move takes two snapshots', [isset($move['destination']['snapshot_id']), isset($move['removal']['snapshot_id'])], [true, true]);
    check('move preserved the exact section', $helper->resolveTarget(['key' => 'to'])['layout']['children'][1] ?? null, $source['children'][0]);
    check('source empty after verification', $helper->resolveTarget(['key' => 'from'])['layout']['children'] ?? null, []);

    $count = count($db->rows);
    $retry = $transfer->handle($apply);
    check('both halves of a move are recognized', [$retry['already_applied'] ?? false, count($db->rows)], [true, $count]);

    $GLOBALS['test_meta'][31] = ['yootheme_page' => json_encode(page('Move from post'))];
    $postMove = [
        'post_id' => 31, 'path' => 'root>section[0]', 'destination' => ['key' => 'to'],
        'parent_path' => 'root', 'operation' => 'move', 'confirm_guarded_write' => true,
        'if_match' => $helper->resolveTarget(['post_id' => 31])['etag'],
        'destination_if_match' => $helper->resolveTarget(['key' => 'to'])['etag'],
    ];
    $GLOBALS['test_meta_throw'] = true;
    $partial = $transfer->handle($postMove);
    $GLOBALS['test_meta_throw'] = false;
    check('second store failure reports partial move', [$partial['code'] ?? null, isset($partial['destination']['snapshot_id'])], ['partial_move', true]);
    $count = count($db->rows);
    $retry = $transfer->handle($postMove);
    check('partial move replay cannot duplicate or delete', [$retry['code'] ?? null, count($db->rows)], ['partial_move', $count]);

    echo "\n=== table repair ===\n";

    $db = freshTable();
    $db->installed = false;
    $GLOBALS['test_options'][LayoutSnapshotStore::SCHEMA_OPTION] = LayoutSnapshotStore::SCHEMA_VERSION;
    LayoutSnapshotStore::maybeInstall();
    check('a request trusts the version option and does not run dbDelta', $db->installed, false);
    LayoutSnapshotStore::maybeInstall(true);
    check('activation rebuilds a table missing behind the version option', [$db->installed, LayoutSnapshotStore::isAvailable()], [true, true]);
    // A network activation switches site within one request: the next site's table is checked on its own.
    $db->prefix = 'wp_2_';
    $db->installed = false;
    check('another site prefix is not taken as installed', LayoutSnapshotStore::isAvailable(), false);
    LayoutSnapshotStore::maybeInstall(true);
    check('and activation rebuilds that site\'s table too', $db->installed, true);
    $db->prefix = 'wp_';

    echo "\n=== no table ===\n";

    $db = freshTable();
    $db->installed = false;
    $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'] = $widgetContent;
    $read = $helper->resolveTarget(['widget_id' => 'builderwidget-2']);
    $refused = updateText(['widget_id' => 'builderwidget-2'], $read['etag'], 'Unprotected');
    check('without the table the write is refused', $refused['code'] ?? null, 'snapshot_failed');
    check('and nothing is written', $GLOBALS['test_options']['widget_builderwidget']['builderwidget-2']['content'], $widgetContent);
    check('snapshot-list says the table is missing', (new TemplateSnapshotListTool())->handle([])['code'] ?? null, 'snapshot_failed');

    echo "\n{$passed} passed, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}
