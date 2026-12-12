<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

class MenuItemListTool extends AbstractTool
{
    public function getName(): string
    {
        return 'menu/item-list';
    }
    public function getDescription(): string
    {
        return 'List classic menus, or pass menu_id for a tree including drafts and the ETag for menu/item-save.';
    }
    public function getInputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['menu_id' => ['type' => 'integer']]];
    }
    public function handle(array $arguments): array
    {
        if (!isset($arguments['menu_id'])) {
            $menus = [];
            foreach (wp_get_nav_menus(['hide_empty' => false]) as $menu) {
                $menus[] = ['menu_id' => (int) $menu->term_id, 'name' => $menu->name];
            }
            return ['menus' => $menus];
        }
        $id = $arguments['menu_id'];
        if (!is_int($id) || $id < 1 || !wp_get_nav_menu_object($id)) {
            return ['error' => 'Choose an existing classic menu.', 'code' => 'menu_not_found'];
        }
        $items = wp_get_nav_menu_items($id, [
            'post_status' => ['draft', 'publish'],
            'output' => 'OBJECT',
            'suppress_filters' => true,
        ]);
        if (!is_array($items)) {
            return ['error' => 'Could not load menu.', 'code' => 'menu_unavailable'];
        }
        $rows = [];
        foreach ($items as $item) {
            $rows[] = [
                'id' => (int) $item->ID,
                'parent_id' => (int) $item->menu_item_parent,
                'title' => $item->title,
                'type' => $item->type,
                'object' => $item->object,
                'object_id' => (int) $item->object_id,
                'link' => $item->url,
                'position' => (int) $item->menu_order,
                'status' => $item->post_status,
            ];
        }
        usort($rows, fn($a, $b) => [$a['position'], $a['id']] <=> [$b['position'], $b['id']]);
        return ['menu_id' => $id, 'items' => $rows, 'etag' => hash('sha256', serialize([$id, $rows]))];
    }
}
