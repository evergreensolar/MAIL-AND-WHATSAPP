<?php
// Run: php tests/selfcheck.php   (checks the pure logic; no mail server or DB needed)
define('APP', true);
require __DIR__ . '/../inc/helpers.php';
require __DIR__ . '/../inc/imap.php';
require __DIR__ . '/../inc/send.php';

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
}

check('parse_rcpts mixed', parse_rcpts('A@x.com, Bob <b@x.com>; a@x.com') === ['a@x.com', 'b@x.com']);
try { parse_rcpts("evil@x.com\r\nBcc: z@y.com"); check('parse_rcpts rejects header injection', false); }
catch (InvalidArgumentException) { check('parse_rcpts rejects header injection', true); }

$raw = build_message('me@x.com', 'রহিম', ['a@x.com'], [], "Hi\r\nBcc: z@y.com", "line1\nline2", []);
check('subject has no injected header', !preg_match('/^Bcc:/mi', $raw));
check('utf-8 name is encoded', str_contains($raw, 'From: =?UTF-8?B?'));
check('body decodes back', str_contains(base64_decode(substr($raw, strpos($raw, "\r\n\r\n") + 4)), "line1\r\nline2"));

$raw = build_message('me@x.com', '', ['a@x.com'], ['c@x.com'], 'S', 'T', [['name' => 'রিপোর্ট.pdf', 'type' => 'application/pdf', 'data' => 'PDF']]);
check('multipart with closing boundary', preg_match('/boundary="([^"]+)"/', $raw, $mm) && str_ends_with($raw, "--{$mm[1]}--\r\n"));
check('utf-8 filename*', str_contains($raw, "filename*=UTF-8''" . rawurlencode('রিপোর্ট.pdf')));
check('cc header', str_contains($raw, "\r\nCc: c@x.com\r\n"));

check('settings ok', settings_errors(['domain' => 'company.com', 'timezone' => 'Asia/Dhaka', 'imap_port' => '993']) === []);
check('settings bad domain', count(settings_errors(['domain' => 'not a domain'])) === 1);

check('hdr decodes', hdr('=?UTF-8?B?' . base64_encode('কোম্পানি') . '?=') === 'কোম্পানি');
check('who strips address', who('Rahim Uddin <r@x.com>') === 'Rahim Uddin' && who('<r@x.com>') === 'r@x.com');
check('latin1 -> utf8', to_utf8("caf\xe9", 'ISO-8859-1') === 'café');
check('unknown charset survives', is_string(to_utf8('abc', 'x-made-up')));
check('html_to_text', html_to_text('<p>Hi&amp;bye</p><script>x</script><br>end') === "Hi&bye\n\nend");

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
