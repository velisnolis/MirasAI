<?php
declare(strict_types=1);

namespace Mirasai\Library\Mcp;

use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;

final class ClientStore
{
    private const KEY = 'mirasai.access';

    private static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    public static function changes(?int $author, ?string $id = null, bool $style = false): array
    {
        $db = self::db();
        $prefix = $style ? 'mirasai.style.' : 'mirasai.change.';
        $where = $id ? 'profile_key='.$db->quote($prefix.$id) : 'profile_key LIKE '.$db->quote($prefix.'%');
        if ($author) $where .= ' AND user_id='.$author;
        return $db->setQuery('SELECT profile_value FROM #__user_profiles WHERE '.$where.' ORDER BY ordering DESC,profile_key DESC', 0, 100)->loadColumn();
    }

    public static function persist(array $change, ?string $expected = null, bool $style = false): bool
    {
        $db = self::db();
        $key = ($style ? 'mirasai.style.' : 'mirasai.change.').$change['change_id'];
        $value = json_encode($change, JSON_THROW_ON_ERROR);
        if (strlen($value) > 60000) return false;
        if ($expected === null) {
            $row = (object) ['user_id'=>$change['author'],'profile_key'=>$key,'profile_value'=>$value,'ordering'=>time()];
            return $db->insertObject('#__user_profiles', $row);
        }
        $db->setQuery('UPDATE #__user_profiles SET profile_value='.$db->quote($value)
            .' WHERE user_id='.(int)$change['author'].' AND profile_key='.$db->quote($key)
            .' AND BINARY profile_value='.$db->quote($expected))->execute();
        return $db->getAffectedRows() === 1;
    }

    public static function styleSite(): string
    {
        return rtrim(\Joomla\CMS\Uri\Uri::root(), '/');
    }

    public static function styleRoot(): string
    {
        return rtrim(JPATH_ROOT, '/');
    }

    public static function reviewer(): int
    {
        if (!class_exists(Factory::class)) return 0;
        $user = Factory::getApplication()->getIdentity();
        return $user && !$user->guest && $user->authorise('core.admin') ? (int) $user->id : 0;
    }

    public static function read(int $id): array
    {
        $db = self::db();
        $raw = $db->setQuery('SELECT profile_value FROM #__user_profiles WHERE profile_key=' . $db->quote(self::KEY) . ' AND user_id=' . $id)->loadResult();
        return $raw === null ? [] : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    }

    public static function ids(): array
    {
        $db = self::db();
        return array_map('intval', $db->setQuery('SELECT user_id FROM #__user_profiles WHERE profile_key=' . $db->quote(self::KEY))->loadColumn());
    }

    public static function save(int $id, array $policy): void
    {
        $db = self::db();
        $where = ' WHERE profile_key=' . $db->quote(self::KEY) . ' AND user_id=' . $id;
        if (!$policy) {
            $db->setQuery('DELETE FROM #__user_profiles' . $where)->execute();
        } else {
            $value = json_encode($policy, JSON_THROW_ON_ERROR);
            if (self::read($id)) {
                $db->setQuery('UPDATE #__user_profiles SET profile_value=' . $db->quote($value) . $where)->execute();
            } else {
                $row = (object) ['user_id'=>$id, 'profile_key'=>self::KEY, 'profile_value'=>$value, 'ordering'=>1];
                $db->insertObject('#__user_profiles', $row);
            }
        }
        if (self::read($id) !== $policy) {
            throw new \RuntimeException('Access not saved.');
        }
    }

    public static function choices(string $kind, string $query): array
    {
        $db = self::db();
        $like = $db->quote('%'.$db->escape($query, true).'%', false);
        $sql = match ($kind) {
            'user_id' => "SELECT id,name AS title,username FROM #__users WHERE block=0 AND requireReset=0
                AND (name LIKE $like OR username LIKE $like) AND id NOT IN
                (SELECT user_id FROM #__user_profiles WHERE profile_key=".$db->quote(self::KEY).")",
            'ids','exclude' => "SELECT a.id,a.title FROM #__content a JOIN #__categories c ON c.id=a.catid
                WHERE c.published=1 AND a.state IN (0,1) AND a.title LIKE $like",
            'categories' => "SELECT id,title FROM #__categories WHERE extension='com_content' AND published=1 AND title LIKE $like",
            'fields' => "SELECT id,title FROM #__fields WHERE context='com_content.article' AND state=1 AND title LIKE $like",
            default => null,
        };
        if (!$sql) return [];
        $items = [];
        foreach ($db->setQuery($sql.' ORDER BY title,id', 0, 30)->loadObjectList() as $row) {
            if ($kind === 'user_id' && !self::user((int) $row->id)) continue;
            $items[$row->id] = $row->title.(isset($row->username) ? ' ('.$row->username.')' : '');
        }
        return $items;
    }

    public static function user(int $id): ?User
    {
        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id);
        return (int) $user->id === $id && !$user->block && !$user->guest && !$user->requireReset
            && $user->authorise('core.login.site') ? $user : null;
    }

    /** Apply native permissions and exclusions before counting or returning any records. */
    public static function contentList(ClientAccess $grant, array $args): array
    {
        $limit = $args['limit'] ?? 20;
        $items = [];
        $ids = implode(',', array_map('intval', $grant->policy['ids'])) ?: '0';
        $cats = implode(',', array_map('intval', $grant->policy['categories'])) ?: '0';
        $sql = "SELECT id, title, state, language FROM #__content WHERE (id IN ($ids) OR catid IN ($cats))";
        $after = 0;
        do {
            $rows = self::db()->setQuery($sql . ' AND id > ' . $after . ' ORDER BY id', 0, 100)->loadAssocList();
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                if (!self::allows($grant, $after, 'content/list')) {
                    continue;
                }
                $items[] = ['id'=>$after, 'title'=>$row['title'], 'state'=>(int) $row['state'], 'language'=>$row['language']];
                if (count($items) >= $limit) {
                    break 2;
                }
            }
        } while (count($rows) === 100);
        return ['articles'=>$items,'total'=>count($items)];
    }

    public static function allows(ClientAccess $grant, int $id, string $tool): bool
    {
        $user = Factory::getApplication()->getIdentity();
        $article = self::db()->setQuery('SELECT a.catid,a.access,c.access AS cat_access,a.state,a.created_by FROM #__content a JOIN #__categories c ON c.id=a.catid WHERE c.published=1 AND a.state IN (0,1) AND a.id=' . $id)->loadObject();
        if (!$article || (int) $user->id !== $grant->userId || !$grant->includes($id, [(int)$article->catid])) {
            return false;
        }
        $levels = $user->getAuthorisedViewLevels();
        if (!in_array($article->access, $levels) || !in_array($article->cat_access, $levels)) {
            return false;
        }
        $asset = 'com_content.article.' . $id;
        $edit = $user->authorise('core.edit', $asset);
        if (($tool === 'template/element-list' && $grant->policy['role'] === 'viewer')
            || str_starts_with($tool, 'seo/') || in_array($tool, ['content/read','content/list','fields/list','template/read','template/element-read'], true)) {
            return $edit || (int) $article->state === 1;
        }
        return $edit && ($tool !== 'content/update' || $user->authorise('core.edit.state', $asset));
    }

    public static function compiledCss(array $compiled): array
    {
        $response = ['compiled_css'=>null, 'compiled_css_status'=>'missing'];
        if (empty($compiled['present'])) {
            return $response;
        }
        $root = realpath(JPATH_ROOT . '/templates/yootheme');
        $file = basename((string) ($compiled['file'] ?? ''));
        $path = $root . '/css/' . $file;
        if (!$root || !preg_match('/^theme(?:\.[A-Za-z0-9_-]+)?\.css$/D', $file)
            || realpath($path) !== $path || !is_file($path) || !is_readable($path)) {
            $response['compiled_css_status'] = 'unavailable';
            return $response;
        }
        $css = file_get_contents($path, false, null, 0, 2097153);
        if ($css === false || strlen($css) > 2097152 || !preg_match('//u', $css)) {
            $response['compiled_css_status'] = 'invalid_or_too_large';
            return $response;
        }
        return ['compiled_css'=>$css, 'compiled_css_status'=>'ok'];
    }

    public static function oauthRead(int $id): ?string
    {
        return self::db()->setQuery("SELECT profile_value FROM #__user_profiles WHERE profile_key='mirasai.oauth' AND user_id=".$id)->loadResult();
    }

    public static function oauthSave(int $id, ?string $before, string $after): bool
    {
        $db = self::db();
        if ($before === null) {
            $row = (object) ['user_id'=>$id,'profile_key'=>'mirasai.oauth','profile_value'=>$after,'ordering'=>1];
            return $db->insertObject('#__user_profiles',$row);
        }
        $db->setQuery('UPDATE #__user_profiles SET profile_value='.$db->quote($after)
            ." WHERE profile_key='mirasai.oauth' AND user_id=".$id.' AND BINARY profile_value='.$db->quote($before))->execute();
        return $db->getAffectedRows() === 1;
    }
}
