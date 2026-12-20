<?php

declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

use Mirasai\WordPress\Tool\AbstractTool;
use Mirasai\WordPress\Tool\LayoutSnapshotStore;
use Mirasai\WordPress\Tool\RuntimeSettings;
use Mirasai\WordPress\Tool\ToolArgumentValidator;
use Mirasai\WordPress\Tool\ToolRegistry;

require_once __DIR__ . '/ClientAccess.php';
require_once __DIR__ . '/ClientStore.php';
require_once __DIR__ . '/Editorial.php';
require_once __DIR__ . '/BrowserStyle.php';

class McpHandler
{
    private ToolRegistry $registry;

    public function __construct(ToolRegistry $registry)
    {
        $this->registry = $registry;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    public function handleRequest(array $request, string|ClientAccess|null $profile = null): ?array
    {
        $method = is_string($request['method'] ?? null) ? (string) $request['method'] : '';
        $params = is_array($request['params'] ?? null) ? (array) $request['params'] : [];
        $id = $request['id'] ?? null;

        $result = match ($method) {
            'initialize' => $this->handleInitialize(),
            'notifications/initialized' => null,
            'tools/list' => $this->handleToolsList($params, $profile),
            'tools/call' => $this->handleToolsCall($params, $profile),
            'ping' => ['status' => 'ok'],
            default => $this->errorResponse(-32601, "Method not found: {$method}"),
        };

        if ($profile instanceof ClientAccess && in_array($method, ['tools/list','tools/call'], true)) {
            $result['profile'] = $profile->policy['role'];
        }

        if ($profile !== null && $method === 'initialize') {
            $result['instructions'] = 'Restricted ' . ($profile instanceof ClientAccess ? $profile->policy['role'] : $profile) . ' profile. Use tools/list for the allowed tools.';
        }

        if ($result === null) {
            return null;
        }

        if (isset($result['error']) && is_array($result['error'])) {
            return [
                'jsonrpc' => '2.0',
                'error' => $result['error'],
                'id' => $id,
            ];
        }

        return [
            'jsonrpc' => '2.0',
            'result' => $result,
            'id' => $id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleInitialize(): array
    {
        return [
            'protocolVersion' => '2024-11-05',
            'capabilities' => [
                'tools' => [
                    'listChanged' => false,
                ],
            ],
            'serverInfo' => [
                'name' => 'MirasAI',
                'version' => MIRASAI_WP_VERSION,
                'host_platform' => 'wordpress',
                'host_contract_version' => MIRASAI_WP_CONTRACT_VERSION,
            ],
            'instructions' => \Mirasai\WordPress\Tool\AgentPlaybook::initializeInstructions(),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolsList(array $params, string|ClientAccess|null $profile): array
    {
        $surface = isset($params['surface']) && is_string($params['surface'])
            ? (string) $params['surface']
            : null;

        $tools = $this->registry->toMcpToolsList($surface);
        if ($profile !== null) {
            $tools = array_values(array_filter($tools, static fn (array $tool): bool => ToolAccess::permits($profile, $tool['name'])));
        }
        if ($profile instanceof ClientAccess) {
            foreach ($tools as &$item) {
                $item['inputSchema'] = ClientAccess::readSchema($item['name'], $item['inputSchema']);
                $item['description'] = match ($item['name']) {
                    'content/list' => 'List authorized content only, up to 100 records.',
                    'template/element-list' => 'List Builder elements on an authorized content ID.',
                    'template/element-read' => 'Read a Builder element by path on an authorized content ID.',
                    'template/read' => 'Read a global template by key or an authorized post layout by post_id.',
                    'template/style-read' => 'Read active style overrides. include_custom_less also requests compiled CSS.',
                    default => $item['description'],
                };
                if (str_starts_with($item['name'], 'seo/')) {
                    $item['inputSchema']['required'] = ['id'];
                    unset($item['inputSchema']['properties']['overlap']);
                    $item['description'] = 'One authorized content ID only. ' . $item['description'];
                }
                if (isset($item['inputSchema']['properties']['dry_run'])) {
                    $item['description'] = 'Preview only. Use changes/create to save a proposal. ' . $item['description'];
                    $item['inputSchema']['properties']['dry_run'] = ['type'=>'boolean','const'=>true];
                    $item['inputSchema']['required'][] = 'dry_run';
                }
            }
            unset($item);
        }
        return ['tools' => array_merge($tools, Editorial::tools($profile), BrowserStyle::tools($profile))];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolsCall(array $params, string|ClientAccess|null $profile, bool $editorial = false): array
    {
        $toolName = isset($params['name']) && is_string($params['name']) ? (string) $params['name'] : '';
        $arguments = $params['arguments'] ?? [];

        if (!is_array($arguments)) {
            return $this->errorResponse(-32602, 'Tool arguments must be an object.');
        }

        if (is_string($toolName) && str_starts_with($toolName,'style/')) {
            if (!$profile instanceof ClientAccess || !$profile->permits($toolName) || $editorial) {
                return $this->errorResponse(-32602, 'Tool unavailable for this credential.');
            }
            try {
                $result = BrowserStyle::run($this->registry,$profile,$toolName,$arguments);
                return $this->wrapToolResult($result,isset($result['error']));
            } catch (\Throwable) {
                return $this->wrapToolResult(['error'=>'Style unavailable.', 'code'=>'style_unavailable'],true);
            }
        }

        if (is_string($toolName) && ($toolName === 'access/me' || str_starts_with($toolName, 'changes/'))) {
            if ($editorial || !in_array($toolName, Editorial::names($profile), true)) {
                return $this->errorResponse(-32602, 'Tool unavailable for this credential.');
            }
            try {
                $execute = function (string $name, array $args) use ($profile): array {
                    $reply = $this->handleToolsCall(['name'=>$name, 'arguments'=>$args], $profile, true);
                    return $reply['structuredContent'] ?? ['error'=>'Target unavailable.', 'code'=>'access_denied'];
                };
                $result = Editorial::run($toolName, $arguments, $profile, $execute,
                    fn(array $args) => $this->registry->get('template/element-read')->handle($args));
                return $this->wrapToolResult($result, isset($result['error']));
            } catch (\Throwable $e) {
                return $this->wrapToolResult(['error'=>'Could not process change.', 'code'=>'change_failed'], true);
            }
        }

        if (!is_string($toolName) || ($profile !== null && !ToolAccess::permits($profile, $toolName))) {
            return $this->errorResponse(-32602, 'Tool unavailable for this credential.');
        }

        if ($editorial && $profile instanceof ClientAccess && $toolName === 'template/copy-blocks') {
            require_once __DIR__ . '/../Tool/EditorialCopies.php';
            $tool = new \Mirasai\WordPress\Tool\EditorialCopies();
        } else {
            $tool = $this->registry->get($toolName);
        }
        if ($tool === null) {
            return $this->errorResponse(-32602, "Unknown tool: {$toolName}");
        }

        // Not a tool argument: the handler checks it below.

        $previewToken = $arguments[PreviewToken::ARGUMENT] ?? null;

        unset($arguments[PreviewToken::ARGUMENT]);


        $schema = $tool->getInputSchema();
        if ($profile instanceof ClientAccess) {
            $schema = ClientAccess::readSchema($toolName, $schema);
        }
        $rejection = ToolArgumentValidator::validate($toolName, $schema, $arguments);

        if ($rejection !== null) {
            return $this->wrapToolResult($rejection, true);
        }

        if ($profile instanceof ClientAccess && !$profile->allowed($toolName, $arguments, $this->registry)) {
            return $this->errorResponse(-32602, 'Target unavailable for this credential.');
        }

        $permissions = AbstractTool::normalizePermissions($tool->getPermissions());

        if (!$editorial && $profile instanceof ClientAccess && $permissions['risk_level'] !== AbstractTool::RISK_READ
            && ($arguments['dry_run'] ?? null) !== true) {
            return $this->wrapToolResult(['error'=>'Use changes/create first.', 'code'=>'proposal_required'], true);
        }

        if ($permissions['risk_level'] === AbstractTool::RISK_GUARDED_WRITE
            && ($arguments['dry_run'] ?? null) !== true
            && ($arguments['confirm_guarded_write'] ?? null) !== true
        ) {
            return $this->wrapToolResult([
                'error' => 'This guarded_write tool requires explicit confirmation before applying changes.',
                'code' => 'guarded_write_confirmation_required',
                'tool' => $toolName,
                'risk_level' => $permissions['risk_level'],
                'workflow_hint' => AbstractTool::workflowHintForRiskLevel($permissions['risk_level']),
                'action_required' => 'Run a dry_run or preview first, then retry the exact write with confirm_guarded_write=true and a fresh if_match when the tool supports ETags.',
            ], true);
        }

        $isGuarded = $permissions['risk_level'] === AbstractTool::RISK_GUARDED_WRITE;

        if ($isGuarded && ($arguments['dry_run'] ?? null) !== true && !is_string($previewToken)
            && ($profile instanceof ClientAccess || in_array($toolName, ['template/element-transfer', 'menu/item-save', 'fields/update'], true))) {
            return $this->wrapToolResult([
                'error' => 'Run dry_run=true and return the preview_token with the same arguments on confirmation.',
                'code' => 'preview_required',
            ], true);
        }

        if ($isGuarded && ($arguments['dry_run'] ?? null) !== true && is_string($previewToken)
            && !hash_equals(($profile instanceof ClientAccess ? $profile->preview($toolName, $arguments) : PreviewToken::for($toolName, $arguments)), $previewToken)
        ) {
            return $this->wrapToolResult([
                'error' => 'These arguments are not the ones the dry run previewed. Run the dry run again with the arguments you mean to write.',
                'code' => 'preview_mismatch',
                'tool' => $toolName,
            ], true);
        }

        if ($permissions['risk_level'] === AbstractTool::RISK_DANGEROUS_EXEC
            && !RuntimeSettings::isDangerousExecEnabled()
        ) {
            return $this->wrapToolResult([
                'error' => 'This dangerous_exec tool requires dangerous execution controls to be enabled for the current domain.',
                'code' => 'dangerous_exec_not_enabled',
                'tool' => $toolName,
                'risk_level' => $permissions['risk_level'],
                'workflow_hint' => AbstractTool::workflowHintForRiskLevel($permissions['risk_level']),
                'dangerous_exec' => RuntimeSettings::dangerousExecStatus(),
            ], true);
        }

        $headers = self::requestHeaders();

        if ($permissions['risk_level'] !== AbstractTool::RISK_READ) {
            self::attributeToClient($headers);
            LayoutSnapshotStore::setClient(McpActionRecord::client($headers));
        }

        try {
            if ($profile instanceof ClientAccess && $toolName === 'content/list') {
                return $this->wrapToolResult(ClientStore::contentList($profile, $arguments), false);
            }
            if ($profile instanceof ClientAccess && $toolName === 'template/list') {
                $arguments['storages'] ??= ['template'];
            }
            $result = $tool->handle($arguments);
            if ($profile instanceof ClientAccess) {
                if ($toolName === 'template/style-read') {
                    if (($result['code'] ?? '') === 'yootheme_inactive') {
                        return $this->wrapToolResult(['overrides'=>null, 'compiled_css'=>null,
                            'compiled_css_status'=>'yootheme_inactive', 'yootheme'=>['active'=>false]], false);
                    }
                    if (!isset($result['error']) && ($arguments['include_custom_less'] ?? false) === true) {
                        $result += ClientStore::compiledCss($result['compiled'] ?? []);
                    }
                }
                if ($toolName === 'template/list' && isset($result['layouts'])) {
                    $result['layouts'] = array_values(array_filter($result['layouts'], static fn($row) =>
                        $row['storage'] === 'template' || ($row['storage'] === 'post'
                            && ClientStore::allows($profile, (int) $row['post_id'], 'template/read'))));
                    $result['count'] = count($result['layouts']);
                    unset($result['collection_etag']);
                }

                $result = $profile->filter($toolName, $result);
                if ($toolName === 'fields/list' && isset($result['fields']) && !current_user_can('edit_post', $arguments['post_id'])) {
                    foreach ($result['fields'] as $index => $field) {
                        $result['fields'][$index]['writable'] = false;
                    }
                }
            }
            self::recordWrite($toolName, $permissions['risk_level'], $arguments, $result, $headers);

            if ($isGuarded && ($arguments['dry_run'] ?? null) === true && !isset($result['error'])) {
                $result[PreviewToken::ARGUMENT] = ($profile instanceof ClientAccess ? $profile->preview($toolName, $arguments) : PreviewToken::for($toolName, $arguments));
            }

            return $this->wrapToolResult($result, isset($result['error']));
        } catch (\Throwable $e) {
            return $this->wrapToolResult([
                'error' => $profile instanceof ClientAccess ? 'Request failed.' : $e->getMessage(),
                'type' => get_class($e),
            ], true);
        }
    }

    /** @return array<string, string> */
    private static function requestHeaders(): array
    {
        return [
            'x-mcp-client' => isset($_SERVER['HTTP_X_MCP_CLIENT']) ? (string) $_SERVER['HTTP_X_MCP_CLIENT'] : '',
            'user-agent' => isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '',
        ];
    }

    /**
     * Simple History marks an event as AI-initiated when it recognises the client. Every MCP write is
     * one, so name the client for anything it logs during this request, MirasAI's own entry included.
     *
     * @param array<string, string> $headers
     */
    private static function attributeToClient(array $headers): void
    {
        if (!function_exists('add_filter')) {
            return;
        }

        $client = McpActionRecord::client($headers);

        add_filter('simple_history/ai_initiator_origin', static function ($origin) use ($client) {
            return $origin ?? ['agent_name' => $client, 'detected_via' => 'header', 'application' => 'MirasAI'];
        });
    }

    /**
     * One Simple History entry per MCP write, when Simple History is active. Logging never fails the write.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     * @param array<string, string> $headers
     */
    private static function recordWrite(string $tool, string $riskLevel, array $arguments, array $result, array $headers): void
    {
        if (!empty($result['already_applied'])) {
            return;
        }

        if (!function_exists('has_action') || !has_action('simple_history_log')) {
            return;
        }

        $record = McpActionRecord::build($tool, $riskLevel, $arguments, $result, $headers);

        if ($record === null) {
            return;
        }

        try {
            do_action('simple_history_log', 'MirasAI ran {mirasai_tool} on {mirasai_target} for {mirasai_client}', [
                'mirasai_tool' => $record['tool'],
                'mirasai_risk_level' => $record['risk_level'],
                'mirasai_target' => $record['target'],
                'mirasai_client' => $record['client'],
                'mirasai_old_etag' => $record['old_etag'],
                'mirasai_new_etag' => $record['new_etag'],
            ], 'info');
        } catch (\Throwable) {
            // The write already happened; a logging failure must not turn it into an error.
        }
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function wrapToolResult(array $result, bool $isError = false): array
    {
        $response = [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $this->encodeToolResultText($result),
                ],
            ],
            'structuredContent' => $result,
        ];

        if ($isError) {
            $response['isError'] = true;
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function encodeToolResultText(array $result): string
    {
        $options = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;
        $encoded = wp_json_encode($result, $options);

        if (is_string($encoded)) {
            return $encoded;
        }

        $encoded = json_encode($this->normalizeForJson($result), $options);

        if (is_string($encoded)) {
            return $encoded;
        }

        return '{"error":"Unable to encode tool result text.","code":"json_encoding_failed"}';
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function normalizeForJson($value)
    {
        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeForJson($item);
            }

            return $normalized;
        }

        if (is_string($value)) {
            if (function_exists('wp_check_invalid_utf8')) {
                $value = wp_check_invalid_utf8($value, true);
            }

            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);

            return is_string($cleaned) ? $cleaned : '';
        }

        if (is_float($value) && !is_finite($value)) {
            return null;
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return (string) $value;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function errorResponse(int $code, string $message): array
    {
        return [
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}
