<?php
defined('APP') or exit;

/**
 * Calls a cPanel UAPI function (module "Email" unless given), e.g. cpanel('add_pop', [...]).
 * Docs: https://api.docs.cpanel.net/cpanel/introduction/ (module "Email").
 */
function cpanel(string $fn, array $args, string $module = 'Email'): array
{
    $host = setting('cpanel_host', 'localhost');
    $user = setting('cpanel_user');
    $token = decrypt_str(setting('cpanel_token'));
    if ($user === '' || $token === '') {
        throw new RuntimeException('cPanel API is not set up yet. Admin → Settings → cPanel username and API token.');
    }
    $ch = curl_init("https://$host:2083/execute/" . rawurlencode($module) . '/' . rawurlencode($fn));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($args), // POST, so passwords never land in access logs
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ["Authorization: cpanel $user:$token"],
    ]);
    if (is_local($host)) {
        // cert never matches "localhost"; the request never leaves this server
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    }
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($res === false) {
        throw new RuntimeException("cPanel API request failed: $err");
    }
    $j = json_decode($res, true);
    if (!is_array($j)) {
        throw new RuntimeException("cPanel API returned HTTP $code. Check cPanel username/token.");
    }
    if (empty($j['status'])) {
        throw new RuntimeException('cPanel: ' . implode(' ', $j['errors'] ?? ['unknown error']));
    }
    return is_array($j['data'] ?? null) ? $j['data'] : [];
}
