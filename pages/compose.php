<?php
defined('APP') or exit;

$m = mail_open();
$me = my_mailbox();
$f = ['to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '', 'in_reply_to' => '', 'references' => ''];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($f as $k => $_) {
        $f[$k] = (string) ($_POST[$k] ?? '');
    }
    try {
        $to = parse_rcpts($f['to']);
        $cc = parse_rcpts($f['cc']);
        $bcc = parse_rcpts($f['bcc']);
        if (!$to) {
            throw new InvalidArgumentException('Add at least one recipient.');
        }
        $all = array_values(array_unique(array_merge($to, $cc, $bcc)));
        if (count($all) > 50) {
            throw new InvalidArgumentException('Max 50 recipients per message (hosting send limits).');
        }
        $raw = build_message($_SESSION['user'], $me['display_name'], $to, $cc, $f['subject'], $f['body'],
            uploaded_files(), $f['in_reply_to'], $f['references']);
        smtp_send($_SESSION['user'], decrypt_str($_SESSION['upass']), $_SESSION['user'], $all, $raw);
        @imap_append($m, imap_ref(special_folder($m, 'sent')), $raw, '\\Seen'); // Bcc is not in $raw, as it should be
        imap_clear_errors();
        imap_close($m);
        flash('Message sent.');
        redirect(['page' => 'mail']);
    } catch (InvalidArgumentException | RuntimeException $e) {
        $error = $e->getMessage();
    }
} else {
    $mode = (string) ($_GET['mode'] ?? '');
    $msg = null;
    if (in_array($mode, ['reply', 'all', 'fwd'], true)) {
        select_folder($m, (string) ($_GET['folder'] ?? 'INBOX'));
        $msg = read_message($m, (int) ($_GET['uid'] ?? 0), false);
    }
    $quote = '';
    if ($msg) {
        $h = $msg['hdr'];
        $subj = hdr($h->subject ?? '');
        $text = $msg['text'] ?? html_to_text($msg['html'] ?? '');
        $from = addr_str(addr_list($h->from ?? []));
        $prefix = fn(string $p) => stripos($subj, $p) === 0 ? $subj : "$p $subj";
        if ($mode === 'fwd') {
            $f['subject'] = $prefix('Fwd:');
            $quote = "\n\n---------- Forwarded message ----------\nFrom: $from\nDate: " . ($h->date ?? '')
                . "\nSubject: $subj\nTo: " . addr_str(addr_list($h->to ?? [])) . "\n\n$text";
        } else {
            $f['subject'] = $prefix('Re:');
            $replyTo = array_column(addr_list($h->reply_to ?? $h->from ?? []), 'email');
            $f['to'] = implode(', ', $replyTo);
            if ($mode === 'all') {
                $others = array_column(array_merge(addr_list($h->to ?? []), addr_list($h->cc ?? [])), 'email');
                $f['cc'] = implode(', ', array_unique(array_diff($others, $replyTo, [$_SESSION['user']])));
            }
            $quote = "\n\nOn " . ($h->date ?? '') . ", $from wrote:\n" . preg_replace('/^/m', '> ', $text);
            $f['in_reply_to'] = $h->message_id ?? '';
            $f['references'] = trim(($h->references ?? '') . ' ' . ($h->message_id ?? ''));
        }
    }
    $f['body'] = ($me['signature'] !== '' ? "\n\n-- \n" . $me['signature'] : '') . $quote;
}

page_start('Compose');
?>
<div class="mail">
<?php mail_sidebar($m, ''); ?>
<form class="card compose" method="post" enctype="multipart/form-data" action="<?= e(url(['page' => 'compose'])) ?>">
  <h1>New message</h1>
  <?php if ($error): ?><div class="note error" role="alert"><?= e($error) ?><?= !empty($_FILES['files']['name'][0]) ? ' Attach files again.' : '' ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <input type="hidden" name="in_reply_to" value="<?= e($f['in_reply_to']) ?>">
  <input type="hidden" name="references" value="<?= e($f['references']) ?>">
  <label>To <input name="to" required value="<?= e($f['to']) ?>" placeholder="name@example.com, other@example.com"></label>
  <label>Cc <input name="cc" value="<?= e($f['cc']) ?>"></label>
  <label>Bcc <input name="bcc" value="<?= e($f['bcc']) ?>"></label>
  <label>Subject <input name="subject" maxlength="300" value="<?= e($f['subject']) ?>"></label>
  <label>Message <textarea name="body" rows="16"><?= e($f['body']) ?></textarea></label>
  <label>Attachments (max 20 MB total) <input type="file" name="files[]" multiple></label>
  <div class="bar"><button class="btn primary">Send</button><a class="btn" href="<?= e(url(['page' => 'mail'])) ?>">Cancel</a></div>
</form>
</div>
<?php
imap_close($m);
page_end();
