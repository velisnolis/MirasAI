<?php
declare(strict_types=1);

namespace Mirasai\Library\Tool;

final class FieldsUpdateTool extends FieldsListTool
{
    public function getName(): string
    {
        return 'fields/update';
    }
    public function getDescription(): string
    {
        return 'Set one writable scalar value by field key from fields/list. Preview with its ETag, then confirm with preview_token.';
    }
    public function getPermissions(): array
    {
        return ['risk_level' => self::RISK_GUARDED_WRITE, 'idempotent' => false];
    }
    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => [self::TARGET, 'field', 'value', 'if_match'],
            'properties' => [
                self::TARGET => ['type' => 'integer'],
                'field' => ['type' => 'string'],
                'value' => ['type' => 'string'],
                'if_match' => ['type' => 'string'],
                'dry_run' => ['type' => 'boolean'],
                'confirm_guarded_write' => ['type' => 'boolean'],
                'preview_token' => ['type' => 'string'],
            ],
        ];
    }
    public function handle(array $arguments): array
    {
        $dry = ($arguments['dry_run'] ?? false) === true;
        if (!$dry && ($arguments['confirm_guarded_write'] ?? false) !== true) {
            return ['error' => 'Preview and confirm first.', 'code' => 'guarded_write_confirmation_required'];
        }
        $state = parent::handle($arguments);
        if (isset($state['error'])) {
            return $state;
        }
        if ($state['etag'] !== ($arguments['if_match'] ?? null)) {
            return ['error' => 'Read fields/list again.', 'code' => 'stale_etag'];
        }
        $key = $arguments['field'] ?? '';
        $field = array_column($state['fields'], null, 'field')[$key] ?? null;
        $value = $arguments['value'] ?? null;
        if (!$field || !$field['writable']) {
            return ['error' => 'Choose a writable field.', 'code' => 'field_not_writable'];
        }
        if (
            !is_string($value) ||
            str_contains($value, "\0") ||
            strip_tags($value) !== $value ||
            ($field['required'] && trim($value) === '') ||
            ($field['maxlength'] > 0 && mb_strlen($value) > $field['maxlength']) ||
            !match ($field['type']) {
                'radio', 'select', 'list' => in_array($value, $field['choices'], true),
                'number' => is_numeric($value) && is_finite((float) $value),
                'integer' => filter_var($value, FILTER_VALIDATE_INT) !== false &&
                    ($field['min'] === null || (int) $value >= (int) $field['min']) &&
                    ($field['max'] === null || (int) $value <= (int) $field['max']) &&
                    ((int) $value - (int) $field['min']) % max(1, (int) $field['step']) === 0,
                'url' => filter_var($value, FILTER_VALIDATE_URL) && preg_match('~^https?://~i', $value),
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'text' => !strpbrk($value, "\r\n"),
                'textarea' => true,
                default => false,
            } ||
            !$this->accepts($key, $value)
        ) {
            return ['error' => 'Check type, choices and constraints in fields/list.', 'code' => 'invalid_field_value'];
        }
        $result = [
            'field' => $key,
            'before' => $field['value'],
            'after' => $value,
            'dry_run' => $dry,
            'would_change' => $field['value'] !== $value,
        ];
        if ($dry || !$result['would_change']) {
            return $result + ['etag' => $state['etag']];
        }
        try {
            if (!$this->saveValue($state[self::TARGET], $key, $value)) {
                throw new \RuntimeException();
            }
            $after = parent::handle($arguments);
            $item = array_column($after['fields'] ?? [], null, 'field')[$key] ?? null;
            if (($item['value'] ?? null) === $value) {
                return $result + ['new_etag' => $after['etag']];
            }
        } catch (\Throwable $e) {
            // A CMS hook can fail after persistence.
        }
        return [
            'error' => 'Read fields/list before retrying.',
            'code' => 'field_write_failed',
            'possibly_written' => true,
        ];
    }
}
