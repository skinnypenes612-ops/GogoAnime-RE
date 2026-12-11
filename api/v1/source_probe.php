<?php
require_once __DIR__ . '/_bootstrap.php';

function source_probe_get($base, $path) {
    $url = $base . '/' . ltrim($path, '/');
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 18,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: GoingMerry-GogoProbe/1.1\r\n"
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

$provider = strtolower(trim((string)($_GET['provider'] ?? 'janime')));
if ($provider === 'rouge') {
    $base = 'https://api-anime-rouge.vercel.app';
    $recent = source_probe_get($base, 'gogoanime/recent-releases?page=1');
    if (!$recent['ok']) api_send(502, ['ok'=>false, 'stage'=>'recent', 'source'=>'gogoanime-rouge', 'probe'=>$recent]);

    $items = $recent['data'];
    if (isset($items['results']) && is_array($items['results'])) $items = $items['results'];
    if (!is_array($items) || !$items) api_send(502, ['ok'=>false, 'stage'=>'recent_schema', 'source'=>'gogoanime-rouge', 'error'=>'expected_nonempty_array']);

    $item = reset($items);
    $animeId = trim((string)($item['id'] ?? ''));
    if ($animeId === '') {
        $candidate = (string)($item['animeUrl'] ?? $item['episodeUrl'] ?? '');
        $animeId = basename((string)parse_url($candidate, PHP_URL_PATH));
    }
    if ($animeId === '') api_send(502, ['ok'=>false, 'stage'=>'recent_schema', 'source'=>'gogoanime-rouge', 'error'=>'first_recent_item_missing_anime_id', 'fields'=>array_keys($item)]);

    $animeResult = source_probe_get($base, 'gogoanime/anime/' . rawurlencode($animeId));
    if (!$animeResult['ok']) api_send(502, ['ok'=>false, 'stage'=>'anime', 'source'=>'gogoanime-rouge', 'anime_id'=>$animeId, 'probe'=>$animeResult]);

    $info = $animeResult['data']['info'] ?? [];
    api_send(200, [
        'ok'=>true,
        'source'=>'gogoanime-rouge',
        'base'=>$base,
        'recent'=>['status'=>$recent['status'], 'count'=>count($items), 'sample_fields'=>array_keys($item)],
        'anime'=>[
            'status'=>$animeResult['status'],
            'id'=>$animeId,
            'title'=>$info['name'] ?? $item['name'] ?? null,
            'poster'=>$info['img'] ?? $item['img'] ?? null,
            'episode_count'=>$info['episodes'] ?? null,
            'genres'=>$info['genre'] ?? [],
            'sample_fields'=>array_keys((array)$info)
        ],
        'episode_listing_supported'=>false,
        'stream_resolution_supported'=>false,
        'limitation'=>'The published GoGoAnime routes document an episode count but no GoGoAnime episode-list or server-resolution route. Recent-release entries expose an episodeId/episodeUrl, but this API documentation does not specify a stream resolver.'
    ]);
}

$base = $provider === 'worker' ? 'https://api.apurvsikka.workers.dev' : rtrim(getenv('GOGO_SOURCE_API') ?: 'https://api3.janime.workers.dev', '/');
$recent = source_probe_get($base, 'recent/1');
if (!$recent['ok']) api_send(502, ['ok'=>false, 'stage'=>'recent', 'source'=>$provider === 'worker' ? 'gogoanime-worker-mirror' : 'gogoanime-janime', 'base'=>$base, 'probe'=>$recent]);

$sourceName = $provider === 'worker' ? 'gogoanime-worker-mirror' : 'gogoanime-janime';
$recentData = $recent['data'];
$items = null;
if (is_array($recentData)) {
    if (isset($recentData['results']) && is_array($recentData['results'])) $items = $recentData['results'];
    elseif (isset($recentData['data']) && is_array($recentData['data'])) $items = $recentData['data'];
    elseif (isset($recentData['recent']) && is_array($recentData['recent'])) $items = $recentData['recent'];
    elseif (isset($recentData['episodes']) && is_array($recentData['episodes'])) $items = $recentData['episodes'];
    elseif (array_is_list($recentData)) $items = $recentData;
}
if (!is_array($items) || !$items) {
    $preview = json_encode($recentData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    api_send(502, [
        'ok'=>false,
        'stage'=>'recent_schema',
        'source'=>$sourceName,
        'base'=>$base,
        'http_status'=>$recent['status'],
        'error'=>'unrecognized_recent_response_shape',
        'top_level_type'=>gettype($recentData),
        'top_level_keys'=>is_array($recentData) ? array_keys($recentData) : [],
        'response_preview'=>substr((string)$preview, 0, 1800)
    ]);
}

$item = $items[0];
$animeId = trim((string)($item['id'] ?? ''));
if ($animeId === '' || strtolower($animeId) === 'category') {
    $candidate = (string)($item['link'] ?? $item['animeUrl'] ?? '');
    $path = (string)parse_url($candidate, PHP_URL_PATH);
    if (preg_match('~/category/([^/]+)~', $path, $match)) $animeId = $match[1];
}
if ($animeId === '') api_send(502, ['ok'=>false, 'stage'=>'recent_schema', 'source'=>$sourceName, 'error'=>'first_recent_item_missing_id', 'fields'=>array_keys($item)]);

$animeResult = source_probe_get($base, 'anime/' . rawurlencode($animeId));
if (!$animeResult['ok']) api_send(502, ['ok'=>false, 'stage'=>'anime', 'source'=>$sourceName, 'anime_id'=>$animeId, 'probe'=>$animeResult]);

$anime = $animeResult['data']['results'] ?? [];
$episodes = $anime['episodes'] ?? [];
if (!is_array($episodes) || !$episodes) api_send(502, ['ok'=>false, 'stage'=>'anime_schema', 'source'=>'gogoanime-janime', 'anime_id'=>$animeId, 'fields'=>array_keys((array)$anime), 'error'=>'no_episode_list']);

$last = end($episodes);
$episodeId = '';
if (is_array($last)) $episodeId = trim((string)($last[1] ?? $last['id'] ?? $last['episodeId'] ?? ''));
if ($episodeId === '' && is_string($last)) $episodeId = trim($last);
if ($episodeId === '') api_send(502, ['ok'=>false, 'stage'=>'episode_schema', 'source'=>$sourceName, 'error'=>'episode_id_not_found']);

$episodeResult = source_probe_get($base, 'episode/' . rawurlencode($episodeId));
if (!$episodeResult['ok']) api_send(502, ['ok'=>false, 'stage'=>'episode', 'source'=>'gogoanime-janime', 'episode_id'=>$episodeId, 'probe'=>$episodeResult]);

$episode = $episodeResult['data']['results'] ?? [];
$stream = $episode['stream'] ?? [];
$sources = is_array($stream) ? ($stream['sources'] ?? []) : [];
$servers = $episode['servers'] ?? [];
api_send(200, [
    'ok'=>true,
    'source'=>$sourceName,
    'base'=>$base,
    'recent'=>['status'=>$recent['status'], 'count'=>count($items), 'sample_fields'=>array_keys($item)],
    'anime'=>['status'=>$animeResult['status'], 'id'=>$animeId, 'title'=>$anime['name'] ?? $item['title'] ?? null, 'episode_count'=>count($episodes)],
    'episode'=>['status'=>$episodeResult['status'], 'id'=>$episodeId, 'embed_server_count'=>is_array($servers) ? count($servers) : 0, 'stream_source_count'=>is_array($sources) ? count($sources) : 0]
]);
