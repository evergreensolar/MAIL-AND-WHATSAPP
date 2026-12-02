<?php
declare(strict_types=1);

define('APP', true);
define('ROOT', dirname(__DIR__));

require __DIR__ . '/helpers.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/imap.php';
require __DIR__ . '/send.php';
require __DIR__ . '/cpanel.php';

start_session();
security_headers();

if (!defined('INSTALLING')) {
    if (!is_file(ROOT . '/config.php')) {
        header('Location: install.php');
        exit;
    }
    $CONFIG = require ROOT . '/config.php';
    date_default_timezone_set(setting('timezone', 'UTC') ?: 'UTC');
}
