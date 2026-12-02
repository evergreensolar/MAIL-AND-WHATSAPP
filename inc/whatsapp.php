<?php
/*
 * WhatsApp Cloud API: the one module that talks to Meta.
 *  - wa_api(): HTTP calls with retries
 *  - wa_text() / wa_media() / wa_template() / ...: pure payload builders
 *  - wa_send(): sends + records a message (enforces the 24-hour window)
 *  - wa_process_payload(): stores webhook messages and status updates
 */
defined('APP') or exit;

const WA_GRAPH_VERSION = 'v26.0'; // upgrade Meta's API here, one line

class WaError extends RuntimeException
{
}

/* ---------------- accounts ---------------- */

function wa_decrypt_account(array $a): array
{
    $a['token'] = decrypt_str($a['access_token']);
    $a['secret'] = decrypt_str($a['app_secret']);
    return $a;
}

function wa_account(int $id): array
{
    $st = db()->prepare('SELECT * FROM wa_accounts WHERE id = ?');
    $st->execute([$id]);
    $a = $st->fetch();
    if (!$a) {
        throw new WaError('WhatsApp number not found.');
    }
    return wa_decrypt_account($a);
}

function wa_account_by_phone(string $phoneNumberId): ?array
{
    $st = db()->prepare('SELECT * FROM wa_accounts WHERE phone_number_id = ?');
    $st->execute([$phoneNumberId]);
    $a = $st->fetch();
    return $a ? wa_decrypt_account($a) : null;
}

/* ---------------- connect: discover numbers + set webhook ---------------- */

/** WABA ids a token may use, from Meta's debug_token answer. */
function wa_scope_wabas(array $debug): array
{
    $ids = [];
    foreach ($debug['granular_scopes'] ?? [] as $s) {
        if (in_array($s['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
            foreach ($s['target_ids'] ?? [] as $id) {
                $ids[(string) $id] = true;
            }
        }
    }
    return array_map('strval', array_keys($ids)); // numeric keys come back as int
}

/**
 * Checks token + app secret and lists every WhatsApp number the token can use.
 * Returns [app id, [['waba_id', 'waba_name', 'phone_number_id', 'display', 'verified_name', 'quality'], ...]].
 */
function wa_discover(string $token, string $secret): array
{
    $acc = ['token' => $token];
    $dbg = wa_api($acc, 'GET', 'debug_token?input_token=' . urlencode($token))['data'] ?? [];
    if (empty($dbg['is_valid'])) {
        throw new WaError('This token is not valid (expired or revoked). Generate a new one.');
    }
    $appId = (string) ($dbg['app_id'] ?? '');
    try { // a wrong app secret makes Meta reject the proof
        wa_api($acc, 'GET', $appId . '?fields=name&appsecret_proof=' . hash_hmac('sha256', $token, $secret));
    } catch (WaError) {
        throw new WaError('The App secret does not belong to this token\'s app. Copy it again from App settings → Basic.');
    }
    $wabas = wa_scope_wabas($dbg);
    if (!$wabas) {
        throw new WaError('This token has no WhatsApp account. Business Settings → System users → Assign assets: add your WhatsApp account (Full control), then generate the token again with whatsapp_business_management + whatsapp_business_messaging.');
    }
    $numbers = [];
    foreach ($wabas as $w) {
        try {
            $name = wa_api($acc, 'GET', "$w?fields=name")['name'] ?? $w;
            foreach (wa_api($acc, 'GET', "$w/phone_numbers?fields=id,display_phone_number,verified_name,quality_rating")['data'] ?? [] as $p) {
                $numbers[] = ['waba_id' => $w, 'waba_name' => $name, 'phone_number_id' => (string) $p['id'],
                    'display' => $p['display_phone_number'] ?? '', 'verified_name' => $p['verified_name'] ?? '', 'quality' => $p['quality_rating'] ?? ''];
            }
        } catch (WaError) {
            continue; // an id in the token that is not a WABA we can read
        }
    }
    return [$appId, $numbers];
}

/** The app id behind an account's token. */
function wa_app_id(array $acc): string
{
    return (string) (wa_api($acc, 'GET', 'debug_token?input_token=' . urlencode($acc['token']))['data']['app_id'] ?? '');
}

/**
 * Points Meta's webhook at this app: app-level URL + "messages" field, then this WABA
 * subscribed with an override URL (wins over any URL an older service set for it).
 * Meta calls our webhook GET to verify, so the account row must already be saved.
 */
function wa_connect_webhook(array $acc, string $webhookUrl, string $appId = ''): void
{
    $appId = $appId ?: wa_app_id($acc);
    wa_api(['token' => $appId . '|' . $acc['secret']], 'POST', "$appId/subscriptions", [
        'object' => 'whatsapp_business_account',
        'callback_url' => $webhookUrl,
        'verify_token' => $acc['verify_token'],
        'fields' => 'messages',
    ]);
    wa_api($acc, 'POST', $acc['waba_id'] . '/subscribed_apps', [
        'override_callback_uri' => $webhookUrl,
        'verify_token' => $acc['verify_token'],
    ]);
}

function wa_webhook_url(): string
{
    return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'your-domain') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/webhooks/whatsapp';
}

/* ---------------- webhook security ---------------- */

/** Meta signs the raw body: X-Hub-Signature-256: sha256=<hex HMAC with the app secret>. */
function wa_signature_valid(string $raw, string $header, string $secret): bool
{
    return $secret !== '' && hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $header);
}

/** Any of our numbers' app secrets may have signed it (several Meta apps are possible). */
function wa_signature_ok(string $raw, string $header): bool
{
    foreach (db()->query('SELECT app_secret FROM wa_accounts')->fetchAll(PDO::FETCH_COLUMN) as $enc) {
        if (wa_signature_valid($raw, $header, decrypt_str($enc))) {
            return true;
        }
    }
    return false;
}

function wa_verify_token_ok(string $token): bool
{
    foreach (db()->query('SELECT verify_token FROM wa_accounts')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (hash_equals($t, $token)) {
            return true;
        }
    }
    return false;
}

/* ---------------- HTTP ---------------- */

/**
 * Calls graph.facebook.com. $body array = JSON, or with $multipart = form upload (CURLFile values).
 * Retries twice on network errors, 5xx and rate limits. Throws WaError with Meta's code + message.
 */
function wa_api(array $acc, string $method, string $path, ?array $body = null, bool $multipart = false): array
{
    $base = getenv('WA_GRAPH_BASE') ?: 'https://graph.facebook.com/'; // env override is for tests only
    $url = $base . WA_GRAPH_VERSION . '/' . ltrim($path, '/');
    for ($try = 1; ; $try++) {
        $headers = ['Authorization: Bearer ' . $acc['token']];
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30];
        if ($body !== null) {
            if ($multipart) {
                $opts[CURLOPT_POSTFIELDS] = $body;
            } else {
                $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $headers[] = 'Content-Type: application/json';
            }
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        $json = is_string($res) ? json_decode($res, true) : null;
        $err = is_array($json) ? ($json['error'] ?? null) : null;
        $code = (int) ($err['code'] ?? 0);
        // 4 = app rate limit, 80007 = WABA rate limit, 130429 = throughput limit
        $retry = $res === false || $http >= 500 || $http === 429 || in_array($code, [4, 80007, 130429], true);
        if ($retry && $try < 3) {
            sleep($try);
            continue;
        }
        if ($res === false) {
            throw new WaError("Cannot reach WhatsApp API: $curlErr");
        }
        if ($http >= 400 || $err) {
            $msg = $err['error_data']['details'] ?? $err['error_user_msg'] ?? $err['message'] ?? "HTTP $http";
            error_log(json_encode(['wa_api_error' => $code ?: $http, 'message' => $msg, 'method' => $method, 'path' => strtok($path, '?')]));
            throw new WaError('WhatsApp API error ' . ($code ?: $http) . ": $msg", $code ?: $http);
        }
        return is_array($json) ? $json : [];
    }
}

/* ---------------- payload builders (pure) ---------------- */

function wa_text(string $body): array
{
    return ['type' => 'text', 'text' => ['body' => $body, 'preview_url' => true]];
}

/** $kind: image|video|audio|document|sticker. $ref: uploaded media id or a public https URL. */
function wa_media(string $kind, string $ref, string $caption = '', string $filename = ''): array
{
    $m = [preg_match('#^https://#', $ref) ? 'link' : 'id' => $ref];
    if ($caption !== '' && in_array($kind, ['image', 'video', 'document'], true)) {
        $m['caption'] = $caption;
    }
    if ($kind === 'document' && $filename !== '') {
        $m['filename'] = $filename;
    }
    return ['type' => $kind, $kind => $m];
}

/** Placeholders in a template's BODY text, in order: ['1','2'] or ['customer_name', ...]. */
function wa_template_vars(array $components): array
{
    foreach ($components as $c) {
        if (($c['type'] ?? '') === 'BODY' && preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $c['text'] ?? '', $m)) {
            return array_values(array_unique($m[1]));
        }
    }
    return [];
}

/**
 * $params: placeholder => value, e.g. ['1' => 'Rahim'] or ['customer_name' => 'Rahim'].
 * shortcut: only BODY variables; header media/variables and button params come with the template picker (Phase 3).
 */
function wa_template(string $name, string $lang, array $params = []): array
{
    $t = ['name' => $name, 'language' => ['code' => $lang]];
    if ($params) {
        $named = !ctype_digit(implode('', array_map('strval', array_keys($params))));
        if (!$named) {
            ksort($params, SORT_NUMERIC);
        }
        $p = [];
        foreach ($params as $k => $v) {
            $p[] = ['type' => 'text', 'text' => (string) $v] + ($named ? ['parameter_name' => (string) $k] : []);
        }
        $t['components'] = [['type' => 'body', 'parameters' => $p]];
    }
    return ['type' => 'template', 'template' => $t];
}

/** Up to 3 reply buttons: [id => title]. */
function wa_buttons(string $body, array $buttons, string $header = '', string $footer = ''): array
{
    if (count($buttons) < 1 || count($buttons) > 3) {
        throw new InvalidArgumentException('WhatsApp allows 1 to 3 buttons.');
    }
    $btns = [];
    foreach ($buttons as $id => $title) {
        $btns[] = ['type' => 'reply', 'reply' => ['id' => (string) $id, 'title' => mb_substr((string) $title, 0, 20)]];
    }
    return wa_interactive(['type' => 'button', 'action' => ['buttons' => $btns]], $body, $header, $footer);
}

/** Up to 10 rows: [id => title] or [id => [title, description]]. */
function wa_list(string $body, string $buttonLabel, array $rows, string $header = '', string $footer = ''): array
{
    if (count($rows) < 1 || count($rows) > 10) {
        throw new InvalidArgumentException('WhatsApp lists allow 1 to 10 rows.');
    }
    $r = [];
    foreach ($rows as $id => $row) {
        [$title, $desc] = is_array($row) ? $row + [1 => ''] : [$row, ''];
        $r[] = ['id' => (string) $id, 'title' => mb_substr((string) $title, 0, 24)] + ($desc !== '' ? ['description' => mb_substr($desc, 0, 72)] : []);
    }
    $action = ['button' => mb_substr($buttonLabel, 0, 20), 'sections' => [['title' => 'Options', 'rows' => $r]]];
    return wa_interactive(['type' => 'list', 'action' => $action], $body, $header, $footer);
}

/** The "Get Started" message that opens a WhatsApp Flow (form). */
function wa_flow(string $flowId, string $flowToken, string $cta, string $body, string $screen, array $data = [], bool $draft = false, string $header = '', string $footer = ''): array
{
    $params = [
        'flow_message_version' => '3',
        'flow_token' => $flowToken,
        'flow_id' => $flowId,
        'flow_cta' => mb_substr($cta, 0, 30),
        'flow_action' => 'navigate',
        'flow_action_payload' => ['screen' => $screen, 'data' => $data ?: new stdClass()], // {} not []
    ];
    if ($draft) {
        $params['mode'] = 'draft';
    }
    return wa_interactive(['type' => 'flow', 'action' => ['name' => 'flow', 'parameters' => $params]], $body, $header, $footer);
}

function wa_interactive(array $i, string $body, string $header, string $footer): array
{
    $i['body'] = ['text' => $body];
    if ($header !== '') {
        $i['header'] = ['type' => 'text', 'text' => $header];
    }
    if ($footer !== '') {
        $i['footer'] = ['text' => $footer];
    }
    return ['type' => 'interactive', 'interactive' => $i];
}

function wa_reaction(string $waMessageId, string $emoji): array
{
    return ['type' => 'reaction', 'reaction' => ['message_id' => $waMessageId, 'emoji' => $emoji]];
}

/** One line for the inbox list / message log. */
function wa_summary(array $p): string
{
    $t = $p['type'];
    return match ($t) {
        'text' => $p['text']['body'],
        'template' => 'Template: ' . $p['template']['name'],
        'interactive' => $p['interactive']['body']['text'] ?? '[interactive]',
        'reaction' => $p['reaction']['emoji'],
        default => trim('[' . $t . '] ' . ($p[$t]['caption'] ?? $p[$t]['filename'] ?? '')),
    };
}

/* ---------------- sending ---------------- */

/** Customer service window: free-form messages only within 24h of the customer's last message. */
function wa_window_open(array $contact, ?int $now = null): bool
{
    return !empty($contact['last_inbound_at']) && (int) $contact['last_inbound_at'] > ($now ?? time()) - 86400;
}

function wa_contact(int $accountId, string $waId, string $name = ''): array
{
    db()->prepare("INSERT INTO wa_contacts (account_id, wa_id, name, created_at) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name = IF(VALUES(name) <> '', VALUES(name), name)")
        ->execute([$accountId, $waId, mb_substr($name, 0, 190), time()]);
    $st = db()->prepare('SELECT * FROM wa_contacts WHERE account_id = ? AND wa_id = ?');
    $st->execute([$accountId, $waId]);
    return $st->fetch();
}

/** Sends a built payload to a contact, records it, returns the wa_messages id. */
function wa_send(array $acc, array $contact, array $payload, string $sentBy = ''): int
{
    if ($payload['type'] !== 'template' && !wa_window_open($contact)) {
        throw new WaError('Outside the 24-hour window: only approved templates can be sent to this contact.');
    }
    $res = wa_api($acc, 'POST', $acc['phone_number_id'] . '/messages',
        ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $contact['wa_id']] + $payload);
    db()->prepare('INSERT INTO wa_messages (account_id, contact_id, direction, wa_message_id, type, body, status, sent_by, raw, ts)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$acc['id'], $contact['id'], 'out', $res['messages'][0]['id'] ?? null, $payload['type'],
            wa_summary($payload), 'accepted', $sentBy, json_encode($payload, JSON_UNESCAPED_UNICODE), time()]);
    return (int) db()->lastInsertId();
}

/** Blue ticks for the customer. */
function wa_mark_read(array $acc, string $waMessageId): void
{
    wa_api($acc, 'POST', $acc['phone_number_id'] . '/messages',
        ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $waMessageId]);
}

/** Uploads a local file, returns the media id to use in wa_media(). */
function wa_upload_media(array $acc, string $path, string $mime): string
{
    $res = wa_api($acc, 'POST', $acc['phone_number_id'] . '/media',
        ['messaging_product' => 'whatsapp', 'type' => $mime, 'file' => new CURLFile($path, $mime)], true);
    return (string) ($res['id'] ?? '');
}

/* ---------------- media storage ---------------- */

function wa_storage_dir(): string
{
    $dir = ROOT . '/storage/wa-media';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create storage/wa-media.');
    }
    if (!is_file(ROOT . '/storage/.htaccess')) {
        file_put_contents(ROOT . '/storage/.htaccess', "Require all denied\n"); // files are served only through the app
    }
    return $dir;
}

/** Downloads Meta media (URL expires in minutes) into storage. Returns [relative path, mime]. */
function wa_download_media(array $acc, string $mediaId): array
{
    $meta = wa_api($acc, 'GET', $mediaId);
    $ch = curl_init((string) ($meta['url'] ?? ''));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $acc['token']],
        CURLOPT_MAXFILESIZE => 110 * 1024 * 1024,
    ]);
    $data = curl_exec($ch);
    if ($data === false || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
        throw new WaError('Media download failed: ' . curl_error($ch));
    }
    $rel = date('Y-m') . '/' . bin2hex(random_bytes(16));
    $dir = wa_storage_dir() . '/' . date('Y-m');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    file_put_contents(wa_storage_dir() . '/' . $rel, $data);
    return [$rel, (string) ($meta['mime_type'] ?? 'application/octet-stream')];
}

/* ---------------- templates ---------------- */

function wa_sync_templates(array $acc): int
{
    $start = time();
    $n = 0;
    $path = $acc['waba_id'] . '/message_templates?fields=name,language,status,category,components&limit=100';
    $up = db()->prepare('INSERT INTO wa_templates (account_id, name, language, category, status, components, synced_at)
        VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE category = VALUES(category), status = VALUES(status),
        components = VALUES(components), synced_at = VALUES(synced_at)');
    do {
        $res = wa_api($acc, 'GET', $path);
        foreach ($res['data'] ?? [] as $t) {
            $up->execute([$acc['id'], $t['name'], $t['language'], $t['category'] ?? '', $t['status'] ?? '',
                json_encode($t['components'] ?? [], JSON_UNESCAPED_UNICODE), $start]);
            $n++;
        }
        $after = $res['paging']['cursors']['after'] ?? null;
        $path = $acc['waba_id'] . '/message_templates?fields=name,language,status,category,components&limit=100&after=' . urlencode((string) $after);
    } while (isset($res['paging']['next']) && $after);
    // templates deleted at Meta disappear here too
    db()->prepare('DELETE FROM wa_templates WHERE account_id = ? AND synced_at < ?')->execute([$acc['id'], $start]);
    return $n;
}

/* ---------------- inbound (webhook processing) ---------------- */

/** Turns one webhook message into [type, body, media_id]. Pure, so it is unit-tested. */
function wa_parse_message(array $m): array
{
    $type = (string) ($m['type'] ?? 'unknown');
    $x = $m[$type] ?? [];
    switch ($type) {
        case 'text':
            return ['text', (string) ($x['body'] ?? ''), null];
        case 'image':
        case 'video':
        case 'audio':
        case 'document':
        case 'sticker':
            return [$type, (string) ($x['caption'] ?? $x['filename'] ?? ''), $x['id'] ?? null];
        case 'location':
            $where = trim(($x['name'] ?? '') . ' ' . ($x['address'] ?? ''));
            return ['location', trim("📍 $where ({$x['latitude']}, {$x['longitude']})"), null];
        case 'contacts':
            $names = array_map(fn($c) => ($c['name']['formatted_name'] ?? '') . ' ' . ($c['phones'][0]['phone'] ?? ''), $x);
            return ['contacts', '👤 ' . implode(', ', array_map('trim', $names)), null];
        case 'button': // quick-reply button on a template
            return ['button', (string) ($x['text'] ?? $x['payload'] ?? ''), null];
        case 'interactive':
            $kind = $x['type'] ?? '';
            if ($kind === 'button_reply' || $kind === 'list_reply') {
                return [$kind, (string) ($x[$kind]['title'] ?? ''), null];
            }
            if ($kind === 'nfm_reply') {
                return ['nfm_reply', 'Form submitted', null];
            }
            return ['interactive', '[interactive]', null];
        case 'reaction':
            return ['reaction', (string) ($x['emoji'] ?? '') ?: '(reaction removed)', null];
        default:
            return [$type, "[$type message not supported]", null];
    }
}

function wa_process_payload(array $payload): void
{
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
            if (($change['field'] ?? '') !== 'messages') {
                continue; // shortcut: other fields (flows, template status) are handled in later phases
            }
            $v = $change['value'] ?? [];
            $acc = wa_account_by_phone((string) ($v['metadata']['phone_number_id'] ?? ''));
            if (!$acc) {
                continue;
            }
            $names = [];
            foreach ($v['contacts'] ?? [] as $c) {
                $names[$c['wa_id'] ?? ''] = $c['profile']['name'] ?? '';
            }
            foreach ($v['messages'] ?? [] as $m) {
                wa_store_inbound($acc, $m, $names[$m['from'] ?? ''] ?? '');
            }
            foreach ($v['statuses'] ?? [] as $s) {
                wa_store_status($s);
            }
        }
    }
}

function wa_store_inbound(array $acc, array $m, string $name): void
{
    $contact = wa_contact((int) $acc['id'], (string) $m['from'], $name);
    $ts = (int) ($m['timestamp'] ?? time());
    db()->prepare('UPDATE wa_contacts SET last_inbound_at = GREATEST(COALESCE(last_inbound_at, 0), ?) WHERE id = ?')
        ->execute([$ts, $contact['id']]);
    $contact['last_inbound_at'] = max((int) $contact['last_inbound_at'], $ts);

    [$type, $body, $mediaId] = wa_parse_message($m);
    $ins = db()->prepare('INSERT IGNORE INTO wa_messages (account_id, contact_id, direction, wa_message_id, type, body, media_id, status, raw, ts)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->execute([$acc['id'], $contact['id'], 'in', $m['id'], $type, $body, $mediaId, 'received', json_encode($m, JSON_UNESCAPED_UNICODE), $ts]);
    if ($ins->rowCount() === 0) {
        return; // Meta re-delivered a message we already have
    }
    $id = (int) db()->lastInsertId();
    try {
        lead_bot($acc, $contact, $m);
    } catch (RuntimeException $e) { // a bot failure must not lose the message
        error_log('lead_bot: ' . $e->getMessage());
        db()->prepare('UPDATE wa_messages SET error = ? WHERE id = ?')->execute(['Bot: ' . $e->getMessage(), $id]);
    }
    if ($mediaId) {
        try {
            [$path, $mime] = wa_download_media($acc, $mediaId);
            db()->prepare('UPDATE wa_messages SET media_path = ?, media_mime = ? WHERE id = ?')->execute([$path, $mime, $id]);
        } catch (RuntimeException $e) {
            db()->prepare('UPDATE wa_messages SET error = ? WHERE id = ?')->execute([$e->getMessage(), $id]);
        }
    }
}

/** sent / delivered / read / failed. Arrives out of order sometimes, so never go backwards. */
function wa_store_status(array $s): void
{
    $status = (string) ($s['status'] ?? '');
    $e = $s['errors'][0] ?? null;
    $error = $e ? trim(($e['code'] ?? '') . ' ' . ($e['title'] ?? '') . ': ' . ($e['error_data']['details'] ?? $e['message'] ?? ''), ' :') : null;
    db()->prepare("UPDATE wa_messages SET status = ?, status_at = ?, error = COALESCE(?, error)
        WHERE wa_message_id = ? AND (? = 'failed' OR FIELD(status, 'accepted', 'sent', 'delivered', 'read') < FIELD(?, 'accepted', 'sent', 'delivered', 'read'))")
        ->execute([$status, (int) ($s['timestamp'] ?? time()), $error, (string) ($s['id'] ?? ''), $status, $status]);
}

/* ---------------- event queue (webhook -> wa_events -> processed) ---------------- */

function wa_queue_event(string $raw): int
{
    db()->prepare("INSERT INTO wa_events (payload, status, received_at) VALUES (?, 'new', ?)")->execute([$raw, time()]);
    return (int) db()->lastInsertId();
}

/** Processes one queued event. Safe to call from webhook and cron at the same time. */
function wa_run_event(int $id): void
{
    $claim = db()->prepare("UPDATE wa_events SET status = 'working', attempts = attempts + 1, locked_at = ? WHERE id = ? AND status = 'new'");
    $claim->execute([time(), $id]);
    if ($claim->rowCount() !== 1) {
        return; // someone else has it
    }
    try {
        $st = db()->prepare('SELECT payload FROM wa_events WHERE id = ?');
        $st->execute([$id]);
        wa_process_payload(json_decode((string) $st->fetchColumn(), true) ?: []);
        db()->prepare("UPDATE wa_events SET status = 'done', last_error = NULL WHERE id = ?")->execute([$id]);
    } catch (Throwable $e) {
        error_log('wa_event ' . $id . ': ' . $e->getMessage());
        // 5 tries (about 5 minutes via cron), then parked as 'dead' for the admin page
        db()->prepare("UPDATE wa_events SET status = IF(attempts >= 5, 'dead', 'new'), last_error = ? WHERE id = ?")
            ->execute([mb_substr($e->getMessage(), 0, 1000), $id]);
    }
}
