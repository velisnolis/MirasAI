<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

/** The public commands are derived from the authenticated identity, never from tool arguments. */
final class Editorial
{
    private const DESCRIPTIONS = [
        'access/me' => 'Return your site identity, editorial mode, allowed actions and content scope.',
        'changes/create' => 'Save a draft. Pass tool and its arguments including if_match. No live change.',
        'changes/preview' => 'Compare before and after. Return a confirmation token for the current state.',
        'changes/submit' => 'Submit a supervised draft for internal approval.',
        'changes/approve' => 'Approve a submitted draft after preview. Only another site administrator can approve.',
        'changes/apply' => 'Apply an approved or autonomous change after preview. May change the public site.',
        'changes/history' => 'List recent changes visible to you, newest first.',
        'changes/revert' => 'Create an inverse draft against the version written by this change. Review before applying.',
    ];
    private const WRITES = ['template/copy-blocks','fields/update','template/element-update-props','template/element-move','content/update'];

    public static function mode(array $policy): string
    {
        return $policy['mode'] ?? ($policy['role'] === 'advanced' ? 'autonomous' : 'supervised');
    }

    public static function names(string|ClientAccess|null $profile): array
    {
        if ($profile === null && ClientStore::reviewer()) {
            return ['access/me','changes/history','changes/preview','changes/approve'];
        }
        if (!$profile instanceof ClientAccess) {
            return [];
        }
        $names = ['access/me'];
        if (!array_intersect(self::WRITES, $profile->policy['tools'])) {
            return $names;
        }
        array_push($names, 'changes/create','changes/preview','changes/history','changes/revert');
        $mode = self::mode($profile->policy);
        if ($mode === 'supervised') $names[] = 'changes/submit';
        if (in_array($mode, ['supervised','autonomous'], true)) $names[] = 'changes/apply';
        return $names;
    }

    public static function tools(string|ClientAccess|null $profile): array
    {
        $tools = [];
        foreach (self::names($profile) as $name) {
            $props = match ($name) {
                'access/me','changes/history' => [],
                'changes/create' => [
                    'tool'=>['type'=>'string','enum'=>array_values(array_intersect(self::WRITES,$profile->policy['tools']))],
                    'arguments'=>['type'=>'object','description'=>'Scoped target, if_match and tool-specific values. Omit confirmation parameters.'],
                ],
                default => ['change_id'=>['type'=>'string']],
            };
            if (in_array($name,['changes/approve','changes/apply'],true)) {
                $props['preview_token'] = ['type'=>'string'];
                $props['confirm_guarded_write'] = ['type'=>'boolean'];
            }
            $read = in_array($name,['access/me','changes/history','changes/preview'],true);
            $tools[] = [
                'name'=>$name, 'description'=>self::DESCRIPTIONS[$name] . ($name === 'changes/create' && $profile->permits('template/copy-blocks')
                    ? ' For template/copy-blocks pass post_id, path (static panel or row with one panel), if_match from template/element-list and copies (1-12 objects). Each copy can override plain title, meta, content, link_text, link (HTTPS or site path), image (uploads path) and images (sibling image paths in order). Unspecified values are copied. HTML blocks are omitted. Show the preview before submitting.' : ''),
                'inputSchema'=>['type'=>'object','properties'=>(object)$props,'required'=>array_keys($props),'additionalProperties'=>false],
                'metadata'=>['risk_level'=>$read ? 'read' : 'guarded_write'],
                'annotations'=>['readOnlyHint'=>$read],
            ];
        }
        return $tools;
    }

    public static function run(string $name, array $args, ?ClientAccess $profile, callable $execute, callable $node): array
    {
        $schemas = array_column(self::tools($profile), 'inputSchema', 'name');
        if (!isset($schemas[$name]) || array_diff_key($args, (array)$schemas[$name]['properties'])) {
            return self::fail('invalid_arguments');
        }
        if ($name === 'access/me') {
            if (!$profile) return ['user_id'=>ClientStore::reviewer(),'role'=>'internal'];
            return ['user_id'=>$profile->userId,'mode'=>self::mode($profile->policy)]
                + array_intersect_key($profile->policy,array_flip(['role','ids','categories','exclude','fields','style_vars','tools']));
        }
        return self::change($name,$args,$profile,$execute,$node);
    }

    private static function fail(string $code): array
    {
        return ['error'=>'Change unavailable. Review permissions, state and current content.', 'code'=>$code];
    }

    private static function summary(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'change_id','author','mode','tool','target','field','path','state','created_at',
            'submitted_at','approved_at','reviewer','applied_at','applied_by','reverts','new_etag',
        ]));
    }

    private static function visible(array $row, ?ClientAccess $profile): bool
    {
        if (!$profile) return true;
        return $row['author'] === $profile->userId
            && $profile->target($row['tool'],$row['args']) === $row['target']
            && ClientStore::allows($profile,$row['target'],$row['tool']);
    }

    private static function change(string $name, array $args, ?ClientAccess $profile, callable $execute, callable $node): array
    {
        if ($name === 'changes/history') {
            $items = [];
            foreach (ClientStore::changes($profile?->userId) as $raw) {
                $row = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                if (self::visible($row,$profile)) $items[] = self::summary($row);
            }
            return ['changes'=>$items];
        }
        if ($name === 'changes/create') {
            return self::draft($profile,$args['tool'] ?? '',$args['arguments'] ?? [],$execute,$node);
        }
        $id = $args['change_id'] ?? '';
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,15}-[a-f0-9]{32}$/D',$id)) return self::fail('invalid_change');
        $raw = ClientStore::changes($profile?->userId,$id)[0] ?? null;
        if (!$raw) return self::fail('change_unavailable');
        $row = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!self::visible($row,$profile) || $row['change_id'] !== $id) return self::fail('change_unavailable');
        $actor = $profile?->userId ?? ClientStore::reviewer();
        $revision = ClientStore::read($row['author'])['revision'] ?? '';
        $current = $revision !== '' && hash_equals($row['policy'],hash('sha256',$revision));
        $token = hash_hmac('sha256',$actor.':'.($profile ? 'apply' : 'approve').':'.$id.':'.$row['state'],$row['nonce']);
        if ($name === 'changes/preview') {
            $result = self::summary($row) + ['before'=>$row['before'],'after'=>$row['after'],'policy_current'=>$current];
            if ($current && self::ready($row,$profile,$actor)) $result['preview_token'] = $token;
            return $result;
        }
        if ($name === 'changes/revert' && $row['state'] === 'applied' && isset($row['inverse'],$row['new_etag'])) {
            return self::draft($profile,$row['tool'],$row['inverse'] + ['if_match'=>$row['new_etag']],$execute,$node,$id);
        }
        if (!$current || !ClientStore::user($row['author'])) return self::fail('policy_changed');
        if ($name === 'changes/submit' && $row['state'] === 'draft' && $row['mode'] === 'supervised') {
            $row['state'] = 'submitted';
            $row['submitted_at'] = gmdate('c');
            return ClientStore::persist($row,$raw) ? self::summary($row) : self::fail('change_conflict');
        }
        if (!in_array($name,['changes/approve','changes/apply'],true) || !self::ready($row,$profile,$actor)) {
            return self::fail('invalid_transition');
        }
        if (($args['confirm_guarded_write'] ?? null) !== true || !is_string($args['preview_token'] ?? null)
            || !hash_equals($token,$args['preview_token'])) return self::fail('preview_required');
        if ($name === 'changes/approve') {
            $row['state'] = 'approved';
            $row['reviewer'] = $actor;
            $row['approved_at'] = gmdate('c');
            return ClientStore::persist($row,$raw) ? self::summary($row) : self::fail('change_conflict');
        }

        // Re-run the native preview under the author's current identity and original if_match.
        $preview = $execute($row['tool'],$row['args'] + ['dry_run'=>true]);
        if (isset($preview['error'])) return $preview;
        if (empty($preview['preview_token']) || empty($preview['would_change'])) return self::fail('stale_change');
        $row['state'] = 'applying';
        if (!ClientStore::persist($row,$raw)) return self::fail('change_conflict');
        $claimed = json_encode($row,JSON_THROW_ON_ERROR);
        $result = $execute($row['tool'],$row['args'] + [
            'dry_run'=>false,'confirm_guarded_write'=>true,'preview_token'=>$preview['preview_token'],
        ]);
        if (isset($result['error']) || empty($result['new_etag'])) {
            $row['state'] = 'needs_review';
            ClientStore::persist($row,$claimed);
            return self::fail('verify_target_before_retry');
        }
        $row['state'] = 'applied';
        $row['new_etag'] = $result['new_etag'];
        $row['applied_by'] = $actor;
        $row['applied_at'] = gmdate('c');
        return ClientStore::persist($row,$claimed) ? self::summary($row) : self::fail('verify_target_before_retry');
    }

    private static function ready(array $row, ?ClientAccess $profile, int $actor): bool
    {
        if (!$profile) return $row['state'] === 'submitted' && $actor && $actor !== $row['author'];
        return ($row['mode'] === 'autonomous' && $row['state'] === 'draft')
            || ($row['mode'] === 'supervised' && $row['state'] === 'approved' && $row['reviewer'] !== $actor);
    }

    private static function draft(ClientAccess $profile, string $tool, array $args, callable $execute, callable $node, ?string $reverts = null): array
    {
        if (($reverts === null && array_key_exists('_remove',$args)) || !in_array($tool,self::WRITES,true) || !$profile->target($tool,$args)
            || array_intersect(array_keys($args),['dry_run','confirm_guarded_write','preview_token','include_element'])
            || !is_string($args['if_match'] ?? null)) return self::fail('invalid_proposal');
        $preview = $execute($tool,$args + ['dry_run'=>true]);
        if (isset($preview['error'])) return $preview;
        if (empty($preview['would_change']) || empty($preview['preview_token'])) return self::fail('no_change');
        $target = $profile->target($tool,$args);
        $row = [
            'author'=>$profile->userId, 'change_id'=>$profile->userId.'-'.bin2hex(random_bytes(16)),
            'nonce'=>bin2hex(random_bytes(32)), 'policy'=>hash('sha256',$profile->policy['revision']),
            'mode'=>self::mode($profile->policy), 'created_at'=>gmdate('c'), 'state'=>'draft',
            'tool'=>$tool, 'args'=>$args, 'target'=>$target,
        ];
        if ($reverts) $row['reverts'] = $reverts;
        $inverse = $args;
        unset($inverse['if_match']);
        if ($tool === 'fields/update') {
            $row['field'] = $args['field'];
            $row['before'] = $preview['before'];
            $row['after'] = $preview['after'];
            $inverse['value'] = $row['before'];
        } elseif ($tool === 'template/copy-blocks') {
            $row['path'] = $args['path'];
            $row['before'] = $preview['before'];
            $row['after'] = $preview['after'];
            if (isset($args['_remove'])) {
                unset($inverse['_remove']);
            } else {
                $inverse['_remove'] = array_column($preview['after'],'path');
            }
        } elseif ($tool === 'content/update') {
            $key = array_key_first($preview['changes']);
            $row += $preview['changes'][$key];
            $inverse[$key] = $row['before'];
        } elseif ($tool === 'template/element-update-props') {
            $row['path'] = $args['path'];
            $old = $node([ClientAccess::TARGET=>$target,'path'=>$args['path']]);
            if (($old['etag'] ?? null) !== $args['if_match']) return self::fail('stale_etag');
            $row['before'] = $old['element']['props']['content'] ?? null;
            $row['after'] = $args['props']['content'];
            $inverse['props'] = ['content'=>$row['before']];
        } else {
            $row['before'] = $preview['old_path'];
            $row['after'] = $preview['new_path'];
            $inverse = self::reverseMove($target,$row['before'],$row['after'],$node);
            if (!$inverse) return self::fail('unsupported_move');
        }
        // Only offer edits we can safely undo with the same CMS validators.
        if ($tool === 'fields/update' || $tool === 'template/element-update-props') {
            if ($row['before'] === null || !$profile->target($tool,$inverse)) return self::fail('not_reversible');
            $check = $execute($tool,$inverse + ['if_match'=>$args['if_match'],'dry_run'=>true]);
            if (isset($check['error'])) return self::fail('not_reversible');
        }
        if ($tool === 'content/update' && !in_array($row['before'],[0,1,'draft','publish'],true)) {
            return self::fail('not_reversible');
        }
        $row['inverse'] = $inverse;
        if (!ClientStore::persist($row)) return self::fail('draft_not_saved');
        return self::summary($row);
    }

    private static function reverseMove(int $target, string $old, string $new, callable $node): ?array
    {
        // Indices count all siblings. The displaced sibling is the inverse anchor.
        if (!preg_match('/^(.*)>[^>]+\[(\d+)\]$/D',$old,$a)
            || !preg_match('/^(.*)>[^>]+\[(\d+)\]$/D',$new,$b) || $a[1] !== $b[1]) return null;
        $from = (int)$a[2];
        $down = $from < (int)$b[2];
        $parent = $node([ClientAccess::TARGET=>$target,'path'=>$a[1],'include_children'=>true]);
        $type = $parent['element']['children'][$from + ($down ? 1 : -1)]['type'] ?? null;
        if (!$type) return null;
        return [ClientAccess::TARGET=>$target, 'path'=>$new,
            ($down ? 'before_path' : 'after_path')=>$a[1].'>'.$type.'['.$from.']'];
    }
}
