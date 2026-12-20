<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

final class ClientStore
{
    private const PREFIX = 'mirasai_access_';

    // Read through SQL so a competing request cannot rely on stale option caches.
    public static function changes(?int $author, ?string $id = null, bool $style = false): array
    {
        global $wpdb;
        $key = $style ? 'mirasai_style_proposal_' : 'mirasai_change_';
        $where = $id ? $wpdb->prepare('option_name = %s', $key.$id)
            : $wpdb->prepare('option_name LIKE %s', $wpdb->esc_like($key . ($author ? $author.'-' : '')).'%');
        return $wpdb->get_col("SELECT option_value FROM $wpdb->options WHERE $where ORDER BY option_id DESC LIMIT 100");
    }

    public static function persist(array $change, ?string $expected = null, bool $style = false): bool
    {
        global $wpdb;
        $name = ($style ? 'mirasai_style_proposal_' : 'mirasai_change_').$change['change_id'];
        $value = json_encode($change, JSON_THROW_ON_ERROR);
        if (strlen($value) > 60000) return false;
        if ($expected === null) {
            return $wpdb->insert($wpdb->options, ['option_name'=>$name,'option_value'=>$value,'autoload'=>'no']) === 1;
        }
        return $wpdb->query($wpdb->prepare(
            "UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",
            $value, $name, $expected
        )) === 1;
    }

    public static function styleSite(): string
    {
        return rtrim(home_url(), '/');
    }

    public static function styleRoot(): string
    {
        return rtrim(ABSPATH, '/');
    }

    public static function reviewer(): int
    {
        return function_exists('current_user_can') && current_user_can('manage_options') ? get_current_user_id() : 0;
    }

    public static function read(int $id): array
    {
        return get_option(self::PREFIX . $id, []);
    }

    public static function ids(): array
    {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like(self::PREFIX) . '%'));
        return array_map(static fn($key) => (int) substr($key, strlen(self::PREFIX)), $names);
    }

    public static function save(int $id, array $policy): void
    {
        if ($policy) {
            update_option(self::PREFIX . $id, $policy, false);
        } else {
            delete_option(self::PREFIX . $id);
        }
        if (self::read($id) !== $policy) {
            throw new \RuntimeException('Access not saved.');
        }
    }

    /** Return labels only. The grant is validated again on submission. */
    public static function choices(string $kind, string $query): array
    {
        $items = [];
        if ($kind === 'user_id') {
            $users = get_users(['number'=>30, 'orderby'=>'display_name', 'exclude'=>self::ids(),
                'search'=>$query === '' ? '' : '*'.$query.'*', 'search_columns'=>['display_name','user_login']]);
            foreach ($users as $user) {
                if (self::user($user->ID)) {
                    $items[$user->ID] = $user->display_name.' ('.$user->user_login.')';
                }
            }
        } elseif ($kind === 'ids' || $kind === 'exclude') {
            $posts = get_posts(['post_type'=>['page','post'], 'post_status'=>['draft','pending','publish','private'],
                's'=>$query, 'search_columns'=>['post_title'], 'numberposts'=>30, 'orderby'=>'title', 'order'=>'ASC']);
            foreach ($posts as $post) {
                if (current_user_can('read_post', $post->ID)) {
                    $items[$post->ID] = $post->post_title ?: 'Sense títol';
                }
            }
        } elseif ($kind === 'categories') {
            $terms = get_terms(['taxonomy'=>'category', 'hide_empty'=>false, 'number'=>30, 'search'=>$query]);
            if (!is_wp_error($terms)) {
                foreach ($terms as $term) $items[$term->term_id] = $term->name;
            }
        } elseif ($kind === 'fields' && function_exists('acf_get_field_groups') && function_exists('acf_get_fields')) {
            foreach (acf_get_field_groups() as $group) {
                foreach (acf_get_fields($group) ?: [] as $field) {
                    $label = $group['title'].' · '.$field['label'];
                    if (stripos($label.' '.$field['key'], $query) !== false) {
                        $items[$field['key']] = $label;
                        if (count($items) === 30) break 2;
                    }
                }
            }
        }
        return $items;
    }

    public static function user(int $id): ?\WP_User
    {
        $user = get_userdata($id);
        return $user && !$user->user_status && !$user->spam && !$user->deleted
            && is_user_member_of_blog($id) && user_can($user, 'read') ? $user : null;
    }

    /** Apply native permissions and exclusions before counting or returning any records. */
    public static function contentList(ClientAccess $grant, array $args): array
    {
        $limit = $args['limit'] ?? 20;
        $items = [];
        $type = $args['post_type'] ?? 'page';
        $query = [
            'post_type'=>$type, 'post_status'=>'publish', 'fields'=>'ids', 'posts_per_page'=>100,
            'orderby'=>['modified'=>'DESC','ID'=>'DESC'], 'no_found_rows'=>true, 'ignore_sticky_posts'=>true,
        ];
        if (!$grant->policy['categories']) {
            $query['post__in'] = $grant->policy['ids'] ?: [0];
        }
        for ($page = 1; ; $page++) {
            $ids = (new \WP_Query($query + ['paged'=>$page]))->posts;
            foreach ($ids as $id) {
                $post = get_post($id);
                if (!$post || $post->post_type !== $type || $post->post_status !== 'publish'
                    || !self::allows($grant, (int) $id, 'content/list')) {
                    continue;
                }
                $items[] = ['id'=>(int) $id, 'title'=>$post->post_title, 'post_type'=>$type, 'status'=>'publish'];
                if (count($items) >= $limit) {
                    break 2;
                }
            }
            if (count($ids) < 100) {
                break;
            }
        }
        return ['items'=>$items,'count'=>count($items),'post_type'=>$type];
    }

    public static function allows(ClientAccess $grant, int $id, string $tool): bool
    {
        $post = get_post($id);
        if (!$post || get_current_user_id() !== $grant->userId || !in_array($post->post_type, ['page','post'], true)
            || !in_array($post->post_status, ['draft','pending','publish','private'], true)
            || !current_user_can('read_post', $id) || ($post->post_password !== '' && !current_user_can('edit_post', $id))) {
            return false;
        }
        $cats = wp_get_post_categories($id);
        if (is_wp_error($cats) || !$grant->includes($id, $cats)) {
            return false;
        }
        if (($tool === 'template/element-list' && $grant->policy['role'] === 'viewer')
            || str_starts_with($tool, 'seo/') || in_array($tool, ['content/read','content/list','fields/list','template/read','template/element-read'], true)) {
            return true;
        }
        if (!current_user_can('edit_post', $id)) {
            return false;
        }
        return $tool !== 'content/update' || ($post->post_type === 'page' && current_user_can('publish_pages'));
    }

    public static function compiledCss(array $compiled): array
    {
        $response = ['compiled_css'=>null, 'compiled_css_status'=>'missing'];
        if (empty($compiled['present'])) {
            return $response;
        }
        $root = realpath(get_template_directory());
        $file = basename((string) ($compiled['file'] ?? ''));
        $path = $root . '/css/' . $file;
        if (!$root || !preg_match('/^theme(?:\.[A-Za-z0-9_-]+)?\.css$/D', $file)
            || realpath($path) !== $path || !is_file($path) || !is_readable($path)) {
            $response['compiled_css_status'] = 'unavailable';
            return $response;
        }
        $css = file_get_contents($path, false, null, 0, 2097153);
        if ($css === false || strlen($css) > 2097152 || !preg_match('//u', $css)) {
            $response['compiled_css_status'] = 'invalid_or_too_large';
            return $response;
        }
        return ['compiled_css'=>$css, 'compiled_css_status'=>'ok'];
    }

    public static function oauthRead(int $id): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name=%s", 'mirasai_oauth_'.$id));
    }

    public static function oauthSave(int $id, ?string $before, string $after): bool
    {
        global $wpdb;
        $name = 'mirasai_oauth_'.$id;
        if ($before === null) {
            return $wpdb->insert($wpdb->options,['option_name'=>$name,'option_value'=>$after,'autoload'=>'no']) === 1;
        }
        return $wpdb->query($wpdb->prepare(
            "UPDATE $wpdb->options SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",
            $after, $name, $before
        )) === 1;
    }
}
