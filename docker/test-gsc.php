<?php
declare(strict_types=1);

function verifyGsc(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

foreach (['WordPress'=>'mirasai-wp','Library'=>'mirasai-joomla/packages/lib_mirasai'] as $cms=>$dir) {
    $src = dirname(__DIR__)."/packages/$dir/src/Tool";
    require_once "$src/SearchConsole.php";
    $api = "Mirasai\\$cms\\Tool\\SearchConsole";
    $panel = "Mirasai\\$cms\\Tool\\SearchConsolePanel";
    if (isset($labCms) && $cms!==$labCms) continue;
    $site = $labSite ?? 'https://example.org/';
    $property = 'sc-domain:'.parse_url($site,PHP_URL_HOST);
    foreach (['ToolInterface','AbstractTool','PublicPageInspector','SeoTool'] as $name) {
        $type = "Mirasai\\$cms\\Tool\\$name";
        if (!class_exists($type) && !interface_exists($type)) require_once "$src/$name.php";
    }
    $tool = "Mirasai\\$cms\\Tool\\SeoTool";
    $performance = static fn($client)=>(new $tool('performance',$site,fn($id)=>$site.'post',null,$client))->handle(['id'=>7]);
    $file = tempnam(sys_get_temp_dir(),'gsc-');
    putenv("MIRASAI_GSC_FILE=$file");
    try {
        $config = ['site'=>$site,'property'=>$property,'client_id'=>'example','client_secret'=>'test'];
        file_put_contents($file,json_encode($config));
        require_once "$src/SearchConsolePanel.php";
        $callback = $site.'admin?page=mirasai&mirasai_google=1';
        $http = static function($url,$body,$headers) use ($site) {
            if ($url==='https://oauth2.googleapis.com/token') {
                parse_str($body,$form);
                if ($form['grant_type']==='authorization_code' && strlen($form['code_verifier'])<43) throw new RuntimeException('PKCE');
                return ['access_token'=>'mock','refresh_token'=>'fixture','scope'=>'https://www.googleapis.com/auth/webmasters.readonly'];
            }
            return ['rows'=>[['keys'=>[$site.'post'],'clicks'=>3,'impressions'=>10,'ctr'=>0.3,'position'=>2]]];
        };
        $p = new $panel($site,$callback,'session1',$http);
        ob_start();
        $p->render('<input name="csrf">');
        $html = ob_get_clean();
        verifyGsc(str_contains($html,'Connecta amb Google') && str_contains($html,$property) && !str_contains($html,'client_secret'),"$cms admin panel");
        parse_str(parse_url($p->redirect([],['gsc_action'=>'start','gsc_property'=>$site]),PHP_URL_QUERY),$args);
        verifyGsc($args['redirect_uri']===$callback && $args['code_challenge_method']==='S256' && $args['access_type']==='offline',"$cms Google consent");
        $other = new $panel($site,$callback,'session2',$http);
        verifyGsc(!$other->finish($args['state'],'code') && $p->finish($args['state'],'code') && !$p->finish($args['state'],'code'),"$cms session binding and replay");
        verifyGsc($performance($api::configured($site,$http))['rows'][0]['clicks']===3,"$cms own report");
        $denied = new $panel($site,$callback,'session1',static fn()=>['error'=>'denied']);
        parse_str(parse_url($denied->start($property),PHP_URL_QUERY),$retry);
        verifyGsc(!$denied->finish($retry['state'],'denied') && $performance($api::configured($site,$http))['rows'][0]['clicks']===3,"$cms failed replacement keeps previous grant");
        $p->disconnect();
        verifyGsc(!$api::configured($site,$http),"$cms disconnect");
        require_once dirname(__DIR__).'/services/search-console/Gateway.php';
        $key = bin2hex(random_bytes(32));
        $registry = ['google'=>['client_id'=>'central','client_secret'=>'private','refresh_token'=>'mock'],
            'sites'=>[hash('sha256',$key)=>['site'=>$site,'property'=>$property]]];
        $relay = function($url,$body,$headers) use ($registry,$http) {
            if ($url!=='https://service.example/report' || str_contains($body,'private')) throw new RuntimeException();
            return Gateway::report($registry,substr($headers[1],22),json_decode($body,true),$http);
        };
        file_put_contents($file,json_encode(['site'=>$site,'endpoint'=>'https://service.example/report','key'=>$key]));
        $managed = $api::configured($site,$relay);
        verifyGsc($performance($managed)['rows'][0]['clicks']===3,"$cms managed report");
        ob_start();
        $p->render('');
        $managedHtml = ob_get_clean();
        verifyGsc(str_contains($managedHtml,'Connexió gestionada') && !str_contains($managedHtml,$key) && !str_contains($managedHtml,'Connecta amb Google'),"$cms managed panel hides key");
        $body = ['site'=>$site,'name'=>'performance','url'=>null,'args'=>[]];
        foreach ([['site'=>$foreignSite ?? 'https://other.example/'],['url'=>'https://example.org.evil/'],['property'=>'sc-domain:other.example'],['args'=>['property'=>'other']],['name'=>'other']] as $attack) {
            verifyGsc(isset(Gateway::report($registry,$key,$attack+$body,static fn()=>throw new RuntimeException())['error']),"$cms reject override");
        }
        verifyGsc(isset(Gateway::report($registry,'invalid',$body,$http)['error']),"$cms unknown key");
        $registry['sites'][hash('sha256',$key)]['property'] = 'sc-domain:other.example';
        verifyGsc(isset(Gateway::report($registry,$key,$body,static fn()=>throw new RuntimeException())['error']),"$cms mismatched central binding");
        unset($registry['sites'][hash('sha256',$key)]);
        verifyGsc(isset(Gateway::report($registry,$key,$body,$http)['error']),"$cms revoked site");
    } finally {
        if (is_file($file.".lock")) unlink($file.".lock");
        unlink($file);
        putenv('MIRASAI_GSC_FILE');
    }
}
