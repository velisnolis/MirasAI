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
     * @return array<string, mixed> the begun snapshot to pass to finishWrite(), or an error
     */
    public function begin(string $storage, string $targetId, string $tool, ?string $postStorage = null, array $extra = []): array
    {
        $captured = $this->capture($storage, $targetId, $postStorage);

        if ($captured === null) {
            return ['error' => "The {$storage} {$targetId} to snapshot was not found.", 'code' => 'target_not_found'];
        }

        $rest = isset($captured['record'], $captured['layout_field'])
            ? LayoutSnapshotMath::restFingerprint($captured['record'], $captured['layout_field'])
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
     * After a layout write: did it land? A write that should have changed the target and left it as it was, a
     * target whose layout can no longer be read where it was written, or a layout a filter turned back into the
     * old one is uncertain. Changes made by CMS filters are otherwise accepted, and etag_after is what was saved.
     *
     * @param array<string, mixed> $begun from begin()
     * @param array<string, mixed> $payloadChanges merged into the snapshot payload
     * @return array{written: bool, etag_after: string|null}
     */
    public function finishWrite(array $begun, bool $changeExpected, array $payloadChanges = []): array
    {
        $after = $this->capture($begun['storage'], $begun['target_id'], $begun['post_storage']);
        $etag = $this->readEtag($begun['storage'], $begun['target_id']);
        $written = $after !== null && $etag !== null;

        if ($written && $begun['storage'] === 'post' && $this->activePostStorage((int) $begun['target_id']) !== $begun['post_storage']) {
            $written = false;
        }

        if ($written && $changeExpected) {
            $before = $this->decodeLayout($begun['kind'], $begun['fields']);
            $now = $this->decodeLayout($after['kind'], $after['fields']);

            if (LayoutSnapshotMath::sameFields($begun['fields'], $after['fields'])
                || ($before !== null && $now !== null && LayoutSnapshotMath::canonical($before) === LayoutSnapshotMath::canonical($now))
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
        $written = $after !== null && LayoutSnapshotMath::sameFields($after['fields'], $restored);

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
        $this->store->purge($begun['storage'], $begun['target_id']);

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
