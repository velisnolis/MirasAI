<?php

declare(strict_types=1);

namespace Mirasai\Library\Tool;

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;

final class MenuItemSaveTool extends MenuItemListTool
{
    public function getName(): string
    {
        return 'menu/item-save';
    }

    public function getDescription(): string
    {
        return 'Create a draft URL or article link, update publication, title or URL, order after a sibling, or associate a complete group of languages. Pass menu/item-list etag as if_match. Preview first. An empty associations array detaches this item only.';
    }

    public function getPermissions(): array
    {
        return ['risk_level' => self::RISK_GUARDED_WRITE, 'idempotent' => false];
    }

    public function getInputSchema(): array
    {
        return ['type' => 'object', 'required' => ['operation', 'if_match'], 'properties' => [
            'operation' => ['type' => 'string', 'enum' => ['create', 'update', 'order', 'associate']],
            'if_match' => ['type' => 'string'],
            'id' => ['type' => 'integer'],
            'menutype' => ['type' => 'string'],
            'language' => ['type' => 'string'],
            'parent_id' => ['type' => 'integer'],
            'article_id' => ['type' => 'integer', 'description' => 'For create, supply either article_id or link.'],
            'published' => ['type' => 'integer', 'enum' => [0, 1], 'description' => 'For update only.'],
            'title' => ['type' => 'string'],
            'alias' => ['type' => 'string', 'description' => 'Required with title and menutype for create. Lowercase ASCII letters, digits and hyphens.'],
            'link' => ['type' => 'string', 'description' => 'Absolute HTTP(S), root-relative path or fragment.'],
            'after_id' => ['type' => 'integer'],
            'associations' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'All peer IDs except id. Use [] to detach.'],
            'dry_run' => ['type' => 'boolean'],
            'preview_token' => ['type' => 'string', 'description' => 'Return the dry run token on confirmation.'],
            'confirm_guarded_write' => ['type' => 'boolean'],
        ]];
    }

    public function handle(array $arguments): array
    {
        $dry = ($arguments['dry_run'] ?? false) === true;
        if (!$dry && ($arguments['confirm_guarded_write'] ?? false) !== true) {
            return ['error' => 'Preview and confirm the menu change.', 'code' => 'guarded_write_confirmation_required'];
        }
        $op = $arguments['operation'] ?? '';
        $id = (int) ($arguments['id'] ?? 0);
        // Joomla's nested-set table takes its own table locks (implicit commit on MySQL).
        $transaction = !$dry && in_array($op, ['associate', 'update'], true);
        if ($transaction) {
            $this->db->transactionStart();
        }
        try {
            $state = $this->state($transaction);
            if ($state['etag'] !== ($arguments['if_match'] ?? '')) {
                return ['error' => 'Re-read menu/item-list and review the new tree.', 'code' => 'stale_etag'];
            }
            $plan = $this->plan($arguments, $state);
            if (isset($plan['error']) || $dry) {
                return $plan + ['dry_run' => $dry, 'etag' => $state['etag']];
            }
            if ($op === 'associate') {
                $this->associate($plan['groups']);
            } elseif ($op === 'update') {
                $change = (object) (['id' => $id] + $plan['fields']);
                $this->db->updateObject('#__menu', $change, 'id');
            } else {
                $table = Table::getInstance('Menu', 'JTable', ['dbo' => $this->db]);
                if ($op === 'create') {
                    foreach ($plan['fields'] as $key => $value) {
                        $table->$key = $value;
                    }
                    $table->setLocation($table->parent_id, 'last-child');
                    if (!$table->check() || !$table->store()) {
                        throw new \RuntimeException('Joomla refused menu creation.');
                    }
                    $id = (int) $table->id;
                } elseif (!$table->load($id) || !$table->moveByReference($plan['after_id'], 'after', $id)) {
                    throw new \RuntimeException('Joomla refused sibling ordering.');
                }
            }

            $after = $this->state();
            $item = $after['items'][$id] ?? null;
            if (!$item || !self::verified($plan, $after['items'], $id)) {
                throw new \RuntimeException('Read-back did not match the preview.');
            }
            if ($transaction) {
                $this->db->transactionCommit();
                $transaction = false;
            }
        } catch (\Throwable $e) {
            return ['error' => 'Menu change not verified. Read menu/item-list before retrying.', 'code' => 'menu_write_failed',
                'id' => $id, 'possibly_written' => !$transaction && !$dry];
        } finally {
            if ($transaction) {
                $this->db->transactionRollback();
            }
        }

        $warnings = [];
        foreach (['com_menus', 'mod_menu', 'page'] as $group) {
            try {
                Factory::getCache($group)->clean();
            } catch (\Throwable $e) {
                $warnings[] = $group;
            }
        }

        return ['dry_run' => false, 'item' => $item, 'new_etag' => $after['etag'], 'cache_failures' => $warnings];
    }

    private function plan(array $args, array $state): array
    {
        $op = $args['operation'] ?? '';
        $allowed = [
            'create' => ['title', 'link', 'language', 'alias', 'menutype', 'parent_id', 'article_id'],
            'update' => ['id', 'title', 'link', 'published'],
            'order' => ['id', 'after_id'],
            'associate' => ['id', 'associations'],
        ];
        $invalid = ['error' => 'Check the operation, item IDs and fields. Read menu/item-list first.', 'code' => 'invalid_menu_change'];
        if (!isset($allowed[$op]) || array_diff(array_keys($args), $allowed[$op], ['operation', 'if_match', 'dry_run', 'confirm_guarded_write'])) {
            return $invalid;
        }
        $rows = $state['items'];
        $id = (int) ($args['id'] ?? 0);
        $row = $rows[$id] ?? null;
        if ($op !== 'create' && (!$row || $row['checked_out'] || (int) $row['published'] < 0)) {
            return $invalid;
        }
        $fields = array_intersect_key($args, array_flip(['title', 'link', 'published']));
        if (isset($fields['title']) && (trim($fields['title']) === '' || mb_strlen($fields['title']) > 255 || strpbrk($fields['title'], '<>') !== false)) {
            return $invalid;
        }
        if (isset($fields['link']) && (($row && $row['type'] !== 'url') || strlen($fields['link']) > 1024
            || !preg_match('~^(?:https?://[^/]|/(?!/)|#)~i', $fields['link']) || preg_match('/[\x00-\x20<>"\\\\]/', $fields['link']))) {
            return $invalid;
        }
        if (isset($fields['published'])) {
            if (!in_array($fields['published'], [0, 1], true) || !empty($row['home'])) return $invalid;
            if ($fields['published'] && (int) $row['parent_id'] !== 1 && (int) ($rows[$row['parent_id']]['published'] ?? 0) !== 1) return $invalid;
            foreach ($rows as $child) {
                if (!$fields['published'] && (int) $child['parent_id'] === $id && (int) $child['published'] === 1) {
                    return ['error' => 'Unpublish child items first.', 'code' => 'published_children'];
                }
            }
        }
        if ($op === 'create') {
            $parent = (int) ($args['parent_id'] ?? 1);
            $menu = $args['menutype'] ?? '';
            $lang = $args['language'] ?? '*';
            $alias = $args['alias'] ?? '';
            $articleId = $args['article_id'] ?? null;
            if (isset($fields['link']) === isset($articleId) || !isset($fields['title'])) return $invalid;
            if (isset($articleId)) {
                if (!is_int($articleId) || $articleId < 1) return $invalid;
                $language = $this->db->setQuery('SELECT language FROM #__content WHERE state >= 0 AND id=' . $articleId)->loadResult();
                if (!$language || !in_array($language, ['*', $lang], true)) return $invalid;
                $fields['link'] = 'index.php?option=com_content&view=article&id=' . $articleId;
            }
            if (count($fields) !== 2 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $alias) || strlen($alias) > 255
                || ($parent !== 1 && (($rows[$parent]['menutype'] ?? null) !== $menu || $rows[$parent]['checked_out']
                    || (int) $rows[$parent]['published'] < 0 || !in_array($rows[$parent]['language'], ['*', $lang], true)))
                || !$this->db->setQuery('SELECT id FROM #__menu_types WHERE client_id=0 AND menutype=' . $this->db->quote($menu))->loadResult()
                || ($lang !== '*' && !$this->db->setQuery('SELECT lang_id FROM #__languages WHERE published=1 AND lang_code=' . $this->db->quote($lang))->loadResult())) {
                return $invalid;
            }
            foreach ($rows as $other) {
                if ((int) $other['parent_id'] === $parent && $other['alias'] === $alias) {
                    return ['error' => 'Use another alias under this parent.', 'code' => 'alias_collision'];
                }
            }
            if (isset($articleId)) {
                $fields['component_id'] = (int) \Joomla\CMS\Component\ComponentHelper::getComponent('com_content')->id;
                $fields['type'] = 'component';
            }
            return ['fields' => $fields + ['alias' => $alias, 'menutype' => $menu, 'parent_id' => $parent,
                'language' => $lang, 'published' => 0, 'type' => 'url', 'client_id' => 0, 'access' => 1]];
        }
        $plan = ['before' => $row];
        if ($op === 'update') {
            return $fields ? $plan + ['fields' => $fields] : $invalid;
        }
        if ($op === 'order') {
            $after = (int) ($args['after_id'] ?? 0);
            $peer = $rows[$after] ?? null;
            return $peer && !$peer['checked_out'] && (int) $peer['published'] >= 0 && $id !== $after && $peer['parent_id'] === $row['parent_id']
                && $peer['menutype'] === $row['menutype'] ? $plan + ['after_id' => $after] : $invalid;
        }

        if (!$state['enabled']) {
            return ['error' => 'Enable Language Filter and item associations first.', 'code' => 'associations_disabled'];
        }

        return self::groups($rows, $id, $args['associations'] ?? null) + $plan;
    }

    /** Never split a peer's existing group implicitly. Only [] detaches the selected item. */
    private static function groups(array $rows, int $id, mixed $peers): array
    {
        $invalid = ['error' => 'Supply a complete group with one unlocked item per language, or [] to detach.', 'code' => 'invalid_associations'];
        if (!is_array($peers) || !array_is_list($peers)) {
            return $invalid;
        }
        $old = $rows[$id]['associations'];
        $members = [$id, ...($peers ?: $old)];
        $languages = [];
        foreach ($members as $member) {
            if (!is_int($member) || !isset($rows[$member])) {
                return $invalid;
            }
            $row = $rows[$member];
            $lang = $row['language'];
            if ($lang === '*' || isset($languages[$lang]) || $row['checked_out'] || (int) $row['published'] < 0
                || array_diff($row['associations'], $members)) {
                return $invalid;
            }
            $languages[$lang] = true;
        }

        return ['groups' => $peers ? [$members] : [[$id], $old]];
    }

    private function associate(array $groups): void
    {
        $ids = implode(',', array_map('intval', array_merge(...$groups)));
        $this->db->setQuery("DELETE FROM #__associations WHERE context='com_menus.item' AND id IN ($ids)")->execute();
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $key = bin2hex(random_bytes(16));
            foreach ($group as $id) {
                $entry = (object) ['id' => $id, 'context' => 'com_menus.item', 'key' => $key];
                $this->db->insertObject('#__associations', $entry);
            }
        }
    }

    private static function verified(array $plan, array $rows, int $id): bool
    {
        foreach ($plan['fields'] ?? [] as $name => $value) {
            if ((string) ($rows[$id][$name] ?? null) !== (string) $value) {
                return false;
            }
        }
        if (isset($plan['after_id']) && (int) $rows[$id]['lft'] !== (int) $rows[$plan['after_id']]['rgt'] + 1) {
            return false;
        }
        if (!isset($plan['groups'])) {
            return $rows[$id]['associations'] === ($plan['before']['associations'] ?? []);
        }
        foreach ($plan['groups'] as $group) {
            foreach ($group as $member) {
                $expected = array_values(array_diff($group, [$member]));
                sort($expected);
                if (($rows[$member]['associations'] ?? null) !== $expected) {
                    return false;
                }
            }
        }
        return true;
    }
}
