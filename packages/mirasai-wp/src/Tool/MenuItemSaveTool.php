<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

final class MenuItemSaveTool extends MenuItemListTool
{
    public function getName(): string
    {
        return 'menu/item-save';
    }
    public function getDescription(): string
    {
        return 'Preview a draft custom link, title or custom URL update, explicit page-to-link conversion, draft/publish change, or move after a sibling in a classic menu. Confirm with preview_token and the menu/item-list ETag.';
    }
    public function getPermissions(): array
    {
        return ['risk_level' => self::RISK_GUARDED_WRITE, 'idempotent' => false];
    }
    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['operation', 'menu_id', 'if_match'],
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => ['create', 'update', 'convert', 'order']],
                'menu_id' => ['type' => 'integer'],
                'id' => ['type' => 'integer'],
                'parent_id' => ['type' => 'integer'],
                'after_id' => ['type' => 'integer'],
                'title' => ['type' => 'string'],
                'link' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['draft', 'publish']],
                'if_match' => ['type' => 'string'],
                'dry_run' => ['type' => 'boolean'],
                'preview_token' => ['type' => 'string'],
                'confirm_guarded_write' => ['type' => 'boolean'],
            ],
        ];
    }
    public function handle(array $arguments): array
    {
        $dry = ($arguments['dry_run'] ?? false) === true;
        if (!$dry && ($arguments['confirm_guarded_write'] ?? false) !== true) {
            return ['error' => 'Preview and confirm first.', 'code' => 'guarded_write_confirmation_required'];
        }
        $menu = $arguments['menu_id'] ?? 0;
        $state = parent::handle(['menu_id' => $menu]);
        if (isset($state['error'])) {
            return $state;
        }
        if ($state['etag'] !== ($arguments['if_match'] ?? null)) {
            return ['error' => 'Read the menu again.', 'code' => 'stale_etag'];
        }
        $rows = array_column($state['items'], null, 'id');
        $op = $arguments['operation'] ?? '';
        $allowed = [
            'create' => ['title', 'link', 'parent_id'],
            'update' => ['id', 'title', 'link', 'status'],
            'convert' => ['id', 'title', 'link'],
            'order' => ['id', 'after_id'],
        ];
        $invalid = ['error' => 'Review fields, menu membership and sibling order.', 'code' => 'invalid_menu_change'];
        if (
            !isset($allowed[$op]) ||
            array_diff(array_keys($arguments), $allowed[$op], [
                'operation',
                'menu_id',
                'if_match',
                'dry_run',
                'confirm_guarded_write',
            ])
        ) {
            return $invalid;
        }
        $id = $arguments['id'] ?? 0;
        $row = $rows[$id] ?? null;
        $parent = $arguments['parent_id'] ?? 0;
        $fields = array_intersect_key($arguments, array_flip(['title', 'link', 'status']));
        if (
            ($op !== 'create' && !$row) ||
            ($op === 'update' && !$fields) ||
            ($op === 'create' && (count($fields) !== 2 || ($parent !== 0 && !isset($rows[$parent])))) ||
            (isset($fields['title']) && (trim($fields['title']) === '' || strpbrk($fields['title'], '<>') !== false)) ||
            (isset($fields['status']) && !in_array($fields['status'], ['publish', 'draft'], true)) ||
            (isset($fields['link']) &&
                (($row && $row['type'] !== 'custom' && $op !== 'convert') ||
                    !preg_match('~^(?:https?://[^/]|/(?!/)|#)~i', $fields['link']) ||
                    preg_match('/[\x00-\x20<>"\\\\]/', $fields['link'])))
        ) {
            return $invalid;
        }
        if (isset($fields['link']) && esc_url_raw($fields['link']) !== $fields['link']) {
            return $invalid;
        }
        if ($op === 'convert') {
            if (
                $row['type'] !== 'post_type' ||
                $row['object'] !== 'page' ||
                !isset($fields['link'], $fields['title'])
            ) {
                return $invalid;
            }
            $fields += ['type' => 'custom', 'object' => 'custom', 'object_id' => $id];
        }
        if (
            ($fields['status'] ?? null) === 'publish' &&
            $row['parent_id'] &&
            ($rows[$row['parent_id']]['status'] ?? null) !== 'publish'
        ) {
            return $invalid;
        }
        if (($fields['status'] ?? null) === 'draft') {
            foreach ($rows as $item) {
                if ($item['parent_id'] === $id && $item['status'] === 'publish') {
                    return $invalid;
                }
            }
        }
        $order = null;
        if ($op === 'order') {
            $after = $arguments['after_id'] ?? 0;
            if ($id === $after || !isset($rows[$after]) || $rows[$after]['parent_id'] !== $row['parent_id']) {
                return $invalid;
            }
            $tree = [];
            foreach ($rows as $item) {
                if ($item['id'] !== $id) {
                    $tree[$item['parent_id']][] = $item['id'];
                }
                if ($item['id'] === $after) {
                    $tree[$item['parent_id']][] = $id;
                }
            }
            $order = [];
            $walk = function ($pid) use (&$walk, &$order, $tree) {
                foreach ($tree[$pid] ?? [] as $child) {
                    $order[] = $child;
                    $walk($child);
                }
            };
            $walk(0);
            if (count($order) !== count($rows)) {
                return $invalid;
            }
        }
        if ($op === 'create') {
            $fields += ['parent_id' => $parent, 'status' => 'draft'];
        }
        if ($dry) {
            return [
                'dry_run' => true,
                'before' => $row,
                'fields' => $fields,
                'order' => $order,
                'etag' => $state['etag'],
            ];
        }
        try {
            if ($op === 'create') {
                $created = wp_update_nav_menu_item(
                    $menu,
                    0,
                    wp_slash([
                        'menu-item-title' => $fields['title'],
                        'menu-item-url' => $fields['link'],
                        'menu-item-type' => 'custom',
                        'menu-item-status' => 'draft',
                        'menu-item-parent-id' => $parent,
                        'menu-item-position' => 1 + max([0, ...array_column($rows, 'position')]),
                    ]),
                );
                if (is_wp_error($created) || !$created) {
                    throw new \RuntimeException();
                }
                $id = (int) $created;
            } elseif ($order !== null) {
                foreach ($order as $index => $key) {
                    if (
                        $rows[$key]['position'] !== $index + 1 &&
                        is_wp_error(wp_update_post(['ID' => $key, 'menu_order' => $index + 1], true))
                    ) {
                        throw new \RuntimeException();
                    }
                }
            } else {
                $post = ['ID' => $id];
                if (isset($fields['title'])) {
                    $post['post_title'] = $fields['title'];
                }
                if (isset($fields['status'])) {
                    $post['post_status'] = $fields['status'];
                }
                if ($op === 'convert') {
                    foreach (['type', 'object', 'object_id'] as $name) {
                        update_post_meta($id, '_menu_item_' . $name, $fields[$name]);
                    }
                }
                if (isset($fields['link'])) {
                    update_post_meta($id, '_menu_item_url', wp_slash(esc_url_raw($fields['link'])));
                }
                if (is_wp_error(wp_update_post(wp_slash($post), true))) {
                    throw new \RuntimeException();
                }
            }
            $saved = parent::handle(['menu_id' => $menu]);
            $item = array_column($saved['items'], null, 'id')[$id] ?? null;
            if (!$item || ($order !== null && $order !== array_column($saved['items'], 'id'))) {
                throw new \RuntimeException();
            }
            foreach ($fields as $key => $value) {
                if ($item[$key] !== $value) {
                    throw new \RuntimeException();
                }
            }
            return ['dry_run' => false, 'item' => $item, 'new_etag' => $saved['etag']];
        } catch (\Throwable $e) {
            return [
                'error' => 'Read the menu again before retrying.',
                'code' => 'menu_write_failed',
                'possibly_written' => true,
                'id' => $id,
            ];
        }
    }
}
