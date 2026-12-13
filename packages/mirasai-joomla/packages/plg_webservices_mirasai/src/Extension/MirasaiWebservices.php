<?php

declare(strict_types=1);

namespace Mirasai\Plugin\WebServices\Mirasai\Extension;

use Joomla\CMS\Event\Application\BeforeApiRouteEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\SubscriberInterface;
use Joomla\Router\Route;
use Mirasai\Library\Mcp\ClientAccess;
use Mirasai\Library\Mcp\ClientStore;
use Mirasai\Library\Mcp\JoomlaApiTokenAuthenticator;
use Mirasai\Library\Mcp\McpActionLog;
use Mirasai\Library\Mcp\McpHandler;
use Mirasai\Library\Mcp\ToolAccess;
use Mirasai\Library\Mcp\McpPathNormalizer;
use Mirasai\Library\Tool\ToolRegistry;

final class MirasaiWebservices extends CMSPlugin implements SubscriberInterface
{
    private const MCP_PATH = '/v1/mirasai/mcp';

    private string $activeMcpPath = self::MCP_PATH;

    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeApiRoute' => 'onBeforeApiRoute',
        ];
    }

    public function onBeforeApiRoute(BeforeApiRouteEvent $event): void
    {
        $event->getRouter()->addRoutes([
            new Route(['GET'], 'v1/mirasai/mcp', 'mcp.displayList', [], ['component' => 'com_mirasai', 'public' => false]),
            new Route(['POST'], 'v1/mirasai/mcp', 'mcp.add', [], ['component' => 'com_mirasai']),
        ]);

        $requestPath = Uri::getInstance()->getPath();
        $path = $this->normalizeApiPath($requestPath);

        if ($path !== self::MCP_PATH) {
            return;
        }

        $this->activeMcpPath = $requestPath;

        // Authenticate via Joomla API token
        $app = $this->getApplication();
        $token = $app->getInput()->server->get('HTTP_X_JOOMLA_TOKEN', '', 'STRING');

        if (!$token) {
            $this->sendJson(['jsonrpc' => '2.0', 'error' => ['code' => -32000, 'message' => 'Missing X-Joomla-Token header'], 'id' => null], 401);

            return;
        }

        if (str_starts_with($token, 'mcl1.')) {
            $profile = ClientAccess::authenticate($token);
            $user = $profile ? ClientStore::user($profile->userId) : null;
            if (!$user) {
                $profile = null;
            }
        } else {
            $profile = ToolAccess::profile($token);
            $user = $profile === null ? $this->authenticateToken($token) : null;
        }

        if (!$user && $profile === null) {
            $this->sendJson(['jsonrpc' => '2.0', 'error' => ['code' => -32000, 'message' => 'Invalid API token'], 'id' => null], 401);

            return;
        }


        if ($user) {
            McpActionLog::setUser($user);
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($method === 'POST') {
            $this->handleJsonRpc($profile, $user);
        } elseif ($method === 'GET') {
            $this->handleSse();
        } else {
            $this->sendJson(['jsonrpc' => '2.0', 'error' => ['code' => -32000, 'message' => 'Method not allowed'], 'id' => null], 405);
        }
    }

    private function handleJsonRpc(string|ClientAccess|null $profile, ?\Joomla\CMS\User\User $user): void
    {
        $input = file_get_contents('php://input');
        $request = json_decode($input ?: '', true);

        if (!$request || !isset($request['method'])) {
            $this->sendJson([
                'jsonrpc' => '2.0',
                'error' => ['code' => -32700, 'message' => 'Parse error'],
                'id' => null,
            ], 400);

            return;
        }

        if ($user && ($profile instanceof ClientAccess || ($request['method'] ?? '') === 'tools/list' || in_array($request['params']['name'] ?? '', ['fields/list', 'fields/update', 'access/me', 'changes/history', 'changes/preview', 'changes/approve'], true))) {
            $this->getApplication()->loadIdentity($user);
        }
        $handler = $this->buildHandler();
        $response = $handler->handleRequest($request, $profile);

        if (empty($response)) {
            http_response_code(204);
            $this->getApplication()->close();

            return;
        }

        $this->sendJson($response);
    }

    private function handleSse(): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');

        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1');
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        echo "event: endpoint\ndata: " . $this->activeMcpPath . "\n\n";
        flush();

        $timeout = 300;
        $start = time();

        while ((time() - $start) < $timeout) {
            if (connection_aborted()) {
                break;
            }

            echo ": heartbeat\n\n";
            flush();
            sleep(15);
        }

        $this->getApplication()->close();
    }

    private function normalizeApiPath(string $path): string
    {
        return McpPathNormalizer::normalize($path, Uri::base(true));
    }

    private function authenticateToken(string $token): ?\Joomla\CMS\User\User
    {
        return JoomlaApiTokenAuthenticator::authenticate($token);
    }

    private function buildHandler(): McpHandler
    {
        return new McpHandler(ToolRegistry::buildDefault());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function sendJson(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->getApplication()->close();
    }
}
