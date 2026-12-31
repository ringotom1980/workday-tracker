<?php
declare(strict_types=1);
// Pure PHP checks; no production data or mail delivery.
require_once __DIR__ . '/../includes/password-reset.php';
function check(bool $result, string $name): void {
    if (!$result) { fwrite(STDERR, "FAIL $name\n"); exit(1); }
    echo "PASS $name\n";
}
$token = bin2hex(random_bytes(32));
$hash = password_hash('test-password-a', PASSWORD_DEFAULT);
$replacement = password_hash('test-password-b', PASSWORD_DEFAULT);
$fingerprint = reset_fingerprint($token, $hash);
check(strlen($token) === 64 && strlen($fingerprint) === 10, 'fits existing database schema');
check($fingerprint === reset_fingerprint($token, $hash), 'consistent fingerprint');
check($fingerprint !== reset_fingerprint(bin2hex(random_bytes(32)), $hash), 'different token rejected');
check($fingerprint !== reset_fingerprint($token, $replacement), 'password change invalidates prior token');
$_SESSION = [];
check(reset_session_limit('test', 2, 3600, 60), 'first request allowed');
check(!reset_session_limit('test', 2, 3600, 60), 'cooldown enforced');
$_SESSION['test'][0] -= 61;
check(reset_session_limit('test', 2, 3600, 60), 'after cooldown allowed');
$_SESSION['test'][1] -= 61;
check(!reset_session_limit('test', 2, 3600, 60), 'hourly quota enforced');
$_SESSION['test'] = [time() - 3601];
check(reset_session_limit('test', 2, 3600, 60), 'expired rate records cleared');
check(!send_password_reset_link("bad\r\nBcc: x@example.invalid", 1, $token), 'email header injection rejected');
check(!send_password_reset_link('test@example.invalid', 1, 'bad'), 'invalid token cannot trigger mail');
