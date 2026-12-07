<?php
/**
 * A member settles their own credit against open items on the member page:
 * the credit is applied and the penningmeester role address gets a notice.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');

$GLOBALS['mails'] = [];
$GLOBALS['credit'] = 10.0;
$GLOBALS['applied'] = [];
class AVBK_Test_Redirect extends RuntimeException {}
function check_admin_referer($action) { return true; }
function is_user_logged_in() { return true; }
function get_current_user_id() { return 5; }
function wp_die($message) { throw new RuntimeException((string) $message); }
function wp_unslash($value) { return $value; }
function esc_url_raw($url) { return (string) $url; }
function home_url($path = '') { return 'https://www.example.org' . $path; }
function admin_url($path = '') { return 'https://www.example.org/wp-admin/' . $path; }
function add_query_arg($key, $value = null, $url = null) {
    if (is_array($key)) {
        return $value . '?' . http_build_query($key);
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . $key . '=' . $value;
}
function wp_safe_redirect($url) { throw new AVBK_Test_Redirect($url); }
function wp_list_pluck($list, $field) { return array_map(fn($o) => $o->$field, array_values($list)); }
function get_option($name, $default = false) { return $default; }
function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function wp_parse_url($url) { return parse_url($url); }
function apply_filters($hook, $value, ...$args) {
    return $hook === 'avpvh_role_email' && $args[0] === 'penningmeester' ? 'penningmeester@example.org' : $value;
}
function wp_mail($to, $subject, $body, $headers = []) {
    $GLOBALS['mails'][] = compact('to', 'subject', 'body');
    return true;
}
function avpvh_format_name($member) { return (string) $member->first_name; }
function avpvh_get_member_by_wp_user($user_id) { return (object) ['id' => 7, 'first_name' => 'Anna']; }
final class AVPVH_DB {
    public static function get_extended_household(int $id): array { return []; }
}
final class AVBK_DB {
    public static function get_member_balance_excluding_closed(int $member_id): array {
        return ['items' => [(object) ['id' => 31, 'status' => 'open', 'remaining' => 15.0]]];
    }
    public static function get_total_credit_for_member(int $member_id): float { return $GLOBALS['credit']; }
    public static function apply_credit_fifo(int $member_id, int $fee_item_id, float $amount): float {
        $GLOBALS['applied'][] = [$member_id, $fee_item_id, $amount];
        $GLOBALS['credit'] -= $amount;
        return $amount;
    }
}

require_once dirname(__DIR__) . '/includes/interface-component.php';
require_once dirname(__DIR__) . '/includes/class-balance-shortcode.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failed = $failed || !$ok;
}

// The member ticks their credit (row -1) and an open item (31).
$_POST = ['redirect_url' => 'https://www.example.org/leden/', 'pay' => ['-1', '31']];
$redirect = '';
try {
    (new AVBK_Balance_Shortcode())->handle_apply_balance_selection();
} catch (AVBK_Test_Redirect $e) {
    $redirect = $e->getMessage();
}
check($GLOBALS['applied'] === [[7, 31, 10.0]], 'the whole credit goes to the ticked item');
check(str_contains($redirect, 'credit_applied=1') && str_ends_with($redirect, '#bijdrage'), 'back to the member page, with the credit applied');
$mail = $GLOBALS['mails'][0] ?? [];
check(($mail['to'] ?? '') === 'penningmeester@example.org', 'the notice goes to the penningmeester role address');
check(str_contains($mail['body'] ?? '', '€ 10,00 tegoed verrekend met 1 openstaande post'), 'the notice says how much was settled');

echo $failed ? "FAIL\n" : "All self credit checks passed\n";
