<?php
defined('APP') or exit;

/** $area: 'mail', 'admin' or 'none' (decides the top navigation). */
function page_start(string $title, string $area = 'mail'): void
{
    $company = defined('INSTALLING') ? 'Office Mail' : setting('company_name', 'Office Mail');
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title . ' · ' . $company) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="top">
  <a class="brand" href="index.php"><?= e($company) ?></a>
  <nav>
  <?php if ($area === 'mail' && !empty($_SESSION['user'])): ?>
    <a href="<?= e(url(['page' => 'mail'])) ?>">Inbox</a>
    <a href="<?= e(url(['page' => 'compose'])) ?>">Compose</a>
    <a href="<?= e(url(['page' => 'settings'])) ?>">Settings</a>
    <span class="me"><?= e($_SESSION['user']) ?></span>
    <form method="post" action="<?= e(url(['page' => 'logout'])) ?>"><?= csrf_field() ?><button class="link">Sign out</button></form>
  <?php elseif ($area === 'admin' && !empty($_SESSION['admin_id'])): ?>
    <a href="<?= e(url(['page' => 'admin'])) ?>">Mailboxes</a>
    <a href="<?= e(url(['page' => 'admin_domains'])) ?>">Domains</a>
    <a href="<?= e(url(['page' => 'admin_whatsapp'])) ?>">WhatsApp</a>
    <a href="<?= e(url(['page' => 'admin_settings'])) ?>">Settings</a>
    <form method="post" action="<?= e(url(['page' => 'admin_logout'])) ?>"><?= csrf_field() ?><button class="link">Sign out</button></form>
  <?php endif; ?>
  </nav>
</header>
<main>
<?php foreach ($flashes as [$type, $msg]): ?>
  <div class="note <?= e($type) ?>" role="status"><?= e($msg) ?></div>
<?php endforeach;
}

function page_end(): void
{
    echo "</main>\n</body>\n</html>\n";
}

function mail_sidebar($m, string $current): void
{
    $unseen = inbox_unseen($m);
    echo '<aside class="folders"><a class="btn primary" href="' . e(url(['page' => 'compose'])) . '">Compose</a><nav>';
    foreach (folder_list($m) as $f) {
        $label = $f['name'] === 'INBOX' ? 'Inbox' : $f['label'];
        $count = $f['name'] === 'INBOX' && $unseen ? ' <b class="count">' . $unseen . '</b>' : '';
        $on = $f['name'] === $current ? ' class="on" aria-current="page"' : '';
        echo '<a' . $on . ' href="' . e(url(['page' => 'mail', 'folder' => $f['name']])) . '">' . e($label) . $count . '</a>';
    }
    echo '</nav></aside>';
}
