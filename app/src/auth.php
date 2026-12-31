<?php
declare(strict_types=1);

const LOGIN_WINDOW_MINUTES = 15;
const LOGIN_MAX_PER_ACCOUNT = 5;
const LOGIN_MAX_PER_IP = 20;

/** Proxys de confiance : adresses exactes, séparées par des virgules. */
function client_ip(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = array_filter(array_map('trim', explode(',', envv('COMM_TRUSTED_PROXIES'))));
    if (!in_array($remote, $trusted, true)) return $remote;
    $chain = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
    foreach (array_reverse($chain) as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP) && !in_array($ip, $trusted, true)) return $ip;
    }
    return $remote;
}

function is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    // Se fier à cet en-tête ne peut que rendre le cookie plus strict.
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function session_idle_seconds(): int {
    return max(300, (int)envv('COMM_SESSION_IDLE', '1800'));
}

function start_secure_session(): void {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)session_idle_seconds());
    session_name('ATESOUCOMMSESSID');
    session_set_cookie_params(['httponly'=>true,'secure'=>is_https(),'samesite'=>'Lax','path'=>'/']);
    session_start();
    if (!empty($_SESSION['user_id']) && time() - (int)($_SESSION['seen_at'] ?? 0) > session_idle_seconds()) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (!empty($_SESSION['user_id'])) {
        // Le compte doit toujours être actif et admin en base.
        $q = db()->prepare('SELECT role, active FROM users WHERE id=?');
        $q->execute([(int)$_SESSION['user_id']]);
        $u = $q->fetch();
        if (!$u || (int)$u['active'] !== 1 || $u['role'] !== 'admin') {
            $_SESSION = [];
            session_regenerate_id(true);
        } else {
            $_SESSION['role'] = $u['role'];
            $_SESSION['seen_at'] = time();
        }
    }
}

function require_admin(): void {
    if (!is_logged_in() || ($_SESSION['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Accès réservé aux administrateurs ATESOU.');
    }
}

function login_hash(string $login): string {
    return hash('sha256', mb_strtolower($login));
}

/**
 * Enregistre la tentative AVANT de vérifier le mot de passe, pour que des
 * requêtes simultanées soient toutes comptées. Retourne false si bloqué.
 */
function login_allowed(string $login): bool {
    $ip = client_ip();
    $hash = login_hash($login);
    $since = 'attempted_at > NOW() - INTERVAL '.LOGIN_WINDOW_MINUTES.' MINUTE';
    db()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
    $q = db()->prepare("SELECT COUNT(*) total, COALESCE(SUM(login_hash=?),0) account FROM login_attempts WHERE ip=? AND $since");
    $q->execute([$hash, $ip]);
    $c = $q->fetch();
    // Une tentative refusée n'est pas comptée : le blocage expire bien.
    if ((int)$c['account'] >= LOGIN_MAX_PER_ACCOUNT || (int)$c['total'] >= LOGIN_MAX_PER_IP) return false;
    db()->prepare('INSERT INTO login_attempts(login_hash, ip) VALUES(?,?)')->execute([$hash, $ip]);
    return true;
}

function login_succeeded(string $login): void {
    db()->prepare('DELETE FROM login_attempts WHERE login_hash=? AND ip=?')
        ->execute([login_hash($login), client_ip()]);
}
