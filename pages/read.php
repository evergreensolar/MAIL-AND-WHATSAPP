<?php
defined('APP') or exit;

$m = mail_open();
$folder = select_folder($m, (string) ($_GET['folder'] ?? 'INBOX'));
$uid = (int) ($_GET['uid'] ?? 0);
$msg = read_message($m, $uid);
if (!$msg) {
    flash('Message not found (maybe deleted).', 'error');
    redirect(['page' => 'mail', 'folder' => $folder]);
}
$h = $msg['hdr'];
$subject = hdr($h->subject ?? '') ?: '(no subject)';
$act = fn(string $mode) => url(['page' => 'compose', 'mode' => $mode, 'folder' => $folder, 'uid' => $uid]);

page_start($subject);
?>
<div class="mail">
<?php mail_sidebar($m, $folder); ?>
<article class="read">
  <h1><?= e($subject) ?></h1>
  <dl class="meta">
    <dt>From</dt><dd><?= e(addr_str(addr_list($h->from ?? []))) ?></dd>
    <dt>To</dt><dd><?= e(addr_str(addr_list($h->to ?? []))) ?></dd>
    <?php if (!empty($h->cc)): ?><dt>Cc</dt><dd><?= e(addr_str(addr_list($h->cc))) ?></dd><?php endif; ?>
    <dt>Date</dt><dd><?= e($h->date ?? '') ?></dd>
  </dl>
  <div class="bar">
    <a class="btn" href="<?= e($act('reply')) ?>">Reply</a>
    <a class="btn" href="<?= e($act('all')) ?>">Reply all</a>
    <a class="btn" href="<?= e($act('fwd')) ?>">Forward</a>
    <form method="post" action="<?= e(url(['page' => 'delete'])) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="folder" value="<?= e($folder) ?>">
      <input type="hidden" name="uids[]" value="<?= $uid ?>">
      <button class="btn danger">Delete</button>
    </form>
  </div>

  <?php if ($msg['html'] !== null): ?>
    <!-- sandbox without allow-scripts: e-mail HTML can never run code or touch this app -->
    <iframe class="body" title="Message body" sandbox="allow-popups allow-popups-to-escape-sandbox"
      srcdoc="<?= e('<base target="_blank"><style>body{font-family:system-ui,sans-serif;margin:12px;word-wrap:break-word}</style>' . $msg['html']) ?>"></iframe>
  <?php else: ?>
    <pre class="body plain"><?= e($msg['text'] ?? '') ?></pre>
  <?php endif; ?>

  <?php if ($msg['atts']): ?>
    <h2 class="small">Attachments</h2>
    <ul class="atts">
      <?php foreach ($msg['atts'] as $a): ?>
        <li><a href="<?= e(url(['page' => 'att', 'folder' => $folder, 'uid' => $uid, 'part' => $a['part']])) ?>"><?= e($a['name']) ?></a>
          <span class="muted"><?= e(fmt_size($a['size'])) ?></span></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</article>
</div>
<?php
imap_close($m);
page_end();
