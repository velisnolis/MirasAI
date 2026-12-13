<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Mcp;

/** One issuer per site. Public clients use PKCE and a fixed callback owned by their provider. */
final class OAuth
{
    private const CALLBACKS = [
        'Claude'=>'https://claude.ai/api/mcp/auth_callback',
        'ChatGPT'=>'https://chatgpt.com/connector_platform_oauth_redirect',
    ];
    private const SCOPES = ['mirasai', 'offline_access'];
    private string $issuer;
    private string $resource;

    public function __construct(private string $site, private string $secret)
    {
        $this->issuer = $site.'/mirasai/oauth';
        $this->resource = $site.'/mirasai/mcp';
    }

    public function metadata(string $path): ?array
    {
        return match ($path) {
            '/.well-known/oauth-protected-resource/mirasai/mcp' => [
                'resource'=>$this->resource, 'authorization_servers'=>[$this->issuer],
                'scopes_supported'=>self::SCOPES, 'bearer_methods_supported'=>['header'],
            ],
            '/.well-known/oauth-authorization-server/mirasai/oauth' => [
                'issuer'=>$this->issuer, 'authorization_endpoint'=>$this->issuer.'/authorize',
                'registration_endpoint'=>$this->issuer.'/register', 'token_endpoint'=>$this->issuer.'/token',
                'revocation_endpoint'=>$this->issuer.'/revoke', 'response_types_supported'=>['code'],
                'token_endpoint_auth_methods_supported'=>['none'], 'code_challenge_methods_supported'=>['S256'],
                'authorization_response_iss_parameter_supported'=>true,
                'grant_types_supported'=>['authorization_code','refresh_token'], 'scopes_supported'=>self::SCOPES,
            ],
            default => null,
        };
    }

    public function register(array $input): array
    {
        $uris = $input['redirect_uris'] ?? [];
        $app = array_search($uris[0] ?? null, self::CALLBACKS, true);
        if (!$app || $uris !== [self::CALLBACKS[$app]]) return ['error'=>'invalid_redirect_uri'];
        $grants = $input['grant_types'] ?? ['authorization_code'];
        if (!is_array($grants) || !in_array('authorization_code',$grants,true)
            || array_filter($grants,static fn($g)=>!in_array($g,['authorization_code','refresh_token'],true))
            || ($input['token_endpoint_auth_method'] ?? 'none') !== 'none'
            || ($input['response_types'] ?? ['code']) !== ['code']) {
            return ['error'=>'invalid_client_metadata'];
        }
        // Stateless registration keeps anonymous requests out of the CMS database.
        $id = $app.'.'.bin2hex(random_bytes(16));
        return ['client_id'=>$id.'.'.$this->signature($id), 'client_name'=>$app, 'redirect_uris'=>$uris,
            'token_endpoint_auth_method'=>'none','grant_types'=>['authorization_code','refresh_token'],
            'response_types'=>['code']];
    }

    private function signature(string $id): string
    {
        return hash_hmac('sha256', $this->issuer.'|'.$id, $this->secret);
    }

    public function assistant(array $q): ?string
    {
        foreach ($q as $value) if (!is_string($value)) return null;
        $parts = explode('.', $q['client_id'] ?? '');
        $app = $parts[0];
        if (count($parts) !== 3 || !isset(self::CALLBACKS[$app])
            || !hash_equals($this->signature($app.'.'.$parts[1]), $parts[2])
            || ($q['redirect_uri'] ?? '') !== self::CALLBACKS[$app]
            || ($q['response_type'] ?? '') !== 'code' || ($q['resource'] ?? '') !== $this->resource
            || ($q['code_challenge_method'] ?? '') !== 'S256'
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $q['code_challenge'] ?? '')
            || !in_array('mirasai',explode(' ', $q['scope'] ?? 'mirasai'),true)
            || array_diff(explode(' ', $q['scope'] ?? 'mirasai'), self::SCOPES)
            || strlen($q['state'] ?? '') > 2048) return null;
        return $app;
    }

    private static function token(int $id): string
    {
        return 'mo1.'.$id.'.'.bin2hex(random_bytes(32));
    }

    public static function owner(string $token): int
    {
        return preg_match('/^mo1\.([1-9][0-9]{0,15})\.[a-f0-9]{64}$/D', $token, $m) ? (int)$m[1] : 0;
    }

    public function authorize(array $q, ClientAccess $grant, array &$state, int $now): string
    {
        $app = $this->assistant($q);
        if (!$app) throw new \InvalidArgumentException('Invalid authorization');
        $code = self::token($grant->userId);
        $state[$app]['pending'] = [
            'digest'=>hash('sha256',$code), 'until'=>$now+90, 'challenge'=>$q['code_challenge'],
            'revision'=>$grant->policy['revision'], 'client'=>$q['client_id'],
            'resource'=>$this->resource, 'scope'=>$q['scope'] ?? 'mirasai',
        ];
        return $code;
    }

    public function exchange(array $q, ClientAccess $grant, array &$state, int $now): array
    {
        $error = ['error'=>'invalid_grant'];
        foreach ($q as $value) if (!is_string($value)) return $error;
        $app = explode('.', $q['client_id'] ?? '')[0];
        if (($q['grant_type'] ?? '') === 'refresh_token') {
            $s = $state[$app]['session'] ?? [];
            $token = $q['refresh_token'] ?? '';
            if (!isset($s['refresh']) || $s['client'] !== $q['client_id'] || $s['until'] <= $now
                || $s['resource'] !== $this->resource || ($q['resource'] ?? '') !== $this->resource
                || $s['revision'] !== $grant->policy['revision'] || ($q['scope'] ?? $s['scope']) !== $s['scope']
                || self::owner($token) !== $grant->userId) return $error;
            if (!hash_equals($s['refresh'],hash('sha256',$token))) {
                // Only an authentic old refresh token can revoke this family.
                if (hash_equals(substr($this->signature($s['family'].substr($token,0,-32)),0,32),substr($token,-32))) {
                    unset($state[$app]['session']);
                }
                return $error;
            }
            return $this->issue($grant->userId,$state[$app]['session'],$now);
        }
        $pending = $state[$app]['pending'] ?? [];
        if (($q['grant_type'] ?? '') !== 'authorization_code' || !$pending
            || ($q['resource'] ?? '') !== $this->resource || $pending['resource'] !== $this->resource
            || $pending['client'] !== $q['client_id'] || $pending['revision'] !== $grant->policy['revision']
            || $pending['until'] <= $now || ($q['redirect_uri'] ?? '') !== self::CALLBACKS[$app]
            || !hash_equals($pending['digest'],hash('sha256',$q['code'] ?? ''))
            || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D',$q['code_verifier'] ?? '')
            || !hash_equals($pending['challenge'],rtrim(strtr(base64_encode(hash('sha256',$q['code_verifier'],true)),'+/','-_'),'='))) {
            return $error;
        }
        $session = ['client'=>$pending['client'], 'revision'=>$pending['revision'], 'resource'=>$this->resource,
            'scope'=>$pending['scope'], 'until'=>$now+2592000];
        $state[$app] = ['session'=>$session];
        return $this->issue($grant->userId, $state[$app]['session'], $now);
    }

    private function issue(int $id, array &$session, int $now): array
    {
        $ttl = min(900, $session['until']-$now);
        $result = ['token_type'=>'Bearer','access_token'=>self::token($id),'expires_in'=>$ttl,'scope'=>$session['scope']];
        $session['access'] = hash('sha256',$result['access_token']);
        $session['expires'] = $now+$ttl;
        if (in_array('offline_access',explode(' ',$session['scope']),true)) {
            $session['family'] ??= bin2hex(random_bytes(16));
            $prefix = substr(self::token($id),0,-32);
            $result['refresh_token'] = $prefix.substr($this->signature($session['family'].$prefix),0,32);
            $session['refresh'] = hash('sha256',$result['refresh_token']);
        }
        return $result;
    }

    public function accepts(string $token, ClientAccess $grant, array $state, int $now): bool
    {
        foreach ($state as $record) {
            $s = $record['session'] ?? null;
            if ($s && $s['resource'] === $this->resource && $s['expires'] > $now
                && $s['revision'] === $grant->policy['revision'] && self::owner($token) === $grant->userId
                && hash_equals($s['access'],hash('sha256',$token))) return true;
        }
        return false;
    }

    public function revoke(string $token, string $client, array &$state): void
    {
        foreach ($state as $app=>$record) {
            $s = $record['session'] ?? null;
            if ($s && $s['client'] === $client && in_array(hash('sha256',$token),[$s['access'],$s['refresh'] ?? null],true)) {
                unset($state[$app]['session']);
            }
        }
    }
}
