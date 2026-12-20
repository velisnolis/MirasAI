<?php
declare(strict_types=1);

// Native checks intentionally deny ID 7, even when its category is granted.
namespace Joomla\Database {
    class DatabaseInterface {
        private string $sql;
        public function setQuery(string $sql, int $offset = 0, int $limit = 0): self {
            $this->sql = $sql;
            return $this;
        }
        public function loadAssocList(): array {
            return array_map(fn($id) => ['id'=>$id,'title'=>"Item $id",'language'=>'*','state'=>1], [6,7,8,9,12]);
        }
        public function loadObject(): object {
            $id = (int) substr(strrchr($this->sql, '='), 1);
            return (object) ['catid'=>in_array($id,[6,7,9]) ? 5 : 2, 'access'=>$id === 7 ? 2 : 1,
                'cat_access'=>1, 'state'=>1];
        }
    }
}
namespace Joomla\CMS {
    class Factory {
        public int $id = 13;
        public static function getApplication(): self { return new self(); }
        public static function getContainer(): self { return new self(); }
        public function get(string $class): object { return new $class(); }
        public function getIdentity(): self { return $this; }
        public function getAuthorisedViewLevels(): array { return [1]; }
        public function authorise(...$args): bool { return false; }
    }
}
namespace {
    function wp_json_encode($value, $flags = 0): string { return json_encode($value, $flags | JSON_THROW_ON_ERROR); }
    class WP_Query { public array $posts = [6,7,8,9,12]; }
    function get_post($id): object {
        return (object) ['post_type'=>'page','post_status'=>'publish','post_password'=>'','post_title'=>"Item $id"];
    }
    function wp_get_post_categories($id): array { return in_array($id,[6,7,9]) ? [5] : [2]; }
    function is_wp_error($value): bool { return false; }
    function get_current_user_id(): int { return 13; }
    function current_user_can($permission, $id): bool { return $permission === 'read_post' && $id !== 7; }

    function check(bool $ok, string $test): void {
        if (!$ok) throw new RuntimeException($test);
        echo "[PASS] $test\n";
    }

    foreach (['Library'=>'mirasai-joomla/packages/lib_mirasai','WordPress'=>'mirasai-wp'] as $ns=>$dir) {
        $base = __DIR__ . '/../packages/' . $dir . '/src/';
        foreach (['Tool/ToolInterface','Tool/AbstractTool','Tool/ToolRegistry','Tool/ToolArgumentValidator','Tool/ContentListTool','Mcp/PreviewToken','Mcp/ToolAccess','Mcp/McpHandler'] as $file) {
            require_once $base . $file . '.php';
        }
        $access = "Mirasai\\$ns\\Mcp\\ClientAccess";
        $store = "Mirasai\\$ns\\Mcp\\ClientStore";
        $registry = "Mirasai\\$ns\\Tool\\ToolRegistry";
        $handler = "Mirasai\\$ns\\Mcp\\McpHandler";
        $registry = new $registry();
        $handler = new $handler($registry);
        $config = ['role'=>'viewer','tools'=>['content/read'],'ids'=>[12],'categories'=>[5],'exclude'=>[9],'fields'=>[]];
        $old = new $access(13,$config);
        $builder = ['id'=>6,'has_yootheme_builder'=>true,'content'=>'layout','yootheme_layout'=>['type'=>'layout'],'meta'=>'hidden'];
        check(!$old->permits('content/list') && !$old->permits('template/read') &&
            array_keys($old->filter('content/read',$builder)) === ['id','has_yootheme_builder'], "$ns existing scopes intact");
        $config['tools'] = ['content/list','content/read','template/element-read','template/element-list',...$access::GLOBAL_READS];
        $issued = $access::issue(13,$config);
        $grant = $access::verify($issued['token'],$issued['policy']);
        $content = "Mirasai\\$ns\\Tool\\ContentListTool";
        $registry->register((new ReflectionClass($content))->newInstanceWithoutConstructor());
        $list = static fn($scope, $args) => $handler->handleRequest(['method'=>'tools/call','id'=>3,
            'params'=>['name'=>'content/list','arguments'=>$args]], $scope);
        check(isset($list($old, [])['error']), "$ns old credential cannot list");
        check(isset($list($grant, ['status'=>'private'])['result']['structuredContent']['error']), "$ns disallow extra filters");
        $rows = $list($grant, ['limit'=>2])['result']['structuredContent'];
        $items = $rows['items'] ?? $rows['articles'];
        check(array_column($items,'id') === [6,12] && ($rows['count'] ?? $rows['total']) === 2, "$ns excludes before limiting and counting");
        $limited = $list($grant,['limit'=>1])['result']['structuredContent'];
        check(count($limited['items'] ?? $limited['articles']) === 1, "$ns list limit");
        check(!$grant->allowed('content/list',['limit'=>101],$registry), "$ns invalid limit");
        foreach (['template/element-list','template/element-read'] as $name) {
            check($grant->allowed($name,[$access::TARGET=>6],$registry)
                && !$grant->allowed($name,[$access::TARGET=>9],$registry)
                && !$grant->allowed($name,[$access::TARGET=>7],$registry)
                && !$grant->allowed($name,[$access::TARGET=>6,'key'=>'global'],$registry), "$ns $name scope");
        }
        check($grant->allowed('template/read',['key'=>'global'],$registry)
            && !$grant->allowed('template/read',['key'=>'global','post_id'=>6],$registry)
            && !$grant->allowed('template/read',['widget_id'=>3],$registry), "$ns global key only");
        check(!isset($grant->filter('content/read',$builder)['meta']) && isset($grant->filter('content/read',$builder)['content']), "$ns explicit layout access");
        check(!$grant->allowed('content/update',['id'=>6],$registry) && !$grant->permits('style/propose'), "$ns read only");
        foreach (['content/list','content/update','template/element-read','style/read'] as $name) {
            try {
                $access::issue(13,array_replace($config,['tools'=>[$name],'ids'=>[],'categories'=>[]]));
                throw new RuntimeException($name);
            } catch (InvalidArgumentException $expected) {}
        }
        $access::issue(13,array_replace($config,['tools'=>['style/read'],'style_vars'=>['@global-color'],'ids'=>[],'categories'=>[]]));
        $access::issue(13,array_replace($config,['tools'=>['menu/item-list'],'ids'=>[],'categories'=>[]]));
        $r = $handler->handleRequest(['method'=>'tools/list','id'=>1],$grant);
        check($r['result']['profile'] === 'viewer' && array_column($r['result']['tools'],'name') === ['content/list','access/me'], "$ns viewer discovery");
        $r = $handler->handleRequest(['method'=>'tools/call','params'=>['name'=>'access/me'],'id'=>2],$grant);
        check($r['result']['profile'] === 'viewer' && $r['result']['structuredContent']['role'] === 'viewer', "$ns viewer identity");
    }
}
