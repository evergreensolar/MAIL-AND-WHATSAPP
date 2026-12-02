<?php
/*
 * Solar lead bot:
 *   customer writes anything -> welcome + [Home] [Commercial] buttons
 *   button tapped           -> WhatsApp Flow form (name, phone, email, bill, pincode)
 *   form submitted          -> POST to the ERP -> inquiry number sent back to the customer
 * Settings live per WhatsApp number in settings key "wa_lead_<account id>" (Admin → WhatsApp → Lead bot).
 */
defined('APP') or exit;

const LEAD_FIELDS = ['name', 'phone', 'email', 'bill', 'pincode'];

const LEAD_DEFAULTS = [
    'enabled' => '0',
    'flow_id' => '',
    'draft' => '0',
    'welcome' => "Hello! 👋 I am your Solar AI assistant ☀️\nWhere would you like to install a solar system?",
    'btn_home' => '🏠 Home',
    'btn_commercial' => '🏢 Commercial',
    'form_text' => 'Please share a few details so our solar expert can prepare your quote. It takes 1 minute.',
    'form_cta' => 'Fill details',
    'thanks' => "Thank you {{name}}! ✅\nYour inquiry number is *{{inquiry_no}}*.\nOur solar expert will contact you soon.",
    'thanks_no_erp' => "Thank you {{name}}! ✅ We have received your details. Our solar expert will contact you soon.",
    'erp_url' => '',
    'erp_headers' => '', // encrypted: lines like "Authorization: Bearer xyz"
    'erp_body' => '{"source":"whatsapp","property_type":"{{property_type}}","name":"{{name}}","phone":"{{phone}}","email":"{{email}}","monthly_bill":"{{bill}}","pincode":"{{pincode}}","whatsapp_number":"{{whatsapp}}"}',
    'erp_ref_path' => 'inquiry_no',
];

function lead_cfg(int $accountId): array
{
    return array_merge(LEAD_DEFAULTS, json_decode(setting('wa_lead_' . $accountId, '{}'), true) ?: []);
}

function lead_save_cfg(int $accountId, array $cfg): void
{
    save_settings(['wa_lead_' . $accountId => json_encode(array_intersect_key($cfg, LEAD_DEFAULTS), JSON_UNESCAPED_UNICODE)]);
}

/** Replaces {{key}}. $json = true escapes values for use inside a JSON string. */
function lead_fill(string $tpl, array $vars, bool $json = false): string
{
    return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($m) use ($vars, $json) {
        $v = (string) ($vars[$m[1]] ?? '');
        return $json ? substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1) : $v;
    }, $tpl);
}

/** "data.inquiry.no" -> $data['data']['inquiry']['no'] or null. */
function json_path($data, string $path)
{
    foreach (explode('.', $path) as $k) {
        if (!is_array($data) || !array_key_exists($k, $data)) {
            return null;
        }
        $data = $data[$k];
    }
    return $data;
}

/** The form customers see after tapping Home/Commercial. Static: needs no Flow endpoint. */
function lead_flow_json(): string
{
    $input = fn(string $name, string $label, string $type, bool $required, string $help = '') =>
        ['type' => 'TextInput', 'name' => $name, 'label' => $label, 'input-type' => $type, 'required' => $required]
        + ($help !== '' ? ['helper-text' => $help] : []);
    $payload = [];
    foreach (LEAD_FIELDS as $f) {
        $payload[$f] = '${form.' . $f . '}';
    }
    $flow = [
        'version' => '7.3',
        'screens' => [[
            'id' => 'LEAD_FORM',
            'title' => 'Solar enquiry',
            'terminal' => true,
            'success' => true,
            'layout' => ['type' => 'SingleColumnLayout', 'children' => [
                ['type' => 'TextSubheading', 'text' => 'Tell us about your requirement'],
                ['type' => 'Form', 'name' => 'lead_form', 'children' => [
                    $input('name', 'Your name', 'text', true),
                    $input('phone', 'Phone number', 'phone', true),
                    $input('email', 'Email', 'email', false),
                    $input('bill', 'Average monthly electricity bill', 'number', true, 'Amount in ₹'),
                    $input('pincode', 'Pincode', 'number', true, '6 digits'),
                    ['type' => 'Footer', 'label' => 'Submit', 'on-click-action' => ['name' => 'complete', 'payload' => $payload]],
                ]],
            ]],
        ]],
    ];
    return json_encode($flow, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

/** Creates the form in Meta and publishes it. Returns [flow id, validation errors]. */
function lead_create_flow(array $acc): array
{
    $res = wa_api($acc, 'POST', $acc['waba_id'] . '/flows', [
        'name' => 'Solar lead form ' . date('Y-m-d H:i'),
        'categories' => ['LEAD_GENERATION'],
        'flow_json' => lead_flow_json(),
        'publish' => true,
    ]);
    $errors = array_map(fn($e) => trim(($e['error'] ?? '') . ': ' . ($e['message'] ?? '')), $res['validation_errors'] ?? []);
    return [(string) ($res['id'] ?? ''), $errors];
}

/* ---------------- conversation ---------------- */

/** Called for every new inbound message (after it is stored). */
function lead_bot(array $acc, array $contact, array $m): void
{
    $cfg = lead_cfg((int) $acc['id']);
    if ($cfg['enabled'] !== '1') {
        return;
    }
    $i = $m['interactive'] ?? [];
    $kind = ($m['type'] ?? '') === 'interactive' ? ($i['type'] ?? '') : ($m['type'] ?? '');

    if ($kind === 'button_reply') {
        $choice = ['lead_home' => 'Home', 'lead_commercial' => 'Commercial'][$i['button_reply']['id'] ?? ''] ?? null;
        if ($choice) {
            lead_send_form($acc, $contact, $cfg, $choice);
        }
    } elseif ($kind === 'nfm_reply') {
        lead_receive_form($acc, (string) ($i['nfm_reply']['response_json'] ?? ''));
    } elseif ($kind === 'text' && !lead_quiet($contact['id'])) {
        wa_send($acc, $contact, wa_buttons($cfg['welcome'],
            ['lead_home' => $cfg['btn_home'], 'lead_commercial' => $cfg['btn_commercial']]), 'bot');
    }
}

/** No new menu if the bot spoke in the last 30 min or the customer already submitted a form today. */
function lead_quiet(int $contactId): bool
{
    $st = db()->prepare("SELECT
        (SELECT COUNT(*) FROM wa_messages WHERE contact_id = ? AND direction = 'out' AND sent_by = 'bot' AND ts > ?) +
        (SELECT COUNT(*) FROM wa_leads WHERE contact_id = ? AND status <> 'form_sent' AND created_at > ?)");
    $st->execute([$contactId, time() - 1800, $contactId, time() - 86400]);
    return (int) $st->fetchColumn() > 0;
}

function lead_send_form(array $acc, array $contact, array $cfg, string $propertyType): void
{
    if ($cfg['flow_id'] === '') {
        throw new WaError('Lead bot: Flow ID is not set (Admin → WhatsApp → Lead bot).');
    }
    $token = bin2hex(random_bytes(16));
    db()->prepare("INSERT INTO wa_leads (account_id, contact_id, flow_token, property_type, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, 'form_sent', ?, ?)")
        ->execute([$acc['id'], $contact['id'], $token, $propertyType, time(), time()]);
    wa_send($acc, $contact, wa_flow($cfg['flow_id'], $token, $cfg['form_cta'], $cfg['form_text'], 'LEAD_FORM', [],
        $cfg['draft'] === '1', $propertyType === 'Home' ? $cfg['btn_home'] : $cfg['btn_commercial']), 'bot');
}

function lead_receive_form(array $acc, string $responseJson): void
{
    $r = json_decode($responseJson, true) ?: [];
    $answers = [];
    foreach (LEAD_FIELDS as $f) {
        $answers[$f] = mb_substr(trim((string) ($r[$f] ?? '')), 0, 200);
    }
    // Only the first submission per form counts (Meta may redeliver)
    $st = db()->prepare("UPDATE wa_leads SET answers = ?, status = 'submitted', updated_at = ?
        WHERE flow_token = ? AND account_id = ? AND status = 'form_sent'");
    $st->execute([json_encode($answers, JSON_UNESCAPED_UNICODE), time(), (string) ($r['flow_token'] ?? ''), $acc['id']]);
    if ($st->rowCount() === 1) {
        $id = db()->prepare('SELECT id FROM wa_leads WHERE flow_token = ?');
        $id->execute([(string) $r['flow_token']]);
        lead_push((int) $id->fetchColumn());
    }
}

/** Sends a submitted lead to the ERP and tells the customer the result. Also used for retries. */
function lead_push(int $leadId): void
{
    $st = db()->prepare('SELECT l.*, c.wa_id, c.last_inbound_at FROM wa_leads l JOIN wa_contacts c ON c.id = l.contact_id WHERE l.id = ?');
    $st->execute([$leadId]);
    $lead = $st->fetch();
    if (!$lead || !in_array($lead['status'], ['submitted', 'erp_failed'], true)) {
        return;
    }
    $acc = wa_account((int) $lead['account_id']);
    $cfg = lead_cfg((int) $acc['id']);
    $vars = (json_decode((string) $lead['answers'], true) ?: [])
        + ['property_type' => $lead['property_type'], 'whatsapp' => $lead['wa_id'], 'lead_id' => $lead['id']];

    $upd = db()->prepare('UPDATE wa_leads SET status = ?, inquiry_no = ?, erp_error = ?, erp_attempts = erp_attempts + ?, updated_at = ? WHERE id = ?');
    if (trim($cfg['erp_url']) === '') {
        $upd->execute(['saved', null, null, 0, time(), $leadId]);
        $msg = lead_fill($cfg['thanks_no_erp'], $vars);
    } else {
        try {
            $vars['inquiry_no'] = lead_erp_call($cfg, $vars);
            $upd->execute(['erp_ok', $vars['inquiry_no'], null, 1, time(), $leadId]);
            $msg = lead_fill($cfg['thanks'], $vars);
        } catch (RuntimeException $e) {
            $upd->execute(['erp_failed', null, mb_substr($e->getMessage(), 0, 1000), 1, time(), $leadId]);
            if ($lead['status'] === 'erp_failed') {
                return; // the customer was already thanked on the first try
            }
            $msg = lead_fill($cfg['thanks_no_erp'], $vars);
        }
    }
    $contact = ['id' => $lead['contact_id'], 'wa_id' => $lead['wa_id'], 'last_inbound_at' => $lead['last_inbound_at']];
    if (wa_window_open($contact)) { // a late retry (>24h) can only update the ERP, not message the customer
        wa_send($acc, $contact, wa_text($msg), 'bot');
    }
}

/** POSTs the lead to the ERP, returns the inquiry number found at erp_ref_path in its JSON reply. */
function lead_erp_call(array $cfg, array $vars): string
{
    $body = lead_fill($cfg['erp_body'], $vars, true);
    if (json_decode($body) === null) {
        throw new RuntimeException('ERP body template is not valid JSON.');
    }
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    foreach (preg_split('/\R/', decrypt_str($cfg['erp_headers'])) as $h) {
        if (preg_match('/^[\w-]+:\s*\S[^\r\n]*$/', trim($h))) {
            $headers[] = trim($h);
        }
    }
    $ch = curl_init($cfg['erp_url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $res = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($res === false) {
        throw new RuntimeException('ERP unreachable: ' . curl_error($ch));
    }
    if ($http >= 400) {
        throw new RuntimeException("ERP HTTP $http: " . mb_substr((string) $res, 0, 300));
    }
    $no = json_path(json_decode((string) $res, true), $cfg['erp_ref_path']);
    if (!is_scalar($no) || trim((string) $no) === '') {
        throw new RuntimeException("ERP reply has no \"{$cfg['erp_ref_path']}\": " . mb_substr((string) $res, 0, 300));
    }
    return trim((string) $no);
}
