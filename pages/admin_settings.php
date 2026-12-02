<?php
defined('APP') or exit;

$fields = [
    'company_name' => 'Company name',
    'domain' => 'Main mail domain',
    'timezone' => 'Timezone',
    'imap_host' => 'IMAP host',
    'imap_port' => 'IMAP port',
    'smtp_host' => 'SMTP host',
    'smtp_port' => 'SMTP port',
    'cpanel_host' => 'cPanel host',
    'cpanel_user' => 'cPanel username',
];
$defaults = ['imap_host' => 'localhost', 'imap_port' => '993', 'smtp_host' => 'localhost', 'smtp_port' => '465', 'cpanel_host' => 'localhost'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'settings') {
        $s = [];
        foreach ($fields as $k => $_) {
            $s[$k] = post($k);
        }
        $s['domain'] = strtolower($s['domain']);
        $errors = settings_errors($s);
        if ($errors) {
            flash(implode(' ', $errors), 'error');
        } else {
            if (post('cpanel_token') !== '') {
                $s['cpanel_token'] = encrypt_str(post('cpanel_token'));
            }
            save_settings($s);
            flash('Settings saved.');
        }
    } else {
        $st = db()->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $st->execute([$_SESSION['admin_id']]);
        $new = (string) ($_POST['new'] ?? '');
        if (!password_verify((string) ($_POST['current'] ?? ''), (string) $st->fetchColumn())) {
            flash('Current password is wrong.', 'error');
        } elseif (strlen($new) < 10 || $new !== (string) ($_POST['confirm'] ?? '')) {
            flash('New password must be 10+ characters and match the confirmation.', 'error');
        } else {
            db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $_SESSION['admin_id']]);
            flash('Admin password changed.');
        }
    }
    redirect(['page' => 'admin_settings']);
}

// Live check of the cPanel connection on every visit
$apiStatus = '';
try {
    cpanel('list_pops', ['domain' => array_key_first(domain_list())]);
    $apiStatus = 'ok';
} catch (RuntimeException $e) {
    $apiStatus = $e->getMessage();
}

page_start('Settings', 'admin');
?>
<div class="grid2">
<form class="card" method="post">
  <h1>Settings</h1>
  <?= csrf_field() ?><input type="hidden" name="action" value="settings">
  <?php foreach ($fields as $k => $label): ?>
    <label><?= e($label) ?> <input name="<?= e($k) ?>" required value="<?= e(setting($k, $defaults[$k] ?? '')) ?>"></label>
  <?php endforeach; ?>
  <label>cPanel API token <input name="cpanel_token" type="password" autocomplete="off" placeholder="<?= setting('cpanel_token') !== '' ? '•••••• saved — leave empty to keep' : 'cPanel → Security → Manage API Tokens' ?>"></label>
  <div class="note <?= $apiStatus === 'ok' ? 'ok' : 'error' ?>">cPanel connection: <?= e($apiStatus === 'ok' ? 'working' : $apiStatus) ?></div>
  <button class="btn primary">Save settings</button>
</form>

<form class="card" method="post">
  <h1>Admin password</h1>
  <?= csrf_field() ?><input type="hidden" name="action" value="password">
  <label>Current password <input type="password" name="current" required autocomplete="current-password"></label>
  <label>New password <input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
  <label>Confirm <input type="password" name="confirm" required minlength="10" autocomplete="new-password"></label>
  <button class="btn primary">Change password</button>
</form>
</div>
<?php page_end();
