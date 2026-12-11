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
if ($provider === 'anineko') {
    $base = 'https://anineko.to';
    $searchUrl = $base . '/browser?keyword=Frieren';
    $ctx = stream_context_create([
        'http'=>[
            'timeout'=>25,
            'ignore_errors'=>true,
            'header'=>"Accept: text/html,application/xhtml+xml\\r\\nUser-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36\\r\\n"
        ],
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]
    ]);
    $html = @file_get_contents($searchUrl, false, $ctx);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\\/\\S+\\s+(\\d{3})/', $header, $m)) $status = (int)$m[1];
    }
    if ($html === false) api_send(502, ['ok'=>false,'stage'=>'search','source'=>'gogoanime-anineko','http_status'=>$status,'error'=>'search_page_unreachable','url'=>$searchUrl]);

    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML($html);
    $xp = new DOMXPath($doc);
    $cards = $xp->query("//article[contains(concat(' ', normalize-space(@class), ' '), ' nv-anime-card ')]");
    $results = [];
    foreach ($cards as $card) {
        $anchors = $xp->query(".//h3[contains(concat(' ', normalize-space(@class), ' '), ' nv-anime-title ')]//a | .//a[contains(concat(' ', normalize-space(@class), ' '), ' nv-anime-thumb ')]", $card);
        if (!$anchors || $anchors->length === 0) continue;
        $a = $anchors->item(0);
        $href = trim($a->getAttribute('href'));
        if ($href === '') continue;
        $imgNodes = $xp->query(".//img", $card);
        $img = $imgNodes && $imgNodes->length ? $imgNodes->item(0)->getAttribute('src') : '';
        $results[] = [
            'id'=>$href,
            'title'=>trim($a->getAttribute('title') ?: $a->textContent),
            'poster'=>$img
        ];
    }
    if (!$results) api_send(200, [
        'ok'=>false,'stage'=>'search_schema','source'=>'gogoanime-anineko',
        'base'=>$base,'http_status'=>$status,'error'=>'no_search_cards_found',
        'html_bytes'=>strlen($html),'html_title'=>preg_match('/<title[^>]*>(.*?)<\\/title>/is',$html,$tm) ? trim(strip_tags($tm[1])) : null,
        'html_preview'=>substr(preg_replace('/\\s+/', ' ', strip_tags($html)),0,500)
    ]);

    $selected = $results[0];
    $watchPath = $selected['id'];
    if (strpos($watchPath, '/watch/') !== 0) $watchPath = '/watch/' . ltrim($watchPath, '/');
    $watchUrl = $base . $watchPath;
    $watchHtml = @file_get_contents($watchUrl, false, $ctx);
    if ($watchHtml === false) api_send(502,['ok'=>false,'stage'=>'episodes','source'=>'gogoanime-anineko','search_count'=>count($results),'selected'=>$selected,'error'=>'watch_page_unreachable']);

    $watchDoc = new DOMDocument();
    $watchDoc->loadHTML($watchHtml);
    $wx = new DOMXPath($watchDoc);
    $episodeNodes = $wx->query("//article[contains(concat(' ', normalize-space(@class), ' '), ' nv-info-episode-item ')]//a[contains(concat(' ', normalize-space(@class), ' '), ' nv-info-episode-main ')]");
    $episodes = [];
    foreach ($episodeNodes as $a) {
        $href = trim($a->getAttribute('href'));
        if ($href === '') continue;
        $strong = $wx->query(".//strong", $a);
        $span = $wx->query(".//span", $a);
        $numText = $strong && $strong->length ? trim($strong->item(0)->textContent) : '';
        $titleText = $span && $span->length ? trim($span->item(0)->textContent) : '';
        preg_match('/ep-(\\d+(?:\\.\\d+)?)/', $href, $em);
        $episodes[] = ['id'=>$href,'number'=>isset($em[1])?(float)$em[1]:null,'label'=>trim($numText . ' ' . $titleText)];
    }
    if (!$episodes) api_send(200,['ok'=>false,'stage'=>'episode_schema','source'=>'gogoanime-anineko','search_count'=>count($results),'selected'=>$selected,'error'=>'no_episode_links_found','watch_html_bytes'=>strlen($watchHtml)]);

    $firstEpisode = $episodes[0];
    $episodeUrl = $base . (strpos($firstEpisode['id'],'/')===0?'':'/') . $firstEpisode['id'];
    $episodeHtml = @file_get_contents($episodeUrl, false, $ctx);
    if ($episodeHtml === false) api_send(502,['ok'=>false,'stage'=>'servers','source'=>'gogoanime-anineko','selected'=>$selected,'episode_count'=>count($episodes),'first_episode'=>$firstEpisode,'error'=>'episode_page_unreachable']);

    $episodeDoc = new DOMDocument();
    $episodeDoc->loadHTML($episodeHtml);
    $ex = new DOMXPath($episodeDoc);
    $buttons = $ex->query("//button[contains(concat(' ', normalize-space(@class), ' '), ' nv-server-btn ')]");
    $servers = [];
    foreach ($buttons as $button) {
        $video = trim($button->getAttribute('data-video'));
        if ($video === '') continue;
        if (strpos($video,'//')===0) $video='https:'.$video;
        elseif (strpos($video,'/')===0) $video=$base.$video;
        $servers[] = ['label'=>trim(preg_replace('/\\s+/',' ',$button->textContent)),'url'=>$video];
    }
    api_send(200,[
        'ok'=>count($servers)>0,'source'=>'gogoanime-anineko','base'=>$base,
        'search'=>['http_status'=>$status,'count'=>count($results),'sample'=>$selected],
        'episodes'=>['count'=>count($episodes),'first'=>$firstEpisode],
        'servers'=>['count'=>count($servers),'items'=>array_slice($servers,0,8)],
        'next_stage'=>count($servers)>0?'embed_extraction':'server_buttons_not_found'
    ]);
}


if ($provider === 'animeparadise') {
    $base = 'https://api.animeparadise.moe';
    $routes = [
        'search?q=Frieren&sort=POPULARITY&page=1&v=1',
        'search?q=One%20Piece&sort=POPULARITY&page=1&v=1',
        'search?sort=POPULARITY&page=1&v=1',
        'ep/recently-added?limit=25&page=1&v=1'
    ];
    $checks = [];
    $chosen = null;
    $chosenRoute = null;
    foreach ($routes as $route) {
        $probe = source_probe_get($base, $route);
        $payload = $probe['data'] ?? [];
        $items = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $checks[] = [
            'route'=>$route,'http_status'=>$probe['status'] ?? 0,
            'success'=>$payload['success'] ?? null,'count'=>count($items),
            'pagination'=>$payload['pagination'] ?? null,
            'sample_fields'=>isset($items[0]) && is_array($items[0]) ? array_keys($items[0]) : [],
            'sample'=>isset($items[0]) ? array_slice($items[0],0,1) : []
        ];
        if (!$chosen && ($probe['ok'] ?? false) && $items) {
            $chosen = $items[0];
            $chosenRoute = $route;
        }
    }
    if (!$chosen) api_send(502,[
        'ok'=>false,'stage'=>'catalogue','source'=>'animeparadise',
        'error'=>'all_search_and_catalogue_routes_empty','route_checks'=>$checks
    ]);
    $slug = trim((string)($chosen['link'] ?? ''));
    $animeId = trim((string)($chosen['_id'] ?? ''));
    if ($animeId === '' && $slug !== '') {
        $detail = source_probe_get($base,'anime/'.rawurlencode($slug));
        $detailData = $detail['data']['data'] ?? [];
        $animeId = trim((string)($detailData['_id'] ?? ''));
    }
    if ($animeId === '') api_send(502,[
        'ok'=>false,'stage'=>'anime_identity','source'=>'animeparadise',
        'chosen_route'=>$chosenRoute,'chosen_fields'=>array_keys($chosen),
        'error'=>'could_not_resolve_anime_internal_id','route_checks'=>$checks
    ]);
    $episodesResult = source_probe_get($base,'anime/'.rawurlencode($animeId).'/episode');
    $episodeData = $episodesResult['data'] ?? [];
    $episodes = is_array($episodeData['data'] ?? null) ? $episodeData['data'] : [];
    if (!$episodesResult['ok'] || !$episodes) api_send(502,[
        'ok'=>false,'stage'=>'episodes','source'=>'animeparadise','anime_id'=>$animeId,
        'http_status'=>$episodesResult['status'] ?? 0,'response_keys'=>array_keys($episodeData),
        'error'=>'episode_list_failed_or_empty','route_checks'=>$checks
    ]);
    $ep = $episodes[0];
    $uid = trim((string)($ep['uid'] ?? ''));
    if ($uid === '') api_send(502,['ok'=>false,'stage'=>'episode_schema','source'=>'animeparadise','episode_fields'=>array_keys($ep),'error'=>'episode_uid_missing']);
    $video = source_probe_get($base,'ep/'.rawurlencode($uid).'?origin='.rawurlencode($animeId));
    $videoData = $video['data'] ?? [];
    $episodeInfo = $videoData['data']['episode'] ?? [];
    $streamLink = trim((string)($episodeInfo['streamLink'] ?? ''));
    if (!$video['ok'] || $streamLink === '') api_send(502,[
        'ok'=>false,'stage'=>'stream_resolution','source'=>'animeparadise','http_status'=>$video['status'] ?? 0,
        'anime_id'=>$animeId,'episode_uid'=>$uid,'response_keys'=>array_keys($videoData),
        'episode_keys'=>is_array($episodeInfo)?array_keys($episodeInfo):[],'error'=>'stream_link_missing',
        'route_checks'=>$checks
    ]);
    $playlistUrl = 'https://stream.animeparadise.moe/m3u8?url='.rawurlencode($streamLink);
    $playlistCtx = stream_context_create(['http'=>[
        'timeout'=>25,'ignore_errors'=>true,
        'header'=>"Accept: application/vnd.apple.mpegurl,application/x-mpegURL,*/*\r\nUser-Agent: Mozilla/5.0 GoingMerry/1.0\r\nReferer: https://animeparadise.moe/\r\n"
    ],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $playlist = @file_get_contents($playlistUrl,false,$playlistCtx);
    $playlistStatus = 0;
    foreach (($http_response_header ?? []) as $header) if (preg_match('/^HTTP\/\S+\s+(\d{3})/',$header,$m)) $playlistStatus=(int)$m[1];
    $isHls = is_string($playlist) && strpos(ltrim($playlist),'#EXTM3U') === 0;
    $qualities = [];
    if ($isHls && preg_match_all('/RESOLUTION=\d+x(\d+)/',$playlist,$qm)) $qualities = array_values(array_unique($qm[1]));
    api_send(200,[
        'ok'=>$isHls,'source'=>'animeparadise','base'=>$base,
        'catalogue'=>['route'=>$chosenRoute,'route_checks'=>$checks,'sample'=>[
            'title'=>$chosen['alternativeTitle']['english'] ?? $chosen['title'] ?? null,
            'slug'=>$slug,'internal_id'=>$animeId
        ]],
        'episodes'=>['http_status'=>$episodesResult['status'],'count'=>count($episodes),'first'=>[
            'uid'=>$uid,'number'=>$ep['number'] ?? null,'fields'=>array_keys($ep)
        ]],
        'stream'=>['http_status'=>$video['status'],'stream_link_present'=>true,'hls_http_status'=>$playlistStatus,
            'is_hls_manifest'=>$isHls,'quality_heights'=>$qualities,'bytes'=>is_string($playlist)?strlen($playlist):0,
            'subtitle_tracks'=>is_array($episodeInfo['subData'] ?? null)?count($episodeInfo['subData']):0],
        'next_stage'=>$isHls?'integrate_api_and_tv_playback':'inspect_hls_proxy_response'
    ]);
}
if ($provider === 'rouge') {
    $base = 'https://api-anime-rouge.vercel.app';
    // Probe multiple documented catalogue routes plus title search. Do not assume
    // the first route is populated; report the actual response shape for each.
    $routes = [
        'gogoanime/recent-releases?page=1',
        'gogoanime/popular?page=1',
        'gogoanime/top-airing?page=1',
        'gogoanime/home',
        'gogoanime/search?keyword=one%20piece&page=1'
    ];
    $checks = [];
    foreach ($routes as $route) {
        $probe = source_probe_get($base, $route);
        $data = $probe['data'] ?? [];
        $items = null;
        if (is_array($data)) {
            if (isset($data['results']) && is_array($data['results'])) $items = $data['results'];
            elseif (isset($data['data']) && is_array($data['data'])) $items = $data['data'];
            elseif (isset($data['results']['data']) && is_array($data['results']['data'])) $items = $data['results']['data'];
            elseif (array_is_list($data)) $items = $data;
        }
        $checks[] = [
            'route'=>$route,
            'http_status'=>$probe['status'] ?? 0,
            'ok'=>$probe['ok'] ?? false,
            'top_level_type'=>gettype($data),
            'top_level_keys'=>is_array($data) ? array_slice(array_keys($data), 0, 12) : [],
            'count'=>is_array($items) ? count($items) : null,
            'sample_fields'=>is_array($items) && isset($items[0]) && is_array($items[0]) ? array_keys($items[0]) : [],
            'preview'=>substr((string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 700)
        ];
    }
    api_send(200, [
        'ok'=>true,
        'source'=>'gogoanime-rouge',
        'base'=>$base,
        'route_checks'=>$checks,
        'note'=>'Catalogue discovery probe only; episode and stream resolution will be tested after a populated route is identified.'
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
