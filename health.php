<?php
header('Content-Type: application/json; charset=utf-8');
try {
    require_once __DIR__ . '/app/config/db.php';
    $conn->query('SELECT 1');
    echo json_encode(['ok' => true, 'service' => 'gogoanime-re', 'database' => 'connected']);
} catch (Throwable $e) {
    error_log('Health check failed: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'service' => 'gogoanime-re']);
}
