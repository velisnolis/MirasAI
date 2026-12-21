<?php
/**
 * Test: YOOtheme 5.1's element schemas on both hosts: reading them (YoothemeElementSchemaSource), element
 * placement against their allowedChildren (YoothemeElementPlacement) and the catalog search of
 * template/element-types (YoothemeElementCatalog). The rules and components below have the shape
 * YOOtheme\Builder\ElementSchemas produced on a 5.1.0-beta.1 site (2026-12-10).
 *
 * Run from the repo root:
 *   php docker/test-element-placement.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);

foreach (['YoothemeElementSchemaSource', 'YoothemeElementPlacement', 'YoothemeElementCatalog'] as $class) {
    require_once $root . "/packages/mirasai-wp/src/Tool/{$class}.php";
}
require_once $root . '/packages/mirasai-joomla/packages/plg_mirasai_yootheme/src/Tool/YoothemeBoot.php';
foreach (['YoothemeElementSchemaSource', 'YoothemeElementPlacement', 'YoothemeElementCatalog'] as $class) {
    require_once $root . "/packages/mirasai-joomla/packages/plg_mirasai_yootheme/src/Tool/{$class}.php";
}

// template/element-types on each host, for its search argument.
foreach (['ToolInterface', 'AbstractTool', 'ToolArgumentValidator', 'YoothemeWpHelper', 'YoothemeElementNavigator', 'SourceListPaths', 'TemplateElementSourceSupportTrait', 'TemplateReadTool', 'TemplateElementTypesTool'] as $class) {
    require_once $root . "/packages/mirasai-wp/src/Tool/{$class}.php";
}
foreach (['ToolInterface', 'AbstractTool', 'YooThemeHelper', 'YooThemeElementNavigator'] as $class) {
    require_once $root . "/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/{$class}.php";
}
require_once $root . '/packages/mirasai-joomla/packages/plg_mirasai_yootheme/src/Tool/TemplateElementTypesTool.php';
require_once $root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/SystemInfoTool.php';

// A Joomla root without YOOtheme: YoothemeBoot::ensure() finds no bootstrap.php.
define('JPATH_ROOT', $root . '/docker/fixtures/no-such-joomla');

$fails = 0;
$count = 0;
function check(bool $ok, string $name): void
{
    global $fails, $count;
    $count++;
    if (!$ok) {
        $fails++;
        echo "FAIL: $name\n";
    }
}

const RULES = [
    'layout' => ['enum' => ['section']],
    'section' => ['enum' => ['row']],
    'fragment' => ['enum' => ['row']],
    'row' => ['enum' => ['column']],
    'column' => ['not' => ['enum' => ['column', 'grid_item', 'layout', 'row', 'section']]],
    'grid' => ['enum' => ['grid_item']],
    'grid_item' => null,
    'headline' => null,
    'text' => null,
];

$el = static fn (string $type, array $children = []): array => ['type' => $type, 'props' => [], 'children' => $children];
$page = static fn (array $columnChildren): array => $el('layout', [$el('section', [$el('row', [$el('column', $columnChildren)])])]);

const COMPONENTS = [
    'accordion' => ['type' => 'accordion', 'title' => 'Accordion', 'description' => 'A stack of expandable content panels; use it for FAQs or dense optional detail.', 'synonyms' => ['collapsible panels', 'expandable list', 'FAQ']],
    'grid' => ['type' => 'grid', 'title' => 'Grid', 'description' => 'A grid of repeated items such as cards or teasers.', 'synonyms' => ['card grid', 'tiles']],
    'grid_item' => ['type' => 'grid_item', 'title' => 'Grid Item', 'description' => 'One item inside a grid.'],
    'headline' => ['type' => 'headline', 'title' => 'Headline', 'description' => 'A standalone styled heading; use text for body copy.', 'synonyms' => ['heading', 'title', 'hero heading']],
    'text' => ['type' => 'text', 'title' => 'Text', 'description' => 'Rich body copy.'],
];

foreach ([
    'wordpress' => '\\Mirasai\\WordPress\\Tool\\',
    'joomla' => '\\Mirasai\\Plugin\\Mirasai\\Yootheme\\Tool\\',
] as $host => $ns) {
    $P = $ns . 'YoothemeElementPlacement';
    $S = $ns . 'YoothemeElementSchemaSource';
    $C = $ns . 'YoothemeElementCatalog';
    $placement = new $P(RULES);
    $before = $page([$el('headline')]);

    check($placement->check($before, $page([$el('headline'), $el('text')])) === null, "$host: an element added to a column passes");
    check($placement->check($before, $page([$el('grid', [$el('grid_item'), $el('grid_item')])])) === null, "$host: items inside their own parent pass");
    check($placement->check($before, $page([$el('flart_grid', [$el('flart_item', [$el('anything')])])])) === null, "$host: third-party types without rules pass, in a column and inside each other");

    $headlineInRow = $el('layout', [$el('section', [$el('row', [$el('column', []), $el('headline')])])]);
    $rejection = $placement->check($before, $headlineInRow);
    check(($rejection['code'] ?? null) === 'invalid_placement', "$host: a headline inside a row is refused");
    check(($rejection['at'] ?? null) === 'root>section[0]>row[0]>headline[1]', "$host: the refusal names the path");
    check(($rejection['misplaced'][0]['allowed_parents'] ?? null) === ['column'], "$host: it says where a headline goes");
    check(($rejection['misplaced'][0]['parent_accepts'] ?? null) === ['column'], "$host: it says what a row takes");
    check(str_contains((string) ($rejection['error'] ?? ''), 'It goes inside: column.'), "$host: the message carries the hint");

    $itemInColumn = $placement->check($before, $page([$el('headline'), $el('grid_item')]));
    check(($itemInColumn['code'] ?? null) === 'invalid_placement' && ($itemInColumn['misplaced'][0]['allowed_parents'] ?? null) === ['grid'], "$host: an item straight in a column is refused and pointed at its parent");

    check(($placement->check($before, $el('layout', [$el('row')]))['at'] ?? null) === 'root>row[0]', "$host: a row straight in the layout is refused");

    // What the layout already had is not this write's fault: only a pair that becomes more frequent is refused.
    check($placement->check($headlineInRow, $headlineInRow) === null, "$host: an existing misplacement does not block an unrelated write");
    $movedAround = $el('layout', [$el('section', [$el('row', [$el('headline'), $el('column', [$el('text')])])])]);
    check($placement->check($headlineInRow, $movedAround) === null, "$host: an existing misplacement that only moves within its parent is not new");
    $twoInRow = $el('layout', [$el('section', [$el('row', [$el('column', []), $el('headline'), $el('headline')])])]);
    $second = $placement->check($headlineInRow, $twoInRow);
    check(($second['misplaced_count'] ?? null) === 1 && ($second['at'] ?? null) === 'root>section[0]>row[0]>headline[2]', "$host: a second one of the same pair is refused, and only it is reported");

    $many = $placement->check($before, $el('layout', [$el('section', [$el('row', array_fill(0, 12, $el('text')))])]));
    check(($many['misplaced_count'] ?? null) === 12 && count($many['misplaced'] ?? []) === 10, "$host: the count is complete and the list is capped");

    check($placement->check($before, $el('layout', [['props' => []], 'not an element'])) === null, "$host: nodes without a type are left alone");
    check((new $P([]))->check($before, $headlineInRow) === null, "$host: no rules, nothing refused");

    // The schema source reads ElementSchemas through its public API only.
    $schemas = new class {
        public function manifestHash(): string
        {
            return 'm';
        }

        /** @param list<string> $hashes */
        public function blobs(array $hashes): array
        {
            $all = [
                'm' => json_encode(['kind' => 'yootheme/builder', 'components' => [
                    'row' => ['hash' => 'h1', 'title' => 'Row'],
                    'headline' => ['hash' => 'h2', 'title' => 'Headline', 'description' => 'A heading.', 'synonyms' => ['title', 7]],
                    'broken' => ['title' => 'No hash'],
                ]]),
                'h1' => json_encode(['allowedChildren' => ['enum' => ['column']]]),
                'h2' => json_encode(['title' => 'Headline', 'properties' => ['props' => ['properties' => ['parallax_x' => ['type' => 'string']]]]]),
            ];

            return array_intersect_key($all, array_flip($hashes));
        }
    };
    $read = $S::fromSchemas($schemas);
    check(($read['props']['headline']['parallax_x']['type'] ?? null) === 'string', "$host: subpanel properties survive the schema manifest");
    check(($read['allowed_children'] ?? null) === ['row' => ['enum' => ['column']], 'headline' => null], "$host: each type maps to its allowedChildren");
    check(($read['components']['headline'] ?? null) === ['type' => 'headline', 'title' => 'Headline', 'description' => 'A heading.', 'synonyms' => ['title']], "$host: a component keeps its title, description and string synonyms");
    check(($read['components']['row'] ?? null) === ['type' => 'row', 'title' => 'Row'] && !isset($read['components']['broken']), "$host: empty fields are left out and an entry without a hash is skipped");

    $empty = new class {
        public function manifestHash(): string
        {
            return 'm';
        }

        public function blobs(array $hashes): array
        {
            return ['m' => '{"components":{}}'];
        }
    };
    check($S::fromSchemas($empty) === null, "$host: a manifest without components gives no schemas");
    check($S::load() === null && $P::fromInstalledBuilder() === null && $C::fromInstalledBuilder() === null, "$host: without YOOtheme there are no schemas, rules or catalog");

    // Catalog search, as template/element-types with search.
    $catalog = new $C(COMPONENTS, new $P(RULES));
    $types = static fn (array $hits): array => array_column($hits, 'type');
    check($types($catalog->search('faq')) === ['accordion'], "$host: a synonym finds the element");
    check($types($catalog->search('heading'))[0] === 'headline', "$host: a synonym outranks a word in another description");
    check($types($catalog->search('Grid'))[0] === 'grid' && in_array('grid_item', $types($catalog->search('grid')), true), "$host: the type and title rank first, case-insensitively");
    check($types($catalog->search('item')) === ['grid_item', 'grid'], "$host: underscores split words, so item finds grid_item first (grid only says items)");
    check($types($catalog->search('expand')) === ['accordion'], "$host: a word of three letters or more matches the start of a word");
    check($catalog->search('ab') === [] && $catalog->search('  ') === [], "$host: short prefixes and empty searches find nothing");
    check(($catalog->search('faq')[0]['allowed_parents'] ?? null) === ['column'], "$host: a hit says where it goes (an open column when nothing lists it)");
    check(($catalog->search('grid item')[0]['type'] ?? null) === 'grid_item' && ($catalog->search('grid item')[0]['allowed_parents'] ?? null) === ['grid'], "$host: more matching words rank higher, and an item goes inside its parent");
    check(count($catalog->search('a e i o u text heading grid faq', 2)) === 2, "$host: the limit caps the hits");

    // template/element-types with search.
    $T = $ns . 'TemplateElementTypesTool';
    $tool = (new ReflectionClass($T))->newInstanceWithoutConstructor();
    $schema = $tool->getInputSchema();
    check(($schema['properties']['search']['type'] ?? null) === 'string', "$host: template/element-types takes search");
    $found = $T::searchCatalog(['search' => ' faq '], $catalog);
    check(($found['search'] ?? null) === 'faq' && ($found['count'] ?? null) === 1 && ($found['components'][0]['type'] ?? null) === 'accordion', "$host: search returns the matching components");
    check(($found['source'] ?? null) === 'YOOtheme\\Builder\\ElementSchemas', "$host: search names its source");
    check(($T::searchCatalog(['search' => '  '], $catalog)['code'] ?? null) === 'invalid_search', "$host: an empty search is refused");
    check(($T::searchCatalog(['search' => 'faq', 'key' => 'abc'], $catalog)['code'] ?? null) === 'search_with_target', "$host: search does not take a target");
    check(($T::searchCatalog(['search' => 'faq'], null)['code'] ?? null) === 'element_catalog_unavailable', "$host: without 5.1 schemas search says so");
    check(($T::searchCatalog(['search' => 'zzz'], $catalog)['count'] ?? null) === 0, "$host: no hit is an empty list, not an error");
}

// system/info yootheme.mcp_supported: YOOtheme ships its own MCP from 5.1, betas included.
$mcpCases = [
    '5.1.0-beta.1' => true, '5.1.0' => true, '5.1' => true, '5.2.3' => true, '6.0.0' => true,
    '5.0.20' => false, '4.5.33' => false, '' => false, 'unknown' => false,
];
foreach (['wordpress' => 'Mirasai\\WordPress\\Tool\\YoothemeWpHelper', 'joomla' => 'Mirasai\\Library\\Tool\\SystemInfoTool'] as $host => $class) {
    foreach ($mcpCases as $version => $expected) {
        check($class::supportsYoothemeMcp((string) $version) === $expected, "$host: YOOtheme $version mcp_supported is " . var_export($expected, true));
    }
    check($class::supportsYoothemeMcp(null) === false, "$host: no YOOtheme version is not mcp_supported");
}

echo $fails === 0 ? "OK: $count checks\n" : "FAILED: $fails of $count checks\n";
exit($fails === 0 ? 0 : 1);
