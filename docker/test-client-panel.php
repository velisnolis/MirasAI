<?php
declare(strict_types=1);

namespace Joomla\CMS\Uri {
    class Uri { public static function root(): string { return '/'; } }
}

namespace {
    function home_url(): string { return '/'; }
    function admin_url(string $path): string { return '/'.$path; }

    class PanelFixture {
        public static function ids(): array { return [5,6]; }
        public static function reviewer(): bool { return false; }
        public static function read(int $id): array {
            if ($id === 6) return ['role'=>'viewer', 'tools'=>['template/read','system/info']];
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
            '(//form)[1]//select[@data-preset]/option[@value!=""]' => 4,
            '(//form)[1]//button[@data-apply and @type="button"]' => 1,
            '(//form)[1]//fieldset[legend="Lectures globals"]//strong' => 1,
            '(//form)[1]//fieldset[legend="Lectures globals"]//input' => 6,
            '(//form)[3]//input[@checked]' => 2,
            '(//form)[3]//input[@checked and (@value="template/read" or @value="system/info")]' => 2,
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
        $globals = ['menu/item-list','template/list','template/read','template/style-read','system/info','system/diagnose'];
        $scoped = ['content/list','template/element-list','template/element-read'];
        foreach ([...$globals, ...$scoped, 'style/read'] as $tool) {
            $boxes = $xpath->query('(//form)[1]//input[@value="'.$tool.'"]');
            $box = $boxes->item(0);
            if ($boxes->length !== 1 || $box->getAttribute('data-level') !== '0' ||
                $box->hasAttribute('checked') || $box->hasAttribute('data-scoped') !== in_array($tool, $scoped, true)) {
                throw new RuntimeException("$ns: $tool");
            }
        }
        foreach ($xpath->query('(//form)[1]//select[@data-preset]/option[@value!=""]') as $preset) {
            foreach (explode(',', $preset->getAttribute('value')) as $tool) {
                if (!$xpath->query('(//form)[1]//input[@data-level="0" and @value="'.$tool.'"]')->length) {
                    throw new RuntimeException("$ns: invalid preset tool $tool");
                }
            }
        }
        echo "[PASS] $ns access panel\n";
    }
}
