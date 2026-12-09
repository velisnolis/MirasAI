<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/**
 * The layout snapshots that writes left behind, newest first, without their content. See docs/layout-snapshots.md.
 */
class TemplateSnapshotListTool extends TemplateReadTool
{
    private const DEFAULT_LIMIT = 20;

    private const MAX_LIMIT = 100;

    public function getName(): string
    {
        return 'template/snapshot-list';
    }

    public function getDescription(): string
    {
        return 'Lists the snapshots that YOOtheme layout writes saved before writing, newest first, for one target or all. '
            . 'matches_current_state says the target still reads as that write left it. restore_etag is the if_match of template/snapshot-restore. '
            . 'Snapshots older than 30 days, or beyond the newest 20 of a target, are gone.';
    }

    public function getPermissions(): array
    {
        return ['risk_level' => self::RISK_READ];
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => $this->targetSelectorSchema() + [
                'limit' => [
                    'type' => 'integer',
                    'description' => 'At most this many snapshots. Defaults to 20, at most 100.',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(array $arguments): array
    {
        if (!LayoutSnapshotStore::isAvailable()) {
            return [
                'error' => 'The layout snapshot table is missing.',
                'code' => 'snapshot_failed',
                'fix' => 'Reinstall or update the MirasAI plugin so it creates the table.',
            ];
        }

        $filter = self::filter($arguments);

        if (isset($filter['error'])) {
            return $filter;
        }

        $limit = (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $snapshots = new LayoutSnapshots();
        $rows = $snapshots->store()->listFor($filter['storage'], $filter['target_id'], $limit);
        $readEtags = [];
        $restoreEtags = [];
        $items = [];

        foreach ($rows as $row) {
            $target = $row['storage'] . "\n" . $row['target_id'];
            $readEtags[$target] ??= $snapshots->readEtag($row['storage'], $row['target_id']);
            $postStorage = $row['storage'] === 'post' ? LayoutSnapshots::snapshotPostStorage($row['kind'], $row['first_field'] ?? null) : null;
            $fieldsKey = $target . "\n" . $row['kind'] . "\n" . (string) $postStorage;

            if (!array_key_exists($fieldsKey, $restoreEtags)) {
                $current = $row['storage'] === 'post' && $postStorage === null
                    ? null
                    : $snapshots->capture($row['storage'], $row['target_id'], $postStorage);
                $restoreEtags[$fieldsKey] = $current !== null && $current['kind'] === $row['kind']
                    ? LayoutSnapshotMath::restoreEtag($row['kind'], $current['fields'])
                    : null;
            }

            $items[] = [
                'snapshot_id' => $row['id'],
                'storage' => $row['storage'],
                'target_id' => $row['target_id'],
                'kind' => $row['kind'],
                'post_storage' => $postStorage,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z', $row['created_at']),
                'tool' => $row['tool'],
                'client' => $row['client'],
                'user_id' => $row['user_id'],
                'outcome' => $row['outcome'],
                'etag_before' => $row['etag_before'],
                'etag_after' => $row['etag_after'],
                'bytes' => $row['bytes'],
                'matches_current_state' => LayoutSnapshotMath::matchesCurrentState($row['outcome'], $row['etag_after'], $readEtags[$target]),
                'restore_etag' => $restoreEtags[$fieldsKey],
            ];
        }

        return [
            'count' => count($items),
            'limit' => $limit,
            'snapshots' => $items,
            'note' => 'matches_current_state means the target reads as that write left it, not that nothing touched it since. restore_etag is null when the target is gone.',
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{storage: string|null, target_id: string|null}|array{error: string, code: string}
     */
    private static function filter(array $arguments): array
    {
        $key = trim((string) ($arguments['key'] ?? ''));
        $postId = (int) ($arguments['post_id'] ?? 0);
        $widgetId = trim((string) ($arguments['widget_id'] ?? ''));
        $given = array_filter(['template' => $key, 'post' => $postId > 0 ? (string) $postId : '', 'widget' => $widgetId], static fn (string $id): bool => $id !== '');

        if (count($given) > 1) {
            return ['error' => 'Provide at most one of key, post_id, or widget_id.', 'code' => 'ambiguous_target'];
        }

        if ($given === []) {
            return ['storage' => null, 'target_id' => null];
        }

        return ['storage' => (string) array_key_first($given), 'target_id' => (string) reset($given)];
    }
}
