<?php
declare(strict_types=1);

require_once __DIR__ . '/mail.php';

const RESET_VALID_MINUTES = 15;
const RESET_GENERIC_MESSAGE = '若此信箱已註冊且帳號可使用，系統將寄出重設密碼連結。請查看收件匣及垃圾郵件。';

function reset_fingerprint(string $token, string $passwordHash): string
{
    // Existing email_verifications.code is VARCHAR(10). Store a 60-bit
    // fingerprint of the 256-bit random token, never its plaintext.
    // The current password hash also invalidates links after a password change.
    return substr(strtr(base64_encode(hash_hmac('sha256', $token, $passwordHash, true)), '+/', '-_'), 0, 10);
}

function reset_session_limit(string $key, int $max, int $period, int $interval = 0): bool
{
    $now = time();
    $events = array_values(array_filter($_SESSION[$key] ?? [], static fn($t) => is_int($t) && $t > $now - $period));
    if (count($events) >= $max || ($interval > 0 && $events && $now - end($events) < $interval)) {
        return false;
    }
    $events[] = $now;
    $_SESSION[$key] = $events;
    return true;
}

/** Returns no account-specific result. The sender can be replaced by a test double. */
function request_password_reset(PDO $pdo, string $email, callable $send): void
{
    $id = null;
    $token = null;
    try {
        $pdo->beginTransaction();
        $lookup = $pdo->prepare('SELECT id, email, password_hash, status FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
        $lookup->execute([$email]);
        $user = $lookup->fetch();
        if (!$user || $user['status'] !== 'active') {
            $pdo->commit();
            return;
        }
        $email = $user['email']; // Mail only to the stored account address.
        $recent = $pdo->prepare("SELECT COUNT(*) AS total, MAX(created_at) AS latest,
          TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) AS age
          FROM email_verifications WHERE email = ? AND purpose = 'reset_password'
          AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $recent->execute([$email]);
        $rate = $recent->fetch();
        if ((int)$rate['total'] >= 5 || ($rate['age'] !== null && (int)$rate['age'] < 60)) {
            $pdo->commit();
            return;
        }
        $pdo->prepare("UPDATE email_verifications SET verified_at = NOW()
          WHERE email = ? AND purpose = 'reset_password' AND verified_at IS NULL")->execute([$email]);
        $token = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO email_verifications (email, code, purpose, expires_at)
          VALUES (?, ?, 'reset_password', DATE_ADD(NOW(), INTERVAL 15 MINUTE))")
          ->execute([$email, reset_fingerprint($token, $user['password_hash'])]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    // Do not hold account-row locks while communicating with the mail server.
    $delivered = false;
    try { $delivered = $send($email, $id, $token); }
    catch (Throwable) { /* Do not expose transport/recipient details. */ }
    if (!$delivered) {
        $pdo->prepare("UPDATE email_verifications SET verified_at = NOW()
          WHERE id = ? AND purpose = 'reset_password' AND verified_at IS NULL")->execute([$id]);
        error_log('Workday password reset: mail transport did not accept message.');
    }
}

/** Atomic single-use reset; false is deliberately indistinguishable for every invalid link. */
function consume_password_reset(PDO $pdo, int $id, string $token, string $password): bool
{
    if ($id < 1 || !preg_match('/^[a-f0-9]{64}$/D', $token)) { return false; }

    try {
        // Lock the account first, then its verification row (same order as issuance).
        $candidate = $pdo->prepare("SELECT email FROM email_verifications WHERE id = ? AND purpose = 'reset_password'");
        $candidate->execute([$id]);
        $address = $candidate->fetchColumn();
        if (!is_string($address)) { return false; }
        $pdo->beginTransaction();
        $account = $pdo->prepare('SELECT id, email, password_hash, status FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
        $account->execute([$address]);
        $user = $account->fetch();
        $lookup = $pdo->prepare("SELECT id, code, verified_at, attempt_count, expires_at > NOW() AS valid
          FROM email_verifications WHERE id = ? AND email = ? AND purpose = 'reset_password' FOR UPDATE");
        $lookup->execute([$id, $address]);
        $row = $lookup->fetch();

        if (!$user || $user['status'] !== 'active' || !$row || $row['verified_at'] !== null ||
            !(int)$row['valid'] || (int)$row['attempt_count'] >= 5) {
            $pdo->commit();
            return false;
        }
        if (!hash_equals($row['code'], reset_fingerprint($token, $user['password_hash']))) {
            $pdo->prepare('UPDATE email_verifications SET attempt_count = attempt_count + 1 WHERE id = ?')->execute([$id]);
            $pdo->commit();
            return false;
        }
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$user['id']]);
        $pdo->prepare("UPDATE email_verifications SET verified_at = NOW()
          WHERE email = ? AND purpose = 'reset_password' AND verified_at IS NULL")->execute([$address]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}
