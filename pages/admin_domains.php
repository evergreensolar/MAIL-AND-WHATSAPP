<?php
defined('APP') or exit;

$v = ['domain' => '', 'role' => 'department'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $domain = strtolower(post('domain'));
    $role = post('role');
    try {
        if ($action === 'add') {
            $v = ['domain' => $domain, 'role' => $role];
            if ($errs = settings_errors(['domain' => $domain])) {
                throw new InvalidArgumentException(implode(' ', $errs));
            }
            if (!isset(DOMAIN_ROLES[$role])) {
                throw new InvalidArgumentException('Pick a role.');
            }
            if (isset(domain_list()[$domain])) {
                throw new InvalidArgumentException("$domain is already added.");
            }
            $d = setting('cpanel_user') !== '' ? cpanel('list_domains', [], 'DomainInfo') : null; // no cPanel (e.g. Hostinger): trust the admin
            $onAccount = $d ? array_merge([$d['main_domain'] ?? ''], $d['addon_domains'] ?? [], $d['sub_domains'] ?? [], $d['parked_domains'] ?? []) : [$domain];
            if (!in_array($domain, array_map('strtolower', $onAccount), true)) {
                throw new InvalidArgumentException("$domain is not on this cPanel account. Create it first in cPanel → Domains, then add it here.");
            }
            db()->prepare('INSERT INTO domains (domain, role, created_at) VALUES (?, ?, NOW())')->execute([$domain, $role]);
            flash("Added $domain. Now run cPanel → Email Deliverability → Repair for it.");
        } elseif ($action === 'role' && isset(DOMAIN_ROLES[$role])) {
            db()->prepare('UPDATE domains SET role = ? WHERE domain = ?')->execute([$role, $domain]);
            flash("Saved role for $domain.");
        } elseif ($action === 'remove') {
            // Only hides the domain in this app; its mailboxes and mail stay in cPanel.
            db()->prepare('DELETE FROM domains WHERE domain = ?')->execute([$domain]);
            flash("Removed $domain from this app. Its mailboxes still exist in cPanel.");
        }
        redirect(['page' => 'admin_domains']);
    } catch (InvalidArgumentException | RuntimeException $e) {
        $error = $e->getMessage();
    }
}

// Mailbox count per domain: one cPanel call for all domains
$counts = [];
$apiError = '';
try {
    foreach (cpanel('list_pops', []) as $b) {
        if ($addr = managed_address((string) ($b['email'] ?? ''))) {
            $counts[$addr[1]] = ($counts[$addr[1]] ?? 0) + 1;
        }
    }
} catch (RuntimeException $e) {
    $apiError = $e->getMessage();
}

/** ✓ when cPanel says the SPF/DKIM record in DNS is correct. */
$auth = function (string $fn, string $domain): string {
    try {
        return (cpanel($fn, ['domain' => $domain], 'EmailAuth')[0]['state'] ?? '') === 'VALID' ? '✓' : '✗';
    } catch (RuntimeException) {
        return '?';
    }
};

page_start('Domains', 'admin');
?>
<?php if ($apiError): ?><div class="note error"><?= e($apiError) ?></div><?php endif; ?>
<div class="grid2">
<section class="card">
  <h1>Domains</h1>
  <table class="data">
    <thead><tr><th>Domain</th><th>Role</th><th>Mailboxes</th><th>SPF</th><th>DKIM</th><th></th></tr></thead>
    <tbody>
    <?php foreach (domain_list() as $d => $role): ?>
      <tr>
        <td><?= e($d) ?></td>
        <td>
          <?php if ($role === 'main'): ?>Main
          <?php else: ?>
          <form method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="domain" value="<?= e($d) ?>">
            <select name="role" aria-label="Role for <?= e($d) ?>">
              <?php foreach (DOMAIN_ROLES as $k => $label): ?><option value="<?= e($k) ?>"<?= $k === $role ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
            <button class="btn">Save</button>
          </form>
          <?php endif; ?>
        </td>
        <td><?= (int) ($counts[$d] ?? 0) ?></td>
        <td><?= $auth('validate_current_spfs', $d) ?></td>
        <td><?= $auth('validate_current_dkims', $d) ?></td>
        <td>
          <?php if ($role !== 'main'): ?>
          <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="domain" value="<?= e($d) ?>">
            <button class="link">Remove</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small">✗ in SPF or DKIM: cPanel → Email Deliverability → Repair for that domain. The main domain is changed in Settings.</p>
  <?php if (in_array('marketing', domain_list(), true)): ?>
  <div class="note error">
    <strong>Marketing domains:</strong> send newsletters and bulk mail through a mail service (Brevo, Mailchimp, Amazon SES), not this server.
    All domains here share one server and IP. Spam reports against bulk mail sent from here hurt your main office mail too, and can get the hosting account suspended.
  </div>
  <?php endif; ?>
</section>

<form class="card" method="post">
  <h1>Add domain</h1>
  <?php if ($error): ?><div class="note error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <?= csrf_field() ?><input type="hidden" name="action" value="add">
  <label>Domain or subdomain <input name="domain" required value="<?= e($v['domain']) ?>" placeholder="sales.<?= e(array_key_first(domain_list())) ?>"></label>
  <label>Role
    <select name="role">
      <?php foreach (DOMAIN_ROLES as $k => $label): ?><option value="<?= e($k) ?>"<?= $k === $v['role'] ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
    </select>
  </label>
  <button class="btn primary">Add</button>
  <p class="muted small">The domain must already exist on your cPanel account (cPanel → Domains).</p>
</form>
</div>
<?php page_end();
