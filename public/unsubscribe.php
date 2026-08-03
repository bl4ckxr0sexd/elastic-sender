<?php

declare(strict_types=1);

/**
 * Public one-click unsubscribe endpoint.
 *
 * Referenced by the List-Unsubscribe header (and any visible {unsubscribe_url}
 * link in the body). Handles:
 *   - GET  : a person clicking the link in an email client / browser.
 *   - POST : RFC 8058 one-click unsubscribe (List-Unsubscribe-Post) sent
 *            automatically by Gmail/Apple Mail etc.
 *
 * Expects query/body params:  e = recipient email,  t = HMAC token.
 * The token is verified with UNSUBSCRIBE_SECRET so nobody can unsubscribe an
 * arbitrary address. On success the address is added to email_suppressions and
 * will be skipped at both enqueue and send time.
 *
 * Deploy this behind your public web root (Cloudways: public_html/). The
 * UNSUBSCRIBE_URL in .env must resolve to this script.
 */

use ElasticSender\Unsubscribe;

/** @var array{0: \ElasticSender\Config, 1: \PDO} $boot */
$boot = require __DIR__ . '/../bootstrap.php';
[$config, $pdo] = $boot;

$unsub = Unsubscribe::fromConfig($config);

$email = isset($_REQUEST['e']) ? trim((string) $_REQUEST['e']) : '';
$token = isset($_REQUEST['t']) ? trim((string) $_REQUEST['t']) : '';

$respond = static function (int $status, string $message): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Unsubscribe</title>'
        . '<div style="font-family:system-ui,Arial,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;line-height:1.5">'
        . $message
        . '</div>';
};

if ($email === '' || $token === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $respond(400, '<h1>Invalid request</h1><p>This unsubscribe link is missing or malformed.</p>');
    exit;
}

if (!$unsub->verify($email, $token)) {
    $respond(403, '<h1>Invalid link</h1><p>This unsubscribe link could not be verified.</p>');
    exit;
}

// Idempotent insert into the suppression list.
$stmt = $pdo->prepare(
    "INSERT INTO email_suppressions (email, reason)
     VALUES (:email, 'unsubscribe')
     ON DUPLICATE KEY UPDATE reason = reason"
);
$stmt->execute([':email' => strtolower($email)]);

// RFC 8058 one-click POST expects a simple 200 with no interactive content.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unsubscribed';
    exit;
}

$respond(
    200,
    '<h1>You have been unsubscribed</h1>'
    . '<p><strong>' . htmlspecialchars($email, ENT_QUOTES) . '</strong> will no longer receive these emails.</p>'
);
