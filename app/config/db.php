<?php
$host = "localhost";
$dbname = "gogoanime1";
$username = "root";
$password = "";
$driver = "mysql";
$port = 3306;

if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
    if (isset($db_host)) $host = $db_host;
    if (isset($db_name)) $dbname = $db_name;
    if (isset($db_user)) $username = $db_user;
    if (isset($db_pass)) $password = $db_pass;
    if (isset($db_driver)) $driver = $db_driver;
}

// Railway variables take precedence over local development defaults.
foreach (['DB_HOST' => 'host', 'DB_NAME' => 'dbname', 'DB_USER' => 'username', 'DB_PASS' => 'password', 'DB_DRIVER' => 'driver'] as $key => $target) {
    $value = getenv($key);
    if ($value !== false) $$target = $value;
}
$port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : $port;

try {
    if ($driver === 'sqlite') {
        $conn = new PDO("sqlite:$dbname");
    } else {
        if (!$host || !$dbname || !$username) throw new RuntimeException('Database configuration is incomplete.');
        $conn = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if ($driver === 'sqlite') $conn->exec("PRAGMA foreign_keys = ON;");
} catch (Throwable $e) {
    error_log("Database connection failed: " . $e->getMessage());
    if (php_sapi_name() === 'cli') die("Database connection failed: " . $e->getMessage() . "\n");
    http_response_code(503);
    die("Database is temporarily unavailable.");
}
?>