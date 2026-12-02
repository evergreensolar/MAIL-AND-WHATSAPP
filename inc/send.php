<?php
defined('APP') or exit;

/** "a@x.com, Name <b@x.com>; c@x.com" -> ['a@x.com','b@x.com','c@x.com'] or throws. */
function parse_rcpts(string $s): array
{
    $out = [];
    foreach (preg_split('/[,;]+/', $s) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        if (preg_match('/<([^>]+)>/', $part, $mm)) {
            $part = trim($mm[1]);
        }
        if (!filter_var($part, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid address: $part");
        }
        $out[] = strtolower($part);
    }
    return array_values(array_unique($out));
}

function no_crlf(string $s): string
{
    return trim(preg_replace('/[\r\n\t]+/', ' ', $s));
}

function enc_header(string $s): string
{
    return preg_match('/[^\x20-\x7e]/', $s) ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
}

function fmt_addr(string $email, string $name = ''): string
{
    $name = no_crlf(str_replace(['"', '\\'], '', $name));
    if ($name === '') {
        return $email;
    }
    return (preg_match('/[^\x20-\x7e]/', $name) ? enc_header($name) : '"' . $name . '"') . " <$email>";
}

/**
 * Builds a complete RFC 5322 message (text/plain + optional attachments).
 * $files: list of ['name' => ..., 'type' => ..., 'data' => ...]
 */
function build_message(string $from, string $fromName, array $to, array $cc, string $subject, string $text, array $files, string $inReplyTo = '', string $refs = ''): string
{
    $domain = substr(strrchr($from, '@'), 1);
    $h = [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . fmt_addr($from, $fromName),
        'To: ' . implode(', ', $to),
    ];
    if ($cc) {
        $h[] = 'Cc: ' . implode(', ', $cc);
    }
    $h[] = 'Subject: ' . enc_header(mb_substr(no_crlf($subject), 0, 300));
    $h[] = 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
    if (($inReplyTo = no_crlf($inReplyTo)) !== '') {
        $h[] = 'In-Reply-To: ' . $inReplyTo;
        $h[] = 'References: ' . mb_substr(no_crlf($refs !== '' ? $refs : $inReplyTo), 0, 2000);
    }
    $h[] = 'MIME-Version: 1.0';

    $text = preg_replace('/\r\n|\r|\n/', "\r\n", $text);
    $textPart = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text));
    if (!$files) {
        return implode("\r\n", $h) . "\r\n" . $textPart;
    }

    $b = '=_' . bin2hex(random_bytes(12));
    $h[] = 'Content-Type: multipart/mixed; boundary="' . $b . '"';
    $body = "--$b\r\n$textPart";
    foreach ($files as $f) {
        $ascii = preg_replace('/[^\w.\-]/', '_', $f['name']);
        $star = "UTF-8''" . rawurlencode($f['name']);
        $body .= "--$b\r\n"
            . "Content-Type: {$f['type']}; name=\"$ascii\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"$ascii\"; filename*=$star\r\n\r\n"
            . chunk_split(base64_encode($f['data']));
    }
    return implode("\r\n", $h) . "\r\n\r\n" . $body . "--$b--\r\n";
}

/** Reads the compose form's attachments. Limit: 20 MB total. */
function uploaded_files(): array
{
    $F = $_FILES['files'] ?? null;
    if (!$F || !is_array($F['name'])) {
        return [];
    }
    $out = [];
    $total = 0;
    foreach ($F['name'] as $i => $name) {
        if ($F['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($F['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($F['tmp_name'][$i])) {
            throw new InvalidArgumentException("Could not upload \"$name\" (file too large?).");
        }
        $total += $F['size'][$i];
        if ($total > 20 * 1024 * 1024) {
            throw new InvalidArgumentException('Attachments are limited to 20 MB in total.');
        }
        $type = function_exists('mime_content_type') ? (string) mime_content_type($F['tmp_name'][$i]) : '';
        $out[] = [
            'name' => basename(no_crlf($name)),
            'type' => preg_match('#^[\w.+-]+/[\w.+-]+$#', $type) ? $type : 'application/octet-stream',
            'data' => file_get_contents($F['tmp_name'][$i]),
        ];
    }
    return $out;
}

/** Sends $raw through the hosting's SMTP server with the user's own login (keeps SPF/DKIM happy). */
function smtp_send(string $user, string $pass, string $from, array $rcpts, string $raw): void
{
    $host = setting('smtp_host', 'localhost');
    $port = (int) setting('smtp_port', '465');
    $ssl = is_local($host) ? ['verify_peer' => false, 'verify_peer_name' => false] : []; // cert never matches "localhost"
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 20,
        STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
    if (!$fp) {
        throw new RuntimeException("Could not reach the SMTP server: $errstr");
    }
    stream_set_timeout($fp, 60);

    $cmd = function (?string $line, array $ok) use ($fp): string {
        if ($line !== null) {
            fwrite($fp, $line . "\r\n");
        }
        $resp = '';
        while (($l = fgets($fp, 2048)) !== false) {
            $resp .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') {
                break;
            }
        }
        if (!in_array((int) substr($resp, 0, 3), $ok, true)) {
            throw new RuntimeException('Mail server refused: ' . trim($resp));
        }
        return $resp;
    };

    try {
        $cmd(null, [220]);
        $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
        $cmd($ehlo, [250]);
        if ($port !== 465) {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP TLS handshake failed.');
            }
            $cmd($ehlo, [250]);
        }
        $cmd('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), [235]);
        $cmd("MAIL FROM:<$from>", [250]);
        foreach ($rcpts as $r) {
            $cmd("RCPT TO:<$r>", [250, 251]);
        }
        $cmd('DATA', [354]);
        $cmd(rtrim(preg_replace('/^\./m', '..', $raw), "\r\n") . "\r\n.", [250]); // dot-stuffing
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}
