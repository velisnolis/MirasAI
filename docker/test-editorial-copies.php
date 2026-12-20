<?php
declare(strict_types=1);

function wp_strip_all_tags($v) { return strip_tags($v); }
use Mirasai\WordPress\Tool\EditorialCopies;
use Mirasai\WordPress\Mcp\{ClientAccess,Editorial};

spl_autoload_register(static function ($name) {
    $prefix = 'Mirasai\\WordPress\\';
    if (str_starts_with($name,$prefix)) require_once __DIR__.'/../packages/mirasai-wp/src/'.str_replace('\\','/',substr($name,strlen($prefix))).'.php';
});
function checkCopy($ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "[PASS] $test\n";
}
$row = ['type'=>'row','children'=>[
    ['type'=>'column','children'=>[['type'=>'panel','props'=>['meta'=>'Three','title'=>'Original','id'=>'heading']],['type'=>'html','props'=>['content'=>'<script></script>']]]],
    ['type'=>'column','children'=>[['type'=>'image','props'=>['image'=>'old.jpg']]]],
]];
$layout = ['type'=>'layout','children'=>[['type'=>'section','children'=>array_fill(0,3,$row)]]];
$args = ['post_id'=>123,'path'=>'root>section[0]>row[2]','if_match'=>'abc','copies'=>array_map(fn($i)=>[
    'meta'=>"Session $i",'title'=>"Title $i",'content'=>'Description','link'=>"/page/$i",'images'=>["wp-content/uploads/$i.jpg"]
],range(4,9))];
$tool = new EditorialCopies();
$result = $tool->applyToLayout($layout,$args);
checkCopy(!isset($result['error']),json_encode($result['code']??'valid batch'));
$rows = $result['layout']['children'][0]['children'];
checkCopy(count($rows)===9 && array_slice($rows,0,3)===$layout['children'][0]['children'],'3 to 9, originals intact');
checkCopy($rows[8]['children'][0]['children'][0]['props']['meta']==='Session 9' && $rows[3]['children'][1]['children'][0]['props']['image']==='wp-content/uploads/4.jpg','ordered changes');
checkCopy(count($rows[3]['children'][0]['children'])===1 && $result['after'][0]['omitted_html']===1,'exclude code');
checkCopy(count(array_unique(array_column(array_column($result['after'],'panel'),'title')))===6,'six titles');
$undo = ['_remove'=>array_column($result['after'],'path')]+$args;
checkCopy($tool->applyToLayout($result['layout'],$undo)['layout']===$layout,'exact inverse');
foreach ([[],array_fill(0,13,[]),[['content'=>'<script>']],[['link'=>'javascript:bad']],[['images'=>['../bad.jpg']]],[['source'=>'bad']]] as $bad) {
    checkCopy(isset($tool->applyToLayout($layout,['copies'=>$bad]+$args)['error']),'reject unsafe or invalid copies');
}
$grant = new ClientAccess(3,['role'=>'editor','tools'=>['template/copy-blocks','template/element-list']]);
$never = static fn()=>throw new RuntimeException('unexpected execution');
checkCopy(Editorial::run('changes/create',['tool'=>'template/copy-blocks','arguments'=>$undo],$grant,$never,$never)['code']==='invalid_proposal','reject forged inverse');
$panel = ['path'=>$args['path'].'>column[0]>panel[0]','copies'=>[['title'=>'One','image'=>'wp-content/uploads/a.jpg'],['title'=>'Two']]]+$args;
$pair = $tool->applyToLayout($layout,$panel);
checkCopy(count($pair['after'])===2 && $pair['after'][0]['panel']['image']==='wp-content/uploads/a.jpg','panel-only copies');
$denied = new ClientAccess(3,['role'=>'editor','tools'=>['template/element-list','template/element-update-props']]);
checkCopy(Editorial::run('changes/create',['tool'=>'template/copy-blocks','arguments'=>$args],$denied,$never,$never)['code']==='invalid_proposal','existing editors do not inherit duplication');
checkCopy(!in_array('template/copy-blocks',ClientAccess::ceiling('viewer'),true),'viewers cannot duplicate');
checkCopy(!in_array('template/duplicate',$grant->policy['tools'],true),'no template duplication grant');
