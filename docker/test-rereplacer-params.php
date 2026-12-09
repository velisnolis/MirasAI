<?php
/**
 * rereplacer/update-item-simple and rereplacer/attach-condition keep the item's own params.
 *
 * Until 0.18.0 both rebuilt params from the simple defaults, so editing an item reset settings the simple form does
 * not cover, such as a replacement limit or the title and feed scope. mergeSimpleParams() is what both use now.
 * It needs no database, so the service is built without its constructor.
 *
 * Run from the repo root:
 *   php docker/test-rereplacer-params.php
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/packages/mirasai-joomla/packages/plg_mirasai_rereplacer/src/Support/RereplacerService.php';

use Mirasai\Plugin\Mirasai\Rereplacer\Support\RereplacerService;

$passed = 0;
$failed = 0;

function check(string $label, mixed $actual, mixed $expected): void
{
    global $passed, $failed;

    if ($actual === $expected) {
        echo "[PASS] {$label}\n";
        $passed++;

        return;
    }

    echo "[FAIL] {$label}\n";
    echo "       Expected: " . var_export($expected, true) . "\n";
    echo "       Actual:   " . var_export($actual, true) . "\n";
    $failed++;
}

$service = (new ReflectionClass(RereplacerService::class))->newInstanceWithoutConstructor();
$flags = ['word_search' => false, 'casesensitive' => false, 'strip_p_tags' => false];
$condition5 = ['id' => 5, 'alias' => 'home-ca', 'name' => 'Home CA'];
$condition7 = ['id' => 7, 'alias' => 'shop', 'name' => 'Shop'];

// An item made in the admin: settings the simple form does not cover, a key a later ReReplacer may add, condition 5.
$existing = $service->buildSimpleParams($flags, $condition5);
$existing['max_replacements'] = '3';
$existing['enable_in_title'] = '0';
$existing['enable_in_feeds'] = '1';
$existing['limit_tagselect'] = '1';
$existing['tagselect'] = 'img[alt]';
$existing['a_future_setting'] = 'kept';

$edited = $service->mergeSimpleParams($existing, ['word_search' => true, 'casesensitive' => true, 'strip_p_tags' => false], $condition5);
$untouched = ['max_replacements', 'enable_in_title', 'enable_in_feeds', 'limit_tagselect', 'tagselect', 'a_future_setting'];
check('an edit keeps the settings the simple form does not cover', array_intersect_key($edited, array_flip($untouched)), array_intersect_key($existing, array_flip($untouched)));
check('and changes the flags it was given', [$edited['word_search'], $edited['casesensitive'], $edited['strip_p_tags']], ['1', '1', '0']);
check('an edit that keeps the condition leaves it linked', [$edited['has_conditions'], $edited['condition_id'], $edited['condition_name']], ['1', '5', 'Home CA']);
check('nothing else changes', array_diff_assoc($edited, $existing), ['word_search' => '1', 'casesensitive' => '1']);

$attached = $service->mergeSimpleParams($existing, $flags, $condition7);
check('attaching a condition changes only the condition keys', array_diff_assoc($attached, $existing), ['condition_id' => '7', 'condition_alias' => 'shop', 'condition_name' => 'Shop']);

$cleared = $service->mergeSimpleParams($existing, $flags, null);
check('clearing the condition unlinks it and keeps the rest', array_diff_assoc($cleared, $existing), ['has_conditions' => '0', 'condition_id' => '', 'condition_alias' => '', 'condition_name' => '']);

// A regex item keeps regex on: attach-condition works on any item and must not turn its rule into a plain one.
$regex = $existing;
$regex['regex'] = '1';
$regex['treat_as_php'] = '1';
$regexAttached = $service->mergeSimpleParams($regex, $flags, $condition7);
check('attaching to a regex or PHP item keeps regex and PHP on', [$regexAttached['regex'], $regexAttached['treat_as_php']], ['1', '1']);

check('params that do not decode get the simple defaults', $service->mergeSimpleParams([], $flags, null), $service->buildSimpleParams($flags, null));
check('params missing some keys get the defaults for those only', $service->mergeSimpleParams(['max_replacements' => '2'], $flags, null)['max_replacements'] . '/' . $service->mergeSimpleParams(['max_replacements' => '2'], $flags, null)['enable_in_title'], '2/1');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
