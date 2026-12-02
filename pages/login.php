<?php
defined('APP') or exit;

if (!empty($_SESSION['user'])) {
    redirect(['page' => 'mail']);
}
$domain = array_key_first(domain_list());
$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(post('email'));
    $pass = (string) ($_POST['password'] ?? '');
    if ($email !== '' && !str_contains($email, '@')) {
        $email .= '@' . $domain; // allow typing just "rahim" for the main domain
    }
    if (too_many_attempts()) {
        $error = 'Too many failed attempts. Try again in 15 minutes.';
    } elseif (!managed_address($email)) {
        $error = 'Use your company email address.';
    } elseif ($pass === '' || !imap_check_login($email, $pass)) {
        log_attempt($email, false);
        $error = 'Wrong email or password.';
    } else {
        log_attempt($email, true);
        session_regenerate_id(true);
        $_SESSION['user'] = $email;
        $_SESSION['upass'] = encrypt_str($pass);
        redirect(['page' => 'mail']);
    }
}

page_start('Sign in', 'none');
?>
<form class="card narrow" method="post">
  <h1>Sign in</h1>
  <?php if ($error): ?><div class="note error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label>Email <input name="email" type="text" autocomplete="username" required autofocus value="<?= e($email) ?>" placeholder="name@<?= e($domain) ?>"></label>
  <label>Password <input name="password" type="password" autocomplete="current-password" required></label>
  <button class="btn primary">Sign in</button>
  <p class="muted small"><a href="<?= e(url(['page' => 'admin_login'])) ?>">Admin</a></p>
</form>
<?php page_end();
