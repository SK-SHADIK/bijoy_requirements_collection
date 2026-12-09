<?php
// Saves ticks/notes into the Postgres table hrms_requirements (credentials in .hrms-requirements.env, kept OUTSIDE this web folder).
// GET api.php?a=data  -> all records     POST api.php?a=save  -> body { id: record, or null to remove }
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

function fail($code) { http_response_code($code); echo '{}'; exit; }

$env = [];
foreach (file(((getenv('HOME') ?: (function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['dir'] : dirname(__DIR__, 2))) . '/.hrms-requirements.env'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
    if (preg_match('/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/', $l, $m)) $env[$m[1]] = $m[2];
}
try {
    $pdo = new PDO("pgsql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_DATABASE']}",
        $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS hrms_requirements (id text PRIMARY KEY, record jsonb NOT NULL, updated_at timestamptz NOT NULL DEFAULT now())");
    $pdo->exec("ALTER TABLE hrms_requirements ADD COLUMN IF NOT EXISTS ip text");

    $load = function () use ($pdo) {
        $out = [];
        foreach ($pdo->query("SELECT id, record FROM hrms_requirements") as $r) $out[$r['id']] = json_decode($r['record']);
        return $out ?: new stdClass();
    };

    $pdo->exec("CREATE TABLE IF NOT EXISTS hrms_users (username text PRIMARY KEY, password_hash text NOT NULL)");
    $seed = $pdo->prepare("INSERT INTO hrms_users (username, password_hash) VALUES (?, ?) ON CONFLICT DO NOTHING");
    $seed->execute(['Abeda', password_hash('Abeda@123', PASSWORD_DEFAULT)]);
    $seed->execute(['Admin', password_hash('Admin@123', PASSWORD_DEFAULT)]);
    $seed->execute(['Tanvir', password_hash('Tanvir@123', PASSWORD_DEFAULT)]);

    // one-time: rows used to be stored per user as "user::id"; make them shared (skip if a shared row already exists)
    $pdo->exec("UPDATE hrms_requirements r SET id = split_part(r.id, '::', 2) WHERE r.id LIKE '%::%' AND NOT EXISTS (SELECT 1 FROM hrms_requirements x WHERE x.id = split_part(r.id, '::', 2))");

    $a = $_GET['a'] ?? '';
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($post && strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0 && $a !== 'logout') fail(415);

    if ($a === 'login' && $post) {
        $b = json_decode(file_get_contents('php://input'), true) ?: [];
        $st = $pdo->prepare("SELECT username, password_hash FROM hrms_users WHERE lower(username) = lower(?)");
        $st->execute([trim((string)($b['username'] ?? ''))]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || !password_verify((string)($b['password'] ?? ''), $u['password_hash'])) { sleep(1); fail(401); }
        session_regenerate_id(true);
        $_SESSION['user'] = $u['username'];
        echo json_encode(['user' => $u['username']]); exit;
    }
    if ($a === 'logout' && $post) { $_SESSION = []; session_destroy(); echo '{}'; exit; }
    if ($a === 'me') { if (empty($_SESSION['user'])) fail(401); echo json_encode(['user' => $_SESSION['user']]); exit; }
    if (empty($_SESSION['user'])) fail(401);
    $user = $_SESSION['user'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $a === 'data') { echo json_encode($load()); exit; }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $a !== 'save') fail(404);

    $raw = file_get_contents('php://input');
    if (strlen($raw) > 1000000) fail(413);
    $changes = json_decode($raw, true);
    if (!is_array($changes)) fail(400);

    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $pdo->beginTransaction();
    $up = $pdo->prepare("INSERT INTO hrms_requirements (id, record, ip) VALUES (?, ?::jsonb, ?) ON CONFLICT (id) DO UPDATE SET record = EXCLUDED.record, ip = EXCLUDED.ip, updated_at = now()");
    $del = $pdo->prepare("DELETE FROM hrms_requirements WHERE id = ?");
    foreach ($changes as $id => $rec) {
        if (is_array($rec)) $rec['person'] = $user;                 // tag with the last user who changed it (rows are shared by all users)
        if ($rec) $up->execute([$id, json_encode($rec), $ip]); else $del->execute([$id]);
    }
    $pdo->commit();
    echo json_encode($load());
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log($e->getMessage());
    fail(500);
}
