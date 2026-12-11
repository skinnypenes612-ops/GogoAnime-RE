<?php
require_once __DIR__ . '/_bootstrap.php';

$id = (int)($_GET['id'] ?? 0);
if ($id < 1) api_send(400, ['ok' => false, 'error' => 'missing_episode_id']);

$stmt = $conn->prepare("SELECT e.id, e.anime_id, e.episode_number, e.title, e.video_url,
                              a.title AS anime_title, a.slug AS anime_slug
                       FROM episodes e JOIN anime a ON a.id = e.anime_id
                       WHERE e.id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$episode = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$episode) api_send(404, ['ok' => false, 'error' => 'episode_not_found']);

$servers = $conn->prepare("SELECT vp.id AS provider_id, vp.name AS provider, vp.label,
                                  ev.video_url
                           FROM episode_videos ev
                           JOIN video_providers vp ON vp.id = ev.provider_id
                           WHERE ev.episode_id = :episode_id AND vp.is_active = 1
                           ORDER BY vp.id ASC");
$servers->execute(['episode_id' => $id]);
$results = $servers->fetchAll(PDO::FETCH_ASSOC);

if (!$results && !empty($episode['video_url'])) {
    $results[] = [
        'provider_id' => 0,
        'provider' => 'Default',
        'label' => 'Default',
        'video_url' => $episode['video_url']
    ];
}

$valid = [];
foreach ($results as $server) {
    $url = trim((string)$server['video_url']);
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if ($url !== '' && in_array($scheme, ['http', 'https'], true)) {
        $server['video_url'] = $url;
        $valid[] = $server;
    }
}

unset($episode['video_url']);
api_send(200, ['ok' => true, 'episode' => $episode, 'servers' => $valid]);
