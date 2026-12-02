<?php
defined('APP') or exit;

csrf_check();
$m = mail_open();
$folder = select_folder($m, (string) ($_POST['folder'] ?? 'INBOX'));
$uids = array_filter(array_map('intval', (array) ($_POST['uids'] ?? [])));
if ($uids) {
    $set = implode(',', $uids);
    $trash = special_folder($m, 'trash');
    if ($folder === $trash) {
        imap_delete($m, $set, FT_UID); // already in Trash: delete for good
    } else {
        imap_mail_move($m, $set, $trash, CP_UID);
    }
    imap_expunge($m);
    imap_clear_errors();
    flash(count($uids) . ($folder === $trash ? ' deleted permanently.' : ' moved to Trash.'));
}
imap_close($m);
redirect(['page' => 'mail', 'folder' => $folder]);
