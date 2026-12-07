<?php
/** avbk_sso_url() with an older avpvh-members that only has the AUTHELIA_URL constant. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
function wp_lostpassword_url() { return 'https://example.org/wp-login.php?action=lostpassword'; }
final class AVPVH_Nav_Auth {
    public const AUTHELIA_URL = 'https://auth.example.org/';
}
require_once __DIR__ . '/../includes/functions-public-forms.php';

$ok = avbk_sso_url() === 'https://auth.example.org'
    && avbk_password_reset_url('anna@example.org') === 'https://auth.example.org/reset-password/step1?username=anna%40example.org';
echo $ok ? "ok   the old AUTHELIA_URL constant still gives the single sign-on reset page\n" : "FAIL the old AUTHELIA_URL constant\n";
