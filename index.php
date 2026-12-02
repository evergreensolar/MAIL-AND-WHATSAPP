<?php
require __DIR__ . '/inc/bootstrap.php';

// page => who may open it: 0 anyone, 1 signed-in mail user, 2 signed-in admin
$routes = [
    'login' => 0, 'logout' => 0, 'admin_login' => 0, 'admin_logout' => 0,
    'mail' => 1, 'read' => 1, 'att' => 1, 'compose' => 1, 'delete' => 1, 'settings' => 1,
    'admin' => 2, 'admin_mailbox' => 2, 'admin_domains' => 2, 'admin_whatsapp' => 2, 'admin_wa_account' => 2, 'admin_wa_bot' => 2, 'admin_settings' => 2,
];

$page = (string) ($_GET['page'] ?? 'mail');
if (!isset($routes[$page])) {
    http_response_code(404);
    exit('Not found');
}
if (!empty($_SESSION['user']) && !managed_address($_SESSION['user'])) {
    unset($_SESSION['user'], $_SESSION['upass']); // their domain was removed from the app
}
if ($routes[$page] === 1 && empty($_SESSION['user'])) {
    redirect(['page' => 'login']);
}
if ($routes[$page] === 2 && empty($_SESSION['admin_id'])) {
    redirect(['page' => 'admin_login']);
}

try {
    require __DIR__ . "/pages/$page.php";
} catch (Throwable $e) {
    error_log((string) $e);
    $msg = $e instanceof PDOException ? 'Database error. Check the server error log.' : $e->getMessage();
    page_start('Error', $routes[$page] === 2 ? 'admin' : 'mail');
    echo '<div class="card"><div class="note error">' . e($msg) . '</div><p><a href="index.php">Back</a></p></div>';
    page_end();
}
