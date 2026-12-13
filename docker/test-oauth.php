<?php
declare(strict_types=1);

function check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "[PASS] $label\n";
}

foreach (['WordPress'=>'mirasai-wp', 'Library'=>'mirasai-joomla/packages/lib_mirasai'] as $platform=>$folder) {
    $dir = __DIR__."/../packages/$folder/src/Mcp";
    require_once "$dir/ClientAccess.php";
    require_once "$dir/OAuth.php";
    $class = "Mirasai\\$platform\\Mcp\\OAuth";
    $site = 'https://site.test';
    $resource = "$site/mirasai/mcp";
    $auth = "$site/mirasai/oauth";
    $server = new $class($site, 'test-secret');
    $meta = $server->metadata('/.well-known/oauth-protected-resource/mirasai/mcp');
    check($meta['resource'] === $resource && $meta['authorization_servers'] === [$auth], "$platform resource discovery");
    $config = $server->metadata('/.well-known/oauth-authorization-server/mirasai/oauth');
    check($config['issuer'] === $auth && $config['code_challenge_methods_supported'] === ['S256'], "$platform issuer discovery");
    $uri = 'https://claude.ai/api/mcp/auth_callback';
    $client = $server->register(['redirect_uris'=>[$uri]]);
    check(isset($client['client_id']) && $client['token_endpoint_auth_method'] === 'none', 'register Claude');
    check(isset($server->register(['redirect_uris'=>[$uri.'x']])['error']), 'exact callbacks only');
    $verifier = str_repeat('x', 64);
    $query = ['client_id'=>$client['client_id'], 'redirect_uri'=>$uri, 'response_type'=>'code',
        'resource'=>$resource,'state'=>'opaque','scope'=>'mirasai offline_access',
        'code_challenge_method'=>'S256','code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=')];
    check($server->assistant($query)==='Claude', 'valid authorization');
    foreach (['resource'=>'https://other.test','redirect_uri'=>$uri.'x','code_challenge_method'=>'plain','scope'=>'admin','client_id'=>'invented'] as $key=>$value) {
        check(!$server->assistant([$key=>$value]+$query), "reject wrong $key");
    }
    check(!$server->assistant(['scope'=>'offline_access']+$query), 'renewal alone confers no permissions');
    check(isset($server->register(['redirect_uris'=>[$uri],'grant_types'=>[['authorization_code']]])['error']), 'malformed metadata');
    $access = "Mirasai\\$platform\\Mcp\\ClientAccess";
    $grant = new $access(7,['tools'=>['content/read'],'role'=>'viewer','revision'=>'v1']);
    $state = [];
    $code = $server->authorize($query, $grant, $state, 1000);
    $request = ['grant_type'=>'authorization_code','code'=>$code,'client_id'=>$client['client_id'],
        'redirect_uri'=>$uri,'code_verifier'=>$verifier,'resource'=>$resource];
    foreach ([['code_verifier'=>str_repeat('y',64)],['resource'=>'https://other.test'],['client_id'=>'wrong']] as $invalid) {
        check(isset($server->exchange($invalid+$request,$grant,$state,1020)['error']), 'invalid exchange');
    }
    check(isset($server->exchange($request,$grant,$state,1200)['error']), 'expired code');
    $issued = $server->exchange($request,$grant,$state,1020);
    check(isset($issued['access_token'],$issued['refresh_token']), 'code with PKCE');
    check(isset($server->exchange($request,$grant,$state,1021)['error']), 'one-time code');
    check(!str_contains(json_encode($state),$issued['access_token']), 'no bearer stored');
    check($server->accepts($issued['access_token'],$grant,$state,1022), 'valid access');
    check(!$server->accepts($issued['access_token'],$grant,$state,1920), 'access expires');
    $refresh = ['grant_type'=>'refresh_token','refresh_token'=>$issued['refresh_token'],'client_id'=>$client['client_id'],'resource'=>$resource];
    $next = $server->exchange($refresh,$grant,$state,1921);
    check(isset($next['refresh_token']) && $next['refresh_token']!==$issued['refresh_token'], 'rotate refresh');
    check(isset($server->exchange($refresh,$grant,$state,1922)['error']), 'reject reused refresh');
    check(!$server->accepts($next['access_token'],$grant,$state,1923), 'replay ends session');
    foreach (['Claude'=>$uri,'ChatGPT'=>'https://chatgpt.com/connector_platform_oauth_redirect'] as $name=>$url) {
        $id = $server->register(['redirect_uris'=>[$url]])['client_id'];
        $key = ['client_id'=>$id,'redirect_uri'=>$url];
        $code = $server->authorize($key+$query,$grant,$state,2000);
        $tokens[$name] = $server->exchange(['code'=>$code]+$key+$request,$grant,$state,2001);
    }
    $server->revoke($tokens['ChatGPT']['refresh_token'],$id,$state);
    check(!$server->accepts($tokens['ChatGPT']['access_token'],$grant,$state,2002), 'revoke ChatGPT');
    check($server->accepts($tokens['Claude']['access_token'],$grant,$state,2002), 'keep Claude');
    $grant->policy['revision'] = 'v2';
    check(!$server->accepts($tokens['Claude']['access_token'],$grant,$state,2002), 'require consent after permission change');
}
