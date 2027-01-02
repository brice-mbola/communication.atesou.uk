<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$action = $_GET['action'] ?? 'dashboard';
if ($action === 'logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}
if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $login = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if (!login_allowed($login)) {
        flash('error', 'Trop de tentatives. Réessayez dans '.LOGIN_WINDOW_MINUTES.' minutes.');
        header('Location: index.php?action=login');
        exit;
    }
    $stmt = db()->prepare('SELECT id, display_name, login, password_hash, role, active FROM users WHERE login = ? LIMIT 1');
    $stmt->execute([$login]);
    $user = $stmt->fetch();
    if ($user && (int)$user['active'] === 1 && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        login_succeeded($login);
        $_SESSION['seen_at'] = time();
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['display_name'] = $user['display_name'];
        $_SESSION['role'] = $user['role'];
        header('Location: index.php');
        exit;
    }
    flash('error', 'Identifiant ou mot de passe incorrect.');
    header('Location: index.php?action=login');
    exit;
}
if ($action === 'api-chat' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    header('Content-Type: application/json; charset=utf-8');
    try {
        $body = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        $prompt = trim((string)($body['message'] ?? ''));
        $conversationId = isset($body['conversation_id']) ? (int)$body['conversation_id'] : 0;
        if ($prompt === '' || mb_strlen($prompt) > 12000) {
            throw new RuntimeException('Message vide ou trop long (maximum 12 000 caractères).');
        }
        // Libère le verrou de session pendant l'appel au fournisseur.
        session_write_close();
        set_time_limit(150);
        $result = ai_dispatch($prompt, $conversationId, (string)($body['provider'] ?? ''));
        echo json_encode(['ok' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(400);
        error_log('[ATESOU chat] '.$e->getMessage());
        // Les messages SQL ne sont pas montrés à l'écran.
        $message = $e instanceof PDOException ? 'Erreur de base de données.' : $e->getMessage();
        echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}
if ($action === 'api-function' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    header('Content-Type: application/json; charset=utf-8');
    try {
        $body = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        $result = function_dispatch((string)($body['function'] ?? ''), (string)($body['month'] ?? ''), (string)($body['param'] ?? ''), (int)($body['conversation_id'] ?? 0));
        echo json_encode(['ok' => true] + $result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(400);
        error_log('[ATESOU fonction] '.$e->getMessage());
        echo json_encode(['ok' => false, 'error' => $e instanceof DomainException ? $e->getMessage() : 'Lecture impossible. Voir le journal du conteneur.']);
    }
    exit;
}
if ($action === 'api-memory' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    $userId = current_user_id();
    session_write_close();
    set_time_limit(150);
    ignore_user_abort(true);
    header('Content-Type: application/json; charset=utf-8');
    try {
        $body = json_decode((string)file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        echo json_encode(['ok' => true, 'updated' => update_conversation_memory($userId, (int)($body['conversation_id'] ?? 0))]);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
    }
    exit;
}

if (!is_logged_in()) {
    render('login', ['title' => 'Connexion']);
    exit;
}
require_admin();

if ($action === 'questions') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $id = (int)($_POST['id'] ?? 0);
        if (($_POST['do'] ?? '') === 'delete') {
            delete_question($id);
            flash('success', 'Question supprimée.');
        } else {
            $error = save_question($id, (string)($_POST['label'] ?? ''), (string)($_POST['prompt'] ?? ''), (int)($_POST['position'] ?? 100));
            flash($error ? 'error' : 'success', $error ?? 'Question enregistrée.');
        }
        header('Location: index.php?action=questions');
        exit;
    }
    render('questions', ['questions' => quick_questions()]);
    exit;
}
if ($action === 'data') {
    render('data', data_overview());
    exit;
}
if ($action === 'new-chat') {
    // Réutilise une discussion vide au lieu d'en créer une à chaque clic.
    $empty = db()->prepare("SELECT c.id FROM conversations c LEFT JOIN messages m ON m.conversation_id=c.id
        WHERE c.user_id=? AND c.title='Nouvelle discussion' AND m.id IS NULL ORDER BY c.id DESC LIMIT 1");
    $empty->execute([current_user_id()]);
    if ($id = $empty->fetchColumn()) {
        header('Location: index.php?conversation=' . (int)$id);
        exit;
    }
    $stmt = db()->prepare('INSERT INTO conversations(user_id, title, created_at, updated_at) VALUES(?,?,NOW(),NOW())');
    $stmt->execute([current_user_id(), 'Nouvelle discussion']);
    header('Location: index.php?conversation=' . db()->lastInsertId());
    exit;
}
if ($action === 'conversation-title' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $title = trim((string)($_POST['title'] ?? ''));
    if ($id && $title !== '') {
        db()->prepare('UPDATE conversations SET title=? WHERE id=? AND user_id=?')->execute([mb_substr($title,0,180),$id,current_user_id()]);
    }
    header('Location: index.php?conversation=' . $id);
    exit;
}
$conversationId = (int)($_GET['conversation'] ?? 0);
if (!$conversationId) {
    $stmt = db()->prepare('SELECT id FROM conversations WHERE user_id=? ORDER BY updated_at DESC LIMIT 1');
    $stmt->execute([current_user_id()]);
    $conversationId = (int)($stmt->fetchColumn() ?: 0);
}
$messages = [];
$currentConversation = null;
if ($conversationId) {
    $stmt = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
    $stmt->execute([$conversationId,current_user_id()]);
    $currentConversation = $stmt->fetch() ?: null;
    if ($currentConversation) {
        $stmt = db()->prepare('SELECT role, content, provider, created_at FROM messages WHERE conversation_id=? ORDER BY id ASC');
        $stmt->execute([$conversationId]);
        $messages = $stmt->fetchAll();
    } else { $conversationId = 0; }
}
$history = db()->prepare('SELECT id,title,updated_at FROM conversations WHERE user_id=? ORDER BY updated_at DESC LIMIT 100');
$history->execute([current_user_id()]);
$providers = provider_status();
$usage = db()->query("SELECT provider, COALESCE(SUM(cost_usd),0) total, COALESCE(SUM(input_tokens),0)+COALESCE(SUM(output_tokens),0) tokens FROM api_usage WHERE created_at >= DATE_FORMAT(NOW(),'%Y-%m-01') GROUP BY provider")->fetchAll();
$questions = quick_questions();
render('dashboard', compact('questions','messages','conversationId','currentConversation','history','providers','usage') + ['title'=>'Accueil']);
