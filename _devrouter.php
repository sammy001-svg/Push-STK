<?php
/* TEMPORARY dev router for local page smoke tests. Deleted after the run. */
define('DB_NAME', 'numbarush_test');
define('APP_BASE_PATH', '');
define('GAME_CRON_TOKEN', 'devtoken');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;

// Fake an admin session for page requests (not for the API endpoints).
if (!str_starts_with($path, '/api/')) {
    Auth::start();
    $u = Database::fetchOne("SELECT * FROM admin_users ORDER BY id LIMIT 1");
    if ($u) {
        $_SESSION['user_id']   = (int)$u['id'];
        $_SESSION['user_name'] = $u['name'];
        $_SESSION['user_email'] = $u['email'];
        $_SESSION['user_role'] = 'super_admin';
        $_SESSION['logged_in'] = true;
        $_SESSION['last_active'] = time();
    }
}

if (is_file($file) && str_ends_with($file, '.php')) { require $file; return true; }
http_response_code(404);
echo 'not found: ' . htmlspecialchars($path);
