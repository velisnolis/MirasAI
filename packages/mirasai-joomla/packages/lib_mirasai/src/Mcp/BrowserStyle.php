<?php
declare(strict_types=1);

namespace Mirasai\Library\Mcp;

use Mirasai\Library\Tool\ToolRegistry;

require_once __DIR__.'/Maxcache.php';

final class BrowserStyle
{
    public static function tools(string|ClientAccess|null $grant): array
    {
        if (!$grant instanceof ClientAccess) return [];
        $tools = [];
        foreach (array_intersect(ClientAccess::STYLE,$grant->policy['tools']) as $name) {
            $props = match ($name) {
                'style/propose'=>['if_match'=>['type'=>'string'],'vars'=>['type'=>'object','minProperties'=>1,
                    'properties'=>(object)array_fill_keys($grant->policy['style_vars'],['type'=>'string','pattern'=>'^#[0-9a-fA-F]{6}$']),
                    'additionalProperties'=>false]],
                'style/revert'=>['change_id'=>['type'=>'string']],
                default=>[],
            };
            $tools[] = ['name'=>$name,'description'=>match ($name) {
                'style/read'=>'Read permitted global color overrides and ETag. Null means inherited.',
                'style/propose'=>'Save a site-wide color draft. Open review_url in your browser. Only a separate administrator can publish.',
                'style/history'=>'List your recent style proposals.',
                'style/revert'=>'Draft an inverse change for your last published style. Requires a new review.',
            },'inputSchema'=>['type'=>'object','properties'=>(object)$props,'required'=>array_keys($props),'additionalProperties'=>false],
                'metadata'=>['risk_level'=>$props ? 'guarded_write' : 'read'],'annotations'=>['readOnlyHint'=>!$props]];
        }
        return $tools;
    }

    public static function valid(ClientAccess $grant,array $vars): bool
    {
        if (!$grant->permits('style/propose') || !$vars || array_diff(array_keys($vars),$grant->policy['style_vars'])) return false;
        foreach ($vars as $value) {
            if (!is_string($value) || !preg_match('/^#[a-fA-F0-9]{6}$/D',$value)) return false;
        }
        return true;
    }

    private static function fail(string $code): array
    {
        return ['error'=>'Style proposal unavailable. Check access, active style and version.','code'=>$code];
    }

    private static function sources(ToolRegistry $registry): array
    {
        $s = $registry->get('template/style-sources')?->handle(['include_imports'=>true]);
        if (empty($s['etag']) || empty($s['is_active_style'])) return self::fail($s['code'] ?? 'no_active_style');
        $worker = $s['compile_contract']['worker'];
        $input = array_intersect_key($s,array_flip(['filename','filepath','imports','vars','overrides','desturl','etag','template_style_id']));
        $input['worker'] = $worker;
        $input['sha256'] = hash_file('sha256',ClientStore::styleRoot().'/'.$worker);
        if (!$input['sha256']) return self::fail('worker_unavailable');
        $input['fingerprint'] = hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
        return $input;
    }

    private static function summary(array $row): array
    {
        unset($row['revision'],$row['fingerprint'],$row['hashes']);
        $row['review_url'] = ClientStore::styleSite().'/mirasai/style?id='.$row['change_id'];
        return $row;
    }

    public static function run(ToolRegistry $registry,ClientAccess $grant,string $name,array $args): array
    {
        $schema = array_column(self::tools($grant),'inputSchema','name')[$name] ?? null;
        if (!$schema || array_diff_key($args,(array)$schema['properties']) || array_diff($schema['required'],array_keys($args))) {
            return self::fail('invalid_arguments');
        }
        $author = $grant->userId;
        $revision = hash('sha256',$grant->policy['revision']);
        if ($name==='style/history') {
            $rows = [];
            foreach (ClientStore::changes($author,null,true) as $raw) {
                $row = json_decode($raw,true);
                if ($row['author']===$author && $row['revision']===$revision) $rows[] = self::summary($row);
            }
            return ['changes'=>$rows];
        }
        $s = self::sources($registry);
        if (isset($s['error'])) return $s;
        $less = $s['overrides']['less'];
        $allowed = array_fill_keys($grant->policy['style_vars'],null);
        if ($name==='style/read') {
            return ['etag'=>$s['etag'],'vars'=>array_intersect_key($less,$allowed)+$allowed,'approval'=>'separate_admin'];
        }
        if ($name==='style/revert') {
            $id = $args['change_id'];
            if (!is_string($id) || !preg_match('/^[1-9]\d{0,15}-[a-f0-9]{32}$/D',$id)) return self::fail('invalid_id');
            $old = json_decode(ClientStore::changes($author,$id,true)[0] ?? '[]',true);
            if (($old['author'] ?? null)!==$author || $old['revision']!==$revision || $old['state']!=='published'
                || $old['new_etag']!==$s['etag']) return self::fail('revert_unavailable');
            $patch = $old['before'];
        } else {
            if ($args['if_match']!==$s['etag']) return self::fail('stale_etag');
            $patch = $args['vars'];
            if (!is_array($patch) || !self::valid($grant,$patch)) return self::fail('invalid_color');
        }
        $before = [];
        foreach ($patch as $key=>$value) {
            if (array_key_exists($key,$s['vars'])) return self::fail('fixed_variable');
            $before[$key] = $less[$key] ?? null;
        }
        if ($before===$patch) return self::fail('no_change');
        $row = ['change_id'=>$author.'-'.bin2hex(random_bytes(16)), 'author'=>$author,'revision'=>$revision,
            'created_at'=>gmdate('c'),'state'=>'draft','before'=>$before,'after'=>$patch,'etag'=>$s['etag'],
            'fingerprint'=>$s['fingerprint'],'reverts'=>$id ?? null];
        return ClientStore::persist($row,null,true) ? self::summary($row) : self::fail('save_failed');
    }

    public static function review(ToolRegistry $registry,string $key,int $actor,string $session,?array $post): array
    {
        $raw = ClientStore::changes(null,$key,true)[0] ?? null;
        if (!$raw || !$session) return self::fail('access_denied');
        $row = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        $author = $row['author'];
        $admin = $actor!==$author && $actor===ClientStore::reviewer();
        $policy = ClientStore::read($author);
        if ((!$admin && $actor!==$author) || !ClientStore::user($author) || !$policy
            || $row['revision']!==hash('sha256',$policy['revision']) || !in_array('style/propose',$policy['tools'],true)
            || array_diff(array_keys($row['after']),$policy['style_vars'])) return self::fail('access_denied');
        $action = match (true) {
            $row['state']==='draft' && !$admin && ($policy['mode'] ?? '')!=='draft'=>'submit',
            $row['state']==='submitted' && $admin=>'publish',
            default=>null,
        };
        $token = hash_hmac('sha256',$actor.'|'.$action.'|'.$raw,$session);
        if ($post!==null && (!$action || ($post['action'] ?? '')!==$action || ($post['confirm'] ?? null)!==true
            || !is_string($post['token'] ?? null) || !hash_equals($token,$post['token']))) return self::fail('access_denied');
        if (!in_array($row['state'],['draft','submitted'],true)) return ['proposal'=>self::summary($row)];
        $s = self::sources($registry);
        if (($s['fingerprint'] ?? '')!==$row['fingerprint']) return self::fail('style_conflict');
        if ($post===null) return ['proposal'=>self::summary($row),'sources'=>$s,'action'=>$action,'token'=>$token];
        if ($action==='submit') {
            if (array_diff(array_keys($post),['action','confirm','token','ltr','rtl'])) return self::fail('invalid_arguments');
            foreach (['ltr','rtl'] as $dir) {
                if (!is_string($post[$dir] ?? null) || !preg_match('/^[0-9a-f]{64}$/D',$post[$dir])) return self::fail('invalid_hash');
                $row['hashes'][$dir] = $post[$dir];
            }
            $row['state'] = 'submitted';
            $row['submitted_at'] = gmdate('c');
            return ClientStore::persist($row,$raw,true) ? self::summary($row) : self::fail('conflict');
        }

        // Only a separate administrator supplies CSS. The client's hashes bind the two previews.
        $args = ['if_match'=>$row['etag'],'vars'=>array_filter($row['after'],fn($v)=>$v!==null),
            'unset_vars'=>array_keys(array_filter($row['after'],fn($v)=>$v===null))];
        foreach (['ltr'=>'compiled_css','rtl'=>'compiled_rtl'] as $dir=>$field) {
            if (!is_string($post[$dir] ?? null) || hash('sha256',$post[$dir])!==$row['hashes'][$dir]) return self::fail('preview_mismatch');
            $args[$field] = $post[$dir];
            $args[$field.'_sha256'] = $row['hashes'][$dir];
        }
        $writer = $registry->get('template/style-update');
        $preview = $writer->handle($args+['dry_run'=>true]);
        if (($preview['action'] ?? '')!=='preview') return self::fail($preview['code'] ?? 'preview_failed');
        $row['state'] = 'publishing';
        $row['reviewer'] = $actor;
        if (!ClientStore::persist($row,$raw,true)) return self::fail('conflict');
        $expected = json_encode($row,JSON_THROW_ON_ERROR);
        $result = $writer->handle($args+['dry_run'=>false,'confirm_guarded_write'=>true]);
        $row['new_etag'] = $result['new_etag'] ?? null;
        $row['state'] = $row['new_etag'] ? 'published' : 'failed';
        $row['finished_at'] = gmdate('c');
        $saved = ClientStore::persist($row,$expected,true);
        // This page does not go through McpHandler, which does it for every other write.
        $purge = Maxcache::pagesChanged('template/style-update','guarded_write',[],$result) ? Maxcache::purge() : null;
        if (!$saved) return self::fail('verify_history');
        if (!$row['new_etag']) return self::fail($result['code'] ?? 'publish_failed');
        unset($purge['reason']);
        return self::summary($row) + ($purge ? ['maxcache'=>$purge] : []);
    }
}
