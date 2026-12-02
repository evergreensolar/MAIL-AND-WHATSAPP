<?php
defined('APP') or exit;

$part = (string) ($_GET['part'] ?? '');
if (!preg_match('/^\d+(\.\d+)*$/', $part)) {
    http_response_code(400);
    exit('Bad request');
}
$m = mail_open();
select_folder($m, (string) ($_GET['folder'] ?? 'INBOX'));
$a = fetch_attachment($m, (int) ($_GET['uid'] ?? 0), $part);
imap_close($m);
if (!$a) {
    http_response_code(404);
    exit('Attachment not found');
}

// Always a download, never rendered inline: attachments are untrusted.
header('Content-Type: application/octet-stream');
header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^\w.\-]/', '_', $a['name']) . "\"; filename*=UTF-8''" . rawurlencode($a['name']));
header('Content-Length: ' . strlen($a['data']));
echo $a['data'];
