<?php
defined('APP') or exit;

$acc = wa_account((int) ($_GET['id'] ?? 0));
$back = ['page' => 'admin_wa_account', 'id' => $acc['id']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        switch ($_POST['action'] ?? '') {
            case 'save':
                if (!preg_match('/^\d{5,32}$/', post('waba_id')) || post('name') === '') {
                    throw new InvalidArgumentException('Name and a numeric WABA ID are required.');
                }
                $set = ['name' => mb_substr(post('name'), 0, 190), 'waba_id' => post('waba_id')];
                if (post('access_token') !== '') {
                    $set['access_token'] = encrypt_str(post('access_token'));
                }
                if (post('app_secret') !== '') {
                    $set['app_secret'] = encrypt_str(post('app_secret'));
                }
                $cols = implode(', ', array_map(fn($k) => "$k = ?", array_keys($set)));
                db()->prepare("UPDATE wa_accounts SET $cols WHERE id = ?")->execute([...array_values($set), $acc['id']]);
                flash('Saved.');
                break;

            case 'test':
                $r = wa_api($acc, 'GET', $acc['phone_number_id'] . '?fields=verified_name,display_phone_number,quality_rating,messaging_limit_tier');
                flash(sprintf('Connected: %s (%s). Quality: %s. Messaging limit: %s.', $r['verified_name'] ?? '?',
                    $r['display_phone_number'] ?? '?', $r['quality_rating'] ?? '?', $r['messaging_limit_tier'] ?? '?'));
                break;

            case 'subscribe':
                wa_api($acc, 'POST', $acc['waba_id'] . '/subscribed_apps');
                flash('This Meta app now receives webhooks for the WABA.');
                break;

            case 'sync':
                flash(wa_sync_templates($acc) . ' templates synced.');
                break;

            case 'send':
                $to = preg_replace('/[\s+\-()]/', '', post('to'));
                if (!preg_match('/^\d{7,15}$/', $to)) {
                    throw new InvalidArgumentException('Phone number with country code, digits only (e.g. 8801712345678).');
                }
                $contact = wa_contact((int) $acc['id'], $to);
                if (post('mode') === 'template') {
                    $st = db()->prepare('SELECT name, language, components FROM wa_templates WHERE id = ? AND account_id = ?');
                    $st->execute([(int) post('template_id'), $acc['id']]);
                    $t = $st->fetch() ?: throw new InvalidArgumentException('Pick a template.');
                    $vars = wa_template_vars(json_decode($t['components'], true) ?: []);
                    $values = array_values(array_filter(array_map('trim', explode("\n", post('params'))), 'strlen'));
                    if (count($values) !== count($vars)) {
                        throw new InvalidArgumentException('This template needs ' . count($vars) . ' value(s), one per line: ' . implode(', ', $vars));
                    }
                    $payload = wa_template($t['name'], $t['language'], $vars ? array_combine($vars, $values) : []);
                } else {
                    $payload = wa_text(post('text') ?: throw new InvalidArgumentException('Write a message.'));
                }
                wa_send($acc, $contact, $payload, 'admin');
                flash("Sent to +$to. Delivery ticks appear in the log below.");
                break;

            case 'delete':
                if (post('confirm') !== $acc['phone_number_id']) {
                    throw new InvalidArgumentException('Type the Phone Number ID to confirm.');
                }
                // Message history and contacts are kept; only the connection and templates go.
                db()->prepare('DELETE FROM wa_templates WHERE account_id = ?')->execute([$acc['id']]);
                db()->prepare('DELETE FROM wa_accounts WHERE id = ?')->execute([$acc['id']]);
                flash('Number removed.');
                redirect(['page' => 'admin_whatsapp']);
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($back);
}

$templates = db()->prepare('SELECT * FROM wa_templates WHERE account_id = ? ORDER BY name, language');
$templates->execute([$acc['id']]);
$templates = $templates->fetchAll();
$log = db()->prepare('SELECT m.*, c.wa_id, c.name FROM wa_messages m JOIN wa_contacts c ON c.id = m.contact_id
    WHERE m.account_id = ? ORDER BY m.id DESC LIMIT 30');
$log->execute([$acc['id']]);
$webhookUrl = 'https://' . // Meta accepts only https
 ($_SERVER['HTTP_HOST'] ?? 'your-domain') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/webhooks/whatsapp';
$ticks = ['accepted' => '🕓', 'sent' => '✓', 'delivered' => '✓✓', 'read' => '✓✓ read', 'failed' => '✗ failed', 'received' => ''];
$act = fn(string $a, string $label, string $cls = 'btn') => '<form method="post">' . csrf_field()
    . '<input type="hidden" name="action" value="' . $a . '"><button class="' . $cls . '">' . $label . '</button></form>';

page_start($acc['name'], 'admin');
?>
<p><a href="<?= e(url(['page' => 'admin_whatsapp'])) ?>">← All numbers</a></p>
<h1><?= e($acc['name']) ?></h1>
<div class="bar"><a class="btn primary" href="<?= e(url(['page' => 'admin_wa_bot', 'id' => $acc['id']])) ?>">Lead bot & leads</a><?= $act('test', 'Test connection') ?><?= $act('subscribe', 'Subscribe app to WABA') ?><?= $act('sync', 'Sync templates') ?></div>

<div class="grid2">
<section class="card">
  <h2>Webhook settings for Meta</h2>
  <p class="muted small">Meta App → WhatsApp → Configuration → Webhook → Edit. Then subscribe to the <code>messages</code> field.</p>
  <dl class="meta">
    <dt>Callback URL</dt><dd><code><?= e($webhookUrl) ?></code></dd>
    <dt>Verify token</dt><dd><code><?= e($acc['verify_token']) ?></code></dd>
  </dl>
</section>

<form class="card" method="post">
  <h2>Send a test message</h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="send">
  <label>To (with country code) <input name="to" required placeholder="8801712345678"></label>
  <label><input type="radio" name="mode" value="template" checked> Template (works any time)</label>
  <label>Template
    <select name="template_id">
      <?php foreach ($templates as $t): if ($t['status'] !== 'APPROVED') continue; ?>
        <option value="<?= (int) $t['id'] ?>"><?= e($t['name'] . ' (' . $t['language'] . ')') ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Template values, one per line <textarea name="params" rows="3"></textarea></label>
  <label><input type="radio" name="mode" value="text"> Text (only if they messaged you in the last 24 hours)</label>
  <label>Text <textarea name="text" rows="3"></textarea></label>
  <button class="btn primary">Send</button>
</form>
</div>

<section class="card">
  <h2>Recent messages</h2>
  <table class="data">
    <thead><tr><th>Time</th><th></th><th>Contact</th><th>Message</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($log as $m): ?>
      <tr>
        <td><?= e(date('d M H:i', (int) $m['ts'])) ?></td>
        <td><?= $m['direction'] === 'in' ? '⬅ in' : 'out ➡' ?></td>
        <td><?= e(trim($m['name'] . ' +' . $m['wa_id'])) ?></td>
        <td><?= e(mb_strimwidth($m['body'], 0, 80, '…')) ?><?= $m['media_path'] ? ' <span class="muted">[' . e($m['media_mime']) . ' saved]</span>' : '' ?></td>
        <td><?= e($ticks[$m['status']] ?? $m['status']) ?><?= $m['error'] ? '<br><span class="small" style="color:var(--err-text)">' . e($m['error']) . '</span>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h2>Templates <span class="muted">(<?= count($templates) ?>)</span></h2>
  <table class="data">
    <thead><tr><th>Name</th><th>Language</th><th>Category</th><th>Status</th><th>Variables</th></tr></thead>
    <tbody>
    <?php foreach ($templates as $t): ?>
      <tr><td><?= e($t['name']) ?></td><td><?= e($t['language']) ?></td><td><?= e($t['category']) ?></td><td><?= e($t['status']) ?></td>
        <td><?= e(implode(', ', wa_template_vars(json_decode($t['components'], true) ?: []))) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<div class="grid2">
<form class="card" method="post" autocomplete="off">
  <h2>Edit</h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <label>Name <input name="name" required value="<?= e($acc['name']) ?>"></label>
  <label>Phone Number ID <input value="<?= e($acc['phone_number_id']) ?>" disabled></label>
  <label>WABA ID <input name="waba_id" required value="<?= e($acc['waba_id']) ?>"></label>
  <label>New access token <input name="access_token" type="password" placeholder="leave empty to keep"></label>
  <label>New app secret <input name="app_secret" type="password" placeholder="leave empty to keep"></label>
  <button class="btn primary">Save</button>
</form>

<form class="card danger-zone" method="post">
  <h2>Remove number</h2>
  <p>Disconnects this number from the app. Message history is kept.</p>
  <?= csrf_field() ?><input type="hidden" name="action" value="delete">
  <label>Type <code><?= e($acc['phone_number_id']) ?></code> to confirm <input name="confirm" required autocomplete="off"></label>
  <button class="btn danger">Remove</button>
</form>
</div>
<?php page_end();
