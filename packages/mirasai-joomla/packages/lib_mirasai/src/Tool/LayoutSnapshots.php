<?php

declare(strict_types=1);

namespace Mirasai\Library\Tool;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Snapshots of the raw fields a layout write overwrites, and their restore. A write calls begin() before it
 * writes and finishWrite() after; a snapshot is never deleted because a write failed. See docs/layout-snapshots.md.
 *
 * Targets: template (#__extensions custom_data, field layout), article (#__content fulltext and introtext) and
 * module (#__modules content of a YOOtheme Builder module).
 */
final class LayoutSnapshots
{
    private YooThemeHelper $helper;

    private LayoutSnapshotStore $store;

    public function __construct(private readonly DatabaseInterface $db, ?YooThemeHelper $helper = null, ?LayoutSnapshotStore $store = null)
    {
        $this->helper = $helper ?? new YooThemeHelper($db);
        $this->store = $store ?? new LayoutSnapshotStore($db);
    }

    public function store(): LayoutSnapshotStore
    {
        return $this->store;
    }

    /**
     * The raw fields a write to this target would overwrite.
     *
     * @return array{kind: string, fields: array<string, array{exists: bool, value: mixed}>, record?: array<string, mixed>, layout_field?: string}|null
     *         null when the target does not exist
     */
    public function capture(string $storage, string $targetId): ?array
    {
        if ($storage === 'template') {
            $record = $this->helper->loadTemplates()[$targetId] ?? null;

            if (!is_array($record)) {
                return null;
            }

            $exists = array_key_exists('layout', $record);

            return [
                'kind' => 'template',
                'fields' => ['layout' => ['exists' => $exists, 'value' => $exists ? $record['layout'] : null]],
                'record' => $record,
                'layout_field' => 'layout',
            ];
        }

        if ($storage === 'article') {
            $article = $this->helper->loadArticle((int) $targetId);

            if ($article === null) {
                return null;
            }

            return [
                'kind' => 'article',
                'fields' => [
                    'fulltext' => ['exists' => true, 'value' => (string) ($article['fulltext'] ?? '')],
                    'introtext' => ['exists' => true, 'value' => (string) ($article['introtext'] ?? '')],
                ],
            ];
        }

        if ($storage === 'module') {
            $module = $this->helper->loadModule((int) $targetId);

            if ($module === null || (string) ($module['module'] ?? '') !== 'mod_yootheme_builder') {
                return null;
            }

            return [
                'kind' => 'module',
                'fields' => ['content' => ['exists' => true, 'value' => (string) ($module['content'] ?? '')]],
            ];
        }

        return null;
    }

    /**
     * Whether a snapshot's fields are exactly what its kind holds: the field names, an exists flag, no value for an
     * absent field, and strings for the text columns of articles and modules. A template's layout is restored as
     * it was captured, whatever its type. Anything else is unreadable and nothing is written.
     *
     * @param array<mixed> $fields
     */
    public static function validFields(string $storage, string $kind, array $fields): bool
    {
        $names = match (true) {
            $storage === 'template' && $kind === 'template' => ['layout'],
            $storage === 'article' && $kind === 'article' => ['fulltext', 'introtext'],
            $storage === 'module' && $kind === 'module' => ['content'],
            default => null,
        };

        if ($names === null || array_keys($fields) !== $names) {
            return false;
        }

        foreach ($fields as $field) {
            if (!is_array($field) || count($field) !== 2 || !is_bool($field['exists'] ?? null) || !array_key_exists('value', $field)) {
                return false;
            }

            if ($kind === 'template'
                ? (!$field['exists'] && $field['value'] !== null)
                : (!$field['exists'] || !is_string($field['value']))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The etag the read tools give for this target, or null when they give none: the target is gone, or it is an
     * article or module without a layout template/element-list can read. A template keeps the etag of its record,
     * as template/read gives it, with or without a layout.
     */
    public function readEtag(string $storage, string $targetId): ?string
    {
        if ($storage !== 'template') {
            $captured = $this->capture($storage, $targetId);

            if ($captured === null || $this->decodeLayout($captured['kind'], $captured['fields']) === null) {
                return null;
            }
        }

        if ($storage === 'template') {
            $record = $this->helper->loadTemplates()[$targetId] ?? null;

            return is_array($record) ? $this->helper->buildTemplateEtag($record) : null;
        }

        if ($storage === 'article') {
            $article = $this->helper->loadArticle((int) $targetId);

            return $article === null ? null : $this->helper->buildArticleLayoutEtag($article);
        }

        if ($storage === 'module') {
            $module = $this->helper->loadModule((int) $targetId);

            return $module === null || (string) ($module['module'] ?? '') !== 'mod_yootheme_builder'
                ? null
                : $this->helper->buildModuleLayoutEtag($module);
        }

        return null;
    }

    /**
     * Save the pending snapshot of a target, right before the write.
     *
     * @param array<string, mixed> $extra more payload, e.g. the source of a template translation
     * @return array<string, mixed> the begun snapshot to pass to finishWrite(), or an error
     */
    /**
     * $expectedRestoreEtag (restores only): the restore_etag the target must still have. It is compared with the
     * fields captured here, the ones the write replaces, before a snapshot row is added: a mismatch is stale_etag
     * and leaves no row, so retention cannot purge the snapshot being restored.
     */
    public function begin(string $storage, string $targetId, string $tool, array $extra = [], ?string $expectedRestoreEtag = null): array
    {
        $captured = $this->capture($storage, $targetId);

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
        ];
    }

    /**
     * After a layout write: did it land? A write that should have changed the layout and left it as it was, a
     * target whose layout can no longer be read, a layout turned back into the old one, or a record the caller
     * found not as written is uncertain. Only the layout counts as a change: the same layout saved with other
     * formatting (a module turned from a comment into raw JSON) is written.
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
        $changeExpected = $before === null || LayoutSnapshotMath::canonical($before) !== LayoutSnapshotMath::canonical($intendedLayout);
        $after = $this->capture($begun['storage'], $begun['target_id']);
        $etag = $this->readEtag($begun['storage'], $begun['target_id']);
        // A template keeps its record etag without a layout: a layout write must leave one that reads.
        $now = $after === null ? null : $this->decodeLayout($after['kind'], $after['fields']);
        $written = $recordWritten && $after !== null && $etag !== null && $now !== null;

        if ($written && $changeExpected) {
            if (LayoutSnapshotMath::sameFields($begun['fields'], $after['fields'])
                || ($before !== null && LayoutSnapshotMath::canonical($before) === LayoutSnapshotMath::canonical($now))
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
        $after = $this->capture($begun['storage'], $begun['target_id']);
        $written = $after !== null && LayoutSnapshotMath::sameFields($after['fields'], $restored);

        return $this->finish($begun, $written, $written ? $this->readEtag($begun['storage'], $begun['target_id']) : null);
    }

    /**
     * Write raw fields back, bypassing the layout writers: no re-encoding, no regenerated introtext.
     *
     * @param array<string, array{exists: bool, value: mixed}> $fields
     * @return array<string, mixed> the cache report, or an error
     */
    public function writeFields(string $storage, string $targetId, string $kind, array $fields): array
    {
        if ($kind === 'template') {
            $templates = $this->helper->loadTemplates();

            if (!is_array($templates[$targetId] ?? null)) {
                return ['error' => "Template {$targetId} not found.", 'code' => 'target_not_found'];
            }

            $value = $fields['layout'] ?? ['exists' => false, 'value' => null];

            if ($value['exists']) {
                $templates[$targetId]['layout'] = $value['value'];
            } else {
                unset($templates[$targetId]['layout']);
            }

            return $this->helper->writeTemplates($templates);
        }

        $id = (int) $targetId;
        $query = $this->db->getQuery(true);

        if ($kind === 'article') {
            $fulltext = (string) ($fields['fulltext']['value'] ?? '');
            $introtext = (string) ($fields['introtext']['value'] ?? '');
            $query->update($this->db->quoteName('#__content'))
                ->set($this->db->quoteName('fulltext') . ' = :fulltext')
                ->set($this->db->quoteName('introtext') . ' = :introtext')
                ->bind(':fulltext', $fulltext)
                ->bind(':introtext', $introtext);
        } elseif ($kind === 'module') {
            $content = (string) ($fields['content']['value'] ?? '');
            $query->update($this->db->quoteName('#__modules'))
                ->set($this->db->quoteName('content') . ' = :content')
                ->bind(':content', $content);
        } else {
            return ['error' => "Snapshot kind {$kind} cannot be restored here.", 'code' => 'snapshot_unreadable'];
        }

        $query->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();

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
        $value = static fn (string $field): mixed => ($fields[$field]['exists'] ?? false) ? $fields[$field]['value'] : null;

        return match ($kind) {
            'template' => is_array($value('layout')) ? $value('layout') : null,
            'article' => $this->helper->getArticleLayout(['fulltext' => $value('fulltext')]),
            'module' => $this->helper->getModuleLayout(['content' => $value('content')]),
            default => null,
        };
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
        if ($etag === '' || !$this->store->isAvailable()) {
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
                $restChanged = !hash_equals($row['rest_fingerprint'], LayoutSnapshotMath::restFingerprint($captured['record'], $captured['layout_field']));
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
}
