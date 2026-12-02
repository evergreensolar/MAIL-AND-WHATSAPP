<?php
defined('APP') or exit;

$me = my_mailbox();
[$myLocal, $myDomain] = explode('@', $_SESSION['user'], 2);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'profile') {
            db()->prepare('INSERT INTO mailboxes (email, display_name, signature, created_at) VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), signature = VALUES(signature)')
                ->execute([$_SESSION['user'], mb_substr(post('display_name'), 0, 190), mb_substr(post('signature'), 0, 2000)]);
            flash('Profile saved.');
        } else {
            $cur = (string) ($_POST['current'] ?? '');
            $new = (string) ($_POST['new'] ?? '');
            if (!hash_equals(decrypt_str($_SESSION['upass']), $cur) || !imap_check_login($_SESSION['user'], $cur)) {
                throw new InvalidArgumentException('Current password is wrong.');
            }
            if (strlen($new) < 8 || $new !== (string) ($_POST['confirm'] ?? '')) {
                throw new InvalidArgumentException('New password must be 8+ characters and match the confirmation.');
            }
            cpanel('passwd_pop', ['email' => $myLocal, 'password' => $new, 'domain' => $myDomain]);
            $_SESSION['upass'] = encrypt_str($new);
            flash('Password changed. Update it in Outlook / phone mail apps too.');
        }
        redirect(['page' => 'settings']);
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash($e->getMessage(), 'error');
        redirect(['page' => 'settings']);
    }
}

$host = setting('imap_host', 'localhost');
$clientHost = is_local($host) ? 'mail.' . array_key_first(domain_list()) : $host;
page_start('Settings');
?>
<div class="grid2">
<form class="card" method="post">
  <h1>Profile</h1>
  <?= csrf_field() ?><input type="hidden" name="action" value="profile">
  <label>Display name <input name="display_name" maxlength="190" value="<?= e($me['display_name']) ?>"></label>
  <label>Signature <textarea name="signature" rows="5"><?= e($me['signature']) ?></textarea></label>
  <button class="btn primary">Save</button>
</form>

<form class="card" method="post">
  <h1>Change password</h1>
  <?= csrf_field() ?><input type="hidden" name="action" value="password">
  <label>Current password <input type="password" name="current" required autocomplete="current-password"></label>
  <label>New password <input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
  <label>Confirm new password <input type="password" name="confirm" required minlength="8" autocomplete="new-password"></label>
  <button class="btn primary">Change password</button>
</form>

<section class="card">
  <h1>Phone / Outlook setup</h1>
  <dl class="meta">
    <dt>Username</dt><dd><?= e($_SESSION['user']) ?></dd>
    <dt>Incoming (IMAP)</dt><dd><?= e($clientHost) ?>, port 993, SSL/TLS</dd>
    <dt>Outgoing (SMTP)</dt><dd><?= e($clientHost) ?>, port 465, SSL/TLS, login required</dd>
  </dl>
  <p class="muted small">If the phone shows a certificate warning, ask your admin for the server hostname from cPanel → Email Accounts → Connect Devices.</p>
</section>
</div>
<?php page_end();
