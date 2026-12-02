<?php
defined('APP') or exit;

$error = '';
$v = ['name' => '', 'phone_number_id' => '', 'waba_id' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $v = ['name' => post('name'), 'phone_number_id' => post('phone_number_id'), 'waba_id' => post('waba_id')];
    $token = post('access_token');
    $secret = post('app_secret');
    try {
        if ($v['name'] === '' || $token === '' || $secret === '') {
            throw new InvalidArgumentException('All fields are required.');
        }
        if (!preg_match('/^\d{5,32}$/', $v['phone_number_id']) || !preg_match('/^\d{5,32}$/', $v['waba_id'])) {
            throw new InvalidArgumentException('Phone Number ID and WABA ID are long numbers from Meta (WhatsApp → API Setup).');
        }
        db()->prepare('INSERT INTO wa_accounts (name, phone_number_id, waba_id, access_token, app_secret, verify_token, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([mb_substr($v['name'], 0, 190), $v['phone_number_id'], $v['waba_id'], encrypt_str($token), encrypt_str($secret),
                bin2hex(random_bytes(16)), time()]);
        $id = (int) db()->lastInsertId();
        flash('Number added. Next: set up the webhook in Meta with the URL and verify token shown below.');
        redirect(['page' => 'admin_wa_account', 'id' => $id]);
    } catch (PDOException $e) {
        $error = $e->getCode() === '23000' ? 'This Phone Number ID is already added.' : throw $e;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$accounts = db()->query('SELECT id, name, phone_number_id, waba_id FROM wa_accounts ORDER BY name')->fetchAll();
$q = db()->query("SELECT MAX(received_at) AS last_in, SUM(status = 'new') AS waiting, SUM(status = 'dead') AS dead FROM wa_events")->fetch();
$lastDead = db()->query("SELECT last_error FROM wa_events WHERE status = 'dead' ORDER BY id DESC LIMIT 1")->fetchColumn();

page_start('WhatsApp', 'admin');
?>
<div class="grid2">
<section class="card">
  <h1>WhatsApp numbers</h1>
  <?php if (!$accounts): ?><p class="empty">No number yet. Add your first one →</p><?php else: ?>
  <table class="data">
    <thead><tr><th>Name</th><th>Phone Number ID</th><th>WABA ID</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $a): ?>
      <tr><td><?= e($a['name']) ?></td><td><?= e($a['phone_number_id']) ?></td><td><?= e($a['waba_id']) ?></td>
        <td><a href="<?= e(url(['page' => 'admin_wa_account', 'id' => $a['id']])) ?>">Open</a></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <h2 style="margin-top:20px">Webhook</h2>
  <dl class="meta">
    <dt>Last event</dt><dd><?= $q['last_in'] ? e(date('d M Y H:i:s', (int) $q['last_in'])) : 'never' ?></dd>
    <dt>Waiting</dt><dd><?= (int) $q['waiting'] ?> <span class="muted">(handled by cron within a minute)</span></dd>
    <dt>Failed</dt><dd><?= (int) $q['dead'] ?><?= $lastDead ? ' — last error: ' . e($lastDead) : '' ?></dd>
  </dl>
</section>

<form class="card" method="post" autocomplete="off">
  <h1>Add number</h1>
  <?php if ($error): ?><div class="note error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label>Name <input name="name" required value="<?= e($v['name']) ?>" placeholder="Sales WhatsApp"></label>
  <label>Phone Number ID <input name="phone_number_id" required inputmode="numeric" value="<?= e($v['phone_number_id']) ?>"></label>
  <label>WhatsApp Business Account ID (WABA ID) <input name="waba_id" required inputmode="numeric" value="<?= e($v['waba_id']) ?>"></label>
  <label>Permanent access token (System User) <input name="access_token" type="password" required></label>
  <label>App secret (Meta App → App settings → Basic) <input name="app_secret" type="password" required></label>
  <button class="btn primary">Add number</button>
  <p class="muted small">Token and secret are stored encrypted. Step-by-step: docs/whatsapp-setup.md</p>
</form>
</div>
<?php page_end();
