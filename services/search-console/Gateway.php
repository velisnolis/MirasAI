<?php
declare(strict_types=1);

use Mirasai\WordPress\Tool\SearchConsole;

require_once dirname(__DIR__,2).'/packages/mirasai-wp/src/Tool/SearchConsole.php';

final class Gateway
{
    public static function report(array $registry, string $key, array $request, ?Closure $post = null): array
    {
        $deny = ['error'=>'Report unavailable.', 'code'=>'access_denied'];
        $binding = $registry['sites'][hash('sha256',$key)] ?? null;
        if (!preg_match('/^[a-f0-9]{64}$/D',$key) || !is_array($binding)
            || !is_string($binding['site'] ?? null) || ($request['site'] ?? '')!==$binding['site']
            || array_diff(array_keys($request),['site','name','url','args'])) return $deny;
        $site = $binding['site'];
        $name = $request['name'] ?? '';
        $url = $request['url'] ?? null;
        $args = $request['args'] ?? [];
        if (!in_array($name,['performance','queries','compare','opportunities','inspect'],true)
            || ($name==='inspect' && !$url) || ($url!==null && (!is_string($url) || !str_starts_with($url,$site)))
            || !is_array($args) || array_diff(array_keys($args),['days','end_date','limit','overlap'])
            || (isset($args['overlap']) && ($name!=='queries' || !is_bool($args['overlap'])))) return $deny;

        $config = ['site'=>$site,'property'=>$binding['property'] ?? null] +
            array_intersect_key($registry['google'] ?? [],array_flip(['client_id','client_secret','refresh_token']));
        $api = SearchConsole::fromConfig($site,$config,$post);
        return $api?->report($name,$site,$url,$args) ?? $deny;
    }
}
