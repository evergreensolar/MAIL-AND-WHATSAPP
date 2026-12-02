<?php
defined('APP') or exit;

$m = mail_open();
$folder = select_folder($m, (string) ($_GET['folder'] ?? 'INBOX'));
$p = max(1, (int) ($_GET['p'] ?? 1));
$q = trim(preg_replace('/[\x00-\x1f]+/', ' ', (string) ($_GET['q'] ?? '')));
[$rows, $total] = list_messages($m, $p, $q);
$pages = max(1, (int) ceil($total / PER_PAGE));
$isSent = folder_kind($m, $folder) === 'sent';
$label = $folder === 'INBOX' ? 'Inbox' : (array_column(folder_list($m), 'label', 'name')[$folder] ?? $folder);
$link = fn(int $n) => url(['page' => 'mail', 'folder' => $folder, 'q' => $q, 'p' => $n]);

page_start($label);
?>
<div class="mail">
<?php mail_sidebar($m, $folder); ?>
<section class="list">
  <form class="search" method="get" role="search">
    <input type="hidden" name="page" value="mail">
    <input type="hidden" name="folder" value="<?= e($folder) ?>">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search in <?= e($label) ?>" aria-label="Search">
    <button class="btn">Search</button>
  </form>

  <form method="post" action="<?= e(url(['page' => 'delete'])) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="folder" value="<?= e($folder) ?>">
    <?php if (!$rows): ?>
      <p class="empty"><?= $q !== '' ? 'Nothing found.' : 'No messages here.' ?></p>
    <?php else: ?>
    <table class="msgs">
      <?php foreach ($rows as $r):
          $open = url(['page' => 'read', 'folder' => $folder, 'uid' => $r->uid]);
          $who = who(hdr($isSent ? ($r->to ?? '') : ($r->from ?? '')));
      ?>
      <tr class="<?= $r->seen ? '' : 'unread' ?>">
        <td class="ck"><input type="checkbox" name="uids[]" value="<?= (int) $r->uid ?>" aria-label="Select message"></td>
        <td class="who"><a href="<?= e($open) ?>"><?= e($isSent ? "To: $who" : $who) ?></a></td>
        <td class="subj"><a href="<?= e($open) ?>"><?= e(hdr($r->subject ?? '') ?: '(no subject)') ?></a></td>
        <td class="date"><?= e(fmt_date($r->date ?? null)) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <div class="bar">
      <button class="btn">Delete selected</button>
      <span class="pager">
        <?php if ($p > 1): ?><a href="<?= e($link($p - 1)) ?>">← Newer</a><?php endif; ?>
        <span class="muted"><?= $p ?> / <?= $pages ?> (<?= $total ?>)</span>
        <?php if ($p < $pages): ?><a href="<?= e($link($p + 1)) ?>">Older →</a><?php endif; ?>
      </span>
    </div>
    <?php endif; ?>
  </form>
</section>
</div>
<?php
imap_close($m);
page_end();
