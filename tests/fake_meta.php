<?php
// Stand-in Graph API for tests/connect_test.php (php -S). Not deployed.
const TOKEN = 'EAAtoken';
const SECRET = 'appsecret';
header('Content-Type: application/json');
$path = preg_replace('#^/v[\d.]+/#', '/', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
$auth = substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$log = sys_get_temp_dir() . '/fake_meta_calls.log';
file_put_contents($log, $_SERVER['REQUEST_METHOD'] . " $path " . json_encode($body, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
$fail = function (string $m) {
    http_response_code(400);
    exit(json_encode(['error' => ['code' => 190, 'message' => $m]]));
};

if ($path === '/debug_token') {
    echo json_encode(['data' => ['is_valid' => $q['input_token'] === TOKEN, 'app_id' => '555',
        'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['111']], ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['111']], ['scope' => 'business_management', 'target_ids' => ['999']]]]]);
} elseif ($path === '/555' && isset($q['appsecret_proof'])) {
    hash_equals(hash_hmac('sha256', TOKEN, SECRET), $q['appsecret_proof']) ? print('{"name":"My App","id":"555"}') : $fail('Invalid appsecret_proof');
} elseif ($path === '/111') {
    echo '{"name":"Solar WABA","id":"111"}';
} elseif ($path === '/111/phone_numbers') {
    echo '{"data":[{"id":"222","display_phone_number":"+91 90000 00000","verified_name":"Solar Co","quality_rating":"GREEN"}]}';
} elseif ($path === '/555/subscriptions') {
    $auth === '555|' . SECRET ? print('{"success":true}') : $fail('needs app token');
} elseif ($path === '/111/subscribed_apps') {
    $auth === TOKEN && !empty($body['override_callback_uri']) ? print('{"success":true}') : $fail('bad subscribe');
} else {
    $fail("unknown $path");
}
