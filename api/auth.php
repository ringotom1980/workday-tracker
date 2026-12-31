<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/response.php';

$action = $_GET['action'] ?? '';

function login_log(?int $userId, ?string $email, bool $success, string $message): void
{
    try {
        $stmt = db()->prepare(
            'INSERT INTO login_logs (user_id, email, ip_address, user_agent, success, message)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $email,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null,
            $success ? 1 : 0,
            $message,
        ]);
    } catch (Throwable) {
        // Login should not fail only because logging failed.
    }
}

if ($action === 'me') {
    json_success(['user' => current_user()]);
}

if ($action === 'logout') {
    if (request_method() !== 'POST') {
        json_error('Method not allowed', 405);
    }

    $payload = input_json();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['csrf_token'] ?? null;
    if (!verify_csrf($token)) {
        json_error('CSRF verification failed.', 419);
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();

    json_success([], html_entity_decode('&#24050;&#30331;&#20986;', ENT_QUOTES, 'UTF-8'));
}

if (in_array($action, ['forgot_password', 'reset_password'], true)) {
    require_once __DIR__ . '/../includes/password-reset.php';
    header('Cache-Control: no-store');
    if (request_method() !== 'POST') { json_error('Method not allowed', 405); }
    $payload = input_json();
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['csrf_token'] ?? null;
    if (!is_string($csrf) || !verify_csrf($csrf)) { json_error('請重新整理頁面後再試。', 419); }

    try {
        if ($action === 'forgot_password') {
            $email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
            if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                json_error('請輸入有效的註冊信箱。');
            }
            if (reset_session_limit('workday_reset_requests', 5, 3600, 60)) {
                request_password_reset(db(), $email, 'send_password_reset_link');
            }
            json_success([], RESET_GENERIC_MESSAGE);
        }
        $id = $payload['id'] ?? '';
        $token = $payload['token'] ?? '';
        $password = $payload['password'] ?? '';
        $confirm = $payload['confirm_password'] ?? '';
        if (!is_string($password) || preg_match('/^.{8,}$/usD', $password) !== 1 || strlen($password) > 72 || str_contains($password, "\0")) {
            json_error('新密碼至少 8 個字元，且不得超過 72 個位元組。');
        }
        if ($password !== $confirm) { json_error('兩次新密碼不一致。'); }
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) || !is_string($token) ||
            !reset_session_limit('workday_reset_attempts', 10, 900) ||
            !consume_password_reset(db(), (int)$id, $token, $password)) {
            json_error('重設連結無效、已使用或已過期，請重新申請。', 400);
        }
        // Do not automatically log in. Clear the current session if present.
        $_SESSION = [];
        session_regenerate_id(true);
        json_success(['redirect' => '/login.php'], '密碼已更新，請使用新密碼登入。');
    } catch (Throwable) {
        // Do not expose SQL, token, password, account or mail transport details.
        error_log('Workday password reset: request failed.');
        json_error('目前無法處理，請稍後再試或聯絡管理員。', 503);
    }
}

if ($action !== 'login') {
    json_error('Unknown action', 404);
}

if (request_method() !== 'POST') {
    json_error('Method not allowed', 405);
}

$payload = input_json();
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $payload['csrf_token'] ?? null;

if (!verify_csrf($token)) {
    json_error('CSRF verification failed.', 419);
}

$identifier = trim((string) ($payload['identifier'] ?? ''));
$password = (string) ($payload['password'] ?? '');

if ($identifier === '' || $password === '') {
    json_error(html_entity_decode('&#35531;&#36664;&#20837;&#24115;&#34399;&#33287;&#23494;&#30908;', ENT_QUOTES, 'UTF-8'));
}

$stmt = db()->prepare(
    'SELECT id, username, real_name, email, password_hash, role, status
     FROM users
     WHERE username = ? OR email = ?
     LIMIT 1'
);
$stmt->execute([$identifier, $identifier]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, $user['password_hash'])) {
    login_log(isset($user['id']) ? (int) $user['id'] : null, $user['email'] ?? $identifier, false, 'Invalid credentials');
    json_error(html_entity_decode('&#24115;&#34399;&#25110;&#23494;&#30908;&#37679;&#35492;', ENT_QUOTES, 'UTF-8'), 401);
}

if ($user['status'] !== 'active') {
    login_log((int) $user['id'], $user['email'], false, 'Account disabled');
    json_error(html_entity_decode('&#24115;&#34399;&#24050;&#20572;&#29992;', ENT_QUOTES, 'UTF-8'), 403);
}

session_regenerate_id(true);
$_SESSION['user_id'] = (int) $user['id'];

db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
login_log((int) $user['id'], $user['email'], true, 'Login success');

json_success([
    'redirect' => '/work-log.php',
    'user' => [
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'real_name' => $user['real_name'],
        'email' => $user['email'],
        'role' => $user['role'],
    ],
], html_entity_decode('&#30331;&#20837;&#25104;&#21151;', ENT_QUOTES, 'UTF-8'));
