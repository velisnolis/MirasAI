<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

final class SearchConsolePanel
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    public function __construct(
        private string $site, private string $callback, private string $session, private ?\Closure $post = null
    ) {
        $this->site = rtrim($site,'/').'/';
        $this->post ??= \Closure::fromCallable([SearchConsole::class,'post']);
    }

    private function properties(): array
    {
        $host = parse_url($this->site,PHP_URL_HOST);
        if (!$host || $this->site !== "https://$host/" || !str_starts_with($this->callback,$this->site)) return [];
        return array_unique([$this->site,'sc-domain:'.$host,'sc-domain:'.preg_replace('/^www\./','',$host)]);
    }

    // Serialize callbacks and disconnects. Readers always see a complete old or new file.
    private function change(\Closure $edit): mixed
    {
        $path = SearchConsole::privateFile();
        if (!$path || !$this->session || !$this->properties()) throw new \RuntimeException();
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new \RuntimeException();
        try {
            $config = json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
            if (($config['site'] ?? '') !== $this->site || isset($config['endpoint'])
                || empty($config['client_id']) || empty($config['client_secret'])) throw new \RuntimeException();
            $result = $edit($config);
            $json = json_encode($config,JSON_THROW_ON_ERROR);
            $tmp = tempnam(dirname($path),'gsc-');
            if (!$tmp || dirname($tmp)!==dirname($path) || !chmod($tmp,0600)
                || file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,$path)) throw new \RuntimeException();
            return $result;
        } finally {
            if (!empty($tmp) && is_file($tmp)) unlink($tmp);
            fclose($lock);
        }
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
    }

    public function start(string $property): string
    {
        if (!in_array($property,$this->properties(),true)) throw new \InvalidArgumentException();
        return $this->change(function(&$config) use ($property) {
            $state = bin2hex(random_bytes(32));
            $verifier = self::encode(random_bytes(48));
            $config['pending'] = ['expires'=>time()+600,'property'=>$property,'verifier'=>$verifier,
                'binding'=>hash_hmac('sha256',$state.$this->callback,$this->session)];
            return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
                'client_id'=>$config['client_id'],'redirect_uri'=>$this->callback,'response_type'=>'code',
                'scope'=>self::SCOPE,'access_type'=>'offline','prompt'=>'consent select_account',
                'state'=>$state,'code_challenge'=>self::encode(hash('sha256',$verifier,true)),'code_challenge_method'=>'S256',
            ]);
        });
    }

    public function finish(string $state,string $code): bool
    {
        return $this->change(function(&$config) use ($state,$code) {
            $pending = $config['pending'] ?? [];
            if (($pending['expires'] ?? 0)<=time() || !hash_equals($pending['binding'],
                hash_hmac('sha256',$state.$this->callback,$this->session))) return false;
            unset($config['pending']);
            if ($code==='') return false;
            $grant = ($this->post)('https://oauth2.googleapis.com/token',http_build_query([
                'grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>$this->callback,
                'client_id'=>$config['client_id'],'client_secret'=>$config['client_secret'],'code_verifier'=>$pending['verifier'],
            ]),['Content-Type: application/x-www-form-urlencoded']);
            if (($grant['scope'] ?? '')!==self::SCOPE || empty($grant['refresh_token'])) return false;
            $candidate = array_replace($config,['property'=>$pending['property'],'refresh_token'=>$grant['refresh_token']]);
            $api = SearchConsole::fromConfig($this->site,$candidate,$this->post);
            $result = $api?->report('performance',$this->site,null,['limit'=>1]);
            if (!isset($result['rows'])) return false;
            $config = $candidate;
            return true;
        });
    }

    public function disconnect(): void
    {
        $this->change(static function(&$config) {
            unset($config['pending'],$config['refresh_token']);
        });
    }

    /** Called only by the CMS administrator after checking its POST token. */
    public function redirect(array $query, array $post): ?string
    {
        $base = substr($this->callback,0,-strlen('&mirasai_google=1'));
        try {
            if (isset($query['mirasai_google'])) {
                $ok = $this->finish($query['state'] ?? '',$query['code'] ?? '');
                return $base.'&gsc_result='.($ok ? 'connected' : 'error');
            }
            if (($post['gsc_action'] ?? '')==='start') return $this->start($post['gsc_property'] ?? '');
            if (($post['gsc_action'] ?? '')==='disconnect') {
                $this->disconnect();
                return $base.'&gsc_result=disconnected';
            }
        } catch (\Throwable) {
            return $base.'&gsc_result=error';
        }
        return null;
    }

    public function render(string $csrf): void
    {
        $path = SearchConsole::privateFile();
        $config = $path ? json_decode(file_get_contents($path),true) : [];
        $escape = static fn($s)=>htmlspecialchars($s,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
        echo '<section style="margin:18px 0;padding:16px;border:1px solid #adb5bd;border-radius:6px"><strong>Google Search Console</strong>';
        if (($_GET['gsc_result'] ?? '')==='error') {
            echo '<p role="alert">No s’ha pogut completar la connexió. Revisa el permís de lectura, la propietat i la configuració OAuth.</p>';
        }
        if (($config['site'] ?? '')!==$this->site || !$this->properties()) {
            echo '<p>Sense connexió. L’auditoria SEO pública continua disponible.</p>';
        } elseif (isset($config['endpoint'])) {
            echo SearchConsole::configured($this->site) ? '<p>Connexió gestionada per Miras. Demana a Miras que la retiri si cal.</p>' : '<p>Configuració gestionada incompleta.</p>';
        } elseif (!empty($config['refresh_token'])) {
            echo '<p>Connexió pròpia · '.$escape($config['property']).'</p><form method="post">'.$csrf
                .'<button type="submit" name="gsc_action" value="disconnect">Desconnecta del web</button></form>'
                .'<p>Per revocar el permís a Google, retira també l’accés al teu compte de Google.</p>';
        } else {
            echo '<p>Google permet llegir totes les propietats del compte. Utilitza un compte amb accés només a aquest web.</p>'
                .'<form method="post">'.$csrf.'<label>Propietat <select name="gsc_property">';
            foreach ($this->properties() as $property) echo '<option>'.$escape($property).'</option>';
            echo '</select></label> <button type="submit" name="gsc_action" value="start">Connecta amb Google</button></form>'
                .'<p>URL de retorn per a Google Cloud · <code>'.$escape($this->callback).'</code></p>';
        }
        echo '</section>';
    }
}
