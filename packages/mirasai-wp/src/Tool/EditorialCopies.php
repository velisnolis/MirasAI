<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/** Only invoked from Editorial. Never register the inverse as an MCP command. */
final class EditorialCopies extends AbstractTemplateElementWriteTool
{
    public function getName(): string { return 'template/copy-blocks'; }

    public function getInputSchema(): array
    {
        return ['type'=>'object','required'=>['post_id','path','if_match','copies'],'properties'=>[
            'post_id'=>['type'=>'integer'], 'path'=>['type'=>'string'], 'if_match'=>['type'=>'string'],
            'copies'=>['type'=>'array','items'=>['type'=>'object']],
            '_remove'=>['type'=>'array','items'=>['type'=>'string']],
            'dry_run'=>['type'=>'boolean'], 'confirm_guarded_write'=>['type'=>'boolean'],
        ],'additionalProperties'=>false];
    }

    public function handle(array $arguments): array
    {
        return $this->mutateTemplateElement($arguments, function (array $layout, array $args): array {
            $nav = new YoothemeElementNavigator();
            $path = $args['path'];
            $copies = $args['copies'];
            if (!array_is_list($copies) || !$copies || count($copies)>12 ||
                !preg_match('/^root(?:>[a-zA-Z0-9_-]+\[\d+\])*>(row|panel)\[\d+\]$/D',$path)) {
                return self::invalid('invalid_copies');
            }
            if (isset($args['_remove'])) {
                // Stored paths only, newest sibling first. The enclosing write pins the entire layout ETag.
                foreach (array_reverse($args['_remove']) as $remove) {
                    $deleted = $nav->deleteElement($layout,$remove);
                    if (isset($deleted['error'])) return $deleted;
                    $layout = $deleted['layout'];
                }
                return ['layout'=>$layout,'before'=>$args['_remove'],'after'=>[]];
            }

            $anchor = $path;
            $after = [];
            foreach ($copies as $values) {
                if (!is_array($values) || !self::valid($values)) return self::invalid('invalid_copy_fields');
                $copy = $nav->cloneElementBeside($layout,$path,$anchor,'after');
                if (isset($copy['error'])) return $copy;
                $layout = $copy['layout'];
                $anchor = $copy['new_path'];
                $element =& $layout;
                foreach (array_slice(explode('>',$anchor),1) as $segment) {
                    if (!preg_match('/^(.+)\[(\d+)\]$/D',$segment,$m) ||
                        ($element['children'][(int)$m[2]]['type'] ?? null) !== $m[1]) return self::invalid('invalid_path');
                    $element =& $element['children'][(int)$m[2]];
                }
                $info = ['path'=>$anchor,'images'=>[],'omitted_html'=>0];
                if (!self::edit($element,$values,$info) || !isset($info['panel']) ||
                    count($values['images'] ?? []) > count($info['images'])) return self::invalid('unsupported_block');
                unset($element);
                $after[] = $info;
            }
            return ['layout'=>$layout,'before'=>['source'=>$path,'copies'=>0],'after'=>$after];
        });
    }

    private static function invalid(string $code): array
    {
        return ['error'=>'Choose a static panel or a row with one panel and optional images.', 'code'=>$code];
    }

    private static function valid(array $values): bool
    {
        if (array_diff(array_keys($values),['title','meta','content','link','link_text','image','images'])) return false;
        foreach ($values as $key=>$v) {
            if ($key === 'images') {
                if (!is_array($v) || !array_is_list($v)) return false;
                foreach ($v as $image) if (!self::image($image)) return false;
            } elseif ($key === 'image') {
                if (!self::image($v)) return false;
            } elseif (!is_string($v) || strlen($v)>4000 || preg_match('/[<>\[\]{}\x00-\x08\x0b-\x1f]/',$v)) {
                return false;
            } elseif ($key === 'link') {
                if ($v !== '' && !preg_match('~^/(?!/)[a-zA-Z0-9_./#?=&%-]*$~D',$v) &&
                    !(str_starts_with($v,'https://') && filter_var($v,FILTER_VALIDATE_URL) && !parse_url($v,PHP_URL_USER))) return false;
            } elseif (str_contains($v,'&')) return false;
        }
        return true;
    }

    private static function image(mixed $value): bool
    {
        return is_string($value) && ($value === '' ||
            (!str_contains($value,'..') && preg_match('~^/?wp-content/uploads/[a-zA-Z0-9_./-]+\.(?:png|jpe?g|webp|gif|avif)$~iD',$value)));
    }

    private static function edit(array &$node, array $values, array &$info): bool
    {
        $type = $node['type'] ?? '';
        if (isset($node['source']) || isset($node['source_extended']) || isset($node['props']['source'])) return false;
        if ($type === 'panel' && !isset($info['panel'])) {
            unset($values['images']);
            $node['props'] = $values + ($node['props'] ?? []);
            $info['panel'] = array_intersect_key($node['props'],array_flip(['title','meta','content','image','link','link_text']));
            return empty($node['children']);
        }
        if ($type === 'image') {
            $index = count($info['images']);
            if (isset($values['images'][$index])) $node['props']['image'] = $values['images'][$index];
            $info['images'][] = $node['props']['image'] ?? '';
            return empty($node['children']);
        }
        if (!in_array($type,['row','column'],true)) return false;
        $children = [];
        foreach ($node['children'] ?? [] as $child) {
            if ($child['type'] === 'html') {
                ++$info['omitted_html'];
                continue;
            }
            if (!self::edit($child,$values,$info)) return false;
            $children[] = $child;
        }
        $node['children'] = $children;
        return true;
    }
}
