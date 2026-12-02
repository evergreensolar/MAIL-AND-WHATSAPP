<?php
defined('APP') or exit;

// Step 1 result (numbers found for a token) waits in the session for step 2
$found = $_SESSION['wa_found'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        switch ($_POST['action'] ?? '') {
            case 'discover':
                $token = post('access_token');
                $secret = post('app_secret');
                if ($token === '' || $secret === '') {
                    throw new InvalidArgumentException('Paste both the access token and the App secret.');
                }
                [$appId, $numbers] = wa_discover($token, $secret);
                if (!$numbers) {
                    throw new InvalidArgumentException('The token works, but its WhatsApp account has no phone number yet. Add one in WhatsApp Manager first.');
                }
                $_SESSION['wa_found'] = ['token' => encrypt_str($token), 'secret' => encrypt_str($secret), 'app_id' => $appId, 'numbers' => $numbers];
                break;

            case 'connect':
                if (!$found) {
                    throw new InvalidArgumentException('Start again: paste the token.');
                }
                $pick = array_flip((array) ($_POST['numbers'] ?? []));
                $done = [];
                foreach ($found['numbers'] as $n) {
                    if (!isset($pick[$n['phone_number_id']])) {
                        continue;
                    }
                    db()->prepare('INSERT INTO wa_accounts (name, phone_number_id, waba_id, access_token, app_secret, verify_token, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), waba_id = VALUES(waba_id),
                        access_token = VALUES(access_token), app_secret = VALUES(app_secret)')
                        ->execute([mb_substr(trim($n['verified_name'] . ' ' . $n['display']), 0, 190), $n['phone_number_id'], $n['waba_id'],
                            $found['token'], $found['secret'], bin2hex(random_bytes(16)), time()]);
                    $acc = wa_account_by_phone($n['phone_number_id']);
                    $step = 'saved';
                    try {
                        wa_connect_webhook($acc, wa_webhook_url(), $found['app_id']);
                        $step = 'webhook connected';
                        $step .= ', ' . wa_sync_templates($acc) . ' templates';
                    } catch (RuntimeException $e) {
                        $step .= ' — ' . $e->getMessage();
                    }
                    $done[] = $n['display'] . ': ' . $step;
                }
                if (!$done) {
                    throw new InvalidArgumentException('Tick at least one number.');
                }
                unset($_SESSION['wa_found']);
                flash('Connected. ' . implode(' | ', $done));
                break;

            case 'cancel':
                unset($_SESSION['wa_found']);
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect(['page' => 'admin_whatsapp']);
}

$accounts = db()->query('SELECT id, name, phone_number_id, waba_id FROM wa_accounts ORDER BY name')->fetchAll();
$q = db()->query("SELECT MAX(received_at) AS last_in, SUM(status = 'new') AS waiting, SUM(status = 'dead') AS dead FROM wa_events")->fetch();
$lastDead = db()->query("SELECT last_error FROM wa_events WHERE status = 'dead' ORDER BY id DESC LIMIT 1")->fetchColumn();
$connected = array_column($accounts, 'id', 'phone_number_id');

page_start('WhatsApp', 'admin');
?>
<div class="grid2">
<section class="card">
  <h1>WhatsApp numbers</h1>
  <?php if (!$accounts): ?><p class="empty">No number yet. Connect one →</p><?php else: ?>
  <table class="data">
    <thead><tr><th>Name</th><th>Phone Number ID</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $a): ?>
      <tr><td><?= e($a['name']) ?></td><td><?= e($a['phone_number_id']) ?></td>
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

<?php if ($found): ?>
<form class="card" method="post">
  <h1>Step 2: choose numbers</h1>
  <?= csrf_field() ?><input type="hidden" name="action" value="connect">
  <?php foreach ($found['numbers'] as $n): ?>
    <label><input type="checkbox" name="numbers[]" value="<?= e($n['phone_number_id']) ?>" <?= count($found['numbers']) === 1 ? 'checked' : '' ?>>
      <strong><?= e($n['display']) ?></strong> — <?= e($n['verified_name']) ?>
      <span class="muted small">(<?= e($n['waba_name']) ?>, quality <?= e($n['quality'] ?: '?') ?><?= isset($connected[$n['phone_number_id']]) ? ', already connected: will refresh' : '' ?>)</span>
    </label>
  <?php endforeach; ?>
  <p class="muted small">Connecting also points this number's webhook in Meta to <code><?= e(wa_webhook_url()) ?></code>. Any older service stops receiving its messages.</p>
  <div class="bar"><button class="btn primary">Connect selected</button></div>
</form>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="link">Cancel</button></form>
<?php else: ?>
<form class="card" method="post" autocomplete="off">
  <h1>Connect WhatsApp</h1>
  <p class="small">Paste two things from Meta. The app finds your WhatsApp numbers, sets the webhook and syncs templates by itself.</p>
  <?= csrf_field() ?><input type="hidden" name="action" value="discover">
  <label>1. Permanent access token (System User) <input name="access_token" type="password" required></label>
  <label>2. App secret (developers.facebook.com → your app → App settings → Basic) <input name="app_secret" type="password" required></label>
  <button class="btn primary">Find my numbers</button>
  <p class="muted small">Both are stored encrypted. Where to find them: docs/whatsapp-setup.md</p>
</form>
<?php endif; ?>
</div>
<?php page_end();
