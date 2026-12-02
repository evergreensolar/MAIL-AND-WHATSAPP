<?php
defined('APP') or exit;

const PER_PAGE = 50;

const SCHEMA_VERSION = '3'; // bump whenever SCHEMA changes

const SCHEMA = [
    "CREATE TABLE IF NOT EXISTS settings (
        k VARCHAR(64) PRIMARY KEY,
        v TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS admins (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(64) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS mailboxes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(190) NOT NULL UNIQUE,
        display_name VARCHAR(190) NOT NULL DEFAULT '',
        signature TEXT NULL,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS domains (
        domain VARCHAR(190) PRIMARY KEY,
        role VARCHAR(20) NOT NULL,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    // ---- WhatsApp (times are unix seconds: no MySQL/PHP timezone mismatch) ----
    "CREATE TABLE IF NOT EXISTS wa_accounts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(190) NOT NULL,
        phone_number_id VARCHAR(32) NOT NULL UNIQUE,
        waba_id VARCHAR(32) NOT NULL,
        access_token TEXT NOT NULL,
        app_secret TEXT NOT NULL,
        verify_token VARCHAR(64) NOT NULL,
        created_at INT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS wa_events (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        payload MEDIUMTEXT NOT NULL,
        status VARCHAR(10) NOT NULL,
        attempts TINYINT NOT NULL DEFAULT 0,
        last_error TEXT NULL,
        received_at INT NOT NULL,
        locked_at INT NULL,
        INDEX status_id (status, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS wa_contacts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        wa_id VARCHAR(32) NOT NULL,
        name VARCHAR(190) NOT NULL DEFAULT '',
        last_inbound_at INT NULL,
        created_at INT NOT NULL,
        UNIQUE KEY acc_wa (account_id, wa_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS wa_messages (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        contact_id INT NOT NULL,
        direction VARCHAR(3) NOT NULL,
        wa_message_id VARCHAR(128) NULL UNIQUE,
        type VARCHAR(20) NOT NULL,
        body TEXT NOT NULL,
        media_id VARCHAR(64) NULL,
        media_path VARCHAR(255) NULL,
        media_mime VARCHAR(100) NULL,
        status VARCHAR(12) NOT NULL,
        error TEXT NULL,
        sent_by VARCHAR(190) NOT NULL DEFAULT '',
        raw MEDIUMTEXT NOT NULL,
        ts INT NOT NULL,
        status_at INT NULL,
        INDEX contact_id_id (contact_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS wa_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        name VARCHAR(190) NOT NULL,
        language VARCHAR(20) NOT NULL,
        category VARCHAR(30) NOT NULL,
        status VARCHAR(20) NOT NULL,
        components MEDIUMTEXT NOT NULL,
        synced_at INT NOT NULL,
        UNIQUE KEY acc_name_lang (account_id, name, language)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS wa_leads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        contact_id INT NOT NULL,
        flow_token VARCHAR(64) NOT NULL UNIQUE,
        property_type VARCHAR(20) NOT NULL,
        status VARCHAR(20) NOT NULL,
        answers TEXT NULL,
        inquiry_no VARCHAR(100) NULL,
        erp_error TEXT NULL,
        erp_attempts TINYINT NOT NULL DEFAULT 0,
        created_at INT NOT NULL,
        updated_at INT NOT NULL,
        INDEX contact (contact_id),
        INDEX status_updated (status, updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        who VARCHAR(190) NOT NULL,
        ok TINYINT NOT NULL,
        at DATETIME NOT NULL,
        INDEX ip_at (ip, at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
];

function cfg(string $k)
{
    global $CONFIG;
    return $CONFIG[$k] ?? null;
}

function make_pdo(array $d): PDO
{
    return new PDO(
        "mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4",
        $d['user'],
        $d['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function db(): PDO
{
    static $pdo;
    return $pdo ??= make_pdo(cfg('db'));
}

function setting(string $k, string $default = ''): string
{
    static $cache;
    $cache ??= db()->query('SELECT k, v FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    return isset($cache[$k]) && $cache[$k] !== '' ? $cache[$k] : $default;
}

function save_settings(array $kv): void
{
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    foreach ($kv as $k => $v) {
        $st->execute([$k, (string) $v]);
    }
}

/** Returns a list of problems with the given settings (empty = valid). */
function settings_errors(array $s): array
{
    $err = [];
    if (isset($s['domain']) && !preg_match('/^(?=.{3,190}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $s['domain'])) {
        $err[] = 'Mail domain looks wrong (example: yourcompany.com).';
    }
    if (isset($s['timezone']) && !in_array($s['timezone'], timezone_identifiers_list(), true)) {
        $err[] = 'Unknown timezone (example: Asia/Dhaka, Asia/Kolkata).';
    }
    foreach (['imap_port', 'smtp_port'] as $p) {
        if (isset($s[$p]) && !preg_match('/^\d{2,5}$/', $s[$p])) {
            $err[] = "$p must be a number.";
        }
    }
    foreach (['imap_host', 'smtp_host', 'cpanel_host'] as $h) {
        if (isset($s[$h]) && !preg_match('/^[a-z0-9.:-]+$/i', $s[$h])) {
            $err[] = "$h looks wrong.";
        }
    }
    return $err;
}

function e($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(array $q): string
{
    return 'index.php?' . http_build_query($q);
}

function redirect(array $q): never
{
    header('Location: ' . url($q));
    exit;
}

function post(string $k): string
{
    return trim((string) ($_POST[$k] ?? ''));
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function is_local(string $host): bool
{
    return in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
}

function start_session(): void
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('OFFICEMAIL');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
    session_start();
    // 2 hours idle = signed out
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > 7200) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
}

function security_headers(): void
{
    // No JavaScript anywhere; e-mail HTML is shown in a sandboxed iframe that inherits this policy.
    header("Content-Security-Policy: default-src 'self'; script-src 'none'; img-src * data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; form-action 'self'; base-uri 'self'");
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function csrf_check(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Request expired or upload too large. Go back, reload the page and try again.');
    }
}

/* ---- encryption (mail password in session, API tokens in DB) ----
 * AES-256-GCM via openssl (every host has it; sodium is often missing on Hostinger).
 * Stored as base64(iv 12 bytes . tag 16 bytes . ciphertext). */

function encrypt_str(string $plain): string
{
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', base64_decode(cfg('app_key')), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function decrypt_str(string $enc): string
{
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) < 28) {
        return '';
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', base64_decode(cfg('app_key')), OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

/* ---- brute-force protection ---- */

function too_many_attempts(): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND ok = 0 AND at > NOW() - INTERVAL 15 MINUTE');
    $st->execute([$_SERVER['REMOTE_ADDR'] ?? '']);
    return (int) $st->fetchColumn() >= 10;
}

function log_attempt(string $who, bool $ok): void
{
    db()->prepare('INSERT INTO login_attempts (ip, who, ok, at) VALUES (?, ?, ?, NOW())')
        ->execute([$_SERVER['REMOTE_ADDR'] ?? '', substr($who, 0, 190), $ok ? 1 : 0]);
    if (random_int(1, 50) === 1) {
        db()->exec('DELETE FROM login_attempts WHERE at < NOW() - INTERVAL 30 DAY');
    }
}

const DOMAIN_ROLES = ['department' => 'Department', 'marketing' => 'Marketing'];

/** domain => role. The main domain (Admin → Settings) comes first; extra ones live in the domains table. */
function domain_list(): array
{
    static $list;
    if ($list === null) {
        $list = [strtolower(setting('domain')) => 'main'];
        foreach (db()->query('SELECT domain, role FROM domains ORDER BY domain') as $r) {
            $list[$r['domain']] ??= $r['role'];
        }
    }
    return $list;
}

/** "rahim@sales.x.com" -> ['rahim', 'sales.x.com'] when that domain is managed here, else null. */
function managed_address(string $email): ?array
{
    $email = strtolower(trim($email));
    $at = strrpos($email, '@');
    if ($at === false || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $domain = substr($email, $at + 1);
    return isset(domain_list()[$domain]) ? [substr($email, 0, $at), $domain] : null;
}

function my_mailbox(): array
{
    $st = db()->prepare('SELECT display_name, signature FROM mailboxes WHERE email = ?');
    $st->execute([$_SESSION['user']]);
    $r = $st->fetch() ?: [];
    return ['display_name' => $r['display_name'] ?? '', 'signature' => $r['signature'] ?? ''];
}
