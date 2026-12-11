<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: public, max-age=60, stale-while-revalidate=300');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

function api_send($status, $payload) {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * AnimeParadise source bridge.
 * Actions:
 *   catalog:  ?action=catalog&page=1&q=&sort=POPULARITY
 *   recent:   ?action=recent&page=1
 *   anime:    ?action=anime&slug=sousou-no-frieren
 *   episodes: ?action=episodes&anime_id=<internal-id>
 *   episode:  ?action=episode&anime_id=<internal-id>&uid=<episode-uid>
 */
const AP_API = 'https://api.animeparadise.moe';
const AP_STREAM = 'https://stream.animeparadise.moe';
const AP_REFERER = 'https://animeparadise.moe/';

function ap_get_json($path) {
    $url = AP_API . '/' . ltrim($path, '/');
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 22,
            'ignore_errors' => true,
            'header' => "Accept: application/json, text/plain, */*\r\nUser-Agent: Mozilla/5.0 GoingMerry/1.0\r\nOrigin: https://animeparadise.moe\r\nReferer: " . AP_REFERER . "\r\n"
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m)) $status = (int)$m[1];
    }
    if ($body === false) return ['ok'=>false, 'status'=>$status, 'error'=>'upstream_unreachable'];
    $json = json_decode($body, true);
    if (!is_array($json)) return ['ok'=>false, 'status'=>$status, 'error'=>'invalid_json'];
    if ($status < 200 || $status >= 300 || (($json['success'] ?? true) === false)) {
        return ['ok'=>false, 'status'=>$status, 'error'=>$json['error'] ?? 'upstream_error', 'payload'=>$json];
    }
    return ['ok'=>true, 'status'=>$status, 'data'=>$json['data'] ?? [], 'pagination'=>$json['pagination'] ?? null];
}

function ap_anime_card($item) {
    // AnimeParadise's posterImage field points to AniList CDN; Going Merry must not use AniList.\n    // Prefer the provider's Kitsu cover artwork, then its own image field.\n    $poster = $item['coverImage']['large'] ?? $item['coverImage']['original'] ?? $item['image'] ?? null;
    $title = $item['alternativeTitle']['english'] ?? $item['title'] ?? '';
    return [
        'provider'=>'animeparadise',
        'id'=>(string)($item['_id'] ?? ''),
        'slug'=>(string)($item['link'] ?? ''),
        'title'=>$title,
        'original_title'=>$item['title'] ?? $title,
        'synopsis'=>$item['synopsys'] ?? $item['synopsis'] ?? '',
        'poster'=>$poster,
        'cover'=>$item['coverImage']['large'] ?? $item['coverImage']['original'] ?? null,
        'type'=>$item['type'] ?? 'TV',
        'status'=>$item['status'] ?? null,
        'year'=>$item['year'] ?? null,
        'season'=>$item['animeSeason'] ?? null,
        'genres'=>$item['genres'] ?? [],
        'episode_count'=>(int)($item['episodeCount'] ?? count($item['episodes'] ?? [])),
        'rating'=>$item['rate'] ?? null,
        'available_languages'=>['sub']
    ];
}

function ap_episode_card($item) {
    return [
        'uid'=>(string)($item['uid'] ?? ''),
        'number'=>(float)($item['number'] ?? 0),
        'title'=>$item['title'] ?? null,
        'image'=>$item['image'] ?? null,
        'air_date'=>$item['airDate'] ?? null,
        'has_stream'=>!empty($item['uid'])
    ];
}

$action = strtolower(trim((string)($_GET['action'] ?? 'catalog')));
$page = max(1, (int)($_GET['page'] ?? 1));

if ($action === 'catalog') {
    $query = trim((string)($_GET['q'] ?? ''));
    $sort = strtoupper(trim((string)($_GET['sort'] ?? 'POPULARITY')));
    if (!in_array($sort, ['POPULARITY','RELEASE_DATE','POST_DATE'], true)) $sort = 'POPULARITY';
    $path = 'search?sort=' . rawurlencode($sort) . '&page=' . $page . '&v=1';
    if ($query !== '') $path .= '&q=' . rawurlencode($query);
    $result = ap_get_json($path);
    if (!$result['ok']) api_send(502, ['ok'=>false,'source'=>'animeparadise','stage'=>'catalog','error'=>$result['error'],'upstream_status'=>$result['status']]);
    $items = array_map('ap_anime_card', is_array($result['data']) ? $result['data'] : []);
    api_send(200, ['ok'=>true,'source'=>'animeparadise','page'=>$page,'query'=>$query,'sort'=>$sort,'pagination'=>$result['pagination'],'data'=>$items]);
}

if ($action === 'recent') {
    $result = ap_get_json('ep/recently-added?limit=25&page=' . $page . '&v=1');
    if (!$result['ok']) api_send(502, ['ok'=>false,'source'=>'animeparadise','stage'=>'recent','error'=>$result['error'],'upstream_status'=>$result['status']]);
    $seen = [];
    $items = [];
    foreach ((array)$result['data'] as $entry) {
        $origin = $entry['origin'] ?? [];
        $slug = (string)($origin['link'] ?? '');
        if ($slug === '' || isset($seen[$slug])) continue;
        $seen[$slug] = true;
        $card = ap_anime_card($origin);
        $card['latest_episode'] = $entry['number'] ?? null;
        $card['latest_episode_uid'] = $entry['uid'] ?? null;
        $card['latest_episode_image'] = $entry['image'] ?? null;
        $items[] = $card;
    }
    api_send(200, ['ok'=>true,'source'=>'animeparadise','page'=>$page,'pagination'=>$result['pagination'],'data'=>$items]);
}

if ($action === 'anime') {
    $slug = trim((string)($_GET['slug'] ?? ''));
    if ($slug === '') api_send(400, ['ok'=>false,'error'=>'missing_slug']);
    $result = ap_get_json('anime/' . rawurlencode($slug));
    if (!$result['ok'] || !is_array($result['data'])) api_send(502, ['ok'=>false,'source'=>'animeparadise','stage'=>'anime','error'=>$result['error'] ?? 'anime_not_found','upstream_status'=>$result['status']]);
    $anime = ap_anime_card($result['data']);
    api_send(200, ['ok'=>true,'source'=>'animeparadise','anime'=>$anime]);
}

if ($action === 'episodes') {
    $animeId = trim((string)($_GET['anime_id'] ?? ''));
    if ($animeId === '') api_send(400, ['ok'=>false,'error'=>'missing_anime_id']);
    $result = ap_get_json('anime/' . rawurlencode($animeId) . '/episode');
    if (!$result['ok']) api_send(502, ['ok'=>false,'source'=>'animeparadise','stage'=>'episodes','error'=>$result['error'],'upstream_status'=>$result['status']]);
    $items = array_map('ap_episode_card', is_array($result['data']) ? $result['data'] : []);
    api_send(200, ['ok'=>true,'source'=>'animeparadise','anime_id'=>$animeId,'count'=>count($items),'data'=>$items]);
}

if ($action === 'episode') {
    $animeId = trim((string)($_GET['anime_id'] ?? ''));
    $uid = trim((string)($_GET['uid'] ?? ''));
    if ($animeId === '' || $uid === '') api_send(400, ['ok'=>false,'error'=>'missing_anime_id_or_uid']);
    $result = ap_get_json('ep/' . rawurlencode($uid) . '?origin=' . rawurlencode($animeId));
    if (!$result['ok']) api_send(502, ['ok'=>false,'source'=>'animeparadise','stage'=>'episode','error'=>$result['error'],'upstream_status'=>$result['status']]);
    $episode = $result['data']['episode'] ?? [];
    $streamLink = (string)($episode['streamLink'] ?? '');
    if ($streamLink === '') api_send(502, ['ok'=>false,'source'=>'animeparadise','stage'=>'stream','error'=>'stream_link_missing']);
    $hlsUrl = AP_STREAM . '/m3u8?url=' . rawurlencode($streamLink);
    $subtitles = [];
    foreach ((array)($episode['subData'] ?? []) as $track) {
        $src = (string)($track['src'] ?? '');
        if ($src === '') continue;
        $type = strtolower((string)($track['type'] ?? ''));
        $url = preg_match('/^https?:\/\//i', $src) ? $src : AP_API . '/stream/file/' . rawurlencode($src);
        $subtitles[] = ['label'=>$track['label'] ?? 'Subtitle','type'=>$type,'url'=>$url];
    }
    $playlistCtx = stream_context_create(['http'=>[
        'timeout'=>18,'ignore_errors'=>true,
        'header'=>"Accept: application/vnd.apple.mpegurl,application/x-mpegURL,*/*\r\nUser-Agent: Mozilla/5.0 GoingMerry/1.0\r\nReferer: " . AP_REFERER . "\r\n"
    ],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $playlist = @file_get_contents($hlsUrl, false, $playlistCtx);
    $playlistStatus = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m)) $playlistStatus = (int)$m[1];
    }
    $isHls = is_string($playlist) && strpos(ltrim($playlist), '#EXTM3U') === 0;
    $qualities = [];
    $variants = [];
    if ($isHls) {
        $lines = preg_split('/\r\n|\r|\n/', $playlist);
        for ($i = 0; $i < count($lines); $i++) {
            $line = trim($lines[$i]);
            if (strpos($line, '#EXT-X-STREAM-INF:') !== 0) continue;
            $height = 0;
            $bandwidth = 0;
            if (preg_match('/RESOLUTION=\d+x(\d+)/i', $line, $hm)) $height = (int)$hm[1];
            if (preg_match('/BANDWIDTH=(\d+)/i', $line, $bm)) $bandwidth = (int)$bm[1];
            $next = '';
            for ($j = $i + 1; $j < count($lines); $j++) {
                $candidate = trim($lines[$j]);
                if ($candidate !== '' && substr($candidate, 0, 1) !== '#') {
                    $next = $candidate;
                    $i = $j;
                    break;
                }
            }
            if ($next === '') continue;
            if (preg_match('/^https?:\/\//i', $next)) $variantUrl = $next;
            elseif (strpos($next, '//') === 0) $variantUrl = 'https:' . $next;
            elseif (substr($next, 0, 1) === '/') $variantUrl = AP_STREAM . $next;
            else $variantUrl = AP_STREAM . '/' . $next;
            if ($height > 0) $qualities[] = $height;
            $variants[] = [
                'url' => $variantUrl,
                'height' => $height,
                'bandwidth' => $bandwidth,
                'label' => $height > 0 ? $height . 'p' : 'Variant'
            ];
        }
        $qualities = array_values(array_unique($qualities));
        rsort($qualities);
        usort($variants, function ($a, $b) {
            if ($a['height'] !== $b['height']) return $b['height'] - $a['height'];
            return $b['bandwidth'] - $a['bandwidth'];
        });
    }
    api_send($isHls ? 200 : 502, [
        'ok'=>$isHls,'source'=>'animeparadise','episode'=>[
            'uid'=>$uid,'anime_id'=>$animeId,'title'=>$episode['title'] ?? null,
            'number'=>$episode['number'] ?? null,'skip_data'=>$episode['skipData'] ?? null
        ],
        'stream'=>['type'=>'hls','url'=>$hlsUrl,'quality'=>'auto','available_heights'=>$qualities,'variants'=>$variants,'http_status'=>$playlistStatus],
        'subtitles'=>$subtitles,'subtitle_count'=>count($subtitles),
        'error'=>$isHls ? null : 'hls_manifest_unavailable'
    ]);
}

api_send(400, ['ok'=>false,'source'=>'animeparadise','error'=>'unknown_action','supported_actions'=>['catalog','recent','anime','episodes','episode']]);
