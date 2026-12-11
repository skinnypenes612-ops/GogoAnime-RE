<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../app/config/db.php';
require_once __DIR__ . '/layout/header.php';

function gogo_api_get($path) {
    $base = rtrim(getenv('GOGO_SOURCE_API') ?: 'https://api-indianime.herokuapp.com', '/');
    $url = $base . '/' . ltrim($path, '/');
    $context = stream_context_create([
        'http' => [
            'timeout' => 12,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: GoingMerry-CatalogSync/1.0\r\n"
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
    ]);
    $raw = @file_get_contents($url, false, $context);
    if ($raw === false) throw new RuntimeException('GogoAnime source API is unreachable.');
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException('GogoAnime source API returned invalid JSON.');
    return $data;
}

function gogo_https_url($value) {
    if (!is_string($value) || trim($value) === '') return '';
    $url = trim($value);
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) ? $url : '';
}

function gogo_slug($value) {
    $value = strtolower(trim((string)$value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value);
    return trim($value, '-');
}

$notice = '';
$error = '';
$stats = ['anime' => 0, 'episodes' => 0, 'skipped' => 0];
$page = max(1, min(20, (int)($_POST['page'] ?? 1)));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // The legacy GogoAnime API used by this project exposes recent releases,
        // anime details, and episode embed URLs through these routes.
        $recent = gogo_api_get('getRecent/' . $page);
        if (isset($recent['data']) && is_array($recent['data'])) $recent = $recent['data'];
        if (!is_array($recent) || !$recent) throw new RuntimeException('The source returned no recent episodes.');

        $provider = $conn->query("SELECT id FROM video_providers WHERE name = 'GogoAnime Embed' LIMIT 1")->fetchColumn();
        if (!$provider) {
            $conn->exec("INSERT INTO video_providers (name, label, is_active) VALUES ('GogoAnime Embed', 'GogoAnime Embed', 1)");
            $provider = $conn->lastInsertId();
        }

        foreach ($recent as $item) {
            if (!is_array($item)) { $stats['skipped']++; continue; }
            $animeRef = trim((string)($item['r_anime_id'] ?? ''));
            $episodeRef = trim((string)($item['episode_id'] ?? $item['r_episode_id'] ?? ''));
            if ($episodeRef === '' && isset($item['episode_url'])) $episodeRef = basename(parse_url((string)$item['episode_url'], PHP_URL_PATH) ?: '');
            if ($animeRef === '') { $stats['skipped']++; continue; }

            $animeData = gogo_api_get('getAnime/' . rawurlencode(basename(parse_url($animeRef, PHP_URL_PATH) ?: $animeRef)));
            $episodeIds = $animeData['episode_id'] ?? [];
            if ($episodeRef === '' && is_array($episodeIds) && $episodeIds) {
                $rawNumber = (string)($item['episode_num'] ?? '');
                preg_match('/[0-9]+(?:\\.[0-9]+)?/', $rawNumber, $numberMatch);
                $requestedNumber = isset($numberMatch[0]) ? (int)$numberMatch[0] : 0;
                $episodeRef = (string)($episodeIds[$requestedNumber > 0 ? min($requestedNumber - 1, count($episodeIds) - 1) : count($episodeIds) - 1] ?? '');
            }
            if ($episodeRef === '') { $stats['skipped']++; continue; }

            $animeTitle = trim((string)($animeData['name'] ?? $item['r_name'] ?? ''));
            if ($animeTitle === '') { $stats['skipped']++; continue; }
            $sourceSlug = gogo_slug(basename(parse_url($animeRef, PHP_URL_PATH) ?: $animeRef));
            if ($sourceSlug === '') $sourceSlug = gogo_slug($animeTitle);
            $image = gogo_https_url($animeData['img_url'] ?? $item['r_img_url'] ?? '');
            $synopsis = trim((string)($animeData['about'] ?? ''));
            $synopsis = preg_replace('/^Plot Summary:\\s*/i', '', $synopsis);
            $exists = $conn->prepare('SELECT id FROM anime WHERE slug = :slug LIMIT 1');
            $exists->execute(['slug' => $sourceSlug]);
            $animeId = $exists->fetchColumn();
            if ($animeId) {
                $update = $conn->prepare('UPDATE anime SET title=:title, synopsis=:synopsis, image_url=:image, type=COALESCE(NULLIF(type, \'\'), \'TV\') WHERE id=:id');
                $update->execute(['title'=>$animeTitle, 'synopsis'=>$synopsis, 'image'=>$image, 'id'=>$animeId]);
            } else {
                $insert = $conn->prepare("INSERT INTO anime (title, slug, synopsis, type, status, release_date, image_url, language) VALUES (:title, :slug, :synopsis, 'TV', 'Ongoing', '', :image, 'Sub')");
                $insert->execute(['title'=>$animeTitle, 'slug'=>$sourceSlug, 'synopsis'=>$synopsis, 'image'=>$image]);
                $animeId = $conn->lastInsertId();
                $stats['anime']++;
            }

            $episodeData = gogo_api_get('getEpisode/' . rawurlencode($episodeRef));
            $episodeNumber = (float)($episodeData['ep_num'] ?? $item['episode_num'] ?? 0);
            $embed = gogo_https_url($episodeData['video'] ?? '');
            if ($episodeNumber <= 0 || $embed === '') { $stats['skipped']++; continue; }
            $episodeTitle = trim((string)($episodeData['animenamewithep'] ?? ($animeTitle . ' Episode ' . $episodeNumber)));
            $findEpisode = $conn->prepare('SELECT id FROM episodes WHERE anime_id=:anime_id AND episode_number=:episode_number LIMIT 1');
            $findEpisode->execute(['anime_id'=>$animeId, 'episode_number'=>$episodeNumber]);
            $episodeId = $findEpisode->fetchColumn();
            if ($episodeId) {
                $updateEpisode = $conn->prepare('UPDATE episodes SET title=:title, video_url=:url WHERE id=:id');
                $updateEpisode->execute(['title'=>$episodeTitle, 'url'=>$embed, 'id'=>$episodeId]);
            } else {
                $insertEpisode = $conn->prepare('INSERT INTO episodes (anime_id, episode_number, title, video_url) VALUES (:anime_id, :number, :title, :url)');
                $insertEpisode->execute(['anime_id'=>$animeId, 'number'=>$episodeNumber, 'title'=>$episodeTitle, 'url'=>$embed]);
                $episodeId = $conn->lastInsertId();
                $stats['episodes']++;
            }
            $link = $conn->prepare('INSERT INTO episode_videos (episode_id, provider_id, video_url) VALUES (:episode_id, :provider_id, :url) ON DUPLICATE KEY UPDATE video_url=VALUES(video_url)');
            $link->execute(['episode_id'=>$episodeId, 'provider_id'=>$provider, 'url'=>$embed]);
        }
        $notice = 'Sync finished. ' . $stats['anime'] . ' new anime, ' . $stats['episodes'] . ' new episodes, ' . $stats['skipped'] . ' skipped. Existing entries were updated.';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<h2>Automatic GogoAnime Sync</h2>
<p>Import recent anime, artwork, descriptions and episode embed URLs into this catalogue. Existing anime and episodes are updated instead of duplicated.</p>
<div class="alert alert-info">The sync uses the legacy GogoAnime source API already referenced by this repository. If that upstream API is unavailable, no catalogue changes are made for the failed request.</div>
<?php if ($notice): ?><div class="alert alert-success"><?=htmlspecialchars($notice, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
<form method="POST" class="card card-body" style="max-width:560px">
    <?php csrf_field(); ?>
    <label for="page" class="form-label">Recent releases page</label>
    <input id="page" name="page" type="number" min="1" max="20" value="<?=htmlspecialchars((string)$page)?>" class="form-control mb-3">
    <button type="submit" class="btn btn-primary">Sync GogoAnime catalogue</button>
</form>
<p class="text-muted mt-3">This imports recent entries returned by the upstream feed. It does not claim that every historical episode is available.</p>
<?php require_once __DIR__ . '/layout/footer.php'; ?>
