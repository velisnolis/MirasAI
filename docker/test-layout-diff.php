<?php
/**
 * LayoutDiff on both hosts: what template/read since answers.
 *
 * Run from the repo root:
 *   php docker/test-layout-diff.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$wpFile = $root . '/packages/mirasai-wp/src/Tool/LayoutDiff.php';
$joomlaFile = $root . '/packages/mirasai-joomla/packages/lib_mirasai/src/Tool/LayoutDiff.php';
require_once $wpFile;
require_once $joomlaFile;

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

const COLUMN = 'root>section[0]>row[0]>column[0]';

/** @param list<array<string, mixed>> $children */
function inColumn(array $children): array
{
    return ['type' => 'layout', 'children' => [['type' => 'section', 'children' => [['type' => 'row', 'children' => [['type' => 'column', 'children' => $children]]]]]]];
}

function el(string $type, string $content, array $extra = []): array
{
    return ['type' => $type, 'props' => ['content' => $content]] + $extra;
}

$strip = static fn (string $file): string => preg_replace('/^namespace .*$|^ \* Mirrored in .*$/m', '', (string) file_get_contents($file));
check($strip($wpFile) === $strip($joomlaFile), 'the two copies are identical apart from the namespace and the mirror line');

foreach (['wordpress' => 'Mirasai\\WordPress\\Tool\\LayoutDiff', 'joomla' => 'Mirasai\\Library\\Tool\\LayoutDiff'] as $host => $D) {
    $old = inColumn([el('headline', 'A'), el('text', 'B'), el('text', 'C'), el('headline', 'D')]);

    $same = $D::compare($old, $old);
    check($same === ['changes' => [], 'change_count' => 0, 'truncated' => false], "$host: the same layout has no changes");

    $reordered = $old;
    $reordered['children'][0]['children'][0]['children'][0]['children'][1]['props'] = ['content' => 'B'];
    check($D::compare($old, $reordered)['change_count'] === 0, "$host: key order is not a change");

    $diff = $D::compare($old, inColumn([el('headline', 'A'), el('text', 'B2'), el('headline', 'D'), el('headline', 'D')]));
    check($diff['changes'] === [
        ['op' => 'update', 'path' => COLUMN . '>text[1]', 'type' => 'text', 'props' => ['content' => ['from' => 'B', 'to' => 'B2']]],
        ['op' => 'remove', 'old_path' => COLUMN . '>text[2]', 'type' => 'text'],
        ['op' => 'add', 'path' => COLUMN . '>headline[3]', 'type' => 'headline', 'element' => el('headline', 'D')],
    ], "$host: a changed prop, a removed element and a duplicate, in order");

    $inserted = $D::compare($old, inColumn([el('text', 'new'), el('headline', 'A'), el('text', 'B'), el('text', 'C'), el('headline', 'D')]));
    check($inserted['changes'] === [['op' => 'add', 'path' => COLUMN . '>text[0]', 'type' => 'text', 'element' => el('text', 'new')]], "$host: an insertion at the start does not show the shifted siblings");

    $shifted = $D::compare($old, inColumn([el('text', 'new'), el('headline', 'A'), el('text', 'B'), el('text', 'C'), el('headline', 'D2')]));
    check(($shifted['changes'][1] ?? null) === ['op' => 'update', 'path' => COLUMN . '>headline[4]', 'old_path' => COLUMN . '>headline[3]', 'type' => 'headline', 'props' => ['content' => ['from' => 'D', 'to' => 'D2']]], "$host: a change after a shift gives path and old_path");

    $byId = $D::compare(inColumn([['type' => 'text', 'props' => ['id' => 'old', 'content' => 'a']]]), inColumn([['type' => 'text', 'props' => ['id' => 'new', 'content' => 'n']], ['type' => 'text', 'props' => ['id' => 'old', 'content' => 'b']]]));
    check(array_column($byId['changes'], 'op') === ['add', 'update'] && ($byId['changes'][1]['old_path'] ?? null) === COLUMN . '>text[0]' && ($byId['changes'][1]['path'] ?? null) === COLUMN . '>text[1]', "$host: an element inserted before an edited one with a props.id is the addition, not the edit");
    $kept = $D::compare(inColumn([['type' => 'text', 'props' => ['id' => 'gone', 'content' => 'x']], ['type' => 'text', 'props' => ['id' => 'kept', 'content' => 'a']]]), inColumn([['type' => 'text', 'props' => ['id' => 'kept', 'content' => 'b']], ['type' => 'text', 'props' => ['id' => 'new', 'content' => 'y']]]));
    check(array_map(static fn (array $c): array => [$c['op'], $c['path'] ?? $c['old_path']], $kept['changes']) === [['remove', COLUMN . '>text[0]'], ['update', COLUMN . '>text[0]'], ['add', COLUMN . '>text[1]']] && ($kept['changes'][1]['props']['content'] ?? null) === ['from' => 'a', 'to' => 'b'], "$host: a removed element before one that keeps its id does not take its place");
    $moved = $D::compare(inColumn([el('headline', 'h'), el('image', 'i'), ['type' => 'text', 'props' => ['id' => 'x', 'content' => 't']]]), inColumn([['type' => 'text', 'props' => ['id' => 'x', 'content' => 't2']], el('headline', 'h2'), el('image', 'i2')]));
    check(array_map(static fn (array $c): array => [$c['op'], $c['path'] ?? $c['old_path']], $moved['changes']) === [['add', COLUMN . '>text[0]'], ['update', COLUMN . '>headline[1]'], ['update', COLUMN . '>image[2]'], ['remove', COLUMN . '>text[2]']], "$host: an element with an id moved over edited siblings does not turn their edits into removals");
    $renamed = $D::compare(inColumn([['type' => 'text', 'props' => ['id' => 'x', 'content' => 'a']]]), inColumn([['type' => 'text', 'props' => ['id' => 'y', 'content' => 'a']]]));
    check(($renamed['changes'][0]['props']['id'] ?? null) === ['from' => 'x', 'to' => 'y'], "$host: an id that changed is still the same element");

    $props = $D::compare(inColumn([['type' => 'text', 'props' => ['content' => 'x', 'margin' => 'small']]]), inColumn([['type' => 'text', 'props' => ['content' => 'x', 'status' => 'disabled']]]));
    check(($props['changes'][0]['props'] ?? null) === ['margin' => ['from' => 'small'], 'status' => ['to' => 'disabled']], "$host: a prop that is gone has only from, a new one only to");

    $bound = $D::compare(inColumn([el('text', 'x')]), inColumn([el('text', 'x', ['source' => ['query' => ['name' => 'posts']]])]));
    check(($bound['changes'][0]['fields']['source'] ?? null) === ['to' => ['query' => ['name' => 'posts']]], "$host: a binding shows under fields");

    $retyped = $D::compare(inColumn([el('text', 'x')]), inColumn([el('headline', 'x')]));
    check(array_column($retyped['changes'], 'op') === ['remove', 'add'], "$host: another type is a removal and an addition");

    $nested = $D::compare($old, ['type' => 'layout', 'children' => []]);
    check($nested['changes'] === [['op' => 'remove', 'old_path' => 'root>section[0]', 'type' => 'section']], "$host: a removed section is one change, not one per element");

    $many = [];
    for ($i = 0; $i < 150; $i++) {
        $many[] = el('text', "t{$i}");
    }
    $big = $D::compare(inColumn([]), inColumn($many));
    check(count($big['changes']) === $D::MAX_CHANGES && $big['change_count'] === 150 && $big['truncated'] === true, "$host: past MAX_CHANGES the list is cut and says how many there are");

    // The since helpers template/read uses.
    check($D::sinceArgument([]) === null && $D::sinceArgument(['since' => null]) === null, "$host: no since is a normal read");
    check($D::sinceArgument(['since' => ' abc ']) === 'abc', "$host: since is trimmed");
    check(($D::sinceArgument(['since' => 5])['code'] ?? null) === 'invalid_since' && ($D::sinceArgument(['since' => ''])['code'] ?? null) === 'invalid_since', "$host: since that is not an etag is refused");
    check($D::changesSince('e1', 'e1', null, $old) === ['since' => ['etag' => 'e1', 'found' => true, 'unchanged' => true], 'changes' => [], 'change_count' => 0], "$host: since the current etag is unchanged");
    check($D::changesSince('e0', 'e1', null, $old) === null, "$host: an etag with no snapshot gives null, for the full read");
    $atSince = ['layout' => inColumn([el('text', 'old')]), 'snapshot_id' => 7, 'created_at' => 0, 'rest_changed' => null];
    $since = $D::changesSince('e0', 'e1', $atSince, inColumn([el('text', 'new')]));
    check(($since['since'] ?? null) === ['etag' => 'e0', 'found' => true, 'unchanged' => false, 'snapshot_id' => 7, 'snapshot_created_at' => '1970-01-01T00:00:00Z'] && $since['change_count'] === 1, "$host: since a snapshot's etag names the snapshot; rest_changed only when it is known");
    check(($D::changesSince('e0', 'e1', ['rest_changed' => true] + $atSince, $old)['since']['rest_changed'] ?? null) === true, "$host: rest_changed is passed on");
    check(($D::sinceNotFound('e0')['found'] ?? null) === false, "$host: not found says found false");
    check(($D::sinceSchemaProperty()['type'] ?? null) === 'string', "$host: since is a string argument");
}

echo $fails === 0 ? "OK: $count checks\n" : "FAILED: $fails of $count checks\n";
exit($fails === 0 ? 0 : 1);
