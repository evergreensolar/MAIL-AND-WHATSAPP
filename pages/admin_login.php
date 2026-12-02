<?php
defined('APP') or exit;

if (!empty($_SESSION['admin_id'])) {
    redirect(['page' => 'admin']);
}
$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = post('username');
    $st = db()->prepare('SELECT id, password_hash FROM admins WHERE username = ?');
    $st->execute([$username]);
    $row = $st->fetch();
    if (too_many_attempts()) {
        $error = 'Too many failed attempts. Try again in 15 minutes.';
    } elseif (!$row || !password_verify((string) ($_POST['password'] ?? ''), $row['password_hash'])) {
        log_attempt('admin:' . $username, false);
        $error = 'Wrong username or password.';
    } else {
        log_attempt('admin:' . $username, true);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int) $row['id'];
        redirect(['page' => 'admin']);
    }
}

page_start('Admin sign in', 'none');
?>
<form class="card narrow" method="post">
  <h1>Admin sign in</h1>
  <?php if ($error): ?><div class="note error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label>Username <input name="username" required autofocus autocomplete="username" value="<?= e($username) ?>"></label>
  <label>Password <input name="password" type="password" required autocomplete="current-password"></label>
  <button class="btn primary">Sign in</button>
  <p class="muted small"><a href="<?= e(url(['page' => 'login'])) ?>">Mail sign in</a></p>
</form>
<?php page_end();
