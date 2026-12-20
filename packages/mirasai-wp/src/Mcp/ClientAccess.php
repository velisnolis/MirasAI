<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

/** A grant belongs to one CMS account on this site. Role ceilings cannot be expanded by a form submission. */
final class ClientAccess
{
    public const TARGET = 'post_id';
    public const GLOBAL_READS = [
        'menu/item-list', 'template/list', 'template/read', 'template/style-read', 'system/info', 'system/diagnose',
    ];
    private const READ = [...self::GLOBAL_READS, 'template/element-list', 'template/element-read',
        'style/read', 'content/list', 'content/read', 'fields/list', 'seo/audit', 'seo/performance', 'seo/queries', 'seo/inspect', 'seo/compare', 'seo/opportunities'];
    public const STYLE = ['style/read','style/propose','style/history','style/revert'];
    private const EDIT = ['template/copy-blocks', 'style/propose', 'style/history', 'style/revert', 'fields/update', 'template/element-update-props'];
    private const ADVANCED = ['template/element-move', 'content/update'];

    public static function ceiling(string $role): array
    {
        return match ($role) {
            'viewer' => self::READ,
            'editor' => array_merge(self::READ, self::EDIT),
            'advanced' => array_merge(self::READ, self::EDIT, self::ADVANCED),
            default => [],
        };
    }

    public function __construct(public int $userId, public array $policy)
    {
        $tools = $policy['tools'] ?? [];
        if ($userId < 1 || !$tools || array_diff($tools, self::ceiling($policy['role'] ?? ''))) {
            throw new \InvalidArgumentException('Invalid user or tool selection.');
        }
    }

    public function permits(string $tool): bool
    {
        return in_array($tool, $this->policy['tools'], true);
    }

    public function includes(int $id, array $categories): bool
    {
        return $id > 0 && !in_array($id, $this->policy['exclude'], true)
            && (in_array($id, $this->policy['ids'], true) || array_intersect($categories, $this->policy['categories']));
    }

    public function target(string $tool, array $args): ?int
    {
        if (!$this->permits($tool) || array_intersect(array_keys($args), [
            'key', 'module_id', 'widget_id', 'include_meta_values', 'parent_id', 'slug',
        ])) {
            return null;
        }
        $key = str_starts_with($tool, 'content/') || str_starts_with($tool, 'seo/') ? 'id' : self::TARGET;
        $id = $args[$key] ?? null;
        if ($tool === 'fields/update' && !in_array($args['field'] ?? null, $this->policy['fields'], true)) {
            return null;
        }
        if ($tool === 'template/element-update-props') {
            $props = $args['props'] ?? [];
            $value = $props['content'] ?? null;
            if ((array_key_exists('merge', $args) && $args['merge'] !== true) || !is_array($props) || array_keys($props) !== ['content']
                || !is_string($value) || preg_match('/[<>&{}\[\]\x00]/', $value)) {
                return null;
            }
        }
        return is_int($id) && $id > 0 ? $id : null;
    }

    public static function readSchema(string $name, array $schema): array
    {
        if (in_array($name, ['template/element-list','template/element-read'], true)) {
            unset($schema['properties']['key'], $schema['properties']['module_id'], $schema['properties']['widget_id']);
            $schema['required'] = array_values(array_unique([...($schema['required'] ?? []), self::TARGET]));
            $schema['properties'][self::TARGET]['description'] = 'An authorized content ID.';
        }
        if ($name === 'template/read') {
            unset($schema['properties']['since'], $schema['properties']['widget_id']);
        }
        if ($name === 'template/list') {
            $schema['properties']['storages']['items']['enum'] = ['template', 'post'];
            $schema['properties']['storages']['description'] = 'Defaults to templates. Posts require content access.';
        }
        if ($name === 'content/read') {
            unset($schema['properties']['include_meta_values']);
        }
        if ($name !== 'content/list') {
            return $schema;
        }
        return ['type'=>'object', 'additionalProperties'=>false, 'properties'=>[
            'limit'=>['type'=>'integer', 'minimum'=>1, 'maximum'=>100, 'default'=>20],
            'post_type'=>['type'=>'string', 'enum'=>['page','post'], 'default'=>'page'],
        ]];
    }

    public function filter(string $tool, array $result): array
    {
        if (isset($result['error'])) {
            return ['error'=>'Request failed.', 'code'=>$result['code'] ?? 'request_failed'];
        }
        if ($tool === 'fields/list') {
            $fields = [];
            foreach ($result['fields'] as $field) {
                if (in_array($field['field'], $this->policy['fields'], true)) {
                    $field['writable'] = $field['writable'] && $this->permits('fields/update');
                    $fields[] = $field;
                }
            }
            $result['fields'] = $fields;
        }
        if ($tool === 'content/update') {
            return array_intersect_key($result, array_flip([
                'id', 'title', 'action', 'dry_run', 'would_change', 'changes', 'etag', 'old_etag', 'new_etag',
            ]));
        }
        if ($tool === 'template/style-read') {
            return array_intersect_key($result, array_flip(['active','overrides','compiled_css','compiled_css_status','etag']));
        }
        if ($tool === 'template/read') {
            return array_intersect_key($result, array_flip(['key','storage','id','name','label','mode','layout','tree','bindings','etag']));
        }
        if ($tool === 'system/info' || $tool === 'system/diagnose') {
            $theme = $result['yootheme'] ?? $result['services']['yootheme'] ?? [];
            return [
                'mirasai_version' => $result['mirasai_version'] ?? null,
                'cms_version' => $result['cms_version'] ?? $result['wordpress']['version'] ?? null,
                'php_version' => $result['php_version'] ?? $result['php']['version'] ?? null,
                'yootheme' => array_intersect_key($theme, array_flip(['installed','active','version'])),
            ];
        }
        if ($tool === 'content/read') {
            if (!empty($result['has_yootheme_builder']) && !$this->permits('template/read')) {
                unset($result['content'], $result['introtext'], $result['fulltext']);
            }
            return array_intersect_key($result, array_flip([
                'id', 'title', 'state', 'status', 'etag', 'language', 'has_yootheme_builder',
                'introtext', 'fulltext', 'content', 'excerpt', 'modified',
                ...($this->permits('template/read') ? ['yootheme_layout','yootheme_layout_summary'] : []),
            ]));
        }
        return $result;
    }

    public function preview(string $tool, array $args): string
    {
        return hash_hmac('sha256', $this->userId . ':' . PreviewToken::for($tool, $args), $this->policy['revision']);
    }

    /** Return the clear credential once. Only the policy goes into CMS storage. */
    public static function issue(int $userId, array $config, array $previous = []): array
    {
        $grant = new self($userId, $config);
        if (array_intersect(self::STYLE, $config['tools'])) {
            $vars = $config['style_vars'] ?? [];
            if (!$grant->permits('style/read') || !$vars || count($vars)>20 ||
                ($grant->permits('style/revert') && (!$grant->permits('style/propose') || !$grant->permits('style/history')))) {
                throw new \InvalidArgumentException('Cal lectura d’estil i entre 1 i 20 colors. Per revertir calen propostes i historial.');
            }
            foreach ($vars as $name) {
                if (!preg_match('/^@global-(?:(?:primary|secondary|muted|emphasis|link|link-hover|success|warning|danger|inverse)-)?(?:color|background|border)$/D',$name)) {
                    throw new \InvalidArgumentException('Variable de color global no admesa.');
                }
            }
        }
        if ((array_diff($config['tools'], self::STYLE, self::GLOBAL_READS) && !$config['ids'] && !$config['categories']) ||
            (!$config['fields'] && ($grant->permits('fields/list') || $grant->permits('fields/update')))) {
            throw new \InvalidArgumentException('Choose content and, for field tools, explicit fields.');
        }
        foreach (['fields/update'=>'fields/list','template/element-update-props'=>'template/element-list',
            'template/copy-blocks'=>'template/element-list','template/element-move'=>'template/element-list','content/update'=>'content/read'] as $write=>$read) {
            if ($grant->permits($write) && !$grant->permits($read)) {
                throw new \InvalidArgumentException("Also select $read.");
            }
        }
        $token = $previous ? null : 'mcl1.' . $userId . '.' . bin2hex(random_bytes(32));
        $config['digest'] = $previous['digest'] ?? hash('sha256', $token);
        $config['revision'] = bin2hex(random_bytes(32));
        return ['policy'=>$config, 'token'=>$token];
    }

    public static function tokenId(string $token): int
    {
        return preg_match('/^mcl1\.([1-9][0-9]{0,15})\.[a-f0-9]{64}$/D', $token, $m) ? (int) $m[1] : 0;
    }

    public static function verify(string $token, array $policy): ?self
    {
        $id = self::tokenId($token);
        if (!$id || empty($policy['revision']) || !hash_equals($policy['digest'] ?? '', hash('sha256', $token))) {
            return null;
        }
        return new self($id, $policy);
    }

    public static function authenticate(string $token): ?self
    {
        $id = self::tokenId($token);
        if (!$id) {
            return null;
        }
        $grant = self::verify($token, ClientStore::read($id));
        return $grant && ClientStore::user($id) ? $grant : null;
    }

    public function allowed(string $tool, array $args, \Mirasai\WordPress\Tool\ToolRegistry $registry): bool
    {
        if (!$this->permits($tool)) {
            return false;
        }
        if ($tool === 'content/list') {
            $limit = $args['limit'] ?? 20;
            return is_int($limit) && $limit >= 1 && $limit <= 100
                && in_array($args['post_type'] ?? 'page', ['post','page'], true);
        }
        if ($tool === 'template/list') {
            $storages = $args['storages'] ?? ['template'];
            return is_array($storages) && $storages && !array_diff($storages, ['template','post']);
        }
        if ($tool === 'template/read' && array_key_exists('key', $args)) {
            return is_string($args['key']) && trim($args['key']) !== ''
                && !array_diff(array_keys($args), ['key','mode']);
        }
        if ($tool !== 'template/read' && in_array($tool, self::GLOBAL_READS, true)) {
            return true;
        }
        if ($tool === 'template/read' && array_diff(array_keys($args), [self::TARGET,'mode'])) {
            return false;
        }
        $id = $this->target($tool, $args);
        if (!$id || !ClientStore::allows($this, $id, $tool)) {
            return false;
        }
        if ($tool === 'template/element-update-props') {
            $read = $registry->get('template/element-read');
            $node = $read?->handle([self::TARGET=>$id, 'path'=>$args['path'] ?? '']);
            return isset($node['etag']) && $node['etag'] === ($args['if_match'] ?? null)
                && in_array($node['element']['type'] ?? '', ['text','headline'], true);
        }
        return true;
    }
}
