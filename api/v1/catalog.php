<?php
require_once __DIR__ . '/_bootstrap.php';

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = min(50, max(1, (int)($_GET['limit'] ?? 24)));
$offset = ($page - 1) * $limit;
$search = trim((string)($_GET['search'] ?? ''));
$sort = strtolower((string)($_GET['sort'] ?? 'popular'));

$where = '';
$params = [];
if ($search !== '') {
    $where = "WHERE (a.title LIKE :title_search OR a.synopsis LIKE :synopsis_search)";
    $params['title_search'] = '%' . $search . '%';
    $params['synopsis_search'] = '%' . $search . '%';
}

$count = $conn->prepare("SELECT COUNT(*) FROM anime a $where");
$count->execute($params);
$total = (int)$count->fetchColumn();

$order = $sort === 'recent' ? 'a.created_at DESC, a.id DESC' : 'a.views DESC, a.id DESC';
$sql = "SELECT a.id, a.title, a.slug, a.synopsis, a.type, a.status,
               a.release_date, a.image_url, a.language, a.views, a.created_at,
               (SELECT COUNT(*) FROM episodes e WHERE e.anime_id = a.id) AS episode_count,
               (SELECT MAX(e.episode_number) FROM episodes e WHERE e.anime_id = a.id) AS latest_episode
        FROM anime a $where
        ORDER BY $order LIMIT :limit OFFSET :offset";
$stmt = $conn->prepare($sql);
foreach ($params as $key => $value) $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

api_send(200, [
    'ok' => true,
    'page' => $page,
    'limit' => $limit,
    'total' => $total,
    'pages' => (int)ceil($total / $limit),
    'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)
]);
