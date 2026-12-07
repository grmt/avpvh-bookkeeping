<?php
/** avbk_sso_url() and avbk_password_reset_url(): single sign-on from avpvh-members, else WordPress's own reset page. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
function add_query_arg($key, $value, $url) { return $url . (str_contains($url, '?') ? '&' : '?') . $key . '=' . $value; }
function wp_lostpassword_url() { return 'https://example.org/wp-login.php?action=lostpassword'; }
require_once __DIR__ . '/../includes/functions-public-forms.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failed = $failed || !$ok;
}

check(avbk_sso_url() === '', 'no avpvh-members: no single sign-on');
check(avbk_password_reset_url('anna@example.org') === 'https://example.org/wp-login.php?action=lostpassword', 'without single sign-on the reset link is WordPress\'s own');

// Declared here, not hoisted, so the checks above ran without it.
if (!class_exists('AVPVH_Nav_Auth')) {
    final class AVPVH_Nav_Auth {
        public static string $url = 'https://auth.example.org/';
        public static function authelia_url(): string { return self::$url; }
    }
}
check(avbk_sso_url() === 'https://auth.example.org', 'the single sign-on URL comes from avpvh-members, without a trailing slash');
check(avbk_password_reset_url('anna@example.org') === 'https://auth.example.org/reset-password/step1?username=anna%40example.org', 'the reset link goes to the single sign-on page for that address');
AVPVH_Nav_Auth::$url = '';
check(avbk_password_reset_url('anna@example.org') === 'https://example.org/wp-login.php?action=lostpassword', 'avpvh-members without single sign-on: WordPress\'s own reset page');

echo $failed ? "FAIL\n" : "All single sign-on checks passed\n";
