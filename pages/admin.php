<?php
defined('APP') or exit;

$domains = domain_list();
$error = '';
$v = ['local' => '', 'domain' => array_key_first($domains), 'name' => '', 'quota' => '1024'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $v = ['local' => strtolower(post('local')), 'domain' => strtolower(post('domain')), 'name' => post('name'), 'quota' => post('quota')];
    $domain = $v['domain'];
    $pass = (string) ($_POST['password'] ?? '');
    try {
        if (!preg_match('/^[a-z0-9]([a-z0-9._-]{0,62}[a-z0-9])?$/', $v['local'])) {
            throw new InvalidArgumentException('Mailbox name: letters, digits, dot, dash or underscore only.');
        }
        if (!isset($domains[$domain])) {
            throw new InvalidArgumentException('Pick one of your domains.');
        }
        if (strlen($pass) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters.');
        }
        cpanel('add_pop', ['email' => $v['local'], 'password' => $pass, 'quota' => max(0, (int) $v['quota']), 'domain' => $domain]);
        db()->prepare('INSERT INTO mailboxes (email, display_name, created_at) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE display_name = VALUES(display_name)')
            ->execute(["{$v['local']}@$domain", mb_substr($v['name'], 0, 190)]);
        flash("Created {$v['local']}@$domain");
        redirect(['page' => 'admin']);
    } catch (InvalidArgumentException | RuntimeException $e) {
        $error = $e->getMessage();
    }
}

$names = db()->query('SELECT email, display_name FROM mailboxes')->fetchAll(PDO::FETCH_KEY_PAIR);
$boxes = [];
$apiError = '';
try {
    foreach (cpanel('list_pops_with_disk', []) as $b) {
        if (managed_address((string) ($b['email'] ?? ''))) {
            $boxes[] = ['email' => strtolower($b['email']), 'used' => $b['humandiskused'] ?? '', 'quota' => $b['humandiskquota'] ?? ''];
        }
    }
} catch (RuntimeException $e) {
    $apiError = $e->getMessage();
    foreach ($names as $em => $_) {
        $boxes[] = ['email' => $em, 'used' => '?', 'quota' => '?'];
    }
}
// group by domain (main first), then by name
$order = array_flip(array_keys($domains));
$dom = fn($email) => $order[substr(strrchr($email, '@'), 1)] ?? PHP_INT_MAX;
usort($boxes, fn($a, $b) => [$dom($a['email']), $a['email']] <=> [$dom($b['email']), $b['email']]);

page_start('Mailboxes', 'admin');
?>
<?php if ($apiError): ?><div class="note error"><?= e($apiError) ?></div><?php endif; ?>
<div class="grid2">
<section class="card">
  <h1>Mailboxes <span class="muted">(<?= count($boxes) ?>)</span></h1>
  <?php if (!$boxes): ?><p class="empty">No mailboxes yet. Create the first one →</p><?php else: ?>
  <table class="data">
    <thead><tr><th>Email</th><th>Name</th><th>Used / Quota</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($boxes as $b): ?>
      <tr>
        <td><?= e($b['email']) ?></td>
        <td><?= e($names[$b['email']] ?? '') ?></td>
        <td><?= e($b['used'] . ' / ' . $b['quota']) ?></td>
        <td><a href="<?= e(url(['page' => 'admin_mailbox', 'email' => $b['email']])) ?>">Manage</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<form class="card" method="post">
  <h1>Create mailbox</h1>
  <?php if ($error): ?><div class="note error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label>Email address
    <span class="addon"><input name="local" required value="<?= e($v['local']) ?>" placeholder="rahim" aria-label="Name before @"><span>@</span>
      <select name="domain" aria-label="Domain">
        <?php foreach ($domains as $d => $_): ?><option value="<?= e($d) ?>"<?= $d === $v['domain'] ? ' selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?>
      </select></span>
  </label>
  <label>Full name <input name="name" value="<?= e($v['name']) ?>" placeholder="Rahim Uddin"></label>
  <label>Password <input name="password" type="password" required minlength="8" autocomplete="new-password"></label>
  <label>Storage quota (MB, 0 = unlimited) <input name="quota" type="number" min="0" value="<?= e($v['quota']) ?>"></label>
  <button class="btn primary">Create</button>
</form>
</div>
<?php page_end();
