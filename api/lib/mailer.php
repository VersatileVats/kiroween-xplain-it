<?php
declare(strict_types=1);

/**
 * Outgoing email. MAIL_TRANSPORT=mail (default) sends through PHP mail() from MAIL_FROM;
 * MAIL_TRANSPORT=file writes each message under logs/mail/ for local development.
 * Messages are multipart/alternative (plain text + HTML), base64 encoded, UTF-8.
 * mail_send() never throws and never logs the recipient, the subject or the body.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app_log.php';

/** True when a header value has no line breaks or NUL bytes (header injection guard). */
function mail_header_safe(string $value): bool
{
    return preg_match('/[\r\n\0]/', $value) !== 1;
}

/** RFC 2047 encode a header value when it is not plain printable ASCII. */
function mail_encode_header(string $value): string
{
    return preg_match('/[^\x20-\x7E]/', $value) === 1
        ? '=?UTF-8?B?' . base64_encode($value) . '?='
        : $value;
}

/** "Name" <address>, with the name quoted (ASCII) or encoded (non-ASCII). */
function mail_format_address(string $name, string $address): string
{
    if ($name === '') {
        return $address;
    }
    $shown = preg_match('/[^\x20-\x7E]/', $name) === 1
        ? mail_encode_header($name)
        : '"' . addcslashes($name, '"\\') . '"';
    return $shown . ' <' . $address . '>';
}

/**
 * Build the headers and the MIME body. Pure.
 *
 * @return array{headers: array<string,string>, body: string}
 */
function mail_build(string $from, string $fromName, string $html, string $text): array
{
    $boundary = 'xit_' . bin2hex(random_bytes(12));
    $part = static fn(string $type, string $content): string =>
        '--' . $boundary . "\r\n"
        . 'Content-Type: ' . $type . "; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($content), 76, "\r\n");

    return [
        'headers' => [
            'From' => mail_format_address($fromName, $from),
            'MIME-Version' => '1.0',
            'Content-Type' => 'multipart/alternative; boundary="' . $boundary . '"',
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
        ],
        'body' => "This is a multi-part message in MIME format.\r\n\r\n"
            . $part('text/plain', $text)
            . $part('text/html', $html)
            . '--' . $boundary . "--\r\n",
    ];
}

/** Send through PHP mail(). False when MAIL_FROM is missing or mail() reports failure. */
function mail_send_php(string $to, string $subject, string $html, string $text): bool
{
    $from = config_mail_from();
    if ($from === null || !function_exists('mail')) {
        app_log('mail', 'not_configured', ['missing' => $from === null ? 'MAIL_FROM' : 'mail()']);
        return false;
    }
    $msg = mail_build($from, config_mail_from_name(), $html, $text);
    // Envelope sender so bounces and SPF checks use the same mailbox (Hostinger requires it).
    $params = preg_match('/\A[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\z/', $from) === 1 ? '-f' . $from : '';
    return @mail($to, mail_encode_header($subject), $msg['body'], $msg['headers'], $params);
}

/** Development transport: write the HTML and text versions under logs/mail/ (deny-all folder). */
function mail_write_file(string $to, string $subject, string $html, string $text, string $purpose): bool
{
    $dir = dirname(config_app_log_path()) . DIRECTORY_SEPARATOR . 'mail';
    app_log_prepare_dir($dir);
    if (!is_dir($dir)) {
        return false;
    }
    $base = $dir . DIRECTORY_SEPARATOR . date('Ymd-His') . '-' . preg_replace('/[^a-z_]/', '', $purpose)
        . '-' . bin2hex(random_bytes(3));
    $meta = 'To: ' . $to . "\nSubject: " . $subject . "\n";
    $okHtml = @file_put_contents($base . '.html', '<!-- ' . str_replace('--', '- -', $meta) . "-->\n" . $html) !== false;
    $okText = @file_put_contents($base . '.txt', $meta . "\n" . $text) !== false;
    return $okHtml && $okText;
}

/**
 * Send one message. $purpose is a short label for the log (e.g. verify_email).
 *
 * @param callable(string,string,string,string):bool|null $transport test override (to, subject, html, text)
 */
function mail_send(string $to, string $subject, string $html, string $text, string $purpose, ?callable $transport = null): bool
{
    if (!mail_header_safe($to) || !mail_header_safe($subject) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        app_log('mail', 'rejected', ['purpose' => $purpose]);
        return false;
    }
    $via = $transport !== null ? 'custom' : config_mail_transport();
    try {
        if ($transport !== null) {
            $ok = (bool) $transport($to, $subject, $html, $text);
        } elseif ($via === 'file') {
            $ok = mail_write_file($to, $subject, $html, $text, $purpose);
        } else {
            $ok = mail_send_php($to, $subject, $html, $text);
        }
    } catch (Throwable $e) {
        $ok = false;
    }
    app_log('mail', $ok ? 'sent' : 'failed', ['purpose' => $purpose, 'transport' => $via]);
    return $ok;
}
