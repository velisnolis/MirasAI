<?php

declare(strict_types=1);

namespace Mirasai\Plugin\Mirasai\Yootheme\Tool;

use Mirasai\Library\Tool\YooThemeElementNavigator;

final class TemplateElementTransferTool extends AbstractTemplateElementWriteTool
{
    public function getName(): string
    {
        return 'template/element-transfer';
    }

    public function getDescription(): string
    {
        return 'Copy or move a subtree to another Builder layout on this site. Give one source selector and one destination selector, with both ETags. Preview first. A move writes and verifies the destination before removing the source. Check dynamic sources in their new context.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => $this->targetSelectorSchema() + [
                'path' => ['type' => 'string'],
                'if_match' => ['type' => 'string', 'description' => 'Source ETag.'],
                'operation' => ['type' => 'string', 'enum' => ['copy', 'move']],
                'destination' => ['type' => 'object', 'properties' => $this->targetSelectorSchema(), 'additionalProperties' => false],
                'destination_if_match' => ['type' => 'string'],
                'parent_path' => ['type' => 'string', 'description' => 'Destination parent. Use root for a section.'],
                'position' => ['type' => 'string', 'enum' => ['append', 'prepend']],
                'dry_run' => ['type' => 'boolean'],
                'preview_token' => ['type' => 'string', 'description' => 'Return the dry run token on confirmation.'],
                'confirm_guarded_write' => ['type' => 'boolean'],
            ],
            'required' => ['path', 'if_match', 'operation', 'destination', 'destination_if_match', 'parent_path'],
        ];
    }

    private function selector(array $args): ?array
    {
        $target = array_intersect_key($args, $this->targetSelectorSchema());
        if (count($target) !== 1) {
            return null;
        }
        $key = array_key_first($target);
        $id = $target[$key];
        if ($this->targetSelectorSchema()[$key]['type'] === 'integer') {
            return is_int($id) && $id > 0 ? $target : null;
        }

        return is_string($id) && trim($id) !== '' ? [$key => trim($id)] : null;
    }

    public function handle(array $arguments): array
    {
        $source = $this->selector($arguments);
        $dest = $this->selector((array) ($arguments['destination'] ?? []));
        $op = $arguments['operation'] ?? '';
        $path = trim((string) ($arguments['path'] ?? ''));
        $parent = trim((string) ($arguments['parent_path'] ?? ''));
        $position = $arguments['position'] ?? 'append';
        $dry = ($arguments['dry_run'] ?? false) === true;
        if (!$source || !$dest || $dest === $source || !in_array($op, ['copy', 'move'], true)
            || !in_array($position, ['prepend', 'append'], true) || !$parent || !$path || $path === 'root') {
            return ['error' => 'Select two distinct layouts, a non-root source and a destination parent.', 'code' => 'invalid_transfer'];
        }
        if (!$dry && ($arguments['confirm_guarded_write'] ?? false) !== true) {
            return ['error' => 'Preview both layouts and confirm the transfer.', 'code' => 'guarded_write_confirmation_required'];
        }

        $reader = new TemplateElementReadTool();
        $request = $arguments;
        unset($request['dry_run'], $request['confirm_guarded_write']);
        $write = $dest + [
            'if_match' => $arguments['destination_if_match'] ?? '',
            'dry_run' => $dry, 'confirm_guarded_write' => !$dry, 'transfer' => $request,
        ];
        $remove = $source + [
            'path' => $path, 'if_match' => $arguments['if_match'] ?? '',
            'dry_run' => $dry, 'confirm_guarded_write' => !$dry, 'transfer' => $request,
        ];

        // A completed move no longer has a source at the original path.
        if (!$dry && $op === 'move') {
            $root = $reader->handle($source + ['path' => 'root']);
            if (isset($root['error'])) {
                return $root;
            }
            if ($root['etag'] !== $remove['if_match']) {
                $other = $reader->handle($dest + ['path' => 'root']);
                $removed = $this->replay($remove, $root['storage'], (string) reset($source), $root['etag']);
                $added = isset($other['etag']) ? $this->replay($write, $other['storage'], (string) reset($dest), $other['etag']) : null;
                if ($removed && $added) {
                    return ['already_applied' => true, 'operation' => 'move', 'would_change' => false,
                        'dry_run' => false, 'destination' => $added, 'removal' => $removed];
                }
                return ['error' => 'Re-read both layouts before moving.', 'code' => 'stale_etag'];
            }
        }

        $from = $reader->handle($source + ['path' => $path, 'include_children' => true]);
        if (isset($from['error'])) {
            return $from;
        }
        if ($from['etag'] !== ($arguments['if_match'] ?? null)) {
            return ['error' => 'Re-read the source layout before transferring.', 'code' => 'stale_etag'];
        }
        $element = $from['element'];
        $element['props'] ??= [];
        if ($rejected = $this->rejectInvalidTree($element)) {
            return $rejected;
        }
        $delete = new TemplateElementDeleteTool();
        if ($op === 'move') {
            $check = $delete->handle(['dry_run' => true] + $remove);
            if (isset($check['error'])) {
                return $check;
            }
        }

        $added = $this->mutateTemplateElement($write, function (array $layout) use ($element, $parent, $position): array {
            $nav = new YooThemeElementNavigator();
            $target = $nav->findElement($layout, $parent);
            if (!$target) {
                return ['error' => 'Destination parent not found.', 'code' => 'parent_not_found'];
            }
            $type = $element['type'];
            $container = $target['element']['type'] ?? 'layout';
            $rules = ['layout' => ['section'], 'fragment' => ['row', 'section'], 'section' => ['row'], 'row' => ['column']];
            if (isset($rules[$container]) ? !in_array($type, $rules[$container], true)
                : in_array($type, ['section', 'row', 'column', 'layout', 'fragment'], true)) {
                return ['error' => 'Invalid Builder parent for this element.', 'code' => 'invalid_placement'];
            }
            if (str_ends_with($type, '_item') && $type !== $container . '_item') {
                return ['error' => 'Transfer the item into its matching collection.', 'code' => 'invalid_placement'];
            }
            $ids = self::ids($element);
            if (array_intersect($ids, self::ids($layout)) || count($ids) !== count(array_unique($ids))) {
                return ['error' => 'Resolve duplicate element IDs before transferring.', 'code' => 'id_collision'];
            }
            $result = $nav->addElement($layout, $parent, $element, $position);
            if (isset($result['error'])) {
                return $result;
            }
            return ['layout' => $result['layout'], 'path' => $result['metadata']['path'], 'type' => $type];
        });
        if (isset($added['error'])) {
            return $added;
        }
        if (!empty($added['already_applied'])) {
            if ($op === 'move') {
                return ['error' => 'Destination already written. Inspect both layouts before removing the source.',
                    'code' => 'partial_move', 'destination' => $added];
            }
            return ['operation' => 'copy', 'already_applied' => true, 'would_change' => false,
                'dry_run' => false, 'destination' => $added];
        }

        $result = ['operation' => $op, 'dry_run' => $dry, 'source' => $source, 'destination' => $added];
        if ($dry) {
            return $result + ['source_preview' => $check ?? null];
        }

        // Two stores may be involved. A partial move must never be retried as another insert.
        try {
            $saved = $reader->handle($dest + ['path' => $added['path'], 'include_children' => true]);
            if (($saved['etag'] ?? null) === $added['new_etag'] && ($saved['element'] ?? null) === $element) {
                if ($op === 'copy') {
                    return $result;
                }
                $removed = $this->mutateTemplateElement($remove, static fn (array $layout): array =>
                    $delete->applyToLayout($layout, ['path' => $path])
                );
                if (!isset($removed['error'])) {
                    return $result + ['removal' => $removed];
                }
                $result['removal'] = $removed;
            }
        } catch (\Throwable $e) {
            $result['verification_failed'] = true;
        }

        return $result + [
            'error' => 'Transfer incomplete. Inspect both layouts and snapshots before retrying.',
            'code' => $op === 'move' ? 'partial_move' : 'copy_verification_failed',
        ];
    }

    private static function ids(array $element): array
    {
        $ids = [];
        foreach ([$element['id'] ?? '', $element['props']['id'] ?? ''] as $id) {
            if (is_string($id) && trim($id) !== '') {
                $ids[] = trim($id);
            }
        }
        foreach ($element['children'] ?? [] as $child) {
            array_push($ids, ...self::ids($child));
        }
        return $ids;
    }
}
