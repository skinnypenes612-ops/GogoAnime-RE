<?php
require_once __DIR__ . '/_bootstrap.php';

$slug = trim((string)($_GET['slug'] ?? ''));
if ($slug === '') api_send(400, ['ok' => false, 'error' => 'missing_slug']);

$stmt = $conn->prepare("SELECT id, title, slug, synopsis, type, status, release_date, image_url, language, views, created_at
                        FROM anime WHERE slug = :slug LIMIT 1");
$stmt->execute(['slug' => $slug]);
$anime = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$anime) api_send(404, ['ok' => false, 'error' => 'anime_not_found']);

$episodes = $conn->prepare("SELECT e.id, e.episode_number, e.title, e.created_at,
    CASE WHEN e.video_url IS NOT NULL AND e.video_url <> '' THEN 1
         WHEN EXISTS (SELECT 1 FROM episode_videos ev WHERE ev.episode_id = e.id) THEN 1
         ELSE 0 END AS has_stream
    FROM episodes e WHERE e.anime_id = :anime_id ORDER BY e.episode_number ASC");
$episodes->execute(['anime_id' => $anime['id']]);

api_send(200, ['ok' => true, 'anime' => $anime, 'episodes' => $episodes->fetchAll(PDO::FETCH_ASSOC)]);
