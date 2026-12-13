<?php
declare(strict_types=1);

function checkStyle(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
foreach (['WordPress'=>'mirasai-wp','Library'=>'mirasai-joomla/packages/lib_mirasai'] as $ns=>$dir) {
    $base = __DIR__."/../packages/$dir/src/Mcp/";
    require_once $base.'ClientAccess.php';
    require_once $base.'BrowserStyle.php';
    $access = "Mirasai\\$ns\\Mcp\\ClientAccess";
    $class = "Mirasai\\$ns\\Mcp\\BrowserStyle";
    $color = '@global-primary-background';
    $config = ['role'=>'editor','mode'=>'supervised','tools'=>['style/read','style/propose','style/history','style/revert'],
        'style_vars'=>[$color],'fields'=>[],'ids'=>[],'categories'=>[],'exclude'=>[]];
    $grant = new $access(13,$access::issue(13,$config)['policy']);
    checkStyle(array_column($class::tools($grant),'name')===$config['tools'] && !$class::tools('monitor'),"$ns scoped tools");
    checkStyle($class::valid($grant,[$color=>'#123456']),"$ns selected color");
    foreach ([[$color=>'red; @import "x"'],['@global-color'=>'#abcdef'],['custom_less'=>'body{}'],[],[$color=>null]] as $bad) {
        checkStyle(!$class::valid($grant,$bad),"$ns deny invalid patch");
    }
}

// Exercise the browser protocol without a database, cookies or licensed theme files.
final class StyleTestStore {
    public static array $policy = [], $rows = [];
    public static int $reviewer = 0;
    public static function styleSite() {return 'https://example.test';}
    public static function styleRoot() {return __DIR__;}
    public static function user($id) {return $id===13;}
    public static function read($id) {return self::$policy;}
    public static function reviewer() {return self::$reviewer;}
    public static function changes($author,$id,$style) {return isset(self::$rows[$id]) ? [self::$rows[$id]] : [];}
    public static function persist($row,$old,$style) {
        $key=$row['change_id'];
        if (!$style || (self::$rows[$key]??null)!==$old) return false;
        self::$rows[$key]=json_encode($row);
        return true;
    }
}
final class StyleTestRegistry {
    public array $writes = [];
    public string $version = 'initial';
    public function get($name) {return $this;}
    public function handle($args) {
        if (isset($args['include_imports'])) return ['etag'=>$this->version,'is_active_style'=>true,
            'compile_contract'=>['worker'=>basename(__FILE__)],'overrides'=>['less'=>$this->writes[0]['vars']??[]],'vars'=>[]];
        if ($args['dry_run']) return ['action'=>'preview'];
        $this->writes[]=$args;
        return ['new_etag'=>$this->version='updated'];
    }
}
foreach (['WordPress','Library'] as $ns) {
    class_alias(StyleTestStore::class,"Mirasai\\$ns\\Mcp\\ClientStore");
    class_alias(StyleTestRegistry::class,"Mirasai\\$ns\\Tool\\ToolRegistry");
    $registry = new StyleTestRegistry();
    $access = "Mirasai\\$ns\\Mcp\\ClientAccess";
    $class = "Mirasai\\$ns\\Mcp\\BrowserStyle";
    $policy = $access::issue(13,['role'=>'advanced','mode'=>'autonomous']+$config)['policy'];
    StyleTestStore::$policy = $policy;
    $grant = new $access(13,$policy);
    $create = fn() => $class::run($registry,$grant,'style/propose',['vars'=>[$color=>'#123456'],'if_match'=>'initial']);
    $key = $create()['change_id'];
    $review = fn($actor,$post=null) => $class::review($registry,$key,$actor,"session-$actor",$post);
    StyleTestStore::$reviewer = 13;
    $draft = $review(13);
    checkStyle($draft['action']==='submit' && isset($review(14)['error']),"$ns only the author sees their draft");
    $submit = ['action'=>'submit','token'=>$draft['token'],'confirm'=>true,'ltr'=>hash('sha256','left'),'rtl'=>hash('sha256','right')];
    checkStyle(isset($review(13,$submit+['compiled_css'=>'unsafe'])['error']),"$ns client CSS rejected");
    checkStyle($review(13,$submit)['state']==='submitted' && $review(13)['action']===null,"$ns no self approval even for admins");
    checkStyle(isset($review(13,$submit)['error']),"$ns no replay");
    StyleTestStore::$reviewer = 14;
    $publish = ['action'=>'publish','confirm'=>true,'token'=>$review(14)['token'],'ltr'=>'left','rtl'=>'right'];
    foreach ([['token'=>'bad'],['confirm'=>false],['rtl'=>'different'],['ltr'=>'different']] as $bad) {
        checkStyle(isset($review(14,$bad+$publish)['error']) && !$registry->writes,"$ns refuse invalid approval");
    }
    $registry->version='different';
    checkStyle($review(14,$publish)['code']==='style_conflict',"$ns reject stale sources");
    $registry->version='initial';
    StyleTestStore::$policy=[];
    checkStyle(isset($review(14,$publish)['error']),"$ns block publication after revocation");
    StyleTestStore::$policy=$policy;
    checkStyle($review(14,$publish)['state']==='published' && count($registry->writes)===1,"$ns publish once with independent approval");
    $inverse=$class::run($registry,$grant,'style/revert',['change_id'=>$key]);
    checkStyle($inverse['state']==='draft' && $inverse['after']===[$color=>null],"$ns reversal must go through review");
}
