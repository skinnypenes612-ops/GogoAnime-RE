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
$sourceName = $provider === 'worker' ? 'gogoanime-worker-mirror' : 'gogoanime-janime';

// Recent can be empty on a mirror while its popular catalogue is still populated.
// Try the documented GoGoAnime popular route before treating the source as unavailable.
$routes = $provider === 'worker'
    ? ['recent/1', 'gogoPopular/1']
    : ['recent/1', 'gogoPopular/1'];
$routeChecks = [];
$recent = null;
$items = null;
$usedRoute = null;
foreach ($routes as $route) {
    $probe = source_probe_get($base, $route);
    $routeData = $probe['data'] ?? [];
    $candidateItems = null;
    if (is_array($routeData)) {
        if (isset($routeData['results']) && is_array($routeData['results'])) $candidateItems = $routeData['results'];
        elseif (isset($routeData['data']) && is_array($routeData['data'])) $candidateItems = $routeData['data'];
        elseif (isset($routeData['recent']) && is_array($routeData['recent'])) $candidateItems = $routeData['recent'];
        elseif (isset($routeData['episodes']) && is_array($routeData['episodes'])) $candidateItems = $routeData['episodes'];
        elseif (array_is_list($routeData)) $candidateItems = $routeData;
    }
    $routeChecks[] = [
        'route'=>$route,
        'http_status'=>$probe['status'] ?? 0,
        'ok'=>$probe['ok'] ?? false,
        'count'=>is_array($candidateItems) ? count($candidateItems) : null,
        'keys'=>is_array($routeData) ? array_keys($routeData) : []
    ];
    if (($probe['ok'] ?? false) && is_array($candidateItems) && count($candidateItems) > 0) {
        $recent = $probe;
        $items = $candidateItems;
        $usedRoute = $route;
        break;
    }
}
if (!is_array($items) || !$items) {
    $lastData = $probe['data'] ?? [];
    $preview = json_encode($lastData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    api_send(502, [
        'ok'=>false,
        'stage'=>'catalogue_empty',
        'source'=>$sourceName,
        'base'=>$base,
        'error'=>'no_items_from_recent_or_popular',
        'route_checks'=>$routeChecks,
        'last_response_preview'=>substr((string)$preview, 0, 1200)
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
