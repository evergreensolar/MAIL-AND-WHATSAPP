<?php
// Run: php tests/connect_test.php   (fake Graph API on localhost; no database)
define('APP', true);
define('ROOT', dirname(__DIR__));
require __DIR__ . '/../inc/helpers.php';
require __DIR__ . '/../inc/whatsapp.php';

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
}

check('scope wabas: unique, only WhatsApp scopes', wa_scope_wabas(['granular_scopes' => [
    ['scope' => 'whatsapp_business_management', 'target_ids' => ['1', '2']], ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['2']],
    ['scope' => 'ads_management', 'target_ids' => ['9']]]]) === ['1', '2']);
check('scope wabas: none', wa_scope_wabas([]) === []);

$port = random_int(20000, 40000);
$log = sys_get_temp_dir() . '/fake_meta_calls.log';
@unlink($log);
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake_meta.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
putenv("WA_GRAPH_BASE=http://127.0.0.1:$port/");
$err = function (callable $f) { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };

[$appId, $numbers] = wa_discover('EAAtoken', 'appsecret');
check('discover: app id', $appId === '555');
check('discover: number found with WABA name', count($numbers) === 1 && $numbers[0]['phone_number_id'] === '222'
    && $numbers[0]['waba_id'] === '111' && $numbers[0]['waba_name'] === 'Solar WABA' && $numbers[0]['display'] === '+91 90000 00000');
check('discover: wrong app secret explained', str_contains($err(fn() => wa_discover('EAAtoken', 'wrong')), 'App secret does not belong'));
check('discover: bad token explained', str_contains($err(fn() => wa_discover('nope', 'appsecret')), 'not valid'));

$acc = ['token' => 'EAAtoken', 'secret' => 'appsecret', 'waba_id' => '111', 'verify_token' => 'vt123'];
check('connect webhook: both calls accepted', $err(fn() => wa_connect_webhook($acc, 'https://x.test/webhooks/whatsapp')) === '');
$calls = (string) file_get_contents($log);
check('connect: app-level URL + messages field', str_contains($calls, 'POST /555/subscriptions {"object":"whatsapp_business_account","callback_url":"https://x.test/webhooks/whatsapp","verify_token":"vt123","fields":"messages"}'));
check('connect: WABA override URL', str_contains($calls, 'POST /111/subscribed_apps {"override_callback_uri":"https://x.test/webhooks/whatsapp","verify_token":"vt123"}'));

proc_terminate($srv);
echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
