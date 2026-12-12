<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

class FieldsListTool extends AbstractTool
{
    protected const TARGET = 'post_id';
    public function getName(): string
    {
        return 'fields/list';
    }
    public function getDescription(): string
    {
        return 'List ACF fields assigned to a post, including empty fields, raw scalar values, choices, write support and ETag.';
    }
    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => [self::TARGET],
            'properties' => [self::TARGET => ['type' => 'integer']],
        ];
    }
    public function handle(array $arguments): array
    {
        $id = $arguments[self::TARGET] ?? 0;
        if (
            !is_int($id) ||
            $id < 1 ||
            !($post = get_post($id)) ||
            in_array($post->post_status, ['trash', 'auto-draft'], true) ||
            in_array($post->post_type, ['revision', 'nav_menu_item', 'acf-field', 'acf-field-group'], true)
        ) {
            return ['error' => 'Choose an existing post.', 'code' => 'invalid_target'];
        }
        if (
            !function_exists('acf_get_field_groups') ||
            !function_exists('acf_get_fields') ||
            !function_exists('get_field')
        ) {
            return ['error' => 'ACF is not active.', 'code' => 'acf_unavailable'];
        }
        $fields = [];
        foreach (acf_get_field_groups(['post_id' => $id]) as $group) {
            foreach (acf_get_fields($group) ?: [] as $field) {
                $key = $field['key'];
                $type = $field['type'];
                $supported =
                    in_array($type, ['text', 'textarea', 'url', 'email', 'number', 'select', 'radio'], true) &&
                    empty($field['multiple']) &&
                    empty($field['readonly']) &&
                    empty($field['disabled']) &&
                    empty($field['conditional_logic']) &&
                    !str_starts_with($field['name'], '_');
                $value = $supported ? get_field($key, $id, false) : null;
                $fields[] = [
                    'field' => $key,
                    'name' => $field['name'],
                    'label' => $field['label'],
                    'type' => $type,
                    'choices' => array_map('strval', array_keys($field['choices'] ?? [])),
                    'required' => !empty($field['required']),
                    'maxlength' => (int) ($field['maxlength'] ?? 0),
                    'writable' =>
                        $supported && (is_scalar($value) || $value === null) && function_exists('update_field'),
                    'value' => is_scalar($value) ? (string) $value : null,
                ];
            }
        }
        $names = array_count_values(array_column($fields, 'name'));
        foreach ($fields as &$entry) {
            if ($names[$entry['name']] > 1 || $entry['name'] === '') {
                $entry['writable'] = false;
            }
        }
        unset($entry);
        return [
            self::TARGET => $id,
            'fields' => $fields,
            'etag' => hash('sha256', serialize([$id, $post->post_type, $post->post_status, $fields])),
        ];
    }
    protected function saveValue(int $id, string $key, string $value): bool
    {
        return (bool) update_field($key, wp_slash($value), $id);
    }
    protected function accepts(string $key, string $value): bool
    {
        if (!function_exists('acf_get_field') || !function_exists('acf_validate_value')) {
            return false;
        }
        $field = acf_get_field($key);
        return $field && acf_validate_value($value, $field, 'acf[' . $key . ']') === true;
    }
}
