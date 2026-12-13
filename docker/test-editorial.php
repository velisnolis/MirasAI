<?php
declare(strict_types=1);

function wp_json_encode($v,$flags=0) { return json_encode($v,$flags); }
function wp_check_invalid_utf8($v) { return $v; }
function checkEditorial(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "[PASS] $test\n";
}
foreach (['WordPress'=>'mirasai-wp','Library'=>'mirasai-joomla/packages/lib_mirasai'] as $ns=>$dir) {
    $base = __DIR__ . '/../packages/' . $dir . '/src/';
    spl_autoload_register(static function ($name) use ($ns,$base) {
        $prefix = "Mirasai\\$ns\\";
        if (str_starts_with($name,$prefix)) require_once $base.str_replace('\\','/',substr($name,strlen($prefix))).'.php';
    });
    $type = "Mirasai\\$ns\\Tool\\ToolRegistry";
    $registry = new $type();
    $type = "Mirasai\\$ns\\Mcp\\McpHandler";
    $handler = new $type($registry);
    $access = "Mirasai\\$ns\\Mcp\\ClientAccess";
    $profile = new $access(13,['role'=>'editor','tools'=>['fields/list','fields/update'],'ids'=>[12],'categories'=>[],'exclude'=>[],'fields'=>['hours']]);
    $rpc = static fn($method,$params,$who) => $handler->handleRequest(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params],$who);
    $tools = static fn($who) => array_column($rpc('tools/list',[],$who)['result']['tools'],'name');
    $call = static fn($name,$args,$who) => $rpc('tools/call',['name'=>$name,'arguments'=>$args],$who);
    $me = $call('access/me',[],$profile);
    checkEditorial(($me['result']['structuredContent']['mode'] ?? '')==='supervised',"$ns editor defaults to supervision");
    checkEditorial(in_array('changes/submit',$tools($profile)) && !in_array('changes/approve',$tools($profile)), "$ns restricts discovery");
    checkEditorial(isset($call('changes/approve',[],$profile)['error']),"$ns blocks self-approval");
    $draft = new $access(13,['mode'=>'draft'] + $profile->policy);
    checkEditorial(!array_intersect(['changes/apply','changes/submit'], $tools($draft)), "$ns isolates draft-only clients");
    $advanced = new $access(13,['role'=>'advanced'] + $profile->policy);
    checkEditorial(in_array('changes/apply',$tools($advanced)) && !in_array('changes/submit',$tools($advanced)), "$ns advanced defaults to autonomous");
    $bad = $call('changes/create',['tool'=>'fields/update','arguments'=>[],'author'=>42],$profile);
    checkEditorial(($bad['result']['structuredContent']['code'] ?? '')==='invalid_arguments', "$ns rejects forged identity arguments");
    $forbidden = $call('changes/create',['tool'=>'db/query','arguments'=>[]],$profile);
    checkEditorial(isset($forbidden['result']['isError']), "$ns limits nested proposals");
    foreach (['monitor','builder'] as $technical) {
        checkEditorial(!in_array('changes/history',$tools($technical)) && isset($call('changes/approve',[],$technical)['error']),"$ns keeps $technical separate");
    }
}
