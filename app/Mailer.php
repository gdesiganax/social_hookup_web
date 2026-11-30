<?php

declare(strict_types=1);

/**
 * Minimal SMTP mailer (no external dependencies).
 *
 * Configured through MAIL_* environment variables (see config/config.php).
 * Supports STARTTLS ("tls"), implicit TLS ("ssl") and plain connections
 * ("none"), with AUTH LOGIN when a username is set.
 */

function mail_is_configured(): bool
{
    return trim((string) config_value('mail.host', '')) !== ''
        && filter_var(mail_from_address(), FILTER_VALIDATE_EMAIL) !== false;
}

function mail_from_address(): string
{
    $from = trim((string) config_value('mail.from_address', ''));
    if ($from === '') {
        $from = trim((string) config_value('mail.username', ''));
    }
    return $from;
}

/**
 * Sends a plain-text + HTML email. Throws RuntimeException on failure.
 *
 * @param string[] $recipients
 */
function smtp_send(array $recipients, string $subject, string $textBody, string $htmlBody = ''): void
{
    $recipients = array_values(array_unique(array_filter(array_map('trim', $recipients), function ($email) {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    })));
    if (!$recipients) {
        throw new RuntimeException('No valid email recipients.');
    }
    if (!mail_is_configured()) {
        throw new RuntimeException('Mail is not configured (MAIL_HOST / MAIL_FROM_ADDRESS).');
    }

    $host = trim((string) config_value('mail.host'));
    $port = (int) config_value('mail.port', 587);
    $encryption = strtolower((string) config_value('mail.encryption', 'tls'));
    $username = (string) config_value('mail.username', '');
    $password = (string) config_value('mail.password', '');
    $from = mail_from_address();
    $fromName = (string) config_value('mail.from_name', 'HookUp');

    $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
    ]]);
    $socket = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        throw new RuntimeException('SMTP connection failed: ' . $errstr);
    }
    stream_set_timeout($socket, 15);

    try {
        smtp_expect($socket, [220]);
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        smtp_command($socket, 'EHLO ' . $ehloHost, [250]);

        if ($encryption === 'tls') {
            smtp_command($socket, 'STARTTLS', [220]);
            $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (!@stream_socket_enable_crypto($socket, true, $crypto)) {
                throw new RuntimeException('SMTP STARTTLS negotiation failed.');
            }
            smtp_command($socket, 'EHLO ' . $ehloHost, [250]);
        }

        if ($username !== '') {
            smtp_command($socket, 'AUTH LOGIN', [334]);
            smtp_command($socket, base64_encode($username), [334], true);
            smtp_command($socket, base64_encode($password), [235], true);
        }

        smtp_command($socket, 'MAIL FROM:<' . $from . '>', [250]);
        foreach ($recipients as $recipient) {
            smtp_command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        }
        smtp_command($socket, 'DATA', [354]);
        fwrite($socket, smtp_build_message($from, $fromName, $recipients, $subject, $textBody, $htmlBody) . "\r\n.\r\n");
        smtp_expect($socket, [250]);
        smtp_command($socket, 'QUIT', [221]);
    } finally {
        fclose($socket);
    }
}

function smtp_command($socket, string $command, array $expected, bool $secret = false): string
{
    fwrite($socket, $command . "\r\n");
    try {
        return smtp_expect($socket, $expected);
    } catch (RuntimeException $e) {
        // Never echo credentials back into logs.
        $shown = $secret ? '[credentials]' : preg_replace('/\s.*/', '', $command);
        throw new RuntimeException('SMTP ' . $shown . ' failed: ' . $e->getMessage());
    }
}

function smtp_expect($socket, array $expected): string
{
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        // Multi-line replies use "250-"; the last line uses "250 ".
        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }
    $code = (int) substr($response, 0, 3);
    if (!in_array($code, $expected, true)) {
        throw new RuntimeException(trim($response) !== '' ? trim($response) : 'no response');
    }
    return $response;
}

function smtp_encode_header(string $value): string
{
    return preg_match('/[^\x20-\x7E]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
}

function smtp_build_message(string $from, string $fromName, array $recipients, string $subject, string $text, string $html): string
{
    $boundary = 'b' . bin2hex(random_bytes(12));
    $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
    $headers = [
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'From: ' . smtp_encode_header($fromName) . ' <' . $from . '>',
        'To: ' . implode(', ', $recipients),
        'Subject: ' . smtp_encode_header($subject),
        'MIME-Version: 1.0',
    ];

    if ($html === '') {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body = chunk_split(base64_encode($text));
    } else {
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $body = '--' . $boundary . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . '--' . $boundary . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . '--' . $boundary . '--';
    }

    // Base64 bodies never contain a line that is just "." so no dot-stuffing
    // is needed.
    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

/**
 * Admin alert recipients: ADMIN_NOTIFICATION_EMAILS plus the Support email
 * saved in Admin > Settings.
 *
 * @return string[]
 */
function admin_notification_recipients(): array
{
    $emails = preg_split('/[,;\s]+/', (string) config_value('admin_notifications.emails', '')) ?: [];
    try {
        $emails[] = get_setting('support_email', '');
    } catch (Throwable $e) {
        // Settings table unavailable: fall back to the environment list only.
    }

    $valid = [];
    foreach ($emails as $email) {
        $email = strtolower(trim((string) $email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $valid[$email] = $email;
        }
    }
    return array_values($valid);
}

/**
 * Sends an admin alert. Never throws: a mail problem must not undo or block a
 * payment or withdrawal that has already been committed.
 *
 * @param array<string, string> $details label => value rows for the email body
 */
function notify_admins(string $subject, string $intro, array $details): bool
{
    $recipients = admin_notification_recipients();
    if (!$recipients || !mail_is_configured()) {
        error_log('Admin notification skipped (mail or recipients not configured): ' . $subject);
        return false;
    }

    $siteName = (string) config_value('app.name', 'HookUp');
    $text = $intro . "\n\n";
    $rows = '';
    foreach ($details as $label => $value) {
        $text .= $label . ': ' . $value . "\n";
        $rows .= '<tr><th align="left" style="padding:6px 12px 6px 0;color:#6b5961;font-weight:600;vertical-align:top">'
            . e((string) $label) . '</th><td style="padding:6px 0">' . e((string) $value) . '</td></tr>';
    }
    $text .= "\n-- " . $siteName . ' admin notifications';
    $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#2b1d24">'
        . '<p>' . e($intro) . '</p><table cellspacing="0" cellpadding="0">' . $rows . '</table>'
        . '<p style="color:#8a7a81;font-size:12px;margin-top:24px">' . e($siteName) . ' admin notifications</p></div>';

    try {
        smtp_send($recipients, '[' . $siteName . '] ' . $subject, $text, $html);
        return true;
    } catch (Throwable $e) {
        error_log('Admin notification failed (' . $subject . '): ' . $e->getMessage());
        return false;
    }
}

function admin_user_label(int $userId): string
{
    $stmt = db()->prepare(
        'SELECT u.email, p.display_name, p.username FROM users u
         LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return 'User #' . $userId;
    }
    $name = trim((string) ($row['display_name'] ?? ''));
    $username = trim((string) ($row['username'] ?? ''));
    return trim(($name !== '' ? $name . ' ' : '') . ($username !== '' ? '(@' . $username . ') ' : '')
        . '<' . $row['email'] . '> #' . $userId);
}

function naira(float $amount): string
{
    return 'NGN ' . number_format($amount, 2);
}

function notify_admins_wallet_topup(string $reference): void
{
    $stmt = db()->prepare('SELECT * FROM wallet_topups WHERE reference = :reference LIMIT 1');
    $stmt->execute(['reference' => $reference]);
    $topup = $stmt->fetch();
    if (!$topup || $topup['status'] !== 'success') {
        return;
    }
    notify_admins('Payment received: wallet top-up ' . naira((float) $topup['amount']), 'A wallet top-up payment was verified with Paystack.', [
        'Type' => 'Wallet top-up',
        'Status' => 'Successful (verified)',
        'User' => admin_user_label((int) $topup['user_id']),
        'Wallet credit' => naira((float) $topup['amount']),
        'Processing fee' => naira((float) $topup['fee_amount']),
        'Amount charged' => naira((float) $topup['payable_amount']),
        'Reference' => (string) $topup['reference'],
        'Paid at' => local_datetime((string) ($topup['paid_at'] ?? ''), 'M j, Y g:ia T'),
    ]);
}

function notify_admins_withdrawal_request(int $withdrawalId): void
{
    $stmt = db()->prepare(
        'SELECT wr.*, wa.cash_balance, wa.pending_withdrawal FROM withdrawal_requests wr
         JOIN wallet_accounts wa ON wa.id = wr.wallet_account_id WHERE wr.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $withdrawalId]);
    $request = $stmt->fetch();
    if (!$request) {
        return;
    }
    notify_admins('Withdrawal requested: ' . naira((float) $request['amount']), 'A member requested a withdrawal. Review it in Admin > Payment Requests.', [
        'Type' => 'Withdrawal request',
        'Status' => ucfirst((string) $request['status']),
        'User' => admin_user_label((int) $request['user_id']),
        'Amount' => naira((float) $request['amount']),
        'Payout method' => (string) $request['payout_method'],
        'Payout details' => (string) $request['payout_details'],
        'Remaining cash balance' => naira((float) $request['cash_balance']),
        'Total pending withdrawal' => naira((float) $request['pending_withdrawal']),
        'Reference' => 'WR-' . (int) $request['id'],
        'Requested at' => local_datetime((string) $request['requested_at'], 'M j, Y g:ia T'),
        'Review' => url('admin/payment-requests.php'),
    ]);
}
