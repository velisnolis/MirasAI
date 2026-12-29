<?php
/**
 * Test: MAx Cache for Joomla is told, once and last, about every write visitors may see.
 * Joomla, its database and MAx Cache are doubles; docs/maxcache.md says how it was checked on a real site.
 *
 * Run from the repo root:
 *   php docker/test-maxcache.php
 */

declare(strict_types=1);

namespace {
    /** What happened, in order. */
    final class Seen
    {
        /** @var list<string> */
        public static array $order = [];
        /** no | old | yes: whether MAx Cache is there, and whether it knows the event. */
        public static string $maxcache = 'yes';
        /** What it answers, or what it throws. */
        public static mixed $answer = null;
        /** @var list<string> */
        public static array $cachePlugins = [];

        /** @return list<string> */
        public static function take(): array
        {
            [$order, self::$order] = [self::$order, []];

            return $order;
        }
    }
}

namespace Joomla\Event {
    class Event
    {
        public function __construct(private string $name, private array $arguments = []) {}
        public function getArgument(string $key): mixed { return $this->arguments[$key] ?? null; }
        public function setArgument(string $key, mixed $value): void { $this->arguments[$key] = $value; }
    }
}

namespace Joomla\Database {
    /** Keeps #__user_profiles in memory; any other query answers nothing. */
    class DatabaseInterface
    {
        /** @var array<string, string> */
        public static array $profiles = [];
        private mixed $query = null;
        private int $affected = 0;

        public function getQuery(bool $new = false): object
        {
            return new class { public function __call(string $name, array $arguments): static { return $this; } };
        }
        public function quote(mixed $value): string { return "'" . strtr((string) $value, ["'" => '%27']) . "'"; }
        public function quoteName(mixed $name): mixed { return $name; }
        public function insertid(): int { return 1; }
        public function setQuery(mixed $query, int $offset = 0, int $limit = 0): static { $this->query = $query; return $this; }
        public function getAffectedRows(): int { return $this->affected; }
        public function insertObject(string $table, object $row): bool
        {
            if ($table === '#__action_logs') { \Seen::$order[] = 'log'; }
            if ($table === '#__user_profiles') { self::$profiles[$row->profile_key] = $row->profile_value; }

            return true;
        }
        public function execute(): bool
        {
            if (is_string($this->query) && preg_match("/^UPDATE .* SET profile_value='(.*?)' WHERE .*profile_key='(.*?)' AND BINARY profile_value='(.*?)'$/s", $this->query, $m)) {
                $this->affected = (int) ((self::$profiles[$m[2]] ?? null) === strtr($m[3], ['%27' => "'"]));
                if ($this->affected) {
                    self::$profiles[$m[2]] = strtr($m[1], ['%27' => "'"]);
                    \Seen::$order[] = 'state:' . (json_decode(self::$profiles[$m[2]], true)['state'] ?? '');
                }
            }

            return true;
        }
        public function loadColumn(): array
        {
            if (!is_string($this->query)) { return \Seen::$cachePlugins; }

            return preg_match("/profile_key='(.*?)'/", $this->query, $m) && isset(self::$profiles[$m[1]]) ? [self::$profiles[$m[1]]] : [];
        }
        public function loadResult(): mixed { return self::$profiles['mirasai.access'] ?? null; }
        public function loadObject(): object { return (object) ['catid' => 2, 'access' => 1, 'cat_access' => 1, 'state' => 1, 'created_by' => 13]; }
    }
}

namespace Joomla\CMS\User {
    class User
    {
        public int $id = 13;
        public string $username = 'someone';
        public bool $guest = false;
        public int $block = 0;
        public int $requireReset = 0;
        public function authorise(string ...$action): bool { return true; }
        public function getAuthorisedViewLevels(): array { return [1]; }
    }
    interface UserFactoryInterface {}
}

namespace Joomla\CMS\Uri {
    class Uri { public static function root(): string { return 'https://example.test/'; } }
}

namespace Joomla\CMS\Component {
    class ComponentHelper
    {
        public static function getComponent(string $name): object
        {
            return new class {
                public function getParams(): static { return $this; }
                public function get(string $key, mixed $default = null): mixed { return $default; }
            };
        }
    }
}

namespace Joomla\CMS\Cache {
    interface CacheControllerFactoryInterface {}
}

namespace Joomla\CMS\Plugin {
    class PluginHelper
    {
        public static bool $loaded = false;
        public static function isEnabled(string $type, string $name): bool { return \Seen::$maxcache !== 'no'; }
        public static function importPlugin(string $type, string $name): void { self::$loaded = true; }
    }
}

namespace Joomla\CMS {
    use Joomla\CMS\Plugin\PluginHelper;

    class Factory
    {
        public static int $userId = 13;
        public static function getApplication(): self { return new self(); }
        public static function getContainer(): self { return new self(); }
        public static function getDate(): object { return new class { public function toSql(): string { return '2026-12-29 10:00:00'; } }; }
        public function getDispatcher(): static { return $this; }
        public function getListeners(string $event): array
        {
            return $event === 'onMaxcachePurgeAll' && PluginHelper::$loaded && \Seen::$maxcache === 'yes' ? ['maxcache'] : [];
        }
        public function dispatch(string $name, object $event): void
        {
            \Seen::$order[] = 'purge';
            if (\Seen::$answer instanceof \Throwable) { throw \Seen::$answer; }
            $event->setArgument('result', \Seen::$answer);
        }
        public function get(string $id, mixed $default = null): mixed
        {
            return match ($id) {
                \Joomla\Database\DatabaseInterface::class => new \Joomla\Database\DatabaseInterface(),
                \Joomla\CMS\User\UserFactoryInterface::class, \Joomla\CMS\Cache\CacheControllerFactoryInterface::class => $this,
                default => $default,
            };
        }
        public function getIdentity(): User\User { return $this->loadUserById(self::$userId); }
        public function loadUserById(int $id): User\User { $user = new User\User(); $user->id = $id; return $user; }
        public function createCacheController(string $type, array $options): static { return $this; }
        public function getAll(): array { return ['com_content' => 1, 'page' => 1]; }
        public function clean(string $group): bool { \Seen::$order[] = 'clean:' . $group; return true; }
    }
}

namespace {
    use Joomla\CMS\Factory;
    use Joomla\Database\DatabaseInterface;
    use Mirasai\Library\Mcp\BrowserStyle;
    use Mirasai\Library\Mcp\ClientAccess;
    use Mirasai\Library\Mcp\McpHandler;
    use Mirasai\Library\Sandbox\ElevationGrant;
    use Mirasai\Library\Sandbox\ElevationService;
    use Mirasai\Library\Sandbox\EnvironmentGuard;
    use Mirasai\Library\Tool\AbstractTool;
    use Mirasai\Library\Tool\ContentTranslateBatchTool;
    use Mirasai\Library\Tool\ContentTranslateTool;
    use Mirasai\Library\Tool\SiteCachePurgeTool;
    use Mirasai\Library\Tool\ToolRegistry;

    define('JPATH_ROOT', dirname(__DIR__));

    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Mirasai\\Library\\')) {
            require_once __DIR__ . '/../packages/mirasai-joomla/packages/lib_mirasai/src/' . strtr(substr($class, 16), '\\', '/') . '.php';
        }
    });

    $fails = 0;
    $count = 0;
    function check(string $name, mixed $actual, mixed $expected): void
    {
        global $fails, $count;
        $count++;
        if ($actual !== $expected) {
            $fails++;
            echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
        }
    }

    final class FakeTool extends AbstractTool
    {
        public function __construct(private string $name, private string $risk, private \Closure $run) {}
        public function getName(): string { return $this->name; }
        public function getDescription(): string { return 'test'; }
        public function getInputSchema(): array { return ['type' => 'object', 'properties' => []]; }
        public function getPermissions(): array { return ['risk_level' => $this->risk]; }
        public function handle(array $arguments): array { return ($this->run)($arguments); }
    }

    /** Run one tool that answers $result, and return what the client gets. */
    $call = static function (string $tool, string $risk, array $arguments, mixed $result, string|ClientAccess|null $profile = null): array {
        $registry = new ToolRegistry();
        $registry->register(new FakeTool($tool, $risk, static function (array $arguments) use ($result): array {
            if ($result instanceof \Throwable) { throw $result; }
            Seen::$order[] = 'tool';

            return $result;
        }));

        return (new McpHandler($registry))->handleRequest(['method' => 'tools/call', 'id' => 1, 'params' => ['name' => $tool, 'arguments' => $arguments]], $profile);
    };

    $done = ['root' => '/home/site/cache', 'removed' => true, 'files' => 12, 'bytes' => 3400, 'joomla_caches_cleaned' => 5];
    $confirmed = ['key' => 'a', 'if_match' => 'e', 'confirm_guarded_write' => true];
    $updated = ['action' => 'updated', 'would_change' => true, 'dry_run' => false, 'new_etag' => 'f'];
    Seen::$answer = $done;

    // A write: one purge, after the write and its log row, and the client is told.
    $reply = $call('template/element-add', 'guarded_write', $confirmed, $updated)['result'];
    check('a write purges once, last', Seen::take(), ['tool', 'log', 'purge']);
    check('the reply keeps its result and adds the purge', $reply['structuredContent'], $updated + ['maxcache' => ['state' => 'purged', 'files' => 12]]);
    check('the text says the same', json_decode($reply['content'][0]['text'], true), $reply['structuredContent']);
    check('a write is not an error', isset($reply['isError']), false);

    foreach ([
        'category created' => ['category/translate', 'safe_write', [], ['action' => 'created', 'category_id' => 4]],
        'module published' => ['site/setup-language-switcher', 'safe_write', [], ['action' => 'published', 'module_id' => 4]],
        'menu item saved' => ['menu/item-save', 'guarded_write', ['preview_token' => null] + $confirmed, ['dry_run' => false, 'item' => ['id' => 3], 'new_etag' => 'f']],
        'lost reply acknowledged' => ['template/element-add', 'guarded_write', $confirmed, ['already_applied' => true, 'would_change' => false]],
        'links fixed' => ['content/check-links', 'guarded_write', ['dry_run' => false] + $confirmed, ['mode' => 'fix', 'total_fixed' => 2]],
    ] as $name => [$tool, $risk, $arguments, $result]) {
        if ($tool === 'menu/item-save') {
            $arguments['preview_token'] = \Mirasai\Library\Mcp\PreviewToken::for($tool, $arguments);
        }
        $call($tool, $risk, $arguments, $result);
        check("purge: $name", array_count_values(Seen::take())['purge'] ?? 0, 1);
    }

    // Errors of tools that had already written something, or cannot tell.
    foreach ([
        'layout partly saved' => ['error' => 'x', 'code' => 'write_failed', 'snapshot_id' => 3],
        'layout read back different' => ['error' => 'x', 'code' => 'write_not_persisted'],
        'move left in two places' => ['error' => 'x', 'code' => 'partial_move', 'destination' => ['new_etag' => 'f']],
        'field possibly written' => ['error' => 'x', 'code' => 'field_write_failed', 'possibly_written' => true],
        'translation to reconcile' => ['error' => 'x', 'code' => 'translation_failed', 'write_performed' => null, 'rollback' => 'requested'],
        'style not rolled back' => ['error' => 'x', 'code' => 'style_write_failed', 'rollback' => ['restored' => false]],
    ] as $name => $result) {
        $reply = $call('template/element-transfer', 'guarded_write', ['preview_token' => \Mirasai\Library\Mcp\PreviewToken::for('template/element-transfer', $confirmed)] + $confirmed, $result)['result'];
        check("purge after an error: $name", Seen::take(), ['tool', 'purge']);
        check("still an error: $name", [$reply['isError'] ?? null, $reply['structuredContent']['error'], $reply['structuredContent']['maxcache']['state']], [true, 'x', 'purged']);
    }

    // Nothing changed for visitors.
    foreach ([
        'read' => ['template/read', 'read', [], ['layout' => []]],
        'dry run' => ['template/element-add', 'guarded_write', ['dry_run' => true], $updated],
        'dry run by default' => ['content/translate', 'guarded_write', [], ['preview' => []]],
        'dry run told by the tool' => ['menu/migrate-theme-to-modules', 'guarded_write', $confirmed, ['dry_run' => true]],
        'preview' => ['template/set-status', 'guarded_write', $confirmed, ['action' => 'preview']],
        'unconfirmed' => ['template/element-add', 'guarded_write', ['key' => 'a'], $updated],
        'other arguments than the preview' => ['template/element-add', 'guarded_write', ['preview_token' => 'other'] + $confirmed, $updated],
        'stale etag' => ['template/element-add', 'guarded_write', $confirmed, ['error' => 'x', 'code' => 'stale_etag']],
        'translation refused' => ['content/translate', 'guarded_write', ['dry_run' => false] + $confirmed, ['error' => 'x', 'write_performed' => false]],
        'style rolled back' => ['template/style-update', 'guarded_write', $confirmed, ['error' => 'x', 'code' => 'style_write_failed', 'rollback' => ['restored' => true]]],
        'exception' => ['template/element-add', 'guarded_write', $confirmed, new RuntimeException('x')],
        'already in that state' => ['content/update', 'guarded_write', $confirmed, ['action' => 'unchanged']],
        'same value' => ['template/move', 'guarded_write', $confirmed, ['action' => 'updated', 'would_change' => false]],
        'module already there' => ['site/setup-language-switcher', 'safe_write', [], ['action' => 'already_exists']],
        'no link to fix' => ['content/check-links', 'guarded_write', ['dry_run' => false] + $confirmed, ['mode' => 'report', 'total_fixed' => 0]],
        'not in this profile' => ['db/query', 'read', [], [], 'builder'],
    ] as $name => $case) {
        $reply = $call(...$case);
        check("no purge: $name", in_array('purge', Seen::take(), true), false);
        check("no mention: $name", isset($reply['result']['structuredContent']['maxcache']), false);
    }

    // Without MAx Cache, or with one older than the event, the reply is the one of always.
    foreach (['no', 'old'] as Seen::$maxcache) {
        $reply = $call('template/element-add', 'guarded_write', $confirmed, $updated)['result'];
        check('MAx Cache ' . Seen::$maxcache . ': nothing asked', Seen::take(), ['tool', 'log']);
        check('MAx Cache ' . Seen::$maxcache . ': same reply', $reply['structuredContent'], $updated);
    }
    Seen::$maxcache = 'yes';

    // The write is made: a purge that fails is a warning.
    foreach ([
        'exception' => [new RuntimeException('disk'), 'disk'],
        'error' => [['error' => 'cannot delete /home/site/cache/x'], 'cannot delete /home/site/cache/x'],
        'unsafe root' => [['root' => '/', 'removed' => false, 'files' => 0, 'skipped' => 'unsafe_root'], 'unsafe_root'],
    ] as $name => [Seen::$answer, $reason]) {
        $reply = $call('template/element-add', 'guarded_write', $confirmed, $updated)['result'];
        $told = $reply['structuredContent']['maxcache'];
        check("purge failed, $name: the write stands", [$reply['isError'] ?? false, $reply['structuredContent']['action']], [false, 'updated']);
        check("purge failed, $name: warned", [$told['state'], str_contains($told['warning'], 'visitors may still get the version from before'), $told['reason']], ['failed', true, $reason]);
        $limited = $call('template/element-add', 'guarded_write', $confirmed, $updated, 'builder')['result']['structuredContent']['maxcache'];
        check("purge failed, $name: no server path for a limited token", [$limited['state'], isset($limited['reason'])], ['failed', false]);
    }
    Seen::$answer = $done;
    Seen::take();

    // A batch: one purge for all its items, none if none was written.
    $batch = static function (array $outcomes): array {
        $registry = new ToolRegistry();
        $registry->register(new class ($outcomes) extends ContentTranslateBatchTool {
            public function __construct(private array $outcomes) {}
            protected function translationTool(): ContentTranslateTool
            {
                return new class ($this->outcomes) extends ContentTranslateTool {
                    public function __construct(private array $outcomes) {}
                    public function handle(array $arguments): array { Seen::$order[] = 'tool'; return array_shift($this->outcomes); }
                };
            }
        });
        $articles = array_map(static fn (int $id): array => ['source_id' => $id, 'translated_title' => 'T', 'if_match' => 'e'], range(1, count($outcomes)));

        return (new McpHandler($registry))->handleRequest(['method' => 'tools/call', 'id' => 1, 'params' => ['name' => 'content/translate-batch', 'arguments' => [
            'target_language' => 'ca-ES', 'articles' => $articles, 'dry_run' => false, 'confirm_guarded_write' => true,
        ]]])['result']['structuredContent'];
    };
    [$ok, $refused, $unknown] = [['status' => 'complete', 'write_performed' => true], ['error' => 'x', 'write_performed' => false], ['error' => 'x', 'write_performed' => null]];
    $reply = $batch([$ok, $refused, $ok]);
    check('batch: one purge at the end', Seen::take(), ['tool', 'tool', 'tool', 'log', 'purge']);
    check('batch: told once', $reply['maxcache']['state'], 'purged');
    $batch([$refused, $refused]);
    check('batch: nothing written, no purge', in_array('purge', Seen::take(), true), false);
    $batch([$refused, $unknown]);
    check('batch: an unknown outcome purges', in_array('purge', Seen::take(), true), true);

    // The same handler may serve more requests: a read after a write does not purge again.
    $registry = new ToolRegistry();
    $registry->register(new FakeTool('template/element-add', 'guarded_write', static fn (): array => $updated));
    $registry->register(new FakeTool('template/read', 'read', static fn (): array => ['etag' => 'f']));
    $handler = new McpHandler($registry);
    foreach (['template/element-add' => 1, 'template/read' => 0] as $tool => $purges) {
        $handler->handleRequest(['method' => 'tools/call', 'id' => 1, 'params' => ['name' => $tool, 'arguments' => $tool === 'template/read' ? [] : $confirmed]]);
        check("same handler: $tool", array_count_values(Seen::take())['purge'] ?? 0, $purges);
    }

    // PHP and files, with the production elevation and on a staging site.
    foreach (['staging', 'production'] as $environment) {
        putenv('MIRASAI_ENV=' . $environment);
        EnvironmentGuard::reset();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $grant = new ElevationGrant(1, 13, 'test', ['sandbox/execute-php', 'file/write'], $now, $now->modify('+1 hour'), null, 0);
        (new ReflectionProperty(ElevationService::class, 'cachedGrant'))->setValue(null, $grant);
        $reply = $call('sandbox/execute-php', 'dangerous_exec', ['confirm_execute_php' => true], ['return_value' => 1, 'exception' => null]);
        check("$environment: PHP that ran purges", [in_array('purge', Seen::take(), true), $reply['result']['structuredContent']['maxcache']['state'] ?? null], [true, 'purged']);
        check("$environment: elevation still told", isset($reply['result']['structuredContent']['_elevation']), $environment === 'production');
        $call('sandbox/execute-php', 'dangerous_exec', ['confirm_execute_php' => true], ['error' => 'Execution failed', 'transaction' => 'rolled_back']);
        check("$environment: PHP that failed does not", in_array('purge', Seen::take(), true), false);
        $call('file/write', 'dangerous_exec', ['path' => 'a.php'], ['written' => true]);
        check("$environment: a sandbox file does not", in_array('purge', Seen::take(), true), false);
    }

    // Delegated access: the filtered reply hides why it failed, and the purge still happens.
    $policy = ['role' => 'advanced', 'mode' => 'autonomous', 'tools' => ['fields/list', 'fields/update'], 'ids' => [12], 'categories' => [], 'exclude' => [], 'fields' => ['5'], 'revision' => 'r'];
    $grant = new ClientAccess(13, $policy);
    DatabaseInterface::$profiles['mirasai.access'] = json_encode($policy);
    $delegated = static function (array $answers) use ($grant): \Closure {
        $registry = new ToolRegistry();
        $registry->register(new FakeTool('fields/update', 'guarded_write', static function (array $arguments) use ($answers): array {
            Seen::$order[] = ($arguments['dry_run'] ?? null) === true ? 'preview' : 'write';

            return ($arguments['dry_run'] ?? null) === true ? ['before' => 'old', 'after' => $arguments['value'], 'dry_run' => true, 'would_change' => true] : $answers;
        }));
        $handler = new McpHandler($registry);

        return static fn (string $name, array $arguments): array => $handler->handleRequest(['method' => 'tools/call', 'id' => 1, 'params' => ['name' => $name, 'arguments' => $arguments]], $grant)['result']['structuredContent'];
    };
    foreach ([
        'applied' => [['would_change' => true, 'dry_run' => false, 'new_etag' => 'f'], ['preview', 'state:applying', 'write', 'log', 'state:applied', 'purge']],
        'needs_review' => [['error' => 'x', 'code' => 'field_write_failed', 'possibly_written' => true], ['preview', 'state:applying', 'write', 'state:needs_review', 'purge']],
    ] as $state => [$answer, $order]) {
        $run = $delegated($answer);
        $draft = $run('changes/create', ['tool' => 'fields/update', 'arguments' => ['article_id' => 12, 'field' => '5', 'value' => 'new', 'if_match' => 'e']]);
        check("$state: a draft does not purge", [$draft['state'] ?? $draft, in_array('purge', Seen::take(), true)], ['draft', false]);
        $preview = $run('changes/preview', ['change_id' => $draft['change_id']]);
        check("$state: its preview does not either", Seen::take(), []);
        $applied = $run('changes/apply', ['change_id' => $draft['change_id'], 'preview_token' => $preview['preview_token'], 'confirm_guarded_write' => true]);
        check("$state: applying purges once, after its last write", Seen::take(), $order);
        check("$state: the author is told", $applied['maxcache'] ?? null, ['state' => 'purged', 'files' => 12]);
    }

    // Colors published from the browser do not go through the MCP handler.
    $color = '@global-primary-background';
    $policy = ['role' => 'editor', 'mode' => 'supervised', 'tools' => ['style/read', 'style/propose'], 'style_vars' => [$color], 'ids' => [], 'categories' => [], 'exclude' => [], 'fields' => [], 'revision' => 'r'];
    DatabaseInterface::$profiles['mirasai.access'] = json_encode($policy);
    $published = static function (array $answer) use ($policy, $color): array {
        $registry = new ToolRegistry();
        $registry->register(new FakeTool('template/style-sources', 'read', static fn (): array => ['etag' => 'e', 'is_active_style' => true, 'compile_contract' => ['worker' => 'package.json'], 'overrides' => ['less' => []], 'vars' => []]));
        $registry->register(new FakeTool('template/style-update', 'guarded_write', static function (array $arguments) use ($answer): array {
            Seen::$order[] = $arguments['dry_run'] ? 'preview' : 'write';

            return $arguments['dry_run'] ? ['action' => 'preview'] : $answer;
        }));
        $id = BrowserStyle::run($registry, new ClientAccess(13, $policy), 'style/propose', ['if_match' => 'e', 'vars' => [$color => '#123456']])['change_id'];
        $token = BrowserStyle::review($registry, $id, 13, 's', null)['token'];
        BrowserStyle::review($registry, $id, 13, 's', ['action' => 'submit', 'confirm' => true, 'token' => $token, 'ltr' => hash('sha256', 'left'), 'rtl' => hash('sha256', 'right')]);
        check('style: a proposal does not purge', in_array('purge', Seen::take(), true), false);
        Factory::$userId = 14;
        $token = BrowserStyle::review($registry, $id, 14, 's', null)['token'];
        $result = BrowserStyle::review($registry, $id, 14, 's', ['action' => 'publish', 'confirm' => true, 'token' => $token, 'ltr' => 'left', 'rtl' => 'right']);
        Factory::$userId = 13;

        return $result;
    };
    $result = $published(['action' => 'updated', 'new_etag' => 'f']);
    check('style: publishing purges once, last', Seen::take(), ['preview', 'state:publishing', 'write', 'state:published', 'purge']);
    check('style: told', [$result['state'], $result['maxcache']], ['published', ['state' => 'purged', 'files' => 12]]);
    $published(['error' => 'x', 'code' => 'stale_etag']);
    check('style: a refused one does not', in_array('purge', Seen::take(), true), false);
    Seen::$answer = ['error' => '/home/site'];
    $result = $published(['action' => 'updated', 'new_etag' => 'f']);
    check('style: a failed purge is told, without paths', [$result['state'], $result['maxcache']['state'], isset($result['maxcache']['reason'])], ['published', 'failed', false]);
    Seen::$answer = $done;
    Seen::take();

    // site/cache-purge empties it itself, after Joomla's caches, and the handler does not repeat it.
    $registry = new ToolRegistry();
    $registry->register(new SiteCachePurgeTool());
    $purge = static fn (array $arguments): array => (new McpHandler($registry))->handleRequest(['method' => 'tools/call', 'id' => 1, 'params' => ['name' => 'site/cache-purge', 'arguments' => $arguments]])['result']['structuredContent'];
    Seen::$cachePlugins = ['maxcache'];
    $result = $purge(['dry_run' => true]);
    check('cache-purge: a dry run lists it and empties nothing', [$result['maxcache'], $result['unsupported'], Seen::take()], [true, [], []]);
    $result = $purge([]);
    check('cache-purge: once and last', Seen::take(), ['clean:com_content', 'clean:page', 'purge', 'log']);
    check('cache-purge: says so', [$result['state'], $result['page'], $result['purged'], $result['unsupported'], $result['maxcache']], ['pass', 'purged', ['joomla_cache', 'maxcache'], [], ['state' => 'purged', 'files' => 12]]);
    Seen::$cachePlugins = ['jchoptimizepagecache', 'maxcache'];
    $result = $purge([]);
    check('cache-purge: another page cache is still unknown', [$result['state'], $result['unsupported'], $result['purged']], ['unknown', ['jchoptimizepagecache'], ['joomla_cache', 'maxcache']]);
    Seen::$cachePlugins = ['maxcache'];
    Seen::$answer = ['error' => 'disk'];
    $result = $purge([]);
    check('cache-purge: a failure is not a pass', [$result['state'], $result['page'], $result['failures'], $result['purged'], $result['groups_cleaned']], ['unknown', 'error', ['maxcache'], ['joomla_cache'], 2]);
    Seen::$maxcache = 'old';
    Seen::take();
    $result = $purge([]);
    check('cache-purge: an old MAx Cache is unsupported, as before', [$result['state'], $result['unsupported'], isset($result['maxcache']), in_array('purge', Seen::take(), true)], ['unknown', ['maxcache'], false, false]);

    echo $fails === 0 ? "OK: $count checks\n" : "$fails of $count checks failed\n";
    exit($fails === 0 ? 0 : 1);
}
