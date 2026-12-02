<?php
// Run: php tests/whatsapp_test.php   (pure logic only: no database, no Meta calls)
define('APP', true);
define('ROOT', dirname(__DIR__));
require __DIR__ . '/../inc/helpers.php';
require __DIR__ . '/../inc/whatsapp.php';

$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
}

/* signature */
$raw = '{"object":"whatsapp_business_account"}';
$sig = 'sha256=' . hash_hmac('sha256', $raw, 's3cret');
check('signature: valid', wa_signature_valid($raw, $sig, 's3cret'));
check('signature: wrong secret', !wa_signature_valid($raw, $sig, 'other'));
check('signature: body changed by 1 byte', !wa_signature_valid($raw . ' ', $sig, 's3cret'));
check('signature: missing header', !wa_signature_valid($raw, '', 's3cret'));
check('signature: empty secret never passes', !wa_signature_valid($raw, 'sha256=' . hash_hmac('sha256', $raw, ''), ''));

/* parsing every inbound type (shapes from Meta's webhook reference) */
$p = fn(array $m) => wa_parse_message($m);
check('parse text', $p(['type' => 'text', 'text' => ['body' => 'Hi']]) === ['text', 'Hi', null]);
check('parse image + caption', $p(['type' => 'image', 'image' => ['id' => 'M1', 'caption' => 'roof', 'mime_type' => 'image/jpeg']]) === ['image', 'roof', 'M1']);
check('parse document filename', $p(['type' => 'document', 'document' => ['id' => 'M2', 'filename' => 'bill.pdf']]) === ['document', 'bill.pdf', 'M2']);
check('parse audio', $p(['type' => 'audio', 'audio' => ['id' => 'M3']]) === ['audio', '', 'M3']);
check('parse video', $p(['type' => 'video', 'video' => ['id' => 'M4']])[2] === 'M4');
check('parse sticker', $p(['type' => 'sticker', 'sticker' => ['id' => 'M5']])[0] === 'sticker');
check('parse location', str_contains($p(['type' => 'location', 'location' => ['latitude' => 22.57, 'longitude' => 88.36, 'name' => 'Office']])[1], 'Office (22.57, 88.36)'));
check('parse contacts', $p(['type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Anika'], 'phones' => [['phone' => '+91 900']]]]])[1] === '👤 Anika +91 900');
check('parse template button', $p(['type' => 'button', 'button' => ['text' => 'Yes', 'payload' => 'YES']]) === ['button', 'Yes', null]);
check('parse button_reply', $p(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'b1', 'title' => 'Sales']]]) === ['button_reply', 'Sales', null]);
check('parse list_reply', $p(['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'r1', 'title' => 'Solar']]]) === ['list_reply', 'Solar', null]);
check('parse nfm_reply', $p(['type' => 'interactive', 'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['response_json' => '{}']]])[0] === 'nfm_reply');
check('parse reaction removed', $p(['type' => 'reaction', 'reaction' => ['message_id' => 'x', 'emoji' => '']])[1] === '(reaction removed)');
check('parse unknown type', $p(['type' => 'order', 'order' => []])[1] === '[order message not supported]');

/* 24-hour window */
$now = 1_800_000_000;
check('window: never messaged', !wa_window_open(['last_inbound_at' => null], $now));
check('window: 23h59m ago open', wa_window_open(['last_inbound_at' => $now - 86340], $now));
check('window: exactly 24h ago closed', !wa_window_open(['last_inbound_at' => $now - 86400], $now));

/* builders */
$f = wa_flow('123', 'tok', 'Get Started', 'Tap below', 'LEAD_FORM');
check('flow: empty data encodes as {}', str_contains(json_encode($f), '"data":{}'));
check('flow: params', $f['interactive']['action']['parameters']['flow_token'] === 'tok' && !isset($f['interactive']['action']['parameters']['mode']));
check('flow: draft mode', wa_flow('1', 't', 'Go', 'b', 'S', [], true)['interactive']['action']['parameters']['mode'] === 'draft');
check('buttons: max 3', (function () { try { wa_buttons('b', [1, 2, 3, 4]); return false; } catch (InvalidArgumentException) { return true; } })());
check('buttons: title cut to 20', mb_strlen(wa_buttons('b', ['x' => str_repeat('a', 30)])['interactive']['action']['buttons'][0]['reply']['title']) === 20);
check('list: row with description', wa_list('b', 'Pick', ['r1' => ['Solar', 'Rooftop']])['interactive']['action']['sections'][0]['rows'][0] === ['id' => 'r1', 'title' => 'Solar', 'description' => 'Rooftop']);
check('media: link vs id', isset(wa_media('image', 'https://x/a.jpg')['image']['link']) && isset(wa_media('image', '998877')['image']['id']));
check('media: no caption on audio', !isset(wa_media('audio', '1', 'hi')['audio']['caption']));

/* templates */
$comps = [['type' => 'HEADER', 'text' => 'Hi {{9}}'], ['type' => 'BODY', 'text' => 'Dear {{1}}, bill {{2}} due. {{1}}']];
check('template vars: body only, unique, ordered', wa_template_vars($comps) === ['1', '2']);
check('template vars: named', wa_template_vars([['type' => 'BODY', 'text' => 'Hi {{customer_name}}']]) === ['customer_name']);
$t = wa_template('bill', 'en', ['2' => 'B', '1' => 'A']);
check('template: positional sorted', array_column($t['template']['components'][0]['parameters'], 'text') === ['A', 'B']);
check('template: positional has no parameter_name', !isset($t['template']['components'][0]['parameters'][0]['parameter_name']));
check('template: named', wa_template('t', 'en', ['customer_name' => 'R'])['template']['components'][0]['parameters'][0]['parameter_name'] === 'customer_name');
check('template: no params, no components', !isset(wa_template('hello_world', 'en_US')['template']['components']));

/* summary */
check('summary text', wa_summary(wa_text('Hello')) === 'Hello');
check('summary media', wa_summary(wa_media('document', '1', '', 'a.pdf')) === '[document] a.pdf');
check('summary template', wa_summary(wa_template('bill', 'en')) === 'Template: bill');

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
