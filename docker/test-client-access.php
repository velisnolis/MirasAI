<?php
declare(strict_types=1);

function checkAccess(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo "[PASS] $message\n";
}

foreach (['WordPress' => 'mirasai-wp', 'Library' => 'mirasai-joomla/packages/lib_mirasai'] as $ns => $path) {
    $base = __DIR__ . '/../packages/' . $path . '/src/Mcp/';
    require_once $base . 'ToolAccess.php';
    require_once $base . 'PreviewToken.php';
    require_once $base . 'ClientAccess.php';
    $access = "Mirasai\\$ns\\Mcp\\ClientAccess";
    $tools = "Mirasai\\$ns\\Mcp\\ToolAccess";
    $config = ['role'=>'editor', 'tools'=>['content/read','fields/list','fields/update'], 'ids'=>[12], 'categories'=>[5], 'exclude'=>[9], 'fields'=>['field_hours']];
    $grant = new $access(13, $config);
    checkAccess($tools::permits($grant, 'fields/update') && !$tools::permits($grant, 'db/query'), "$ns limits tool discovery and execution");

    checkAccess($grant->includes(12, []) && $grant->includes(6, [5]) && !$grant->includes(9, [5]) && !$grant->includes(8, []), "$ns exclusions override categories");
    $key = $ns === 'Library' ? 'article_id' : 'post_id';
    checkAccess($grant->target('fields/update', [$key=>12,'field'=>'field_hours']) === 12 &&
        !$grant->target('fields/update', [$key=>12,'field'=>'field_secret']), "$ns limits writes to assigned fields");
    $fields = [['field'=>'field_hours','writable'=>true],['field'=>'field_secret','writable'=>true]];
    $viewer = new $access(13, array_replace($config, ['role'=>'viewer','tools'=>['fields/list']]));
    checkAccess($viewer->filter('fields/list', ['fields'=>$fields])['fields'] === [['field'=>'field_hours','writable'=>false]], "$ns hides other fields and disables writes");
    checkAccess(!$grant->target('content/read',['id'=>12,'include_meta_values'=>true]), "$ns refuses raw metadata");

    $result = $viewer->filter('content/read', ['id'=>12,'has_yootheme_builder'=>true,'content'=>'layout','fulltext'=>'layout']);
    checkAccess(!isset($result['content']) && !isset($result['fulltext']), "$ns hides raw layouts");
    $result = $grant->filter('content/update', ['id'=>12,'children'=>[13],'menu_items'=>[27]]);
    checkAccess($result === ['id'=>12], "$ns hides other targets in previews");

    $builder = new $access(13, array_replace($config, ['tools'=>['template/element-list','template/element-update-props']]));
    $text = [$key=>12,'props'=>['content'=>'Nou horari']];
    foreach ([['merge'=>null],['merge'=>false],['key'=>'global'],['props'=>['html'=>'text']],['props'=>['content'=>'<b>x</b>']]] as $bad) {
        checkAccess(!$builder->target('template/element-update-props',$bad+$text), "$ns rejects unsafe Builder edits");
    }
    checkAccess($builder->target('template/element-update-props',$text)===12, "$ns accepts plain text");

    $config['revision'] = bin2hex(random_bytes(32));
    $grant = new $access(13,$config);
    $preview = $grant->preview('fields/update', ['value'=>'A']);
    checkAccess($preview !== (new $access(14,$config))->preview('fields/update',['value'=>'A']), "$ns binds confirmations to the account");
    checkAccess($preview !== (new $access(13,array_replace($config,['revision'=>bin2hex(random_bytes(32))])))->preview('fields/update',['value'=>'A']), "$ns invalidates previews on policy changes");

    $issued = $access::issue(13,$config);
    checkAccess($access::verify($issued['token'], $issued['policy'])?->userId === 13, "$ns resolves an issued credential");
    checkAccess(!$access::verify($issued['token'].'x',$issued['policy']) && !$access::verify($issued['token'],[]), "$ns rejects invalid or revoked credentials");
    foreach ([['ids'=>[], 'categories'=>[]], ['tools'=>['db/query']], ['role'=>'viewer'], ['fields'=>[]]] as $bad) {
        try {
            $access::issue(13,array_replace($config,$bad));
            throw new RuntimeException('Invalid scope accepted');
        } catch (InvalidArgumentException $e) {}
    }
}
