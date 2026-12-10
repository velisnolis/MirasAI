<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/**
 * Snapshots of the raw fields a layout write overwrites, and their restore. A write calls begin() before it
 * writes and finishWrite() after; a snapshot is never deleted because a write failed. See docs/layout-snapshots.md.
 *
 * Targets: template (option yootheme, field layout), widget (option widget_builderwidget, field content) and post
 * (the meta key YOOtheme reads first, else post_content).
 */
final class LayoutSnapshots
{
    private YoothemeWpHelper $helper;

    private LayoutSnapshotStore $store;

    public function __construct(?YoothemeWpHelper $helper = null, ?LayoutSnapshotStore $store = null)
    {
        $this->helper = $helper ?? new YoothemeWpHelper();
        $this->store = $store ?? new LayoutSnapshotStore();
    }

    public function store(): LayoutSnapshotStore
    {
        return $this->store;
    }

    /**
     * Where YOOtheme looks for a post layout, first to last: the meta keys, then the comment in post_content.
     *
     * @return list<string>
     */
    public static function postStorages(): array
    {
        return [...YoothemeWpHelper::POST_LAYOUT_META_KEYS, 'post_content'];
    }

    /** The storage a post's layout is read from now: a meta key, post_content, or null when it has none. */
    public function activePostStorage(int $postId): ?string
    {
        $target = $this->helper->loadPostLayout($postId);

        if ($target === null) {
            return null;
        }

        return ($target['source'] ?? '') === 'post_meta' ? (string) $target['meta_key'] : 'post_content';
    }

    /**
     * For a post snapshot, the storage its fields come from; null for other kinds or an unknown meta key.
     */
    public static function snapshotPostStorage(string $kind, ?string $firstField): ?string
    {
        if ($kind === 'post_content') {
            return 'post_content';
        }

        return $kind === 'post_meta' && in_array($firstField, YoothemeWpHelper::POST_LAYOUT_META_KEYS, true) ? $firstField : null;
    }

    /**
     * True when a storage YOOtheme reads before the snapshot's one now holds a layout, so a restore would not be
     * what visitors see. A storage read after it does not count, nor a broken or empty layout in its own storage.
     */
    public function storageChanged(int $postId, string $snapshotStorage): bool
    {
        $active = $this->activePostStorage($postId);
        $order = self::postStorages();

        return $active !== null && (int) array_search($active, $order, true) < (int) array_search($snapshotStorage, $order, true);
    }

    /**
     * The raw fields a write to this target would overwrite.
     *
     * @param string|null $postStorage for a post, which storage to read (a meta key or post_content); the active one by default
     * @return array{kind: string, fields: array<string, array{exists: bool, value: mixed}>, post_storage?: string, record?: array<string, mixed>, layout_field?: string}|null
     *         null when the target does not exist
     */
    public function capture(string $storage, string $targetId, ?string $postStorage = null): ?array
    {
        if ($storage === 'template' || $storage === 'widget') {
            $records = $storage === 'template' ? $this->helper->loadTemplates() : $this->helper->loadBuilderWidgets();
            $record = $records[$targetId] ?? null;

            if (!is_array($record)) {
                return null;
            }

            $field = $storage === 'template' ? 'layout' : 'content';

            return [
                'kind' => $storage,
                'fields' => [$field => self::field($record, $field)],
                'record' => $record,
                'layout_field' => $field,
            ];
        }

        if ($storage !== 'post') {
            return null;
        }

        $postId = (int) $targetId;
        $post = $postId > 0 ? get_post($postId) : null;

        if ($post === null) {
            return null;
        }

        $postStorage ??= $this->activePostStorage($postId) ?? 'post_content';

        if ($postStorage === 'post_content') {
            return [
                'kind' => 'post_content',
                'fields' => ['post_content' => ['exists' => true, 'value' => (string) $post->post_content]],
                'post_storage' => 'post_content',
            ];
        }

        $exists = metadata_exists('post', $postId, $postStorage);

        return [
            'kind' => 'post_meta',
            'fields' => [$postStorage => ['exists' => $exists, 'value' => $exists ? get_post_meta($postId, $postStorage, true) : null]],
            'post_storage' => $postStorage,
        ];
    }

    /**
     * Why this target cannot be written or restored here, or null. A revision is refused: update_post_meta() saves
     * a revision's meta on its parent post, so the write would change the published page, not the snapshot's target.
     *
     * @return array{error: string, code: string}|null
     */
    public function refusal(string $storage, string $targetId): ?array
    {
        if ($storage !== 'post') {
            return null;
        }

        $post = (int) $targetId > 0 ? get_post((int) $targetId) : null;

        return $post !== null && ($post->post_type ?? '') === 'revision'
            ? ['error' => "Post {$targetId} is a revision. WordPress saves a revision's meta on its parent post; edit the parent post instead.", 'code' => 'revision_not_writable']
            : null;
    }

    /**
     * Whether a snapshot's fields are exactly what its kind holds and what its writer puts back as it is: the field
     * names, an exists flag, no value for an absent field, a string for post_content, and text or an array for post
     * meta (update_post_meta() stores any other scalar as text). An option value is restored as it was captured,
     * whatever its type, and the store refused anything JSON cannot keep exactly. Used before a restore and on
     * capture, so a snapshot that could not be put back is never taken.
     *
     * @param array<mixed> $fields
     */
    public static function validFields(string $storage, string $kind, array $fields): bool
    {
        $first = array_key_first($fields);
        $names = match (true) {
            $storage === 'template' && $kind === 'template' => ['layout'],
            $storage === 'widget' && $kind === 'widget' => ['content'],
            $storage === 'post' && $kind === 'post_content' => ['post_content'],
            $storage === 'post' && $kind === 'post_meta' && in_array($first, YoothemeWpHelper::POST_LAYOUT_META_KEYS, true) => [$first],
            default => null,
        };

        if ($names === null || array_keys($fields) !== $names) {
            return false;
        }

        foreach ($fields as $field) {
            if (!is_array($field) || count($field) !== 2 || !is_bool($field['exists'] ?? null) || !array_key_exists('value', $field)) {
                return false;
            }

            if (!$field['exists'] && $field['value'] !== null) {
                return false;
            }

            if ($kind === 'post_meta' && $field['exists'] && !is_string($field['value']) && !is_array($field['value'])) {
                return false;
            }
        }

        // post_content always exists, as a string.
        return $kind !== 'post_content' || ($fields['post_content']['exists'] && is_string($fields['post_content']['value']));
    }

    /** The etag template/read and template/element-list give for this target, or null when they give none. */
    public function readEtag(string $storage, string $targetId): ?string
    {
        $argument = ['template' => 'key', 'post' => 'post_id', 'widget' => 'widget_id'][$storage] ?? null;

        if ($argument === null) {
            return null;
        }

        $target = $this->helper->resolveTarget([$argument => $storage === 'post' ? (int) $targetId : $targetId]);

        return isset($target['error']) ? null : (string) $target['etag'];
    }

    /**
     * Save the pending snapshot of a target, right before the write.
     *
     * @param array<string, mixed> $extra more payload, e.g. the source of a template translation
     * Restores only: $expectedStored is storedFingerprint() from the restore's first check, and $expectedRestoreEtag
     * the restore_etag the target must still have. They are checked before a snapshot row is added, so a mismatch is
     * stale_etag and leaves no row, and retention cannot purge the snapshot being restored. The stored rows must
     * still match the fingerprint, which catches a save made by another request since that check, and this request's
     * cached copy must match the stored rows, which catches one made before it: the ETag, the snapshot and the write
     * all read that cached copy.
     *
     * @param array<string, mixed> $extra more payload, e.g. the source of a template translation
     * @return array<string, mixed> the begun snapshot to pass to finishWrite(), or an error
     */
    public function begin(
        string $storage,
        string $targetId,
        string $tool,
        ?string $postStorage = null,
        array $extra = [],
        ?string $expectedRestoreEtag = null,
        ?string $expectedStored = null,
    ): array {
        $refused = $this->refusal($storage, $targetId);

        if ($refused !== null) {
            return $refused;
        }

        if ($expectedStored !== null) {
            $rows = $this->storedRows($storage, $targetId);

            if (!hash_equals($expectedStored, hash('sha256', serialize($rows)))) {
                return [
                    'error' => 'The target was saved again while the restore was being prepared. Nothing was written. Run the dry run again for a fresh restore_etag.',
                    'code' => 'stale_etag',
                ];
            }

            if (!$this->cacheMatchesStored($storage, $targetId, $rows)) {
                return [
                    'error' => 'The target was saved by another request after this one read it. Nothing was written. Run the dry run again for a fresh restore_etag. If this keeps happening, a plugin changes the value WordPress returns for it, and the restore cannot check it here.',
                    'code' => 'stale_etag',
                ];
            }
        }

        $captured = $this->capture($storage, $targetId, $postStorage);

        if ($captured === null) {
            return ['error' => "The {$storage} {$targetId} to snapshot was not found.", 'code' => 'target_not_found'];
        }

        if ($expectedRestoreEtag !== null) {
            $etag = LayoutSnapshotMath::restoreEtag($captured['kind'], $captured['fields']);

            if (!hash_equals($etag, $expectedRestoreEtag)) {
                return [
                    'error' => 'The target changed while the restore was being prepared. Nothing was written. Review the new preview and retry with expected_etag.',
                    'code' => 'stale_etag',
                    'expected_etag' => $etag,
                    'provided_etag' => $expectedRestoreEtag,
                ];
            }
        }

        if (!self::validFields($storage, $captured['kind'], $captured['fields'])) {
            return [
                'error' => "The {$storage} {$targetId} holds a value its snapshot could not put back as it is (post meta that is neither text nor an array comes back from WordPress as text), so the write was not made.",
                'code' => 'snapshot_failed',
            ];
        }

        $rest = isset($captured['record'], $captured['layout_field'])
            ? LayoutSnapshotMath::restFingerprint($captured['record'], $captured['layout_field'], $captured['kind'])
            : null;
        $etagBefore = $this->readEtag($storage, $targetId);
        $inserted = $this->store->insert(
            $storage,
            $targetId,
            $captured['kind'],
            $tool,
            $etagBefore,
            $rest,
            ['fields' => $captured['fields']] + $extra,
        );

        if (isset($inserted['error'])) {
            return $inserted;
        }

        return [
            'snapshot_id' => $inserted['id'],
            'etag_before' => $etagBefore,
            'storage' => $storage,
            'target_id' => $targetId,
            'kind' => $captured['kind'],
            'fields' => $captured['fields'],
            'post_storage' => $captured['post_storage'] ?? null,
        ];
    }

    /**
     * After a layout write: did it land? A write that should have changed the layout and left it as it was, a
     * target whose layout can no longer be read where it was written, a layout a filter turned back into the old
     * one, or a record the caller found not as written is uncertain. Changes made by CMS filters are otherwise
     * accepted, and etag_after is what was saved. Only the layout counts as a change: the same layout saved with
     * other formatting is written.
     *
     * @param array<string, mixed> $begun from begin()
     * @param array<string, mixed> $intendedLayout the layout the write meant to save
     * @param array<string, mixed> $payloadChanges merged into the snapshot payload
     * @param bool $recordWritten false when the caller's own read-back of the rest of the record failed
     * @return array{written: bool, etag_after: string|null}
     */
    public function finishWrite(array $begun, array $intendedLayout, array $payloadChanges = [], bool $recordWritten = true): array
    {
        $before = $this->decodeLayout($begun['kind'], $begun['fields']);
        // Post meta held as an array is written as it is, types and all; every other layout goes through JSON.
        $exact = LayoutSnapshotMath::keepsTypes($begun['kind'], $begun['fields']);
        $changeExpected = $before === null || LayoutSnapshotMath::layoutKey($before, $exact) !== LayoutSnapshotMath::layoutKey($intendedLayout, $exact);
        $after = $this->capture($begun['storage'], $begun['target_id'], $begun['post_storage']);
        $etag = $this->readEtag($begun['storage'], $begun['target_id']);
        $written = $recordWritten && $after !== null && $etag !== null;

        if ($written && $begun['storage'] === 'post' && $this->activePostStorage((int) $begun['target_id']) !== $begun['post_storage']) {
            $written = false;
        }

        if ($written && $changeExpected) {
            $now = $this->decodeLayout($after['kind'], $after['fields']);

            if (LayoutSnapshotMath::sameFields($begun['fields'], $after['fields'], $begun['kind'])
                || ($before !== null && $now !== null && LayoutSnapshotMath::layoutKey($before, $exact) === LayoutSnapshotMath::layoutKey($now, $exact))
            ) {
                $written = false;
            }
        }

        return $this->finish($begun, $written, $written ? $etag : null, $payloadChanges);
    }

    /**
     * After a restore: every restored field must read back exactly as the snapshot holds it.
     *
     * @param array<string, mixed> $begun from begin()
     * @param array<string, array{exists: bool, value: mixed}> $restored
     * @return array{written: bool, etag_after: string|null}
     */
    public function finishRestore(array $begun, array $restored): array
    {
        $after = $this->capture($begun['storage'], $begun['target_id'], $begun['post_storage']);
        $written = $after !== null && LayoutSnapshotMath::sameFields($after['fields'], $restored, $begun['kind']);

        return $this->finish($begun, $written, $written ? $this->readEtag($begun['storage'], $begun['target_id']) : null);
    }

    /**
     * Write raw fields back, bypassing the layout writers: no re-encoding, no regenerated plain text.
     *
     * @param array<string, array{exists: bool, value: mixed}> $fields
     * @return array<string, mixed> the cache report, or an error
     */
    public function writeFields(string $storage, string $targetId, string $kind, array $fields): array
    {
        if ($kind === 'template' || $kind === 'widget') {
            $field = $kind === 'template' ? 'layout' : 'content';
            $value = $fields[$field] ?? ['exists' => false, 'value' => null];

            if ($kind === 'template') {
                $state = $this->helper->loadState();
                $templates = is_array($state['templates'] ?? null) ? $state['templates'] : [];

                if (!is_array($templates[$targetId] ?? null)) {
                    return ['error' => "Template {$targetId} not found.", 'code' => 'target_not_found'];
                }

                $templates[$targetId] = self::withField($templates[$targetId], $field, $value);
                $state['templates'] = $templates;

                return $this->helper->writeState($state);
            }

            $widgets = $this->helper->loadBuilderWidgets();

            if (!is_array($widgets[$targetId] ?? null)) {
                return ['error' => "YOOtheme Builder widget {$targetId} not found.", 'code' => 'target_not_found'];
            }

            $widgets[$targetId] = self::withField($widgets[$targetId], $field, $value);
            update_option('widget_builderwidget', $widgets, false);

            return $this->helper->invalidateBuilderCache();
        }

        $postId = (int) $targetId;

        if ($kind === 'post_content') {
            // wp_update_post() unslashes its input.
            $result = wp_update_post(wp_slash(['ID' => $postId, 'post_content' => (string) ($fields['post_content']['value'] ?? '')]), true);

            if (is_wp_error($result)) {
                return ['error' => $result->get_error_message(), 'code' => 'write_failed'];
            }

            return $this->helper->invalidateBuilderCache();
        }

        foreach ($fields as $metaKey => $value) {
            if ($value['exists']) {
                // update_post_meta() unslashes its input.
                update_post_meta($postId, (string) $metaKey, wp_slash($value['value']));
            } else {
                delete_post_meta($postId, (string) $metaKey);
            }
        }

        return $this->helper->invalidateBuilderCache();
    }

    /**
     * The layout held by a set of raw fields, or null when they hold none.
     *
     * @param array<string, array{exists: bool, value: mixed}> $fields
     * @return array<string, mixed>|null
     */
    public function decodeLayout(string $kind, array $fields): ?array
    {
        $value = reset($fields);
        $raw = is_array($value) && ($value['exists'] ?? false) ? $value['value'] : null;

        if ($kind === 'template') {
            return is_array($raw) ? $raw : null;
        }

        if ($kind === 'post_content') {
            return is_string($raw) ? $this->helper->extractCommentLayout($raw) : null;
        }

        if (is_array($raw)) {
            return $kind === 'post_meta' ? $raw : null;
        }

        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A fingerprint of the rows that hold the target, read with $wpdb past every object cache. Persistent cache
     * drop-ins differ in what they keep per request and in what a runtime flush does, so the restore compares the
     * database itself rather than refreshing a cache.
     */
    public function storedFingerprint(string $storage, string $targetId): string
    {
        return hash('sha256', serialize($this->storedRows($storage, $targetId)));
    }

    /**
     * The layout the target had when its read etag was $etag, from the newest kept snapshot taken at that etag: the
     * state right before a MirasAI write or restore. Null when no kept snapshot has it. rest_changed says whether a
     * template's or widget's name, conditions, language or status changed since; null when that cannot be told.
     *
     * @return array{layout: array<string, mixed>, snapshot_id: int, created_at: int, rest_changed: bool|null}|null
     */
    public function layoutAtEtag(string $storage, string $targetId, string $etag): ?array
    {
        if ($etag === '' || !LayoutSnapshotStore::isAvailable()) {
            return null;
        }

        foreach ($this->store->listFor($storage, $targetId, LayoutSnapshotMath::MAX_PER_TARGET) as $row) {
            if (!is_string($row['etag_before'] ?? null) || !hash_equals($row['etag_before'], $etag)) {
                continue;
            }

            $full = $this->store->get((int) $row['id']);
            $fields = $full['payload']['fields'] ?? null;
            $layout = is_array($fields) ? $this->decodeLayout((string) $row['kind'], $fields) : null;

            if ($layout === null) {
                continue;
            }

            $restChanged = null;
            $captured = is_string($row['rest_fingerprint'] ?? null) ? $this->capture($storage, $targetId) : null;

            if (isset($captured['record'], $captured['layout_field'])) {
                $restChanged = !hash_equals($row['rest_fingerprint'], LayoutSnapshotMath::restFingerprint($captured['record'], $captured['layout_field'], $captured['kind']));
            }

            return ['layout' => $layout, 'snapshot_id' => (int) $row['id'], 'created_at' => (int) $row['created_at'], 'rest_changed' => $restChanged];
        }

        return null;
    }

    /**
     * After an exception between begin() and the end of the write: mark the snapshot uncertain and purge, if the
     * database still answers. The caller returns the snapshot_id either way.
     *
     * @param array<string, mixed> $begun from begin()
     */
    public function abandon(array $begun): void
    {
        try {
            $this->store->finish((int) $begun['snapshot_id'], LayoutSnapshotMath::OUTCOME_UNCERTAIN, null);
        } catch (\Throwable) {
            // The row stays pending, which snapshot-list reports as such.
        }

        try {
            $this->store->purge($begun['storage'], $begun['target_id']);
        } catch (\Throwable) {
            // Retention is best effort: the next write purges again.
        }
    }

    /**
     * The rows that hold the target, as the database stores them: the option value, or the post's post_content and
     * post_modified_gmt (wp_update_post() saves every field of the post, so a newer save of any of them counts) and
     * its layout meta rows (meta_id, meta_key, meta_value) in meta_id order.
     *
     * @return array<string, mixed>
     */
    private function storedRows(string $storage, string $targetId): array
    {
        global $wpdb;

        if ($storage !== 'post') {
            return ['option' => $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $storage === 'template' ? 'yootheme' : 'widget_builderwidget',
            ))];
        }

        $keys = YoothemeWpHelper::POST_LAYOUT_META_KEYS;
        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));
        $meta = $wpdb->get_col($wpdb->prepare(
            "SELECT CONCAT(meta_id, ':', meta_key, ':', meta_value) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ({$placeholders}) ORDER BY meta_id",
            (int) $targetId,
            ...$keys,
        ));

        return [
            // get_row(), not get_var(): get_var() answers null for an empty post_content too.
            'post' => $wpdb->get_row($wpdb->prepare("SELECT post_content, post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", (int) $targetId), ARRAY_A),
            // No layout meta key holds a colon, so the first two split off the id and the key.
            'meta' => array_map(static fn (string $row): array => explode(':', $row, 3), $meta),
        ];
    }

    /**
     * Whether this request's cached copy of the target, what get_option(), get_post() and get_post_meta() return,
     * holds the values of the stored rows. Compared unserialized, as WordPress returns them.
     *
     * @param array<string, mixed> $rows from storedRows()
     */
    private function cacheMatchesStored(string $storage, string $targetId, array $rows): bool
    {
        if ($storage !== 'post') {
            $cached = get_option($storage === 'template' ? 'yootheme' : 'widget_builderwidget', null);

            return $rows['option'] === null
                ? $cached === null
                : serialize($cached) === serialize(maybe_unserialize($rows['option']));
        }

        $post = get_post((int) $targetId);

        if ($post === null || $rows['post'] === null) {
            return $post === null && $rows['post'] === null;
        }

        if ((string) $post->post_content !== (string) $rows['post']['post_content']
            || (string) ($post->post_modified_gmt ?? '') !== (string) $rows['post']['post_modified_gmt']) {
            return false;
        }

        foreach (YoothemeWpHelper::POST_LAYOUT_META_KEYS as $key) {
            $stored = [];

            foreach ($rows['meta'] as [, $metaKey, $value]) {
                if ($metaKey === $key) {
                    $stored[] = maybe_unserialize($value);
                }
            }

            if (serialize(get_post_meta((int) $targetId, $key, false)) !== serialize($stored)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $begun
     * @param array<string, mixed> $payloadChanges
     * @return array{written: bool, etag_after: string|null}
     */
    private function finish(array $begun, bool $written, ?string $etagAfter, array $payloadChanges = []): array
    {
        $this->store->finish(
            (int) $begun['snapshot_id'],
            $written ? LayoutSnapshotMath::OUTCOME_WRITTEN : LayoutSnapshotMath::OUTCOME_UNCERTAIN,
            $etagAfter,
            $payloadChanges,
        );

        try {
            $this->store->purge($begun['storage'], $begun['target_id']);
        } catch (\Throwable) {
            // Retention is best effort: the next write purges again.
        }

        return ['written' => $written, 'etag_after' => $etagAfter];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{exists: bool, value: mixed}
     */
    private static function field(array $record, string $field): array
    {
        $exists = array_key_exists($field, $record);

        return ['exists' => $exists, 'value' => $exists ? $record[$field] : null];
    }

    /**
     * @param array<string, mixed> $record
     * @param array{exists: bool, value: mixed} $value
     * @return array<string, mixed>
     */
    private static function withField(array $record, string $field, array $value): array
    {
        if ($value['exists']) {
            $record[$field] = $value['value'];
        } else {
            unset($record[$field]);
        }

        return $record;
    }
}
