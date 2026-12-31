<?php

declare(strict_types=1);

function send_verification_code(string $email, string $code): bool
{
    // TODO: Wire PHPMailer with Hostinger SMTP settings in a local-only config.
    return mail($email, '驗證碼', '您的驗證碼是：' . $code);
}

/** Send a single-use link to the address saved on the user's account. */
function send_password_reset_link(string $email, int $id, string $token): bool
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $id < 1 || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return false;
    }
    // Fixed first-party origin, not an untrusted HTTP Host header.
    // The token is in the URL fragment so it is not sent in HTTP access logs.
    $link = 'https://workday.jinghong.pw/login.php?mode=reset#' . $id . '.' . $token;
    $subject = '=?UTF-8?B?' . base64_encode('工作天數系統｜重設密碼') . '?=';
    $body = "您好：\r\n\r\n請點選以下連結自行設定新密碼。連結 15 分鐘內有效，且只能使用一次。\r\n\r\n"
        . $link . "\r\n\r\n如果不是您提出的申請，請忽略這封信，原密碼不會被變更。";
    return mail($email, $subject, $body, "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit");
}
