<?php
defined('APP') or exit;

/** "{host:port/flags}folder" string that ext-imap expects. */
function imap_ref(string $folder = ''): string
{
    $host = setting('imap_host', 'localhost');
    $port = (int) setting('imap_port', '993');
    $flags = $port === 143 ? '/imap/tls' : '/imap/ssl';
    if (is_local($host)) {
        $flags .= '/novalidate-cert'; // the server cert never matches "localhost"; traffic stays on this machine
    }
    return '{' . $host . ':' . $port . $flags . '}' . $folder;
}

function imap_clear_errors(): void
{
    imap_errors();
    imap_alerts();
}

function imap_check_login(string $user, string $pass): bool
{
    // 1 retry only: cPanel's brute-force guard (cPHulk) counts every failed try
    $m = @imap_open(imap_ref('INBOX'), $user, $pass, OP_HALFOPEN, 1);
    imap_clear_errors();
    if (!$m) {
        return false;
    }
    imap_close($m);
    return true;
}

/** Opens INBOX for the signed-in user. */
function mail_open()
{
    $m = @imap_open(imap_ref('INBOX'), $_SESSION['user'], decrypt_str($_SESSION['upass']), 0, 1);
    $err = (string) imap_last_error();
    imap_clear_errors();
    if (!$m) {
        throw new RuntimeException('Could not connect to the mail server. ' . $err);
    }
    return $m;
}

function folder_list($m): array
{
    static $cache;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    foreach (imap_getmailboxes($m, imap_ref(), '*') ?: [] as $b) {
        $name = substr($b->name, strpos($b->name, '}') + 1);
        $parts = $b->delimiter ? explode($b->delimiter, $name) : [$name];
        $cache[] = ['name' => $name, 'delim' => (string) $b->delimiter, 'label' => imap_mutf7_to_utf8(end($parts)) ?: end($parts)];
    }
    usort($cache, fn($a, $b) => [$a['name'] !== 'INBOX', $a['name']] <=> [$b['name'] !== 'INBOX', $b['name']]);
    imap_clear_errors();
    return $cache;
}

/** Switches the connection to $folder if it exists, else stays on INBOX. Returns the folder in use. */
function select_folder($m, string $folder): string
{
    if ($folder === 'INBOX') {
        return 'INBOX';
    }
    foreach (folder_list($m) as $f) {
        if ($f['name'] === $folder) {
            if (!imap_reopen($m, imap_ref($folder))) {
                throw new RuntimeException('Could not open folder.');
            }
            return $folder;
        }
    }
    return 'INBOX';
}

const SPECIAL = [
    'sent' => ['sent', 'sent items', 'sent messages', 'sent mail'],
    'trash' => ['trash', 'deleted items', 'deleted messages', 'bin'],
];

function folder_kind($m, string $folder): string
{
    foreach (folder_list($m) as $f) {
        if ($f['name'] === $folder) {
            foreach (SPECIAL as $kind => $names) {
                if (in_array(strtolower($f['label']), $names, true)) {
                    return $kind;
                }
            }
        }
    }
    return '';
}

/** Finds the Sent/Trash folder, creating "INBOX.Sent" style (cPanel/Dovecot layout) if missing. */
function special_folder($m, string $kind): string
{
    $list = folder_list($m);
    foreach ($list as $f) {
        if (in_array(strtolower($f['label']), SPECIAL[$kind], true)) {
            return $f['name'];
        }
    }
    $name = 'INBOX' . ($list[0]['delim'] ?? '.') . ucfirst($kind);
    @imap_createmailbox($m, imap_ref($name));
    @imap_subscribe($m, imap_ref($name));
    imap_clear_errors();
    return $name;
}

function inbox_unseen($m): int
{
    $s = @imap_status($m, imap_ref('INBOX'), SA_UNSEEN);
    return $s ? (int) $s->unseen : 0;
}

/** Returns [overview rows for this page, total count], newest first. */
function list_messages($m, int $page, string $q): array
{
    $criteria = $q === '' ? 'ALL' : 'TEXT "' . addcslashes($q, "\"\\") . '"';
    $uids = @imap_sort($m, SORTARRIVAL, true, SE_UID, $criteria, $q === '' ? null : 'UTF-8') ?: [];
    imap_clear_errors();
    $slice = array_slice($uids, ($page - 1) * PER_PAGE, PER_PAGE);
    $byUid = [];
    foreach ($slice ? imap_fetch_overview($m, implode(',', $slice), FT_UID) : [] as $r) {
        $byUid[$r->uid] = $r;
    }
    $rows = [];
    foreach ($slice as $u) {
        if (isset($byUid[$u])) {
            $rows[] = $byUid[$u];
        }
    }
    return [$rows, count($uids)];
}

/** Decodes "=?UTF-8?B?...?=" style headers. */
function hdr(?string $s): string
{
    if ($s === null || $s === '') {
        return '';
    }
    $r = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    return mb_scrub($r === false ? $s : $r, 'UTF-8');
}

/** "Name <a@b>" -> "Name" for compact lists. */
function who(string $decoded): string
{
    $name = trim(preg_replace('/\s*<[^>]*>\s*$/', '', $decoded), " \"'");
    return $name !== '' ? $name : trim($decoded, '<> ');
}

function addr_list($arr): array
{
    $out = [];
    foreach (is_array($arr) ? $arr : [] as $a) {
        if (isset($a->mailbox, $a->host) && $a->host !== '.SYNTAX-ERROR.') {
            $out[] = ['email' => strtolower($a->mailbox . '@' . $a->host), 'name' => hdr($a->personal ?? '')];
        }
    }
    return $out;
}

function addr_str(array $list): string
{
    return implode(', ', array_map(fn($a) => $a['name'] !== '' ? "{$a['name']} <{$a['email']}>" : $a['email'], $list));
}

function to_utf8(string $s, string $charset): string
{
    $cs = strtoupper(trim($charset, " \"'"));
    if ($cs === '' || $cs === 'UTF-8' || $cs === 'US-ASCII') {
        return mb_scrub($s, 'UTF-8');
    }
    try {
        $r = mb_convert_encoding($s, 'UTF-8', $cs);
    } catch (\ValueError) {
        $r = @iconv($cs, 'UTF-8//IGNORE', $s);
    }
    return mb_scrub($r === false ? $s : $r, 'UTF-8');
}

function decode_transfer(string $s, int $enc): string
{
    return match ($enc) {
        ENCBASE64 => (string) base64_decode($s),
        ENCQUOTEDPRINTABLE => quoted_printable_decode($s),
        default => $s,
    };
}

/** Walks the MIME tree: fills $out['text'], $out['html'] (first of each) and $out['atts']. */
function walk_part($m, int $uid, object $p, string $num, array &$out, bool $fetchText): void
{
    if ($p->type === TYPEMULTIPART) {
        foreach ($p->parts ?? [] as $i => $sub) {
            walk_part($m, $uid, $sub, ($num === '' ? '' : $num . '.') . ($i + 1), $out, $fetchText);
        }
        return;
    }
    $no = $num === '' ? '1' : $num;
    $params = [];
    foreach (['parameters', 'dparameters'] as $k) {
        if (!empty($p->{'if' . $k})) {
            foreach ($p->$k as $x) {
                $params[strtolower($x->attribute)] = $x->value;
            }
        }
    }
    $name = $params['filename'] ?? $params['name'] ?? '';
    if ($name === '' && isset($params['filename*']) && preg_match("/^([^']*)'[^']*'(.*)$/", $params['filename*'], $mm)) {
        $name = to_utf8(rawurldecode($mm[2]), $mm[1]); // RFC 2231 encoded file name
    }
    $disp = !empty($p->ifdisposition) ? strtolower($p->disposition) : '';

    if ($p->type === TYPETEXT && $disp !== 'attachment' && $name === '') {
        $kind = strtolower($p->subtype ?? 'plain') === 'html' ? 'html' : 'text';
        if ($fetchText && $out[$kind] === null) {
            $raw = (string) imap_fetchbody($m, $uid, $no, FT_UID | FT_PEEK);
            $out[$kind] = to_utf8(decode_transfer($raw, (int) $p->encoding), $params['charset'] ?? '');
        }
        return;
    }
    $out['atts'][] = [
        'part' => $no,
        'name' => $name !== '' ? hdr($name) : 'attachment-' . $no,
        'size' => (int) ($p->bytes ?? 0),
        'enc' => (int) $p->encoding,
    ];
}

function read_message($m, int $uid, bool $markSeen = true): ?array
{
    $s = @imap_fetchstructure($m, $uid, FT_UID);
    $rawHeader = @imap_fetchheader($m, $uid, FT_UID);
    imap_clear_errors();
    if (!$s || !$rawHeader) {
        return null;
    }
    $out = ['text' => null, 'html' => null, 'atts' => []];
    walk_part($m, $uid, $s, '', $out, true);
    if ($markSeen) {
        imap_setflag_full($m, (string) $uid, '\\Seen', ST_UID);
    }
    return ['hdr' => imap_rfc822_parse_headers($rawHeader)] + $out;
}

function fetch_attachment($m, int $uid, string $part): ?array
{
    $s = @imap_fetchstructure($m, $uid, FT_UID);
    imap_clear_errors();
    if (!$s) {
        return null;
    }
    $out = ['text' => null, 'html' => null, 'atts' => []];
    walk_part($m, $uid, $s, '', $out, false);
    foreach ($out['atts'] as $a) {
        if ($a['part'] === $part) {
            $a['data'] = decode_transfer((string) imap_fetchbody($m, $uid, $part, FT_UID | FT_PEEK), $a['enc']);
            return $a;
        }
    }
    return null;
}

function html_to_text(string $html): string
{
    $html = preg_replace(['#<(style|script)[^>]*>.*?</\1>#is', '#<br\s*/?>#i', '#</(p|div|tr|h\d|li)>#i'], ['', "\n", "\n"], $html);
    return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function fmt_date(?string $d): string
{
    $t = $d ? strtotime($d) : false;
    if (!$t) {
        return '';
    }
    return date('Y-m-d') === date('Y-m-d', $t) ? date('H:i', $t) : date('d M Y', $t);
}

function fmt_size(int $b): string
{
    return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
}
