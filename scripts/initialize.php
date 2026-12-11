<?php
// Idempotent Railway pre-deploy initializer.
$host = getenv('DB_HOST');
$name = getenv('DB_NAME');
$user = getenv('DB_USER');
$pass = getenv('DB_PASS');
$port = getenv('DB_PORT') ?: '3306';
if (!$host || !$name || !$user) {
    fwrite(STDERR, "Missing DB_HOST, DB_NAME or DB_USER.\n");
    exit(1);
}
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$exists = $pdo->query("SHOW TABLES LIKE 'anime'")->fetchColumn();
if (!$exists) {
    $sql = file_get_contents(__DIR__ . '/../database.sql');
    if ($sql === false) throw new RuntimeException('Could not read database.sql');

    // Split statements while respecting quoted strings and SQL comments.
    $statements = [];
    $buffer = '';
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';
        if ($lineComment) {
            if ($ch === "\n") { $lineComment = false; $buffer .= "\n"; }
            continue;
        }
        if ($blockComment) {
            if ($ch === '*' && $next === '/') { $blockComment = false; $i++; }
            continue;
        }
        if ($quote !== null) {
            $buffer .= $ch;
            if ($ch === '\\' && $i + 1 < $length) { $buffer .= $sql[++$i]; continue; }
            if ($ch === $quote) {
                if ($next === $quote) { $buffer .= $sql[++$i]; continue; }
                $quote = null;
            }
            continue;
        }
        if (($ch === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) || $ch === '#') {
            $lineComment = true;
            if ($ch === '-') $i++;
            continue;
        }
        if ($ch === '/' && $next === '*') { $blockComment = true; $i++; continue; }
        if ($ch === "'" || $ch === '"' || $ch === chr(96)) { $quote = $ch; $buffer .= $ch; continue; }
        if ($ch === ';') {
            if (trim($buffer) !== '') $statements[] = trim($buffer);
            $buffer = '';
            continue;
        }
        $buffer .= $ch;
    }
    if (trim($buffer) !== '') $statements[] = trim($buffer);

    foreach ($statements as $statement) $pdo->exec($statement);
    echo "Imported GogoAnime-RE database schema.\n";
} else {
    echo "Database schema already exists; import skipped.\n";
}

$pdo->exec("INSERT INTO video_providers (name, label, is_active)
    SELECT 'GogoAnime Embed', 'GogoAnime Embed', 1
    WHERE NOT EXISTS (SELECT 1 FROM video_providers WHERE name = 'GogoAnime Embed')");

$email = getenv('ADMIN_EMAIL');
$password = getenv('ADMIN_PASSWORD');
if ($email && $password) {
    $check = $pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    if (!$check->fetch()) {
        $insert = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, 'admin')");
        $insert->execute(['Site Admin', $email, password_hash($password, PASSWORD_DEFAULT)]);
        echo "Initial admin account created from environment variables.\n";
    } else {
        echo "An admin account already exists; admin bootstrap skipped.\n";
    }
} else {
    echo "No default admin created; set ADMIN_EMAIL and ADMIN_PASSWORD to bootstrap one.\n";
}
