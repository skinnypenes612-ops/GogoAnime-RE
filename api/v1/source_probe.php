<?php
require_once __DIR__ . '/_bootstrap.php';

$base = rtrim(getenv('GOGO_SOURCE_API') ?: 'https://api3.janime.workers.dev', '/');

function source_probe_get($base, $path) {
    $url = $base . '/' . ltrim($path, '/');
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 15,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: GoingMerry-GogoProbe/1.0\r\n"
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m)) $status = (int)$m[1];
    }
    if ($body === false) return ['ok'=>false, 'status'=>$status, 'error'=>'upstream_unreachable', 'url'=>$url];
    $json = json_decode($body, true);
    if (!is_array($json)) return ['ok'=>false, 'status'=>$status, 'error'=>'invalid_json', 'url'=>$url];
    return ['ok'=>$status >= 200 && $status < 300, 'status'=>$status, 'data'=>$json, 'url'=>$url];
}

$recent = source_probe_get($base, 'recent/1');
if (!$recent['ok']) api_send(502, ['ok'=>false, 'stage'=>'recent', 'source'=>'gogoanime', 'base'=>$base, 'probe'=>$recent]);

$items = $recent['data']['results'] ?? null;
if (!is_array($items) || !$items) api_send(502, ['ok'=>false, 'stage'=>'recent_schema', 'source'=>'gogoanime', 'error'=>'expected_nonempty_results_array']);

$item = $items[0];
$animeId = trim((string)($item['id'] ?? ''));
if ($animeId === '' || strtolower($animeId) === 'category') {
    $candidate = (string)($item['link'] ?? $item['animeUrl'] ?? '');
    $path = (string)parse_url($candidate, PHP_URL_PATH);
    if (preg_match('~/category/([^/]+)~', $path, $match)) $animeId = $match[1];
}
if ($animeId === '') api_send(502, ['ok'=>false, 'stage'=>'recent_schema', 'source'=>'gogoanime', 'error'=>'first_recent_item_missing_id', 'fields'=>array_keys($item)]);

$animeResult = source_probe_get($base, 'anime/' . rawurlencode($animeId));
if (!$animeResult['ok']) api_send(502, ['ok'=>false, 'stage'=>'anime', 'source'=>'gogoanime', 'anime_id'=>$animeId, 'probe'=>$animeResult]);

$anime = $animeResult['data']['results'] ?? [];
$episodes = $anime['episodes'] ?? [];
if (!is_array($episodes) || !$episodes) api_send(502, ['ok'=>false, 'stage'=>'anime_schema', 'source'=>'gogoanime', 'anime_id'=>$animeId, 'fields'=>array_keys((array)$anime), 'error'=>'no_episode_list']);

$last = end($episodes);
$episodeId = '';
if (is_array($last)) $episodeId = trim((string)($last[1] ?? $last['id'] ?? $last['episodeId'] ?? ''));
if ($episodeId === '' && is_string($last)) $episodeId = trim($last);
if ($episodeId === '') api_send(502, ['ok'=>false, 'stage'=>'episode_schema', 'source'=>'gogoanime', 'error'=>'episode_id_not_found', 'episode_shape'=>is_array($last) ? array_keys($last) : gettype($last)]);

$episodeResult = source_probe_get($base, 'episode/' . rawurlencode($episodeId));
if (!$episodeResult['ok']) api_send(502, ['ok'=>false, 'stage'=>'episode', 'source'=>'gogoanime', 'episode_id'=>$episodeId, 'probe'=>$episodeResult]);

$episode = $episodeResult['data']['results'] ?? [];
$stream = $episode['stream'] ?? [];
$sources = is_array($stream) ? ($stream['sources'] ?? []) : [];
$servers = $episode['servers'] ?? [];
$serverCount = is_array($servers) ? count($servers) : 0;
$sourceCount = is_array($sources) ? count($sources) : 0;

api_send(200, [
    'ok'=>true,
    'source'=>'gogoanime',
    'base'=>$base,
    'recent'=>['status'=>$recent['status'], 'count'=>count($items), 'sample_fields'=>array_keys($item)],
    'anime'=>['status'=>$animeResult['status'], 'id'=>$animeId, 'title'=>$anime['name'] ?? $item['title'] ?? null, 'episode_count'=>count($episodes), 'sample_episode_shape'=>is_array($last) ? array_keys($last) : gettype($last)],
    'episode'=>['status'=>$episodeResult['status'], 'id'=>$episodeId, 'embed_server_count'=>$serverCount, 'stream_source_count'=>$sourceCount, 'server_names'=>is_array($servers) ? array_keys($servers) : [], 'stream_types'=>array_values(array_unique(array_map(function($s){return is_array($s) ? (string)($s['type'] ?? 'unknown') : gettype($s);}, is_array($sources) ? $sources : [])))]
]);
