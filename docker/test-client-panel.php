<?php
declare(strict_types=1);

namespace Joomla\CMS\Uri {
    class Uri { public static function root(): string { return '/'; } }
}

namespace {
    function home_url(): string { return '/'; }
    function admin_url(string $path): string { return '/'.$path; }

    class PanelFixture {
        public static function ids(): array { return [5]; }
        public static function reviewer(): bool { return false; }
        public static function read(int $id): array {
            return ['role'=>'editor', 'tools'=>['content/read'], 'ids'=>[12,99], 'mode'=>'draft'];
        }
        public static function user(int $id): object { return (object)['name'=>'Anna']; }
    }

    foreach (['WordPress'=>'mirasai-wp', 'Library'=>'mirasai-joomla/packages/lib_mirasai'] as $ns=>$path) {
        $base = __DIR__.'/../packages/'.$path.'/src/Mcp/';
        class_alias(PanelFixture::class, "Mirasai\\$ns\\Mcp\\ClientStore");
        require $base.'ClientAccess.php';
        require $base.'ClientPanel.php';
        $panel = "Mirasai\\$ns\\Mcp\\ClientPanel";
        ob_start();
        $panel::render('', null);
        $dom = new DOMDocument();
        $dom->loadHTML(ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        foreach ([
            '(//form)[1]//*[@data-picker]' => 5,
            '(//form)[1]//select[@name="access[role]"]/option' => 3,
            '(//form)[1]//select[@name="access[mode]"]/option' => 4,
            '(//form)[1]//input[@checked]' => 7,
            '(//form)[2]//input[@checked]' => 1,
            '(//form)[2]//option[@value="draft" and @selected]' => 1,
            '(//form)[2]//input[@name="access[ids]" and @value="12,99"]' => 1,
        ] as $query=>$count) {
            if ($xpath->query($query)->length !== $count) throw new RuntimeException("$ns: $query");
        }
        echo "[PASS] $ns access panel\n";
    }
}
