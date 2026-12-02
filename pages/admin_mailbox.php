<?php
defined('APP') or exit;

$email = strtolower((string) ($_GET['email'] ?? ''));
$addr = managed_address($email);
if (!$addr) {
    http_response_code(404);
    exit('Unknown mailbox');
}
[$local, $domain] = $addr;
$back = ['page' => 'admin_mailbox', 'email' => $email];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        switch ($_POST['action'] ?? '') {
            case 'name':
                db()->prepare('INSERT INTO mailboxes (email, display_name, created_at) VALUES (?, ?, NOW())
                    ON DUPLICATE KEY UPDATE display_name = VALUES(display_name)')
                    ->execute([$email, mb_substr(post('name'), 0, 190)]);
                flash('Name saved.');
                break;
            case 'password':
                $pass = (string) ($_POST['password'] ?? '');
                if (strlen($pass) < 8) {
                    throw new InvalidArgumentException('Password must be at least 8 characters.');
                }
                cpanel('passwd_pop', ['email' => $local, 'password' => $pass, 'domain' => $domain]);
                flash("Password reset for $email.");
                break;
            case 'delete':
                if (post('confirm') !== $email) {
                    throw new InvalidArgumentException('Type the full email address to confirm deletion.');
                }
                cpanel('delete_pop', ['email' => $local, 'domain' => $domain]);
                db()->prepare('DELETE FROM mailboxes WHERE email = ?')->execute([$email]);
                flash("Deleted $email and all its mail.");
                redirect(['page' => 'admin']);
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($back);
}

$st = db()->prepare('SELECT display_name FROM mailboxes WHERE email = ?');
$st->execute([$email]);
$name = (string) $st->fetchColumn();

page_start($email, 'admin');
?>
<p><a href="<?= e(url(['page' => 'admin'])) ?>">← All mailboxes</a></p>
<h1><?= e($email) ?></h1>
<div class="grid2">
<form class="card" method="post">
  <h2>Display name</h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="name">
  <label>Full name <input name="name" value="<?= e($name) ?>"></label>
  <button class="btn primary">Save</button>
</form>

<form class="card" method="post">
  <h2>Reset password</h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="password">
  <label>New password <input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
  <button class="btn primary">Reset password</button>
</form>

<form class="card danger-zone" method="post">
  <h2>Delete mailbox</h2>
  <p>This deletes the mailbox <strong>and every message in it</strong>. It cannot be undone.</p>
  <?= csrf_field() ?><input type="hidden" name="action" value="delete">
  <label>Type <code><?= e($email) ?></code> to confirm <input name="confirm" required autocomplete="off"></label>
  <button class="btn danger">Delete permanently</button>
</form>
</div>
<?php page_end();
