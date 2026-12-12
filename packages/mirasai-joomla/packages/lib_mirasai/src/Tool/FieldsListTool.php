<?php
declare(strict_types=1);

namespace Mirasai\Library\Tool;

use Joomla\CMS\Factory;
use Joomla\Component\Fields\Administrator\Helper\FieldsHelper;

class FieldsListTool extends AbstractTool
{
    protected const TARGET = 'article_id';
    public function getName(): string
    {
        return 'fields/list';
    }
    public function getDescription(): string
    {
        return 'List fields assigned to a Joomla article, including choices, scalar values, write support and ETag.';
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
            !($article = $this->db
                ->setQuery(
                    'SELECT id, catid, language, state, checked_out FROM #__content WHERE state >= 0 AND id=' . $id,
                )
                ->loadObject())
        ) {
            return ['error' => 'Choose an existing article.', 'code' => 'invalid_target'];
        }
        if (method_exists(FieldsHelper::class, 'clearFieldsCache')) {
            FieldsHelper::clearFieldsCache();
        }
        $fields = [];
        $identity = Factory::getApplication()->getIdentity();
        $canEdit = $identity->authorise('core.edit', 'com_content.article.' . $id);
        foreach (FieldsHelper::getFields('com_content.article', $article, false) as $field) {
            $params = $field->fieldparams;
            $choices = [];
            foreach ((array) $params->get('options', []) as $option) {
                $item = (array) $option;
                if (isset($item['value'])) {
                    $choices[] = (string) $item['value'];
                }
            }
            $value = $field->rawvalue ?? null;
            $fields[] = [
                'field' => (string) $field->id,
                'name' => $field->name,
                'label' => $field->label,
                'type' => $field->type,
                'choices' => $choices,
                'min' => $params->get('first'),
                'max' => $params->get('last'),
                'step' => $params->get('step'),
                'required' => (bool) $field->required,
                'maxlength' => (int) $params->get('maxlength', 0),
                'writable' =>
                    $canEdit &&
                    empty($article->checked_out) &&
                    empty($field->checked_out) &&
                    !$params->get('multiple', false) &&
                    in_array($field->type, ['text', 'textarea', 'url', 'list', 'radio', 'integer'], true) &&
                    $identity->authorise('core.edit.value', 'com_content.field.' . (int) $field->id) &&
                    (is_scalar($value) || $value === null),
                'value' => is_scalar($value) ? (string) $value : null,
            ];
        }
        return [self::TARGET => $id, 'fields' => $fields, 'etag' => hash('sha256', serialize([$article, $fields]))];
    }
    protected function accepts(string $key, string $value): bool
    {
        return $value !== '';
    }
    protected function saveValue(int $id, string $key, string $value): bool
    {
        // The core model reads the web session user. MCP authenticates the
        // request only. Never put a token user into the browser session.
        $user = Factory::getApplication()->getIdentity();
        if (
            !$user->authorise('core.edit.value', 'com_content.field.' . (int) $key) ||
            !$user->authorise('core.edit', 'com_content.article.' . $id)
        ) {
            return false;
        }
        $row = (object) ['field_id' => (int) $key, 'item_id' => $id, 'value' => $value];
        $count = (int) $this->db
            ->setQuery(
                'SELECT COUNT(*) FROM #__fields_values WHERE field_id=' .
                    (int) $key .
                    ' AND item_id=' .
                    $this->db->quote((string) $id),
            )
            ->loadResult();
        if ($count > 1) {
            return false;
        }
        if ($count) {
            $this->db->updateObject('#__fields_values', $row, ['field_id', 'item_id']);
        } else {
            $this->db->insertObject('#__fields_values', $row);
        }
        foreach (['com_content', 'page'] as $group) {
            Factory::getCache($group)->clean();
        }
        return true;
    }
}
