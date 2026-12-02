<?php
/*
 * First-run setup. Asks for the database login, creates the tables,
 * the first admin and writes config.php. Locks itself once config.php exists.
 */
define('INSTALLING', true);
require __DIR__ . '/inc/bootstrap.php';

// Shared hosting databases are always on "localhost". Refusing other hosts stops a stranger
// who opens install.php before you from pointing the app at a database they control.
const ALLOW_REMOTE_DB = false;

if (is_file(ROOT . '/config.php')) {
    http_response_code(403);
    exit('Already installed. <a href="index.php">Open the app</a>');
}

$checks = [
    'PHP 8.1 or newer' => PHP_VERSION_ID >= 80100,
    'PHP extension: imap' => extension_loaded('imap'),
    'PHP extension: pdo_mysql' => extension_loaded('pdo_mysql'),
    'PHP extension: openssl' => extension_loaded('openssl'),
    'PHP extension: curl' => extension_loaded('curl'),
    'PHP extension: mbstring' => extension_loaded('mbstring'),
    'PHP extension: iconv' => extension_loaded('iconv'),
    'App folder is writable (for config.php)' => is_writable(ROOT),
];
$ready = !in_array(false, $checks, true);

$v = [
    'db_host' => 'localhost', 'db_name' => '', 'db_user' => '',
    'company_name' => '', 'domain' => '', 'timezone' => date_default_timezone_get(),
    'admin_user' => 'admin', 'cpanel_user' => '',
    'imap_host' => 'localhost', 'smtp_host' => 'localhost',
];
// Hostinger runs mail on separate servers, not on this machine
if (str_contains(($_SERVER['HTTP_HOST'] ?? '') . gethostname(), 'hostinger') || str_contains((string) gethostname(), 'hstgr')) {
    $v['imap_host'] = 'imap.hostinger.com';
    $v['smtp_host'] = 'smtp.hostinger.com';
}
$errors = [];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($v as $k => $_) {
        $v[$k] = post($k);
    }
    $v['domain'] = strtolower($v['domain']);
    $dbPass = (string) ($_POST['db_pass'] ?? '');
    $adminPass = (string) ($_POST['admin_pass'] ?? '');

    $errors = settings_errors(['domain' => $v['domain'], 'timezone' => $v['timezone'], 'imap_host' => $v['imap_host'], 'smtp_host' => $v['smtp_host']]);
    if (!ALLOW_REMOTE_DB && !is_local($v['db_host'])) {
        $errors[] = 'Database host must be localhost (see ALLOW_REMOTE_DB in install.php).';
    }
    if ($v['db_name'] === '' || $v['db_user'] === '') {
        $errors[] = 'Database name and user are required.';
    }
    if ($v['company_name'] === '') {
        $errors[] = 'Company name is required.';
    }
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/', $v['admin_user'])) {
        $errors[] = 'Admin username: 3-64 letters/digits.';
    }
    if (strlen($adminPass) < 10 || $adminPass !== (string) ($_POST['admin_pass2'] ?? '')) {
        $errors[] = 'Admin password must be 10+ characters and match the confirmation.';
    }

    if (!$errors) {
        try {
            $CONFIG = [
                'db' => ['host' => $v['db_host'], 'name' => $v['db_name'], 'user' => $v['db_user'], 'pass' => $dbPass],
                'app_key' => base64_encode(random_bytes(32)),
            ];
            foreach (SCHEMA as $sql) {
                db()->exec($sql);
            }
            db()->prepare('INSERT INTO admins (username, password_hash, created_at) VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)')
                ->execute([$v['admin_user'], password_hash($adminPass, PASSWORD_DEFAULT)]);
            $token = post('cpanel_token');
            save_settings([
                'schema_version' => SCHEMA_VERSION,
                'company_name' => $v['company_name'],
                'domain' => $v['domain'],
                'timezone' => $v['timezone'],
                'imap_host' => $v['imap_host'], 'imap_port' => '993',
                'smtp_host' => $v['smtp_host'], 'smtp_port' => '465',
                'cpanel_host' => 'localhost',
                'cpanel_user' => $v['cpanel_user'],
                'cpanel_token' => $token !== '' ? encrypt_str($token) : '',
            ]);

            $php = "<?php\n// Written by install.php. Contains secrets: never commit or share this file.\nreturn "
                . var_export($CONFIG, true) . ";\n";
            if (file_put_contents(ROOT . '/config.php', $php, LOCK_EX) === false) {
                throw new RuntimeException('Could not write config.php. Check folder permissions.');
            }
            @chmod(ROOT . '/config.php', 0600);

            flash('Installed. Sign in as admin and create your first mailbox.');
            header('Location: index.php?page=admin_login');
            exit;
        } catch (PDOException $e) {
            $errors[] = 'Database connection failed: ' . $e->getMessage();
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

page_start('Install', 'none');
?>
<div class="card wide">
  <h1>Office Mail setup</h1>
  <p class="muted">Create a MySQL database and user in cPanel → <em>MySQL Database Wizard</em> first, then fill this in.</p>

  <ul class="checks">
    <?php foreach ($checks as $label => $ok): ?>
      <li class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? '✓' : '✗' ?> <?= e($label) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php if (!$ready): ?>
    <div class="note error">Fix the items marked ✗ first. In cPanel → <em>Select PHP Version</em>, choose PHP 8.1, 8.2 or 8.3 and tick the missing extensions. Hostinger: hPanel → Advanced → PHP Configuration → PHP extensions.</div>
  <?php else: ?>

  <?php foreach ($errors as $err): ?><div class="note error" role="alert"><?= e($err) ?></div><?php endforeach; ?>

  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <fieldset>
      <legend>1. Database</legend>
      <label>Database host <input name="db_host" required value="<?= e($v['db_host']) ?>"></label>
      <label>Database name <input name="db_name" required value="<?= e($v['db_name']) ?>" placeholder="cpaneluser_mail"></label>
      <label>Database username <input name="db_user" required value="<?= e($v['db_user']) ?>" placeholder="cpaneluser_mailuser"></label>
      <label>Database password <input name="db_pass" type="password"></label>
    </fieldset>
    <fieldset>
      <legend>2. Company</legend>
      <label>Company name <input name="company_name" required value="<?= e($v['company_name']) ?>"></label>
      <label>Mail domain <input name="domain" required value="<?= e($v['domain']) ?>" placeholder="yourcompany.com"></label>
      <label>Timezone <input name="timezone" required value="<?= e($v['timezone']) ?>" placeholder="Asia/Dhaka or Asia/Kolkata"></label>
      <label>Incoming mail server (IMAP) <input name="imap_host" required value="<?= e($v['imap_host']) ?>"></label>
      <label>Outgoing mail server (SMTP) <input name="smtp_host" required value="<?= e($v['smtp_host']) ?>"></label>
      <p class="muted small">cPanel: localhost. Hostinger: imap.hostinger.com / smtp.hostinger.com.</p>
    </fieldset>
    <fieldset>
      <legend>3. Admin account (for this app)</legend>
      <label>Admin username <input name="admin_user" required value="<?= e($v['admin_user']) ?>"></label>
      <label>Admin password (10+ characters) <input name="admin_pass" type="password" required minlength="10" autocomplete="new-password"></label>
      <label>Confirm admin password <input name="admin_pass2" type="password" required minlength="10" autocomplete="new-password"></label>
    </fieldset>
    <fieldset>
      <legend>4. cPanel API (lets the app create mailboxes) — optional. Leave empty on Hostinger: create mailboxes in hPanel → Emails</legend>
      <label>cPanel username <input name="cpanel_user" value="<?= e($v['cpanel_user']) ?>"></label>
      <label>cPanel API token <input name="cpanel_token" type="password" placeholder="cPanel → Security → Manage API Tokens → Create"></label>
    </fieldset>
    <button class="btn primary">Install</button>
  </form>
  <?php endif; ?>
</div>
<?php page_end();
