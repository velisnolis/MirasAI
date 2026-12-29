<?php

declare(strict_types=1);

namespace Mirasai\Library\Mcp;

use Mirasai\Library\Sandbox\ElevationGrant;
use Mirasai\Library\Sandbox\ElevationService;
use Mirasai\Library\Sandbox\EnvironmentGuard;
use Mirasai\Library\Mirasai;
use Mirasai\Library\Tool\AbstractTool;
use Mirasai\Library\Tool\AgentPlaybook;
use Mirasai\Library\Tool\ToolArgumentValidator;
use Mirasai\Library\Tool\ToolRegistry;

require_once __DIR__ . '/ClientAccess.php';
require_once __DIR__ . '/ClientStore.php';
require_once __DIR__ . '/Editorial.php';
require_once __DIR__ . '/BrowserStyle.php';
require_once __DIR__ . '/Maxcache.php';

class McpHandler
{
    private ToolRegistry $registry;

    /** Something visitors may see changed in this request: the pages stored by MAx Cache are old. */
    private bool $pagesChanged = false;

    public function __construct(ToolRegistry $registry)
    {
        $this->registry = $registry;
    }

    /**
     * Handle a JSON-RPC request and return the response.
     *
     * @param  array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function handleRequest(array $request, string|ClientAccess|null $profile = null): array
    {
        $method = $request['method'] ?? '';
        $params = $request['params'] ?? [];
        $id = $request['id'] ?? null;

        $result = match ($method) {
            'initialize' => $this->handleInitialize($params),
            'notifications/initialized' => null,
            'tools/list' => $this->handleToolsList($params, $profile),
            'tools/call' => $this->purgeStoredPages($this->handleToolsCall($params, $profile), $profile),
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
            return [];
        }

        if (isset($result['error'])) {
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
    private function handleInitialize(array $params): array
    {
        $environment = EnvironmentGuard::isStaging() ? 'staging' : 'production';

        $instructions = AgentPlaybook::initializeInstructions()
            . "\n\n"
            . 'MirasAI is an MCP server for Joomla 5. It provides tools for content management, '
            . 'multilingual translation (including YOOtheme Builder layouts), site inspection, '
            . 'file operations, database queries, and transaction-wrapped in-process PHP execution.'
            . "\n\n"
            . 'Getting started: Use system/info to discover the Joomla environment (version, extensions, '
            . 'languages, template). Use content/list to find articles and their translation status. '
            . 'Use db/schema to inspect table structures before writing queries with db/query.'
            . ' In crowded MCP clients, call tools/list with surface="essential" first; advanced tools remain available with surface="advanced" or the default unfiltered list.'
            . "\n\n"
            . 'Translation workflow:'
            . "\n"
            . '1. content/list — discover articles and their existing translations per language.'
            . "\n"
            . '2. content/read — read the source article. The response includes:'
            . "\n"
            . '   - introtext and fulltext for standard Joomla articles.'
            . "\n"
            . '   - yootheme_translatable_nodes (with replacement_key) for YOOtheme Builder articles.'
            . "\n"
            . '3. Translate the text yourself (the MCP server does NOT auto-translate).'
            . "\n"
            . '4. content/translate — create or update the translation:'
            . "\n"
            . '   - Standard articles: pass translated_title + translated_introtext (+ translated_fulltext if needed).'
            . "\n"
            . '   - YOOtheme articles: pass translated_title + yootheme_text_replacements '
            . '(use the replacement_key from step 2 as the key, translated text as the value).'
            . "\n"
            . '   Run dry_run=true first. Apply the identical request with dry_run=false, the preview etag as if_match, and confirm_guarded_write=true. New articles default to unpublished; menus require create_menu or menu_id.'
            . "\n"
            . '5. content/audit-multilingual — verify completeness across all languages.'
            . "\n\n"
            . 'File operations: file/read and file/list work under the Joomla root. '
            . 'file/read blocks common secret-bearing files such as Joomla configuration, .env files, '
            . 'private keys, and certificate bundles. '
            . 'file/write, file/edit, and file/delete are restricted to the sandbox directory '
            . '(media/mirasai/sandbox/).'
            . "\n\n"
            . 'PHP execution: sandbox/execute-php runs PHP in-process via eval() with DB transaction wrapping. '
            . 'It is not an isolated security sandbox. Caught errors roll back the transaction, but DDL statements '
            . '(CREATE TABLE, ALTER TABLE) auto-commit and cannot be rolled back. The 30-second time limit is best effort. '
            . 'Calls must pass confirm_execute_php=true. Use sandbox/status to check the sandbox state.'
            . "\n\n"
            . 'Current environment: ' . $environment . '. ';

        if ($environment === 'production') {
            $elevation = new ElevationService();
            $grant = $elevation->getActiveGrant();

            if ($grant !== null && $grant->isActive()) {
                $remaining = (int) ceil($grant->getRemainingSeconds() / 60);
                $scopes = implode(', ', $grant->scopes);
                $instructions .= "Elevated mode active. {$remaining} minutes remaining. "
                    . "Allowed tools: [{$scopes}]. All calls are being audited. "
                    . 'Use elevation/status to check elevation details.';
            } else {
                $instructions .= 'dangerous_exec tools (file/write, file/edit, file/delete, sandbox/execute-php, '
                    . 'rereplacer/create-item-simple, rereplacer/update-item-simple, rereplacer/publish-item, '
                    . 'rereplacer/attach-condition) '
                    . 'are BLOCKED on production. Ask the site administrator to activate elevation '
                    . 'in the Joomla admin panel (Components → MirasAI → Elevation). '
                    . 'Use elevation/status to check elevation state.';
            }
        } else {
            $instructions .= 'All tools are available on this staging environment.';
        }

        $instructions .= "\n\n"
            . 'System requirements: VPS, Docker, or dedicated hosting with shell_exec enabled.';

        return [
            'protocolVersion' => '2024-11-05',
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'MirasAI',
                'version' => Mirasai::VERSION,
                'host_platform' => 'joomla',
                'host_contract_version' => Mirasai::CONTRACT_VERSION,
            ],
            'instructions' => $instructions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleToolsList(array $params, string|ClientAccess|null $profile): array
    {
        $surface = isset($params['surface']) && is_string($params['surface'])
            ? $params['surface']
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
                    'template/read' => 'Read a global template by key.',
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
     * @return array<string, mixed>
     */
    private function handleToolsCall(array $params, string|ClientAccess|null $profile, bool $editorial = false): array
    {
        $toolName = $params['name'] ?? '';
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

        $tool = $this->registry->get($toolName);

        if (!$tool) {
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

        if (in_array($toolName, ['content/translate', 'content/translate-batch', 'content/check-links'], true) && !array_key_exists('dry_run', $arguments)) {
            $arguments['dry_run'] = true;
        }

        // Environment guard: block dangerous_exec tools on production unless elevated.
        if ($profile instanceof ClientAccess && !$profile->allowed($toolName, $arguments, $this->registry)) {
            return $this->errorResponse(-32602, 'Target unavailable for this credential.');
        }

        $permissions = AbstractTool::normalizePermissions($tool->getPermissions());
        $requiresElevation = $permissions['risk_level'] === AbstractTool::RISK_DANGEROUS_EXEC;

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

        if ($requiresElevation && EnvironmentGuard::isProduction()) {
            $elevation = new ElevationService();

            if (!$elevation->isElevated($toolName)) {
                return $this->wrapToolResult([
                    'error' => 'This tool requires elevation on production environments.',
                    'tool' => $toolName,
                    'environment' => 'production',
                    'action_required' => 'Ask the site administrator to activate elevation in the Joomla admin panel (Components → MirasAI → Elevation).',
                    'docs' => 'The administrator must select which tools to enable, set a duration, and acknowledge the risks.',
                ], true);
            }

            // Elevation active — log before execution (result_summary = 'pending')
            $grant = $elevation->getActiveGrant();
            $argsSummary = $tool->getAuditSummary($arguments);
            $auditId = $elevation->logUsage($grant->id, $toolName, $argsSummary);

            try {
                $result = $tool->handle($arguments);
                $this->noteChange($toolName, $permissions['risk_level'], $arguments, $result);
                $elevation->finalizeAuditEntry($auditId, isset($result['error']) ? 'error' : 'success');
                self::recordWrite((string) $toolName, $permissions['risk_level'], $arguments, $result);

                return $this->wrapResultWithElevation($result, $grant);
            } catch (\Throwable $e) {
                $elevation->finalizeAuditEntry($auditId, 'error');
                throw $e;
            }
        }

        try {
            if ($profile instanceof ClientAccess && $toolName === 'content/list') {
                return $this->wrapToolResult(ClientStore::contentList($profile, $arguments), false);
            }
            $result = $tool->handle($arguments);
            $this->noteChange($toolName, $permissions['risk_level'], $arguments, $result);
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

                $result = $profile->filter($toolName, $result);
            }
            self::recordWrite((string) $toolName, $permissions['risk_level'], $arguments, $result);

            if ($isGuarded && ($arguments['dry_run'] ?? null) === true && !isset($result['error'])) {
                $result[PreviewToken::ARGUMENT] = ($profile instanceof ClientAccess ? $profile->preview($toolName, $arguments) : PreviewToken::for($toolName, $arguments));
            }

            // Check if the tool returned an error
            if (isset($result['error'])) {
                return $this->wrapToolResult($result, true);
            }

            return $this->wrapToolResult($result);
        } catch (\Throwable $e) {
            return $this->wrapToolResult([
                'error' => $profile instanceof ClientAccess ? 'Request failed.' : $e->getMessage(),
                'type' => get_class($e),
            ], true);
        }
    }

    /**
     * One User Actions Log row per MCP write; reads, dry runs, previews and errors are not logged.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     */
    private static function recordWrite(string $toolName, string $riskLevel, array $arguments, array $result): void
    {
        if (!empty($result['already_applied'])) {
            return;
        }

        $record = McpActionRecord::build($toolName, $riskLevel, $arguments, $result, McpActionLog::requestHeaders());

        if ($record !== null) {
            McpActionLog::write($record);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     */
    private function noteChange(string $toolName, string $riskLevel, array $arguments, array $result): void
    {
        $this->pagesChanged = $this->pagesChanged || Maxcache::pagesChanged($toolName, $riskLevel, $arguments, $result);
    }

    /**
     * One MAx Cache purge per request, after its last write, reported next to the tool's own result.
     *
     * @param array<string, mixed> $reply
     * @return array<string, mixed>
     */
    private function purgeStoredPages(array $reply, string|ClientAccess|null $profile): array
    {
        if (!$this->pagesChanged) {
            return $reply;
        }

        $this->pagesChanged = false;
        $purge = Maxcache::purge();

        if ($purge === null || !isset($reply['structuredContent'])) {
            return $reply;
        }

        if ($profile !== null) {
            unset($purge['reason']);
        }

        return $this->wrapToolResult($reply['structuredContent'] + ['maxcache' => $purge], $reply['isError'] ?? false);
    }

    /**
     * Wrap a tool payload as an MCP CallToolResult.
     *
     * Tool-originated errors are still returned as CallToolResult with
     * isError=true, per MCP. structuredContent mirrors the JSON text payload so
     * clients do not need to parse the text block to inspect fields like code.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function wrapToolResult(array $result, bool $isError = false): array
    {
        $response = [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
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
     * Wrap a tool result with elevation metadata (_elevation key).
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function wrapResultWithElevation(array $result, ElevationGrant $grant): array
    {
        $result['_elevation'] = [
            'grant_id' => $grant->id,
            'remaining_minutes' => (int) ceil($grant->getRemainingSeconds() / 60),
            'scopes' => $grant->scopes,
        ];

        return $this->wrapToolResult($result, isset($result['error']));
    }

    /**
     * @return array{error: array{code: int, message: string}}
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
