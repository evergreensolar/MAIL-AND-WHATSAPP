<?php
/*
 * Background worker. cPanel → Cron Jobs, every minute:
 *   /usr/local/bin/php /home/CPANELUSER/inbox.yourcompany.com/cron.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('NO_SESSION', true);
require __DIR__ . '/inc/bootstrap.php';

// One run at a time: a slow run must not overlap the next minute's run
$lock = fopen(sys_get_temp_dir() . '/officemail-cron-' . md5(ROOT) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit;
}

// A run that crashed mid-event leaves it 'working'; give it back after 10 minutes
db()->prepare("UPDATE wa_events SET status = 'new' WHERE status = 'working' AND locked_at < ?")->execute([time() - 600]);

$ids = db()->query("SELECT id FROM wa_events WHERE status = 'new' ORDER BY id LIMIT 500")->fetchAll(PDO::FETCH_COLUMN);
foreach ($ids as $id) {
    wa_run_event((int) $id);
}

// ERP was down: retry failed leads every 10 minutes, 5 tries
$leads = db()->prepare("SELECT id FROM wa_leads WHERE status = 'erp_failed' AND erp_attempts < 5 AND updated_at < ?");
$leads->execute([time() - 600]);
foreach ($leads->fetchAll(PDO::FETCH_COLUMN) as $id) {
    try {
        lead_push((int) $id);
    } catch (RuntimeException $e) {
        error_log('lead retry ' . $id . ': ' . $e->getMessage());
    }
}

// Keep the queue table small
db()->prepare("DELETE FROM wa_events WHERE status = 'done' AND received_at < ?")->execute([time() - 30 * 86400]);
