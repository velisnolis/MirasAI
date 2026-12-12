<?php

declare(strict_types=1);

namespace Mirasai\Library\Tool;

use Joomla\CMS\Language\Associations;

class MenuItemListTool extends AbstractTool
{
    public function getName(): string
    {
        return 'menu/item-list';
    }

    public function getDescription(): string
    {
        return 'List Joomla site menu items in tree order with language peers, checkout status and the ETag for menu/item-save.';
    }

    public function getInputSchema(): array
    {
        return ['type' => 'object', 'properties' => [
            'menutype' => ['type' => 'string'],
            'id' => ['type' => 'integer'],
        ]];
    }

    public function handle(array $arguments): array
    {
        $state = $this->state();
        $items = [];
        foreach ($state['items'] as $row) {
            if ((isset($arguments['menutype']) && $row['menutype'] !== $arguments['menutype'])
                || (isset($arguments['id']) && (int) $row['id'] !== $arguments['id'])) {
                continue;
            }
            $items[] = $row;
        }

        return ['items' => $items, 'etag' => $state['etag'], 'associations_enabled' => $state['enabled']];
    }

    // Read the complete association context, including peers in other language menus.
    protected function state(bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $rows = $this->db->setQuery(
            'SELECT id, client_id, access, menutype, title, alias, link, type, component_id, parent_id, language, published, checked_out, home, lft, rgt'
            . ' FROM #__menu WHERE client_id = 0 AND id > 1 ORDER BY lft' . $suffix
        )->loadAssocList('id');
        $keys = $this->db->setQuery(
            "SELECT id, " . $this->db->quoteName('key') . " FROM #__associations WHERE context = 'com_menus.item' ORDER BY id" . $suffix
        )->loadAssocList('id');
        $groups = [];
        foreach ($keys as $id => $entry) {
            $groups[$entry['key']][] = (int) $id;
        }
        foreach ($rows as $id => &$row) {
            $group = isset($keys[$id]) ? $groups[$keys[$id]['key']] : [];
            $row['associations'] = array_values(array_diff($group, [(int) $id]));
        }
        unset($row);
        $enabled = Associations::isEnabled();

        return ['items' => $rows, 'enabled' => $enabled, 'etag' => hash('sha256', serialize([$rows, $enabled]))];
    }
}
