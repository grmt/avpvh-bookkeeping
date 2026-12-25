<?php
/**
 * "Vraag om betaling" from the activity payments page: the mail to the
 * member goes out from the penningmeester role address and is logged.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');

$GLOBALS['mails'] = [];
$GLOBALS['logged'] = [];
class AVBK_Test_Redirect extends RuntimeException {}
function check_admin_referer($action) { return true; }
function current_user_can($cap) { return true; }
function wp_die($message) { throw new RuntimeException((string) $message); }
function wp_unslash($value) { return $value; }
function sanitize_textarea_field($value) { return trim((string) $value); }
function wp_kses_post($value) { return (string) $value; }
function add_query_arg(array $args, string $url) { return $url . '?' . http_build_query($args); }
function admin_url($path = '') { return 'https://www.example.org/wp-admin/' . $path; }
function home_url($path = '') { return 'https://www.example.org' . $path; }
function wp_login_url($redirect = '') { return 'https://www.example.org/wp-login.php?redirect_to=' . rawurlencode($redirect); }
function wp_safe_redirect($url) { throw new AVBK_Test_Redirect($url); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('a', $length); }
function wp_list_pluck($list, $field) { return array_map(fn($o) => $o->$field, array_values($list)); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function get_option($name, $default = false) { return $name === 'avbk_payment_email_login_help' ? 0 : $default; }
function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function wp_parse_url($url) { return parse_url($url); }
function apply_filters($hook, $value, ...$args) {
    return $hook === 'avpvh_role_email' && $args[0] === 'penningmeester' ? 'penningmeester@example.org' : $value;
}
function add_filter(...$args) {}
function remove_filter(...$args) {}
function add_action(...$args) {}
function remove_action(...$args) {}
function wp_mail($to, $subject, $body, $headers = []) {
    $GLOBALS['mails'][] = compact('to', 'subject', 'body', 'headers');
    return true;
}
function avbk_log_failure(...$args) { $GLOBALS['failures'][] = $args; }
final class AVPVH_Roles {
    public static function current_user_has_role(string $role): bool { return false; }
}
final class AVPVH_DB {
    public static function get_member(int $id): object { return (object) ['id' => $id, 'first_name' => 'Anna', 'email' => 'anna@example.org']; }
    public static function get_activity(int $id): object { return (object) ['id' => $id, 'name' => 'Zomerkamp', 'year' => 2026]; }
}
final class AVBK_DB {
    public static function get_fee_item_for_member_activity(int $member_id, int $activity_id): object {
        return (object) ['id' => 31, 'member_id' => $member_id, 'description' => 'Zomerkamp 2026', 'amount' => 40.0];
    }
    public static function get_fee_item_remaining(object $item): float { return 40.0; }
    public static function log_payment_request(int $fee_item_id, int $member_id, int $activity_id, string $email): void {
        $GLOBALS['logged'][] = [$fee_item_id, $member_id, $activity_id, $email];
    }
}
final class AVBK_QR {
    public const UNSUPPORTED_BANKS_NOTE = 'Niet elke bank-app leest deze QR-code.';
    public static function png_for_fee_item(int $member_id, object $item): ?string { return null; }
    public static function remittance_for_fee_item(int $member_id, object $item): string { return 'PVH-' . $member_id . '-F' . $item->id; }
    public static function short_reference_code(int $member_id, array $ids): string { return 'PVH-' . $member_id . '-F' . implode('-', $ids); }
}
final class AVBK_Matcher {
    public static function match_fee_item_reference(...$args) { return null; }
}

require_once dirname(__DIR__) . '/includes/interface-component.php';
require_once dirname(__DIR__) . '/includes/class-admin.php';
require_once __DIR__ . '/fixtures/mail-address-stub.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failed = $failed || !$ok;
}

$_POST = ['member_id' => '7', 'activity_id' => '3'];
$redirect = '';
try {
    (new AVBK_Admin())->handle_request_payment();
} catch (AVBK_Test_Redirect $e) {
    $redirect = $e->getMessage();
}
$mail = $GLOBALS['mails'][0] ?? [];
check(($mail['to'] ?? '') === 'anna@example.org', 'the payment request goes to the member');
check(in_array('From: AV-PvH Penningmeester <penningmeester@example.org>', $mail['headers'] ?? [], true) && in_array('Reply-To: penningmeester@example.org', $mail['headers'] ?? [], true), 'sent from and answered to the penningmeester role address');
check($GLOBALS['logged'] === [[31, 7, 3, 'anna@example.org']], 'the request is logged on the fee item');
check(str_contains($redirect, 'payment_requested=1'), 'back to the activity page with the request sent');

// The member chose another address for club mail: the request goes there and is logged with it.
$GLOBALS['mails'] = $GLOBALS['logged'] = [];
$GLOBALS['chosen_address'][7] = ['email' => 'anna.werk@example.org', 'via' => 'self', 'member_id' => 7, 'name' => 'Anna'];
try {
    (new AVBK_Admin())->handle_request_payment();
} catch (AVBK_Test_Redirect $e) {
}
check(($GLOBALS['mails'][0]['to'] ?? '') === 'anna.werk@example.org' && $GLOBALS['logged'] === [[31, 7, 3, 'anna.werk@example.org']], 'the chosen address gets the request and is logged');
check(!str_contains($GLOBALS['mails'][0]['body'] ?? '', 'Deze mail is voor'), 'no forward note on the member\'s own address');
check(in_array('club', $GLOBALS['address_purposes'], true), 'the address for club mail is asked');

// Only a parent can be reached: the mail goes there and says whom it is for.
$GLOBALS['mails'] = $GLOBALS['logged'] = [];
$GLOBALS['chosen_address'][7] = ['email' => 'piet@example.org', 'via' => 'ouder', 'member_id' => 8, 'name' => 'Piet Jansen'];
try {
    (new AVBK_Admin())->handle_request_payment();
} catch (AVBK_Test_Redirect $e) {
}
$body = $GLOBALS['mails'][0]['body'] ?? '';
check(($GLOBALS['mails'][0]['to'] ?? '') === 'piet@example.org' && $GLOBALS['logged'] === [[31, 7, 3, 'piet@example.org']], 'via a parent: the parent gets the request and the log says so');
check(str_contains($body, '<body><p><em>Deze mail is voor Anna. We sturen hem naar jou als ouder'), 'the mail names the member it is for, right at the top');

// Nobody can be reached: no mail, the invalid-address notice.
$GLOBALS['mails'] = $GLOBALS['logged'] = [];
$GLOBALS['chosen_address'][7] = null;
$redirect = '';
try {
    (new AVBK_Admin())->handle_request_payment();
} catch (AVBK_Test_Redirect $e) {
    $redirect = $e->getMessage();
}
check($GLOBALS['mails'] === [] && $GLOBALS['logged'] === [] && str_contains($redirect, 'payment_request_failed=1') && end($GLOBALS['failures'])[1] === 'invalid_email', 'nobody reachable: nothing sent, the invalid-address notice');

echo $failed ? "FAIL\n" : "All payment request checks passed\n";
