<?php
declare(strict_types=1);

use Mirasai\WordPress\Tool\MenuItemListTool;
use Mirasai\WordPress\Tool\MenuItemSaveTool;

spl_autoload_register(function ($class) {
    $file = __DIR__ . '/../packages/mirasai-wp/src/Tool/' . basename(str_replace('\\', '/', $class)) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
function verify($ok, $what)
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
    echo "[PASS] $what\n";
}
function wp_get_nav_menu_object($id)
{
    return $id === 7 ? (object) ['term_id' => 7, 'name' => 'Test'] : false;
}
function wp_get_nav_menus()
{
    return [wp_get_nav_menu_object(7)];
}
function wp_get_nav_menu_items($id, $args)
{
    return array_values($GLOBALS['items']);
}
function is_wp_error($v)
{
    return false;
}
function esc_url_raw($v)
{
    return $v;
}
function wp_slash($v)
{
    return $v;
}
function wp_update_post($data)
{
    $p = $GLOBALS['items'][$data['ID']];
    if (isset($data['post_title'])) {
        $p->title = $data['post_title'];
    }
    if (isset($data['menu_order'])) {
        $p->menu_order = $data['menu_order'];
    }
    return $p->ID;
}
$items = [];
foreach ([1, 2, 3] as $i) {
    $items[$i] = (object) [
        'ID' => $i,
        'menu_item_parent' => 0,
        'title' => 'Test',
        'type' => 'custom',
        'url' => '#a',
        'menu_order' => $i,
        'post_status' => 'draft',
        'object_id' => $i,
        'object' => 'custom',
    ];
}
$list = new MenuItemListTool();
$save = new MenuItemSaveTool();
$menu = ['menu_id' => 7];
$state = $list->handle($menu);
$args = $menu + ['operation' => 'update', 'id' => 1, 'title' => 'New', 'if_match' => $state['etag']];
verify(isset($save->handle($args)['error']), 'confirmation required');
verify(
    !isset($save->handle($args + ['dry_run' => true])['error']) && $list->handle($menu) === $state,
    'menu preview preserves tree',
);
verify(
    isset($save->handle(['link' => 'javascript:bad'] + $args + ['dry_run' => true])['error']),
    'unsafe link blocked',
);
$result = $save->handle($args + ['confirm_guarded_write' => true]);
verify(($result['item']['title'] ?? '') === 'New', 'menu update verified');
verify(($save->handle($args + ['dry_run' => true])['code'] ?? '') === 'stale_etag', 'menu conflict refused');

function get_post($id)
{
    return (object) ['ID' => $id, 'post_type' => 'post', 'post_status' => 'draft'];
}
function acf_get_field_groups($filter)
{
    return [['key' => 'group_test']];
}
function acf_get_fields($group)
{
    return [
        [
            'name' => 'color',
            'key' => 'field_x',
            'type' => 'select',
            'choices' => ['r' => 'Red', 'g' => 'Green'],
            'label' => 'Color',
        ],
        ['name' => 'group', 'key' => 'field_y', 'type' => 'repeater', 'label' => 'Nested'],
    ];
}
function get_field($key, $id, $format)
{
    return $GLOBALS['color'] ?? null;
}
function update_field($key, $value, $id)
{
    $GLOBALS['color'] = $value;
    return true;
}
function acf_get_field($key)
{
    return ['key' => $key];
}
function acf_validate_value($value, $field, $key)
{
    return true;
}
$fields = new \Mirasai\WordPress\Tool\FieldsListTool();
$edit = new \Mirasai\WordPress\Tool\FieldsUpdateTool();
$post = ['post_id' => 8];
$state = $fields->handle($post);
verify(
    count($state['fields']) === 2 && !$state['fields'][1]['writable'],
    'discover empty fields and flag complex types',
);
$change = $post + ['field' => 'field_x', 'value' => 'g', 'if_match' => $state['etag']];
verify(isset($edit->handle(['value' => 'x', 'dry_run' => true] + $change)['error']), 'unknown choice blocked');
verify(isset($edit->handle(['field' => 'field_y', 'dry_run' => true] + $change)['error']), 'complex field blocked');
verify(
    !isset($edit->handle($change + ['dry_run' => true])['error']) && $fields->handle($post) === $state,
    'field preview preserves state',
);
verify(
    ($edit->handle($change + ['confirm_guarded_write' => true])['new_etag'] ?? null) ===
        $fields->handle($post)['etag'] && $color === 'g',
    'read back ACF write',
);
verify(($edit->handle($change + ['dry_run' => true])['code'] ?? '') === 'stale_etag', 'field conflict refused');
$items[1]->type = 'post_type';
$items[1]->object = 'page';
$convert = [
    'menu_id' => 7,
    'id' => 1,
    'operation' => 'convert',
    'link' => '#inici',
    'title' => 'Inici',
    'if_match' => $list->handle($menu)['etag'],
    'dry_run' => true,
];
verify(
    ($save->handle($convert)['fields']['type'] ?? '') === 'custom',
    'explicit preview for converting a page into a custom link',
);
verify(isset($save->handle(['operation' => 'update'] + $convert)['error']), 'plain update cannot disconnect page');
