<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/**
 * Puts the raw fields a snapshot holds back into its target, without the layout writers: no re-encoding and no
 * regenerated plain text. A restore leaves its own snapshot, so it can be undone. See docs/layout-snapshots.md.
 */
class TemplateSnapshotRestoreTool extends AbstractTool
{
    public function getName(): string
    {
        return 'template/snapshot-restore';
    }

    public function getDescription(): string
    {
        return 'Restores the layout a write overwrote, from a snapshot_id of template/snapshot-list. if_match is the restore_etag that '
            . 'template/snapshot-list or a dry run gives, which covers every field the restore overwrites. The preview lists later snapshots of '
            . 'the same target, whether the current state came from a known write, and what the restore does not undo (partial_restore, the '
            . 'source scoping of template/translate). The restore saves a snapshot first, so it can be undone too.';
    }

    public function getPermissions(): array
    {
        return [
            'risk_level' => self::RISK_GUARDED_WRITE,
            'idempotent' => true,
        ];
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['snapshot_id', 'if_match'],
            'properties' => [
                'snapshot_id' => ['type' => 'integer', 'description' => 'Snapshot from template/snapshot-list.'],
                'if_match' => ['type' => 'string', 'description' => 'restore_etag from template/snapshot-list or from the stale_etag error.'],
                'dry_run' => ['type' => 'boolean', 'description' => 'Preview without writing.'],
                'confirm_guarded_write' => ['type' => 'boolean', 'description' => 'Required for the real write after review. Not required when dry_run=true.'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array
    {
        $snapshotId = (int) ($arguments['snapshot_id'] ?? 0);
        $ifMatch = trim((string) ($arguments['if_match'] ?? ''));
        $dryRun = ($arguments['dry_run'] ?? null) === true;

        if ($snapshotId <= 0 || $ifMatch === '') {
            return ['error' => 'snapshot_id and if_match are required.', 'code' => 'missing_argument'];
        }

        if (!$dryRun && ($arguments['confirm_guarded_write'] ?? null) !== true) {
            return [
                'error' => 'This is a guarded write. Retry with dry_run=true first, then confirm_guarded_write=true if the preview is correct.',
                'code' => 'guarded_write_confirmation_required',
            ];
        }

        if (!LayoutSnapshotStore::isAvailable()) {
            return [
                'error' => 'The layout snapshot table is missing.',
                'code' => 'snapshot_failed',
                'fix' => 'Reinstall or update the MirasAI plugin so it creates the table.',
            ];
        }

        $snapshots = new LayoutSnapshots();
        $row = $snapshots->store()->get($snapshotId, true);

        if ($row === null) {
            return ['error' => "Snapshot {$snapshotId} not found. It may have been purged.", 'code' => 'snapshot_not_found'];
        }

        if (LayoutSnapshotMath::isExpired($row['created_at'], time())) {
            return ['error' => "Snapshot {$snapshotId} is older than " . LayoutSnapshotMath::MAX_AGE_DAYS . ' days.', 'code' => 'snapshot_expired'];
        }

        $storage = (string) $row['storage'];
        $targetId = (string) $row['target_id'];
        $kind = (string) $row['kind'];
        $fields = is_array($row['payload']['fields'] ?? null) ? $row['payload']['fields'] : [];
        $postStorage = $storage === 'post' ? LayoutSnapshots::snapshotPostStorage($kind, is_string(array_key_first($fields)) ? array_key_first($fields) : null) : null;

        if (!LayoutSnapshots::validFields($storage, $kind, $fields) || ($storage === 'post' && $postStorage === null)) {
            return ['error' => "Snapshot {$snapshotId} cannot be read.", 'code' => 'snapshot_unreadable'];
        }

        $refused = $snapshots->refusal($storage, $targetId);

        if ($refused !== null) {
            return $refused;
        }

        $current = $snapshots->capture($storage, $targetId, $postStorage);

        if ($current === null || $current['kind'] !== $kind) {
            return ['error' => "The {$storage} {$targetId} of snapshot {$snapshotId} no longer exists.", 'code' => 'target_not_found'];
        }

        $restoreEtag = LayoutSnapshotMath::restoreEtag($kind, $current['fields']);

        if (!hash_equals($restoreEtag, $ifMatch)) {
            return [
                'error' => 'The target changed since this restore_etag. Review the new preview and retry with expected_etag.',
                'code' => 'stale_etag',
                'expected_etag' => $restoreEtag,
                'provided_etag' => $ifMatch,
            ];
        }

        if ($postStorage !== null && $snapshots->storageChanged((int) $targetId, $postStorage)) {
            return [
                'error' => "Post {$targetId} now has its layout in a storage YOOtheme reads before {$postStorage}, so the restored layout would not be the one shown.",
                'code' => 'storage_changed',
                'snapshot_storage' => $postStorage,
                'active_storage' => $snapshots->activePostStorage((int) $targetId),
            ];
        }

        $preview = $this->preview($snapshots, $row, $current, $fields);

        if ($dryRun) {
            return $preview + [
                'dry_run' => true,
                'restore_etag' => $restoreEtag,
                'note' => 'No changes were written. Retry with confirm_guarded_write=true and the same if_match.',
            ];
        }

        $begun = $snapshots->begin($storage, $targetId, $this->getName(), $postStorage);

        if (isset($begun['error'])) {
            return $begun;
        }

        // The preview read the history after the check above. Check again against the state begin() captured,
        // which is the one the write replaces.
        $stale = $this->staleAfterBegin($snapshots, $begun, $ifMatch);

        if ($stale !== null) {
            return $stale;
        }

        try {
            $cache = $snapshots->writeFields($storage, $targetId, $kind, $fields);
            $check = $snapshots->finishRestore($begun, $fields);
        } catch (\Throwable $exception) {
            $snapshots->abandon($begun);

            return [
                'error' => 'The restore failed: ' . $exception->getMessage() . ' It may be partly saved; snapshot_id is the snapshot of the state before this restore.',
                'code' => 'write_failed',
                'snapshot_id' => $begun['snapshot_id'],
            ];
        }

        if (isset($cache['error'])) {
            return $cache + ['snapshot_id' => $begun['snapshot_id']];
        }

        if (!$check['written']) {
            return [
                'error' => 'The restored fields did not read back as the snapshot holds them. snapshot_id is the snapshot of the state before this restore.',
                'code' => 'write_not_persisted',
                'snapshot_id' => $begun['snapshot_id'],
                'cache' => $cache,
            ];
        }

        return $preview + [
            'dry_run' => false,
            'restored' => true,
            'old_etag' => $begun['etag_before'],
            'new_etag' => $check['etag_after'],
            'snapshot_id' => $begun['snapshot_id'],
            'cache' => $cache,
        ];
    }

    /**
     * @param array<string, mixed> $begun from begin()
     * @return array<string, mixed>|null the stale_etag error, after abandoning the snapshot, or null
     */
    private function staleAfterBegin(LayoutSnapshots $snapshots, array $begun, string $ifMatch): ?array
    {
        $etag = LayoutSnapshotMath::restoreEtag((string) $begun['kind'], $begun['fields']);

        if (hash_equals($etag, $ifMatch)) {
            return null;
        }

        $snapshots->abandon($begun);

        return [
            'error' => 'The target changed while the restore was being prepared. Nothing was written. Review the new preview and retry with expected_etag.',
            'code' => 'stale_etag',
            'expected_etag' => $etag,
            'provided_etag' => $ifMatch,
        ];
    }

    /**
     * @param array<string, mixed> $row the snapshot
     * @param array<string, mixed> $current from capture()
     * @param array<string, array{exists: bool, value: mixed}> $fields the snapshot's fields
     * @return array<string, mixed>
     */
    private function preview(LayoutSnapshots $snapshots, array $row, array $current, array $fields): array
    {
        $storage = (string) $row['storage'];
        $targetId = (string) $row['target_id'];
        $kind = (string) $row['kind'];
        $readEtag = $snapshots->readEtag($storage, $targetId);
        $history = $snapshots->store()->listFor($storage, $targetId, LayoutSnapshotMath::MAX_PER_TARGET);
        $later = [];
        $inHistory = false;

        foreach ($history as $other) {
            if ($other['id'] > $row['id']) {
                $later[] = [
                    'snapshot_id' => $other['id'],
                    'tool' => $other['tool'],
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z', $other['created_at']),
                    'outcome' => $other['outcome'],
                ];
            }

            $inHistory = $inHistory || LayoutSnapshotMath::matchesCurrentState($other['outcome'], $other['etag_after'], $readEtag);
        }

        $preview = [
            'restored_snapshot_id' => $row['id'],
            'storage' => $storage,
            'target_id' => $targetId,
            'kind' => $kind,
            'snapshot_tool' => $row['tool'],
            'snapshot_created_at' => gmdate('Y-m-d\TH:i:s\Z', $row['created_at']),
            'snapshot_outcome' => $row['outcome'],
            'target_has_layout' => $readEtag !== null,
            'would_change' => !LayoutSnapshotMath::sameFields($current['fields'], $fields, $kind),
            'later_snapshots' => array_reverse($later),
            'current_state_in_history' => $inHistory,
            'elements_before' => LayoutSnapshotMath::countByType($snapshots->decodeLayout($kind, $current['fields'])),
            'elements_after' => LayoutSnapshotMath::countByType($snapshots->decodeLayout($kind, $fields)),
        ];
        $warnings = [];

        if (!$inHistory) {
            $warnings[] = 'The current state was not left by any snapshot still kept: it came from the Builder, another path, or a purged snapshot. The restore overwrites it.';
        }

        if (isset($current['record'], $current['layout_field']) && is_string($row['rest_fingerprint'] ?? null)) {
            $partial = !hash_equals($row['rest_fingerprint'], LayoutSnapshotMath::restFingerprint($current['record'], $current['layout_field'], $kind));
            $preview['partial_restore'] = $partial;

            if ($partial) {
                $warnings[] = "Only {$current['layout_field']} is restored. The name, conditions, language or status changed since the snapshot and stay as they are now.";
            }
        }

        $source = is_array($row['payload']['source'] ?? null) ? $row['payload']['source'] : null;

        if ($source !== null && ($source['scoping_intended'] ?? false) === true) {
            $preview['translation_source'] = $source;
            $warnings[] = ($source['scoping_confirmed'] ?? null) === true
                ? "template/translate also limited source template {$source['key']} to its language. The restore does not undo that."
                : "template/translate meant to limit source template {$source['key']} to its language, and whether it did is unknown. The restore does not undo it.";
        }

        if ($warnings !== []) {
            $preview['warnings'] = $warnings;
        }

        return $preview;
    }
}
