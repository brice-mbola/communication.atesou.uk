<?php
declare(strict_types=1);
function envv(string $key, string $default=''): string { return (string)(getenv($key) !== false ? getenv($key) : $default); }
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = 'mysql:host='.envv('COMM_DB_HOST','mariadb-blazesql').';port='.envv('COMM_DB_PORT','3306').';dbname='.envv('COMM_DB_NAME','IA_communication').';charset=utf8mb4';
    $pdo = new PDO($dsn, envv('COMM_DB_USER'), envv('COMM_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    return $pdo;
}
function is_logged_in(): bool { return !empty($_SESSION['user_id']); }
function current_user_id(): int { return (int)($_SESSION['user_id'] ?? 0); }
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_check(): void {
    $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!$token || !hash_equals(csrf_token(), (string)$token)) {
        http_response_code(419); exit('Jeton de sécurité invalide. Rechargez la page.');
    }
}
function flash(string $type, string $message): void { $_SESSION['flash'] = [$type,$message]; }
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function render(string $view, array $data=[]): void {
    extract($data, EXTR_SKIP);
    require __DIR__.'/views/'.$view.'.php';
}
require __DIR__.'/auth.php';
require __DIR__.'/providers.php';
require __DIR__.'/questions.php';
require_once __DIR__.'/functions.php';
require __DIR__.'/commands.php';
require __DIR__.'/data-overview.php';
// La version dans l'adresse oblige le navigateur à recharger après une mise à jour.
function app_version(): string { return trim((string)@file_get_contents(__DIR__.'/VERSION')); }
function asset(string $name): string { return 'assets/'.$name.'?v='.rawurlencode(app_version()); }
if (PHP_SAPI !== 'cli') start_secure_session();
