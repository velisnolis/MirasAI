<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

require_once __DIR__.'/OAuth.php';
require_once __DIR__.'/ClientAccess.php';
require_once __DIR__.'/ClientStore.php';

final class OAuthHttp
{
    private OAuth $oauth;

    public function __construct(private string $site, string $secret)
    {
        $this->oauth = new OAuth($site, $secret);
    }

    public static function matches(string $path): bool
    {
        return in_array($path, [
            '/.well-known/oauth-protected-resource/mirasai/mcp',
            '/.well-known/oauth-authorization-server/mirasai/oauth',
            '/mirasai/style', '/mirasai/mcp', '/mirasai/oauth/register', '/mirasai/oauth/token',
            '/mirasai/oauth/authorize', '/mirasai/oauth/revoke', '/mirasai/oauth/connections',
        ],true);
    }

    private static function reply(?array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        if ($data !== null) echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private static function save(int $id, ?string $before, array $state): void
    {
        $after = json_encode($state,JSON_THROW_ON_ERROR);
        if ($after !== ($before ?? '[]') && !ClientStore::oauthSave($id,$before,$after)) {
            self::reply(['error'=>'invalid_grant'],400);
        }
    }

    public function serve(string $path, array $query, array $form, callable $browser, callable $execute): void
    {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
        $method = $_SERVER['REQUEST_METHOD'];
        if (!str_starts_with($this->site,'https://')) self::reply(['error'=>'https_required'],400);
        if ($path === '/mirasai/style') {
            require_once __DIR__.'/BrowserStyle.php';
            require_once __DIR__.'/StylePage.php';
            if (!in_array($method,['GET','POST'],true)) self::reply(null,405);
            $key = $query['id'] ?? '';
            if (!is_string($key) || !preg_match('/^[1-9]\d{0,15}-[a-f0-9]{32}$/D',$key)) self::reply(null,400);
            [$id,$session] = $browser($this->site.$path.'?id='.$key);
            if (!$id || !$session || !ClientStore::user($id)) self::reply(null,403);
            try {
                $body = $method==='POST' ? json_decode(file_get_contents('php://input'),true,8,JSON_THROW_ON_ERROR) : null;
                if ($method==='POST' && !is_array($body)) self::reply(null,400);
                $result = BrowserStyle::review(\Mirasai\WordPress\Tool\ToolRegistry::buildDefault(),$key,$id,$session,$body);
                if (isset($result['error']) && $method==='GET') {
                    http_response_code(409);
                    header('Content-Type: text/plain; charset=utf-8');
                    echo 'No es pot obrir aquesta proposta. Comprova el compte i els permisos. Si ha canviat l’estil, crea una proposta nova.';
                    exit;
                }
                if (isset($result['error'])) self::reply($result,409);
                if ($body !== null) self::reply($result);
                StylePage::render($result);
                exit;
            } catch (\Throwable) {
                self::reply(['error'=>'style_unavailable'],409);
            }
        }
        if ($meta = $this->oauth->metadata($path)) {
            if ($method !== 'GET') self::reply(null,405);
            self::reply($meta);
        }
        if (in_array($path,['/mirasai/oauth/authorize','/mirasai/oauth/connections'],true)) {
            if (!in_array($method,['GET','POST'],true)) self::reply(null,405);
            $this->consent($path,$query,$form,$browser);
        }
        if ($method !== 'POST') {
            header('Allow: POST');
            self::reply(null,405);
        }
        $json = strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) === 'application/json';
        if ($path === '/mirasai/mcp') {
            if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== $this->site) {
                self::reply(['error'=>'invalid_origin'],403);
            }
            $this->mcp($execute,$json);
        }
        if ($path === '/mirasai/oauth/register') {
            $data = json_decode(file_get_contents('php://input',false,null,0,16385),true);
            if (!$json || !is_array($data)) self::reply(['error'=>'invalid_client_metadata'],400);
            $out = $this->oauth->register($data);
            self::reply($out,isset($out['error']) ? 400 : 201);
        }
        $revoke = $path === '/mirasai/oauth/revoke';
        foreach ($form as $value) if (!is_string($value)) self::reply(['error'=>'invalid_request'],400);
        $id = OAuth::owner($revoke ? ($form['token'] ?? '') : ($form['code'] ?? $form['refresh_token'] ?? ''));
        if (!$id || !($policy = ClientStore::read($id)) || !ClientStore::user($id)) {
            if ($revoke) self::reply(null);
            self::reply(['error'=>'invalid_grant'],400);
        }
        $raw = ClientStore::oauthRead($id);
        $state = json_decode($raw ?? '[]',true,32,JSON_THROW_ON_ERROR);
        if ($revoke) {
            $this->oauth->revoke($form['token'],$form['client_id'] ?? '',$state);
            self::save($id,$raw,$state);
            self::reply(null);
        }
        $out = $this->oauth->exchange($form,new ClientAccess($id,$policy),$state,time());
        self::save($id,$raw,$state);
        self::reply($out,isset($out['error']) ? 400 : 200);
    }

    private function mcp(callable $execute, bool $json): void
    {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        $token = str_starts_with(strtolower($auth),'bearer ') ? substr($auth,7) : '';
        $id = OAuth::owner($token);
        if (!$id || !($policy = ClientStore::read($id)) || !($user = ClientStore::user($id))
            || !$this->oauth->accepts($token,$grant = new ClientAccess($id,$policy),
                json_decode(ClientStore::oauthRead($id) ?? '[]',true,32,JSON_THROW_ON_ERROR),time())) {
            header('WWW-Authenticate: Bearer resource_metadata="'.$this->site.'/.well-known/oauth-protected-resource/mirasai/mcp", scope="mirasai offline_access"');
            self::reply(['error'=>'invalid_token'],401);
        }
        $request = json_decode(file_get_contents('php://input'),true);
        if (!$json || !is_array($request) || !is_string($request['method'] ?? null)
            || !is_array($request['params'] ?? [])) self::reply(['error'=>'invalid_request'],400);
        // Assistant function names cannot contain the slashes in the internal MCP contract.
        if ($request['method']==='tools/call' && is_string($request['params']['name'] ?? null)) {
            $request['params']['name'] = str_replace('__','/',$request['params']['name']);
        }
        $response = $execute($request,$grant,$user);
        if (!$response) self::reply(null,202);
        if ($request['method']==='initialize' && isset($response['result'])) {
            $response['result']['protocolVersion'] = '2025-06-18';
        }
        if (isset($response['result']['tools'])) {
            foreach ($response['result']['tools'] as &$tool) {
                $tool['name'] = str_replace('/','__',$tool['name']);
            }
        }
        self::reply($response);
    }

    private function consent(string $path, array $query, array $form, callable $browser): void
    {
        $manage = $path === '/mirasai/oauth/connections';
        $app = $manage ? null : $this->oauth->assistant($query);
        if (!$manage && !$app) self::reply(['error'=>'invalid_request'],400);
        $url = $this->site.$path.($query ? '?'.http_build_query($query) : '');
        [$id,$session,$name] = $browser($url);
        if (!$id || !$session || !ClientStore::user($id) || !($policy = ClientStore::read($id))) {
            self::reply(['error'=>'access_denied'],403);
        }
        $csrf = hash_hmac('sha256',$url.'|'.$id.'|'.$policy['revision'],$session);
        $raw = ClientStore::oauthRead($id);
        $state = json_decode($raw ?? '[]',true,32,JSON_THROW_ON_ERROR);
        if ($_SERVER['REQUEST_METHOD']==='POST') {
            if (!is_string($form['csrf'] ?? null) || !hash_equals($csrf,$form['csrf'])) self::reply(['error'=>'access_denied'],403);
            if ($manage) {
                $target = $form['disconnect'] ?? '';
                if (!is_string($target) || !isset($state[$target])) self::reply(['error'=>'invalid_request'],400);
                unset($state[$target]);
                self::save($id,$raw,$state);
                header('Location: '.$this->site.$path,true,303);
                exit;
            }
            $params = ['iss'=>$this->site.'/mirasai/oauth'];
            if (isset($query['state'])) $params['state'] = $query['state'];
            if (($form['decision'] ?? '')==='allow') {
                $params['code'] = $this->oauth->authorize($query,new ClientAccess($id,$policy),$state,time());
                self::save($id,$raw,$state);
            } else {
                $params['error'] = 'access_denied';
            }
            header('Location: '.$query['redirect_uri'].'?'.http_build_query($params),true,303);
            exit;
        }

        header('Content-Type: text/html; charset=utf-8');
        $esc = static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        echo '<!doctype html><html lang="ca"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>MirasAI · Connexions</title>';
        echo '<style>
            body{font:1rem/1.55 system-ui;color:#17283b;background:#f1f5f8;margin:0;padding:5vh 1rem}
            main{margin:auto;max-width:35rem;background:white;border:1px solid #d5dee6;border-radius:1rem;padding:clamp(1rem,4vw,2rem);overflow-wrap:anywhere}
            h1{font-size:1.55rem;line-height:1.25}a{color:#145473}
            button{cursor:pointer;font:inherit;font-weight:600;padding:.65rem 1rem;border:1px solid #91a1ac;color:inherit;background:white;border-radius:.5rem;margin:.25rem}
            button[value=allow]{background:#086859;color:white;border-color:#086859}
        </style><main><strong>MirasAI</strong>';
        echo '<h1>'.($manage ? 'Assistents connectats' : 'Vols connectar '.$esc($app).'?').'</h1>';
        echo '<p>'.$esc($name).' · '.$esc($this->site).'</p>';
        echo '<form method="post"><input type="hidden" name="csrf" value="'.$esc($csrf).'">';
        if ($manage) {
            $count = 0;
            foreach ($state as $provider=>$record) {
                $s = $record['session'] ?? null;
                if (!$s || $s['revision'] !== $policy['revision'] || (isset($s['refresh']) ? $s['until'] : $s['expires']) <= time()) continue;
                echo '<p><button name="disconnect" value="'.$esc($provider).'">Desconnecta '.$esc($provider).'</button></p>';
                $count++;
            }
            if (!$count) echo '<p>Cap connexió activa.</p>';
        } else {
            $role = ['viewer'=>'Consulta','editor'=>'Editor','advanced'=>'Avançat'][$policy['role']];
            $mode = ['draft'=>'Només esborranys','supervised'=>'Cal aprovació interna abans d’aplicar canvis',
                'autonomous'=>'Pots confirmar canvis que afectin directament el web públic'];
            $detail = $policy['role']==='viewer' ? 'Només lectura' : $mode[$policy['mode'] ?? 'supervised'];
            echo '<p>'.$role.' · '.$detail.'</p><ul>';
            foreach (['tools'=>'Eines','ids'=>'Continguts','categories'=>'Categories, inclosos futurs continguts','exclude'=>'Exclusions','style_vars'=>'Colors globals (amb revisió interna)','fields'=>'Camps'] as $key=>$label) {
                if (!empty($policy[$key])) echo '<li>'.$label.' · '.$esc(implode(', ',$policy[$key])).'</li>';
            }
            echo '</ul><p>Les dades consultades es compartiran amb '.$esc($app).'. Una nova connexió substituirà l’anterior del mateix assistent.</p>';
            if (str_contains($query['scope'] ?? '','offline_access')) echo '<p>Permet renovar l’accés durant 30 dies, fins i tot amb el navegador tancat.</p>';
            echo '<p>Només accepta si has iniciat la connexió. Pots retirar el permís a <a href="/mirasai/oauth/connections">Assistents connectats</a>.</p>';
            echo '<button name="decision" value="deny">Cancel·la</button> <button name="decision" value="allow">Autoritza</button>';
        }
        echo '</form></main></html>';
        exit;
    }
}
