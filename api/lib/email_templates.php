<?php
declare(strict_types=1);

/**
 * Email templates in the site's look: paper background, white card with a 2px ink border and
 * hard shadow, the "xplain It" wordmark with the amber tag, and the code in an amber box.
 * Table layout with inline styles only, so Gmail, Outlook and Apple Mail render it the same.
 * Every dynamic value is escaped. Each message also has a plain-text version.
 */

const EMAIL_INK = '#141414';
const EMAIL_PAPER = '#FAF6EE';
const EMAIL_CARD = '#FFFFFF';
const EMAIL_AMBER = '#FFBE0B';
const EMAIL_MUTED = '#5A554C';
const EMAIL_FONT = "'Bricolage Grotesque', 'Segoe UI', Arial, Helvetica, sans-serif";
const EMAIL_MONO = "'JetBrains Mono', Consolas, 'Courier New', monospace";

function email_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/**
 * Render the shared layout.
 *
 * @param array{preheader:string,title:string,greeting:string,intro:list<string>,code:?string,outro:list<string>,action?:array{label:string,url:string}|null} $m
 *        plain-text fields; the layout escapes them. The optional `action` adds a button (http/https url only).
 * @return array{html:string,text:string}
 */
function email_render(array $m): array
{
    $p = static fn(string $t, string $extra = ''): string =>
        '<p style="margin:0 0 14px;font-family:' . email_h(EMAIL_FONT) . ';font-size:16px;line-height:1.55;color:'
        . EMAIL_INK . ';' . $extra . '">' . email_h($t) . '</p>';

    $intro = implode('', array_map(static fn(string $t): string => $p($t), $m['intro']));
    $outro = implode('', array_map(static fn(string $t): string => $p($t, 'font-size:14px;color:' . EMAIL_MUTED . ';'), $m['outro']));

    $codeBlock = '';
    if ($m['code'] !== null) {
        $codeBlock = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 20px;">'
            . '<tr><td style="background:' . EMAIL_AMBER . ';border:2px solid ' . EMAIL_INK . ';border-radius:10px;'
            . 'box-shadow:4px 4px 0 ' . EMAIL_INK . ';padding:14px 22px;font-family:' . email_h(EMAIL_MONO) . ';'
            . 'font-size:34px;line-height:1;font-weight:700;letter-spacing:8px;color:' . EMAIL_INK . ';">'
            . email_h($m['code']) . '</td></tr></table>';
    }

    // Optional button. Only http(s) links are rendered, anything else is dropped.
    $action = $m['action'] ?? null;
    if (is_array($action) && !preg_match('#^https?://#i', (string)($action['url'] ?? ''))) {
        $action = null;
    }
    $actionBlock = '';
    if (is_array($action)) {
        $actionBlock = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 20px;">'
            . '<tr><td style="background:' . EMAIL_AMBER . ';border:2px solid ' . EMAIL_INK . ';border-radius:10px;'
            . 'box-shadow:4px 4px 0 ' . EMAIL_INK . ';">'
            . '<a href="' . email_h((string)$action['url']) . '" style="display:inline-block;padding:12px 22px;font-family:'
            . email_h(EMAIL_FONT) . ';font-size:16px;font-weight:800;color:' . EMAIL_INK . ';text-decoration:none;">'
            . email_h((string)$action['label']) . '</a></td></tr></table>';
    }

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        . '<title>' . email_h($m['title']) . '</title>'
        . '<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500;12..96,800&amp;family=JetBrains+Mono:wght@700&amp;display=swap" rel="stylesheet">'
        . '</head><body style="margin:0;padding:0;background:' . EMAIL_PAPER . ';">'
        // Inbox preview line, hidden in the message itself.
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . email_h($m['preheader']) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . EMAIL_PAPER . ';">'
        . '<tr><td align="center" style="padding:32px 16px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">'
        // Wordmark, same shape as the site header.
        . '<tr><td style="padding:0 0 22px;">'
        . '<span style="display:inline-block;padding:7px 13px 8px;background:' . EMAIL_CARD . ';border:2px solid ' . EMAIL_INK
        . ';border-radius:8px;box-shadow:4px 4px 0 ' . EMAIL_INK . ';font-family:' . email_h(EMAIL_FONT)
        . ';font-size:24px;line-height:1;font-weight:800;letter-spacing:-1px;color:' . EMAIL_INK . ';">xplain '
        . '<span style="display:inline-block;padding:0 6px;background:' . EMAIL_AMBER . ';border:2px solid ' . EMAIL_INK
        . ';border-radius:6px;">It</span></span>'
        . '</td></tr>'
        // Card.
        . '<tr><td style="background:' . EMAIL_CARD . ';border:2px solid ' . EMAIL_INK . ';border-radius:10px;'
        . 'box-shadow:6px 6px 0 ' . EMAIL_INK . ';padding:28px 28px 16px;">'
        . '<h1 style="margin:0 0 16px;font-family:' . email_h(EMAIL_FONT) . ';font-size:26px;line-height:1.2;'
        . 'font-weight:800;letter-spacing:-0.5px;color:' . EMAIL_INK . ';">' . email_h($m['title']) . '</h1>'
        . $p($m['greeting'], 'font-weight:700;')
        . $intro . $codeBlock . $actionBlock . $outro
        . '</td></tr>'
        // Footer.
        . '<tr><td style="padding:20px 4px 0;font-family:' . email_h(EMAIL_FONT) . ';font-size:12px;line-height:1.5;color:'
        . EMAIL_MUTED . ';">xplain it! &middot; learn any concept in 30 seconds.<br>'
        . 'This is an automatic message. Replies to this address are not read.</td></tr>'
        . '</table></td></tr></table></body></html>';

    $text = $m['title'] . "\n" . str_repeat('=', mb_strlen($m['title'], 'UTF-8')) . "\n\n"
        . $m['greeting'] . "\n\n"
        . implode("\n\n", $m['intro']) . "\n\n"
        . ($m['code'] !== null ? '    ' . $m['code'] . "\n\n" : '')
        . (is_array($action) ? $action['label'] . ': ' . $action['url'] . "\n\n" : '')
        . implode("\n\n", $m['outro']) . "\n\n"
        . "--\nxplain it! - learn any concept in 30 seconds.\nThis is an automatic message. Replies to this address are not read.\n";

    return ['html' => $html, 'text' => $text];
}

/**
 * The code email for a purpose ('verify_email' or 'reset_password').
 *
 * @return array{subject:string,html:string,text:string}
 */
function email_code_message(string $purpose, string $username, string $code, int $minutes): array
{
    $expires = 'The code expires in ' . $minutes . ' minutes and works once.';
    if ($purpose === 'reset_password') {
        $subject = 'Your xplain it! password reset code';
        $m = [
            'preheader' => 'Your reset code is ' . $code . '. It expires in ' . $minutes . ' minutes.',
            'title' => 'Reset your password',
            'greeting' => 'Hi @' . $username . ',',
            'intro' => [
                'We got a request to reset the password for your xplain it! account.',
                'Enter this code in the Set a new password window:',
            ],
            'code' => $code,
            'outro' => [
                $expires,
                'Did not ask for this? Ignore this email. Your password stays the same, and nobody can change it without this code.',
            ],
        ];
    } else {
        $subject = $code . ' is your xplain it! verification code';
        $m = [
            'preheader' => 'Confirm your email to unlock your 100 starter credits.',
            'title' => 'Confirm your email',
            'greeting' => 'Hi @' . $username . ',',
            'intro' => [
                'Thanks for joining xplain it! Enter this code to confirm your email address.',
                'Your 100 starter credits land in your wallet as soon as you do.',
            ],
            'code' => $code,
            'outro' => [
                $expires,
                'Did not sign up? Ignore this email and the account will not be activated.',
            ],
        ];
    }
    return ['subject' => $subject] + email_render($m);
}

/**
 * Email to the Creator about a new collab request. Without an action URL the email says the
 * request is waiting in My Space.
 *
 * @return array{subject:string,html:string,text:string}
 */
function email_collab_request_message(
    string $creatorUsername,
    string $requesterUsername,
    string $explainerTitle,
    string $proposalExcerpt,
    string $deadline,
    ?string $actionUrl
): array {
    if (mb_strlen($proposalExcerpt, 'UTF-8') > 200) {
        $proposalExcerpt = mb_substr($proposalExcerpt, 0, 200, 'UTF-8');
    }
    $hasLink = $actionUrl !== null && preg_match('#^https?://#i', $actionUrl) === 1;
    $m = [
        'preheader' => '@' . $requesterUsername . ' wants to collaborate on "' . $explainerTitle . '". Answer by ' . $deadline . '.',
        'title' => 'New collab request',
        'greeting' => 'Hi @' . $creatorUsername . ',',
        'intro' => [
            '@' . $requesterUsername . ' asked to collaborate on your explainer "' . $explainerTitle . '".',
            'Their proposal: "' . $proposalExcerpt . '"',
            'Please accept or decline by ' . $deadline . '.',
        ],
        'code' => null,
        'outro' => [
            $hasLink
                ? 'If you do not answer by then, the request expires and the requester gets their frozen credits back.'
                : 'The request is waiting in My Space on the Collab Requests tab. If you do not answer by the deadline, it expires and the requester gets their frozen credits back.',
        ],
        'action' => $hasLink ? ['label' => 'Open the collab panel', 'url' => $actionUrl] : null,
    ];
    return ['subject' => '@' . $requesterUsername . ' wants to collaborate on "' . $explainerTitle . '"'] + email_render($m);
}

/**
 * Email to the Requester when a collab request expired and the frozen credits were refunded.
 *
 * @return array{subject:string,html:string,text:string}
 */
function email_collab_expired_message(string $requesterUsername, string $explainerTitle, string $deadline): array
{
    $m = [
        'preheader' => 'Your collab request expired and 10 credits were refunded.',
        'title' => 'Collab request expired',
        'greeting' => 'Hi @' . $requesterUsername . ',',
        'intro' => [
            'Your collab request for "' . $explainerTitle . '" got no answer before the deadline (' . $deadline . ').',
            '10 credits were refunded to your wallet.',
        ],
        'code' => null,
        'outro' => ['You can send a new request any time.'],
    ];
    return ['subject' => 'Your collab request for "' . $explainerTitle . '" expired'] + email_render($m);
}

/**
 * Email to the Requester when the Creator accepted the request. The Creator now finishes and
 * publishes the new version, so the email says what happens next.
 *
 * @return array{subject:string,html:string,text:string}
 */
function email_collab_accepted_message(
    string $requesterUsername,
    string $creatorUsername,
    string $explainerTitle,
    ?string $actionUrl
): array {
    $hasLink = $actionUrl !== null && preg_match('#^https?://#i', $actionUrl) === 1;
    $m = [
        'preheader' => '@' . $creatorUsername . ' accepted your collab request for "' . $explainerTitle . '".',
        'title' => 'Collab request accepted',
        'greeting' => 'Hi @' . $requesterUsername . ',',
        'intro' => [
            '@' . $creatorUsername . ' accepted your collab request for "' . $explainerTitle . '".',
            'Your 10 held credits were used to pay your half of the new version. @' . $creatorUsername . ' will now review and publish it.',
        ],
        'code' => null,
        'outro' => [
            'You will see the new version in the catalog and in your Collaborated tab once it is published.',
        ],
        'action' => $hasLink ? ['label' => 'Open My Space', 'url' => $actionUrl] : null,
    ];
    return ['subject' => '@' . $creatorUsername . ' accepted your collab request for "' . $explainerTitle . '"'] + email_render($m);
}
