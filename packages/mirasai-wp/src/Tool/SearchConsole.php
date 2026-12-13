<?php
declare(strict_types=1);

namespace Mirasai\WordPress\Tool;

/** The property and transport belong to this installation, never to the MCP arguments. */
final class SearchConsole
{
    public function __construct(private string $property, private \Closure $send, private bool $managed = false) {}

    /** Per-site credentials live outside the web root and never enter tool schemas or results. */
    public static function privateFile(): ?string
    {
        $path = defined('MIRASAI_GSC_FILE') ? constant('MIRASAI_GSC_FILE') : getenv('MIRASAI_GSC_FILE');
        if (!is_string($path) || !str_starts_with($path,'/') || !is_readable($path) || !is_file($path)
            || (fileperms($path) & 0077) !== 0 || !function_exists('curl_init')) return null;
        $webRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        $real = realpath($path);
        if (!$real || ($webRoot && str_starts_with($real, rtrim($webRoot,'/').'/'))) return null;
        return $real;
    }

    public static function configured(string $site, ?\Closure $post = null): ?self
    {
        $path = self::privateFile();
        if (!$path) return null;
        $config = json_decode((string) file_get_contents($path),true);
        if (!is_array($config)) return null;
        return self::fromConfig($site,$config,$post);
    }

    public static function fromConfig(string $site, array $config, ?\Closure $post = null): ?self
    {
        if (($config['site'] ?? '') !== rtrim($site,'/').'/') return null;
        $post ??= \Closure::fromCallable([self::class,'post']);
        if (isset($config['endpoint'])) {
            if (!is_string($config['endpoint']) || !preg_match('~^https://[a-zA-Z0-9.-]+/[a-zA-Z0-9._/-]*$~D',$config['endpoint'])
                || !is_string($config['key'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$config['key'])) return null;
            return new self($config['site'],static function($name,$site,$url,$args) use ($config,$post) {
                unset($args['id']);
                return $post($config['endpoint'],json_encode(compact('site','name','url','args'),JSON_THROW_ON_ERROR),
                    ['Content-Type: application/json','Authorization: Bearer '.$config['key']]);
            },true);
        }
        foreach (['property','client_id','client_secret','refresh_token'] as $k) {
            if (!is_string($config[$k] ?? null) || $config[$k] === '') return null;
        }
        $token = null;
        return new self($config['property'], static function($url,$body) use ($config,&$token,$post) {
            if (!$token) {
                $auth = $post('https://oauth2.googleapis.com/token',http_build_query([
                    'grant_type'=>'refresh_token','client_id'=>$config['client_id'],
                    'client_secret'=>$config['client_secret'],'refresh_token'=>$config['refresh_token'],
                ]), ['Content-Type: application/x-www-form-urlencoded']);
                if (isset($auth['error'])) return $auth;
                if (($auth['scope'] ?? '') !== 'https://www.googleapis.com/auth/webmasters.readonly'
                    || empty($auth['access_token'])) {
                    return ['error'=>'Expected a read-only Search Console grant.', 'code'=>'invalid_scope'];
                }
                $token = $auth['access_token'];
            }
            return $post($url,json_encode($body,JSON_THROW_ON_ERROR),[
                'Content-Type: application/json','Authorization: Bearer '.$token,
            ]);
        });
    }

    public static function post(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch,[CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $data = is_string($raw) ? json_decode($raw,true) : null;
        if ($status !== 200 || !is_array($data) || isset($data['error'])) {
            if (($data['error']['details'][0]['reason'] ?? '') === 'SERVICE_DISABLED'
                || ($data['error']['errors'][0]['reason'] ?? '') === 'accessNotConfigured') {
                return ['error'=>'Enable Search Console API in the OAuth project.', 'code'=>'google_api_disabled'];
            }
            return ['error'=>'Google request failed.', 'code'=>'google_http_'.$status];
        }
        return $data;
    }

    public function report(string $name, string $site, ?string $url, array $args): array
    {
        $site = rtrim($site, '/') . '/';
        $host = parse_url($site, PHP_URL_HOST);
        if (!$host || $site !== "https://$host/" || !in_array($this->property, [$site, 'sc-domain:'.$host, 'sc-domain:'.preg_replace('/^www\./','',$host)],true)
            || ($url !== null && !str_starts_with($url,$site))) {
            return ['error'=>'Property does not match this site.', 'code'=>'property_mismatch'];
        }
        if ($this->managed) return ($this->send)($name,$site,$url,$args);
        if ($name === 'inspect') {
            $result = ($this->send)('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
                ['inspectionUrl'=>$url,'siteUrl'=>$this->property]);
            if (isset($result['error'])) return $result;
            $index = $result['inspectionResult']['indexStatusResult'] ?? null;
            if (!is_array($index)) return ['error'=>'No index data.', 'code'=>'missing_index_data'];
            return ['url'=>$url] + array_intersect_key($index,array_flip([
                'verdict','coverageState','robotsTxtState','indexingState','lastCrawlTime','pageFetchState',
                'googleCanonical','userCanonical','crawledAs',
            ]));
        }
        $zone = new \DateTimeZone('America/Los_Angeles');
        $today = new \DateTimeImmutable('today', $zone);
        $date = $args['end_date'] ?? $today->modify('-3 days')->format('Y-m-d');
        $days = $args['days'] ?? 28;
        $limit = $args['limit'] ?? 25;
        $end = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) ? \DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone) : false;
        if (!$end || $end->format('Y-m-d') !== $date || $end >= $today
            || !is_int($days) || $days < 1 || $days > 90 || !is_int($limit) || $limit < 1 || $limit > 100) {
            return ['error'=>'Use a past Pacific date, 1–90 days and 1–100 rows.', 'code'=>'invalid_period'];
        }
        $dimension = $name === 'queries' ? 'query' : 'page';
        $start = $end->modify('-'.($days-1).' days');
        if ($name === 'queries' && ($args['overlap'] ?? false)) {
            if ($url !== null) return ['error'=>'Overlap requires site access.', 'code'=>'site_only'];
            $report = $this->query($site,null,'overlap',$start,$end,500);
            if (isset($report['error'])) return $report;
            $groups = [];
            foreach ($report['rows'] as $row) {
                $groups[$row['query']][$row['page']] = $row;
            }
            $report['rows'] = [];
            foreach ($groups as $query=>$pages) {
                if (count($pages) < 2) continue;
                $report['rows'][] = ['query'=>(string)$query,'pages'=>array_values($pages)];
                if (count($report['rows']) >= $limit) break;
            }
            return $report + ['sample_limit'=>500];
        }
        if (!in_array($name,['compare','opportunities'],true)) {
            return $this->query($site,$url,$dimension,$start,$end,$limit);
        }
        // A missing row in a top-N sample is not evidence of zero traffic.
        $now = $this->query($site,$url,'page',$start,$end,500);
        if (isset($now['error'])) return $now;
        $before = $this->query($site,$url,'page',$start->modify("-$days days"),$start->modify('-1 day'),500);
        if (isset($before['error'])) return $before;
        $current = array_column($now['rows'],null,'page');
        $previous = array_column($before['rows'],null,'page');
        $rows = [];
        foreach ($current + $previous as $key=>$row) {
            $a = $current[$key] ?? null;
            $b = $previous[$key] ?? null;
            $delta = $a && $b ? $a['clicks'] - $b['clicks'] : null;
            $signals = [];
            if ($delta !== null && $delta < 0) $signals[] = 'lost_clicks';
            if ($a && $a['impressions'] >= 100 && $a['position'] <= 10 && $a['ctr'] < .02) $signals[] = 'low_ctr';
            if ($a && $a['impressions'] >= 50 && $a['position'] > 10 && $a['position'] <= 20) $signals[] = 'near_first_page';
            if ($name === 'opportunities' && !$signals) continue;
            $rows[] = ['page'=>$key,'current'=>$a,'previous'=>$b,'delta_clicks'=>$delta,'signals'=>$signals];
        }
        usort($rows,static fn($a,$b)=>[min(0,$a['delta_clicks'] ?? 0),-($a['current']['impressions'] ?? 0)]
            <=>[min(0,$b['delta_clicks'] ?? 0),-($b['current']['impressions'] ?? 0)]);
        $now['rows'] = array_slice($rows,0,$limit);
        return $now + ['previous_start_date'=>$before['start_date'],'previous_end_date'=>$before['end_date'],'sample_limit'=>500];
    }

    private function query(string $site, ?string $url, string $dimension, \DateTimeImmutable $start, \DateTimeImmutable $end, int $limit): array
    {
        $filter = ['dimension'=>'page', 'operator'=>$url ? 'equals' : 'includingRegex',
            'expression'=>$url ?? '^'.preg_quote($site)];
        $body = ['startDate'=>$start->format('Y-m-d'), 'endDate'=>$end->format('Y-m-d'),
            'type'=>'web', 'dataState'=>'final', 'dimensions'=>$dimension === 'overlap' ? ['query','page'] : [$dimension], 'rowLimit'=>$limit,
            'dimensionFilterGroups'=>[['filters'=>[$filter]]]];
        $data = ($this->send)('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($this->property).'/searchAnalytics/query',$body);
        if (isset($data['error'])) return $data;
        $rows = [];
        foreach ($data['rows'] ?? [] as $row) {
            $key = $row['keys'][0] ?? null;
            if (!is_string($key) || ($dimension === 'page' && (!str_starts_with($key,$site) || ($url && $url !== $key)))) continue;
            $keys = [$dimension=>$key];
            if ($dimension === 'overlap') {
                $page = $row['keys'][1] ?? null;
                if (!is_string($page) || !str_starts_with($page,$site)) continue;
                $keys = ['query'=>$key, 'page'=>$page];
            }
            $rows[] = $keys + ['clicks'=>(int)$row['clicks'],'impressions'=>(int)$row['impressions'],
                'ctr'=>(float)$row['ctr'],'position'=>(float)$row['position']];
        }
        return ['start_date'=>$body['startDate'],'end_date'=>$body['endDate'],'rows'=>$rows,'top_rows_only'=>true];
    }
}
