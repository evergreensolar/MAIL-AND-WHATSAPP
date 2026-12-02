<?php
/*
 * Meta WhatsApp webhook: https://<your app>/webhooks/whatsapp
 * GET  = verification handshake. POST = events (signature-checked, queued, answered 200 at once).
 */
define('NO_SESSION', true);
require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // PHP turns "hub.mode" into "hub_mode"
    $token = (string) ($_GET['hub_verify_token'] ?? '');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $token !== '' && wa_verify_token_ok($token)) {
        echo (string) ($_GET['hub_challenge'] ?? '');
    } else {
        http_response_code(403);
        echo 'Forbidden';
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = (string) file_get_contents('php://input');
if (strlen($raw) > 5 * 1024 * 1024) {
    http_response_code(413);
    exit;
}
if (!wa_signature_ok($raw, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))) {
    http_response_code(401);
    echo 'Bad signature';
    exit;
}

$id = wa_queue_event($raw);
echo 'OK';

// Answer Meta now, then keep working in the same request when the server allows it.
// Without these functions the cron job picks the event up within a minute.
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} else {
    exit;
}
ignore_user_abort(true);
wa_run_event($id);
