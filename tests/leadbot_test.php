<?php
// Run: php tests/leadbot_test.php   (starts a fake ERP on localhost; no database needed)
define('APP', true);
define('ROOT', dirname(__DIR__));
require __DIR__ . '/../inc/helpers.php';
require __DIR__ . '/../inc/whatsapp.php';
require __DIR__ . '/../inc/leadbot.php';
$CONFIG = ['app_key' => base64_encode(random_bytes(32))];

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
}

/* encryption */
$enc = encrypt_str('tok€n');
check('encrypt round-trip', decrypt_str($enc) === 'tok€n' && decrypt_str(encrypt_str('')) === '');
$raw = base64_decode($enc); $raw[30] = chr(ord($raw[30]) ^ 1);
check('tampered ciphertext is rejected', decrypt_str(base64_encode($raw)) === '' && decrypt_str('junk') === '');

/* templating */
check('fill plain', lead_fill('Hi {{name}}, no. {{ inquiry_no }}', ['name' => 'Rahim', 'inquiry_no' => 'A1']) === 'Hi Rahim, no. A1');
check('fill missing var is empty', lead_fill('{{nope}}x', []) === 'x');
$body = lead_fill(LEAD_DEFAULTS['erp_body'], ['name' => "Ra\"him\n", 'bill' => '2500', 'property_type' => 'Home'], true);
$d = json_decode($body, true);
check('fill json: quotes/newline stay valid JSON', is_array($d) && $d['name'] === "Ra\"him\n" && $d['monthly_bill'] === '2500');
check('fill json: no injection of extra keys', !isset(json_decode(lead_fill('{"a":"{{x}}"}', ['x' => '","admin":"1'], true), true)['admin']));

/* json path */
check('path nested', json_path(['data' => ['id' => 7]], 'data.id') === 7);
check('path missing', json_path(['data' => []], 'data.id') === null);
check('path on scalar', json_path(['a' => 'x'], 'a.b') === null);

/* flow json */
$flow = json_decode(lead_flow_json(), true);
check('flow json valid', is_array($flow) && $flow['version'] === '7.3');
$screen = $flow['screens'][0];
check('flow screen id matches what the bot opens', $screen['id'] === 'LEAD_FORM' && $screen['terminal'] === true);
$form = $screen['layout']['children'][1]['children'];
$names = array_column(array_filter($form, fn($c) => $c['type'] === 'TextInput'), 'name');
check('flow has exactly the 5 fields', $names === LEAD_FIELDS);
$payload = end($form)['on-click-action']['payload'];
check('flow submit returns every field', array_keys($payload) === LEAD_FIELDS && $payload['pincode'] === '${form.pincode}');
check('email optional, rest required', array_column(array_filter($form, fn($c) => $c['type'] === 'TextInput'), 'required', 'name')
    === ['name' => true, 'phone' => true, 'email' => false, 'bill' => true, 'pincode' => true]);

/* ERP call against a real local HTTP server */
$port = random_int(20000, 40000);
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake_erp.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$cfg = LEAD_DEFAULTS;
$cfg['erp_headers'] = encrypt_str("Authorization: Bearer k123\nbad header line");
$vars = ['property_type' => 'Commercial', 'name' => 'Anika', 'phone' => '9000000000', 'email' => 'a@x.com', 'bill' => '12000', 'pincode' => '700091', 'whatsapp' => '919000000000'];

$cfg['erp_url'] = "http://127.0.0.1:$port/ok";
$cfg['erp_ref_path'] = 'data.inquiry_no';
check('erp ok: inquiry number returned', lead_erp_call($cfg, $vars) === 'INQ-1001');

$c1 = $cfg;
$c1['erp_url'] = "http://127.0.0.1:$port/auth";
$c1['erp_ref_path'] = 'inquiry_no';
check('erp gets auth header + body fields', lead_erp_call($c1, $vars) === 'Bearer k123|Commercial|700091');

$err = fn(array $c) => (function () use ($c, $vars) { try { lead_erp_call($c, $vars); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } })();
$c2 = $cfg;
$c2['erp_url'] = "http://127.0.0.1:$port/fail";
check('erp 500 is an error with the reason', str_contains($err($c2), 'ERP HTTP 500') && str_contains($err($c2), 'database down'));
$c3 = $cfg;
$c3['erp_url'] = "http://127.0.0.1:$port/empty";
check('erp reply without the number is an error', str_contains($err($c3), 'has no "data.inquiry_no"'));
$c4 = $cfg;
$c4['erp_url'] = 'http://127.0.0.1:1/nothing';
check('erp unreachable is an error', str_contains($err($c4), 'ERP unreachable'));
$c5 = $cfg;
$c5['erp_body'] = '{"broken": {{name}}';
check('broken body template is caught before sending', $err($c5) === 'ERP body template is not valid JSON.');

proc_terminate($srv);

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
