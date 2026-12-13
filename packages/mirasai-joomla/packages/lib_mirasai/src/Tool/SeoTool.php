<?php
declare(strict_types=1);

namespace Mirasai\Library\Tool;

final class SeoTool extends AbstractTool
{
    public const REPORTS = [
        'audit'=>'Audit public HTML metadata, headings, links and images.',
        'performance'=>'Top pages by clicks, CTR as a fraction and average position.',
        'inspect'=>'Google indexed version, not a live fetch. Requires a content ID.',
        'compare'=>'Compare top pages with the preceding equal period. Missing values are unknown.',
        'opportunities'=>'Rank click losses, low CTR and near-first-page signals. Not traffic forecasts.',
        'queries'=>'Top Google web searches for this page or site.',
    ];

    public function __construct(
        private string $report,
        private ?string $site = null,
        private ?\Closure $resolve = null,
        private ?\Closure $fetch = null,
        private ?SearchConsole $google = null
    ) {}

    public function getName(): string { return 'seo/' . $this->report; }
    public function getDescription(): string { return self::REPORTS[$this->report]; }

    public function getInputSchema(): array
    {
        $properties = ['id'=>['type'=>'integer','minimum'=>1,'description'=>'Published page, post or article ID. Required for delegated access.']];
        if (!in_array($this->report,['audit','inspect'],true)) {
            $properties += [
                'end_date'=>['type'=>'string','description'=>'Last inclusive day (YYYY-MM-DD, Pacific). Defaults to three days ago.'],
                'days'=>['type'=>'integer','minimum'=>1,'maximum'=>90,'default'=>28],
                'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>25],
            ];
        }
        if ($this->report === 'queries') {
            $properties['overlap'] = ['type'=>'boolean','description'=>'Site only. Show queries shared by multiple pages.'];
        }
        $schema = ['type'=>'object','properties'=>$properties,'additionalProperties'=>false];
        if (in_array($this->report,['audit','inspect'],true)) $schema['required'] = ['id'];
        return $schema;
    }

    private function permalink(int $id): ?string
    {
        $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
        $row = $db->setQuery('SELECT id,alias,catid,language FROM #__content WHERE state=1 AND id=' . $id)->loadObject();
        if (!$row) return null;
        $route = \Joomla\Component\Content\Site\Helper\RouteHelper::getArticleRoute(
            $row->id . ':' . $row->alias, $row->catid, $row->language
        );
        return \Joomla\CMS\Router\Route::link('site', $route, false, 0, true);
    }

    public function handle(array $arguments): array
    {
        $id = $arguments['id'] ?? null;
        if (array_diff_key($arguments, $this->getInputSchema()['properties']) || (array_key_exists('id',$arguments) && (!is_int($id) || $id < 1))
            || (!$id && in_array($this->report,['audit','inspect'],true))) {
            return ['error'=>'Expected a content ID.', 'code'=>'invalid_arguments'];
        }
        $site = $this->site ?? \Joomla\CMS\Uri\Uri::root();
        $url = !$id ? null : ($this->resolve ? ($this->resolve)($id) : $this->permalink($id));
        if ($id && (!$url || isset(PublicPageInspector::resolveUrl($url, $site)['error']))) {
            return ['error'=>'No public URL for this content.', 'code'=>'unavailable_page'];
        }
        if ($this->report !== 'audit') {
            $google = $this->google ?? SearchConsole::configured($site);
            if (!$google) return ['error'=>'Search Console is not configured.', 'code'=>'search_console_unconfigured'];
            return $google->report($this->report,$site,$url,$arguments);
        }
        $page = (new SitePublicFetchTool($this->site, $this->fetch))->fetchPage($url);
        if (isset($page['error'])) return ['error'=>'Cannot fetch public page.', 'code'=>$page['code']];
        if ($page['status'] !== 200 || $page['redirects']) {
            return ['url'=>$url, 'status'=>$page['status'], 'issues'=>[$page['redirects'] ? 'redirect' : 'http_error']];
        }
        return $this->audit($page);
    }

    private function audit(array $page): array
    {
        if (!class_exists(\DOMDocument::class) || trim($page['body']) === '') {
            return ['error'=>'HTML or DOM unavailable.', 'code'=>'html_unavailable'];
        }
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $page['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $x = new \DOMXPath($doc);
        $tags = [];
        foreach ($doc->getElementsByTagName('meta') as $node) {
            $tags[strtolower($node->getAttribute('name'))][] = trim($node->getAttribute('content'));
        }
        $canonical = [];
        foreach ($doc->getElementsByTagName('link') as $node) {
            if (preg_match('/\bcanonical\b/i', $node->getAttribute('rel'))) $canonical[] = trim($node->getAttribute('href'));
        }
        $robots = array_merge($tags['robots'] ?? [], $tags['googlebot'] ?? [], [$page['headers']['x-robots-tag'] ?? '']);
        $noindex = (bool) preg_match('/\b(noindex|none)\b/i', implode(',', $robots));
        $titles = $x->query('//head/title');
        $title = trim($titles->item(0)->textContent ?? '');
        $description = $tags['description'][0] ?? '';
        $h1 = $x->query('//h1')->length;
        $alt = $x->query('//img[not(@alt)]')->length;
        $empty = $x->query('//a[not(normalize-space(@href)) and not(@id or @name)]')->length;
        $issues = array_keys(array_filter([
            'missing_title'=>$title === '', 'multiple_titles'=>$titles->length > 1,
            'missing_description'=>$description === '', 'multiple_descriptions'=>count($tags['description'] ?? []) > 1,
            'missing_canonical'=>($canonical[0] ?? '') === '', 'multiple_canonicals'=>count($canonical)>1,
            'noindex'=>$noindex, 'missing_h1'=>$h1===0, 'multiple_h1'=>$h1>1,
            'images_missing_alt'=>$alt>0, 'empty_links'=>$empty>0,
        ]));
        return ['url'=>$page['url'], 'status'=>200, 'title'=>mb_substr($title,0,500),
            'description'=>mb_substr($description,0,1000), 'canonical'=>mb_substr($canonical[0] ?? '',0,2048),
            'robots'=>array_map(fn($v)=>mb_substr($v,0,256),array_slice(array_filter($robots),0,10)),
            'noindex'=>$noindex, 'h1_count'=>$h1, 'images_missing_alt'=>$alt,
            'links'=>$x->query('//a[@href]')->length, 'empty_links'=>$empty, 'issues'=>$issues];
    }
}
