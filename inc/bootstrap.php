<?php
declare(strict_types=1);

define('APP', true);
define('ROOT', dirname(__DIR__));

require __DIR__ . '/helpers.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/imap.php';
require __DIR__ . '/send.php';
require __DIR__ . '/cpanel.php';
require __DIR__ . '/whatsapp.php';
require __DIR__ . '/leadbot.php';

if (!defined('NO_SESSION')) { // webhooks and cron have no browser session
    start_session();
}
security_headers();

if (!defined('INSTALLING')) {
    if (!is_file(ROOT . '/config.php')) {
        header('Location: install.php');
        exit;
    }
    $CONFIG = require ROOT . '/config.php';
    // New tables after an update are created on the first request (all statements are IF NOT EXISTS)
    if (setting('schema_version') !== SCHEMA_VERSION) {
        foreach (SCHEMA as $sql) {
            db()->exec($sql);
        }
        save_settings(['schema_version' => SCHEMA_VERSION]);
    }
    date_default_timezone_set(setting('timezone', 'UTC') ?: 'UTC');
}
