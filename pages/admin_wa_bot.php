<?php
defined('APP') or exit;

$acc = wa_account((int) ($_GET['id'] ?? 0));
$cfg = lead_cfg((int) $acc['id']);
$back = ['page' => 'admin_wa_bot', 'id' => $acc['id']];
$leadSql = 'SELECT l.*, c.wa_id FROM wa_leads l JOIN wa_contacts c ON c.id = l.contact_id
    WHERE l.account_id = ? AND l.status <> \'form_sent\' ORDER BY l.id DESC';

/* ---- CSV download of all submitted leads ---- */
if (isset($_GET['csv'])) {
    $st = db()->prepare($leadSql);
    $st->execute([$acc['id']]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="leads-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads Bengali/₹ correctly
    fputcsv($out, ['Date', 'Inquiry no', 'Status', 'Type', ...LEAD_FIELDS, 'WhatsApp', 'ERP error'], ',', '"', '');
    foreach ($st as $l) {
        $a = json_decode((string) $l['answers'], true) ?: [];
        $row = [date('Y-m-d H:i', (int) $l['created_at']), $l['inquiry_no'], $l['status'], $l['property_type']];
        foreach (LEAD_FIELDS as $f) {
            $row[] = $a[$f] ?? '';
        }
        $row[] = '+' . $l['wa_id'];
        $row[] = $l['erp_error'];
        // customer-typed text starting with = + - @ would run as a formula in Excel
        fputcsv($out, array_map(fn($v) => preg_match('/^[=+\-@]/', (string) $v) && !preg_match('/^\+\d+$/', (string) $v) ? "'" . $v : $v, $row), ',', '"', '');
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        switch ($_POST['action'] ?? '') {
            case 'save':
                foreach (['welcome', 'btn_home', 'btn_commercial', 'form_text', 'form_cta', 'thanks', 'thanks_no_erp', 'erp_url', 'erp_body', 'erp_ref_path', 'flow_id'] as $k) {
                    $cfg[$k] = str_replace("\r\n", "\n", trim((string) ($_POST[$k] ?? '')));
                }
                $cfg['enabled'] = isset($_POST['enabled']) ? '1' : '0';
                $cfg['draft'] = isset($_POST['draft']) ? '1' : '0';
                if (post('erp_headers') !== '') {
                    $cfg['erp_headers'] = encrypt_str(post('erp_headers'));
                }
                if (isset($_POST['clear_headers'])) {
                    $cfg['erp_headers'] = '';
                }
                if ($cfg['flow_id'] !== '' && !preg_match('/^\d{5,32}$/', $cfg['flow_id'])) {
                    throw new InvalidArgumentException('Flow ID is a long number.');
                }
                if ($cfg['erp_url'] !== '' && !preg_match('#^https?://#', $cfg['erp_url'])) {
                    throw new InvalidArgumentException('ERP URL must start with https://');
                }
                if (json_decode(lead_fill($cfg['erp_body'], [], true)) === null) {
                    throw new InvalidArgumentException('ERP body is not valid JSON.');
                }
                if (mb_strlen($cfg['btn_home']) > 20 || mb_strlen($cfg['btn_commercial']) > 20) {
                    throw new InvalidArgumentException('Button labels: max 20 characters (WhatsApp limit).');
                }
                if ($cfg['enabled'] === '1' && $cfg['flow_id'] === '') {
                    throw new InvalidArgumentException('Create the form first (button below), then turn the bot on.');
                }
                lead_save_cfg((int) $acc['id'], $cfg);
                flash('Saved.' . ($cfg['enabled'] === '1' ? ' The bot is ON.' : ' The bot is OFF.'));
                break;

            case 'create_flow':
                [$flowId, $errors] = lead_create_flow($acc);
                if ($flowId !== '') {
                    $cfg['flow_id'] = $flowId;
                    lead_save_cfg((int) $acc['id'], $cfg);
                }
                flash($errors ? "Form created as draft ($flowId), Meta reported: " . implode(' | ', $errors) : "Form created and published. Flow ID $flowId saved.",
                    $errors ? 'error' : 'ok');
                break;

            case 'test_erp':
                $no = lead_erp_call($cfg, ['property_type' => 'Home', 'name' => 'Test Customer', 'phone' => '9000000000',
                    'email' => 'test@example.com', 'bill' => '2500', 'pincode' => '700001', 'whatsapp' => '919000000000', 'lead_id' => '0']);
                flash("ERP works. It returned inquiry number: $no (a test lead may now exist in the ERP).");
                break;

            case 'retry':
                db()->prepare("UPDATE wa_leads SET erp_attempts = 0 WHERE id = ? AND account_id = ?")->execute([(int) post('lead'), $acc['id']]);
                lead_push((int) post('lead'));
                flash('Retried. See the status below.');
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($back);
}

$leads = db()->prepare($leadSql . ' LIMIT 100');
$leads->execute([$acc['id']]);
$area = fn(string $k, string $label, int $rows = 3) => '<label>' . e($label) . ' <textarea name="' . $k . '" rows="' . $rows . '">' . e($cfg[$k]) . '</textarea></label>';
$field = fn(string $k, string $label, string $ph = '') => '<label>' . e($label) . ' <input name="' . $k . '" value="' . e($cfg[$k]) . '" placeholder="' . e($ph) . '"></label>';

page_start('Lead bot', 'admin');
?>
<p><a href="<?= e(url(['page' => 'admin_wa_account', 'id' => $acc['id']])) ?>">← <?= e($acc['name']) ?></a></p>
<h1>Lead bot <span class="muted">— <?= $cfg['enabled'] === '1' ? 'ON' : 'OFF' ?></span></h1>

<section class="card">
  <h2>How it works</h2>
  <p class="small">Customer writes anything → <strong>welcome + 2 buttons</strong> → taps one → <strong>form opens</strong>
    (name, phone, email, monthly bill, pincode) → submitted → <strong>sent to your ERP</strong> → customer gets the <strong>inquiry number</strong>.
    The menu is not repeated within 30 minutes, nor for 24 hours after someone submitted the form.</p>
  <div class="bar">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create_flow">
      <button class="btn<?= $cfg['flow_id'] === '' ? ' primary' : '' ?>"><?= $cfg['flow_id'] === '' ? 'Step 1: Create the form in Meta' : 'Create a new copy of the form' ?></button></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="test_erp"><button class="btn">Test ERP connection</button></form>
  </div>
</section>

<form class="card" method="post" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <div class="grid2">
    <div>
      <h2>Messages</h2>
      <label><input type="checkbox" name="enabled" <?= $cfg['enabled'] === '1' ? 'checked' : '' ?>> <strong>Bot ON</strong> (answers every customer)</label>
      <?= $area('welcome', 'Welcome message', 4) ?>
      <?= $field('btn_home', 'Button 1 (max 20 characters)') ?>
      <?= $field('btn_commercial', 'Button 2 (max 20 characters)') ?>
      <?= $area('form_text', 'Text above the form button') ?>
      <?= $field('form_cta', 'Form button label') ?>
      <?= $area('thanks', 'After submit — with inquiry number. Use {{name}}, {{inquiry_no}}', 4) ?>
      <?= $area('thanks_no_erp', 'After submit — if the ERP is down or not set. Use {{name}}') ?>
    </div>
    <div>
      <h2>Form</h2>
      <?= $field('flow_id', 'Flow ID', 'filled in by "Create the form"') ?>
      <label><input type="checkbox" name="draft" <?= $cfg['draft'] === '1' ? 'checked' : '' ?>> Send as draft (only if Meta did not publish it; for testing)</label>

      <h2 style="margin-top:20px">ERP</h2>
      <?= $field('erp_url', 'ERP API URL (POST)', 'https://erp.yourcompany.com/api/enquiry') ?>
      <label>Extra headers, one per line <?= $cfg['erp_headers'] !== '' ? '<span class="muted">(saved, hidden)</span>' : '' ?>
        <textarea name="erp_headers" rows="2" placeholder="Authorization: Bearer your-api-key"></textarea></label>
      <?php if ($cfg['erp_headers'] !== ''): ?><label><input type="checkbox" name="clear_headers"> Remove saved headers</label><?php endif; ?>
      <?= $area('erp_body', 'JSON body. Placeholders: {{property_type}} {{name}} {{phone}} {{email}} {{bill}} {{pincode}} {{whatsapp}} {{lead_id}}', 6) ?>
      <?= $field('erp_ref_path', 'Where the inquiry number is in the ERP reply', 'inquiry_no  or  data.enquiry_id') ?>
    </div>
  </div>
  <button class="btn primary">Save</button>
</form>

<section class="card">
  <h2>Leads <a class="btn" href="<?= e(url($back + ['csv' => 1])) ?>">Download CSV</a></h2>
  <table class="data">
    <thead><tr><th>Date</th><th>Type</th><th>Name</th><th>Phone</th><th>Bill</th><th>Pincode</th><th>Inquiry no</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($leads as $l): $a = json_decode((string) $l['answers'], true) ?: []; ?>
      <tr>
        <td><?= e(date('d M H:i', (int) $l['created_at'])) ?></td>
        <td><?= e($l['property_type']) ?></td>
        <td><?= e($a['name'] ?? '') ?><br><span class="muted small"><?= e($a['email'] ?? '') ?></span></td>
        <td><?= e($a['phone'] ?? '') ?><br><span class="muted small">WA +<?= e($l['wa_id']) ?></span></td>
        <td><?= e($a['bill'] ?? '') ?></td>
        <td><?= e($a['pincode'] ?? '') ?></td>
        <td><strong><?= e((string) $l['inquiry_no']) ?></strong></td>
        <td><?= e($l['status']) ?>
          <?php if ($l['status'] === 'erp_failed'): ?>
            <br><span class="small" style="color:var(--err-text)"><?= e((string) $l['erp_error']) ?></span>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><input type="hidden" name="lead" value="<?= (int) $l['id'] ?>"><button class="link">Retry now</button></form>
          <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php page_end();
