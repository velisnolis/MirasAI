<?php
declare(strict_types=1);

function checkSeo(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

foreach (['WordPress'=>'mirasai-wp', 'Library'=>'mirasai-joomla/packages/lib_mirasai'] as $cms=>$dir) {
    $src = dirname(__DIR__)."/packages/$dir/src";
    foreach (['ToolInterface','AbstractTool','PublicPageInspector','SitePublicFetchTool','SeoTool'] as $file) {
        require_once "$src/Tool/$file.php";
    }
    $class = "Mirasai\\$cms\\Tool\\SeoTool";
    $target = 'id';
    $page = [$target=>7];
    $site = 'https://example.org/';
    $resolve = fn($id) => $id === 7 ? $site.'post' : null;
    $fetch = fn($url) => ['status'=>200,'headers'=>['x-robots-tag'=>'noindex'],
        'body'=>'<html><head><title>Cafè</title><link rel="canonical" href="/post"></head><body><h1>A</h1><img src="x"><img alt=""><a href="">Oops</a></body></html>'];
    $audit = new $class('audit', $site, $resolve, $fetch);
    $r = $audit->handle($page);
    checkSeo($r['title']==='Cafè' && $r['noindex'] && $r['h1_count']===1 && $r['images_missing_alt']===1
        && $r['empty_links']===1 && in_array('missing_description',$r['issues'],true), "$cms anonymous SEO audit");
    checkSeo(isset($audit->handle($page+['url'=>'https://other.example/'])['error']), "$cms reject URL override");
    require_once "$src/Tool/SearchConsole.php";
    $api = "Mirasai\\$cms\\Tool\\SearchConsole";
    $requests = [];
    $send = function($endpoint,$body) use (&$requests,$site) {
        $requests[] = [$endpoint,$body];
        return ['rows'=>[['keys'=>['query'],'clicks'=>1,'impressions'=>100,'ctr'=>0.01,'position'=>9.5]]];
    };
    $google = new $api('sc-domain:example.org',$send);
    $make = fn($name)=>new $class($name,$site,$resolve,$fetch,$google);
    $q = $make('queries')->handle($page+['end_date'=>'2026-03-01','days'=>28]);
    checkSeo($q['rows'][0]['query']==='query' && $q['start_date']==='2026-02-02'
        && $requests[0][1]['dimensionFilterGroups'][0]['filters'][0]['expression']===$site.'post'
        && str_contains($requests[0][0],'sc-domain%3Aexample.org'), "$cms exact page filter and inclusive dates");
    checkSeo(isset($make('performance')->handle($page+['end_date'=>'2026-02-30'])['error']), "$cms invalid dates");
    checkSeo(isset($make('queries')->handle($page+['property'=>'sc-domain:else.org'])['error']), "$cms fixed property");
    checkSeo(isset((new $class('queries',$site,$resolve,$fetch,new $api('sc-domain:other.org',$send)))->handle($page)['error'])
        && count($requests)===1, "$cms wrong property never calls Google");
    $sample = function($endpoint,$body) use($site) {
        if (isset($body['inspectionUrl'])) {
            return ['inspectionResult'=>['indexStatusResult'=>['verdict'=>'PASS','referringUrls'=>['private']]]];
        }
        $clicks = $body['endDate']==='2026-03-01' ? 1 : 14;
        return ['rows'=>array_map(fn($url)=>['keys'=>[$url],'clicks'=>$clicks,'impressions'=>150,'ctr'=>$clicks/150,'position'=>9],
            [$site.'post',$site.'other','https://foreign.example/'])];
    };
    $report = fn($name,$args)=>(new $class($name,$site,$resolve,$fetch,new $api($site,$sample)))->handle($args);
    $r = $report('compare',$page+['end_date'=>'2026-03-01']);
    checkSeo(count($r['rows'])===1 && $r['rows'][0]['delta_clicks']===-13 && $r['previous_end_date']==='2026-02-01', "$cms prior period, scope and losses");
    $r = $report('opportunities',['end_date'=>'2026-03-01']);
    checkSeo(count($r['rows'])===2 && in_array('low_ctr',$r['rows'][0]['signals'],true), "$cms site opportunities exclude other hosts");
    $r = $report('inspect',$page);
    checkSeo($r['verdict']==='PASS' && !isset($r['referringUrls']), "$cms inspection allowlist");
    checkSeo(isset((new $class('performance',$site,$resolve,$fetch))->handle($page)['error']), "$cms missing config");
    require_once "$src/Mcp/ClientAccess.php";
    require_once "$src/Mcp/ToolAccess.php";
    $grantClass = "Mirasai\\$cms\\Mcp\\ClientAccess";
    $policy = "Mirasai\\$cms\\Mcp\\ToolAccess";
    $grant = new $grantClass(18,['role'=>'viewer','tools'=>['seo/performance'],'ids'=>[7],'exclude'=>[9],'categories'=>[3]]);
    checkSeo($grant->target('seo/performance',[])===null && $grant->target('seo/performance',$page)===7
        && !$grant->includes(9,[3]) && !$policy::permits($grant,'seo/queries') && !$policy::permits('monitor','seo/performance'), "$cms restricted SEO grant");
    foreach ($class::REPORTS as $name=>$description) {
        $schema = $make($name)->toMcpTool();
        checkSeo($schema['name']==="seo/$name" && isset($schema['inputSchema']['properties'][$target]), "$cms seo/$name schema");
    }
    $config = tempnam(sys_get_temp_dir(),'gsc-');
    try {
        $credentials = ['client_id'=>'fake','client_secret'=>'test','refresh_token'=>'mock','property'=>$site,'site'=>$site];
        file_put_contents($config,json_encode($credentials));
        putenv("MIRASAI_GSC_FILE=$config");
        $calls = [];
        $request = function($url,$body,$headers) use (&$calls) {
            $calls[] = $url;
            return count($calls)===1 ? ['access_token'=>'mock','scope'=>'https://www.googleapis.com/auth/webmasters.readonly'] : ['rows'=>[]];
        };
        $client = $api::configured($site,$request);
        $r = $client->report('compare',$site,null,[]);
        checkSeo(count($calls)===3 && $calls[0]==='https://oauth2.googleapis.com/token' && $r['rows']===[], "$cms refresh once per report");
        checkSeo($api::configured('https://www.example.org/',$request)===null,"$cms config pinned to exact origin");
        $r = $api::configured($site,fn()=>['scope'=>'other','access_token'=>'mock'])->report('performance',$site,null,[]);
        checkSeo($r['code']==='invalid_scope',"$cms reject broader token");
        chmod($config,0644);
        clearstatcache();
        checkSeo($api::configured($site,$request)===null, "$cms reject exposed credentials");
    } finally {
        unlink($config);
        putenv('MIRASAI_GSC_FILE');
    }
    $pairs = function($endpoint,$body) use($site) {
        if ($body['dimensions']!==['query','page']) throw new RuntimeException('wrong grouping');
        return ['rows'=>array_map(fn($url)=>['keys'=>['one query',$url],'clicks'=>2,'impressions'=>50,'ctr'=>.04,'position'=>7],
            [$site.'post',$site.'other','https://foreign.example/'])];
    };
    $overlap = new $class('queries',$site,$resolve,$fetch,new $api($site,$pairs));
    $r = $overlap->handle(['overlap'=>true]);
    checkSeo(count($r['rows'][0]['pages'])===2 && isset($overlap->handle($page+['overlap'=>true])['error']),"$cms multi-page queries are site-only");
}
