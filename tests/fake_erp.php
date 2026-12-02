<?php
// Stand-in ERP for tests/leadbot_test.php (php -S). Not deployed.
header('Content-Type: application/json');
$body = json_decode((string) file_get_contents('php://input'), true);
switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
    case '/ok':
        echo json_encode(['data' => ['inquiry_no' => 'INQ-1001'], 'got' => $body, 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '']);
        break;
    case '/auth': // echoes what the app sent, so the test can see header + body
        echo json_encode(['inquiry_no' => ($_SERVER['HTTP_AUTHORIZATION'] ?? '-') . '|' . ($body['property_type'] ?? '-') . '|' . ($body['pincode'] ?? '-')]);
        break;
    case '/fail':
        http_response_code(500);
        echo '{"error":"database down"}';
        break;
    default:
        echo '{"status":"ok"}';
}
