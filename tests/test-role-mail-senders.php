<?php
/**
 * The treasurer's role address where the plugin mails as or points to the
 * penningmeester: payment mails, donation notices and the congress page.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');

$GLOBALS['mails'] = [];
$GLOBALS['options'] = ['avbk_penningmeester_name' => 'Nina'];
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function wp_parse_url($url) { return parse_url($url); }
function home_url($path = '') { return 'https://www.example.org' . $path; }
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
function wp_date($format, $timestamp) { return date($format, $timestamp); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
final class AVPVH_DB {
    public static function get_member(int $id): object { return (object) ['id' => $id, 'first_name' => 'Anna', 'email' => 'anna@example.org']; }
}
class AVBK_Test_Redirect extends RuntimeException {}
function check_admin_referer($action) { return true; }
function current_user_can($cap) { return true; }
function admin_url($path = '') { return 'https://www.example.org/wp-admin/' . $path; }
function add_query_arg($key, $value = null, $url = null) { return is_array($key) ? $value . "?" . http_build_query($key) : $url . "&" . $key . "=" . $value; }
function wp_safe_redirect($url) { throw new AVBK_Test_Redirect($url); }
final class AVBK_DB {
    public static function find_recent_donation_fee_item(int $member_id): ?object { return null; }
    public static function donate_credit(int $member_id, float $amount): float { return $amount; }
    public static function log_mail(array $row): void { $GLOBALS['mail_log'][] = [$row['kind'], $row['member_id'], $row['recipient']]; }
}

require_once dirname(__DIR__) . '/includes/interface-component.php';
require_once dirname(__DIR__) . '/includes/class-admin.php';
require_once dirname(__DIR__) . '/includes/class-congress.php';
require_once __DIR__ . '/fixtures/mail-address-stub.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failed = $failed || !$ok;
}

// A mail from the penningmeester to a member is sent as the role's address.
$send = new ReflectionMethod(AVBK_Admin::class, 'send_penningmeester_mail');
$error = $send->invoke(null, (object) ['id' => 7, 'email' => 'anna@example.org'], 'Betaalverzoek', '<p>Hoi</p>');
$headers = $GLOBALS['mails'][0]['headers'] ?? [];
check($error === null, 'the penningmeester mail is sent');
check(in_array('From: AV-PvH Penningmeester <penningmeester@example.org>', $headers, true) && in_array('Reply-To: penningmeester@example.org', $headers, true), 'sent from and answered to the penningmeester role address');

// An overpayment kept as a donation: the member can reply to the penningmeester.
$GLOBALS['mails'] = [];
$donation = new ReflectionMethod(AVBK_Admin::class, 'maybe_send_donation_emails');
$donation->invoke(new AVBK_Admin(), [['donation_email' => true, 'member_id' => 7, 'amount' => 2.5]], '2026-11-02', 'Zomerkamp');
$mail = $GLOBALS['mails'][0] ?? [];
check(($mail['to'] ?? '') === 'anna@example.org' && str_contains($mail['body'] ?? '', '€ 2,50 teveel betaald voor Zomerkamp'), 'the donation notice goes to the member');
check(in_array('Reply-To: Nina <penningmeester@example.org>', $mail['headers'] ?? [], true), 'the donation notice replies to the penningmeester role address');

// The member chose another address for club mail: the donation notice goes there, and the log says so.
$GLOBALS['mails'] = $GLOBALS['mail_log'] = [];
$GLOBALS['chosen_address'][7] = ['email' => 'anna.werk@example.org', 'via' => 'self', 'member_id' => 7, 'name' => 'Anna'];
$donation->invoke(new AVBK_Admin(), [['donation_email' => true, 'member_id' => 7, 'amount' => 2.5]], '2026-11-02', 'Zomerkamp');
check(($GLOBALS['mails'][0]['to'] ?? '') === 'anna.werk@example.org' && $GLOBALS['mail_log'] === [['donation', 7, 'anna.werk@example.org']], 'the donation notice goes to the chosen address and is logged with it');

// Only a partner can be reached: the notice goes there and says whom it is for.
$GLOBALS['mails'] = $GLOBALS['mail_log'] = [];
$GLOBALS['chosen_address'][7] = ['email' => 'bram@example.org', 'via' => 'partner', 'member_id' => 8, 'name' => 'Bram Visser'];
$donation->invoke(new AVBK_Admin(), [['donation_email' => true, 'member_id' => 7, 'amount' => 2.5]], '2026-11-02', 'Zomerkamp');
check(($GLOBALS['mails'][0]['to'] ?? '') === 'bram@example.org' && str_starts_with($GLOBALS['mails'][0]['body'] ?? '', "Deze mail is voor Anna. We sturen hem naar jou als partner, omdat we van Anna geen bruikbaar e-mailadres hebben.\n\nBeste Anna,"), 'via a partner: the plain-text notice opens with whom it is for');

// Nobody can be reached: no donation notice.
$GLOBALS['mails'] = [];
$GLOBALS['chosen_address'][7] = null;
$donation->invoke(new AVBK_Admin(), [['donation_email' => true, 'member_id' => 7, 'amount' => 2.5]], '2026-11-02', 'Zomerkamp');
check($GLOBALS['mails'] === [], 'nobody reachable: no donation notice');

// Credit given away as a donation: the notice goes to the chosen address.
$GLOBALS['mails'] = $GLOBALS['mail_log'] = [];
$GLOBALS['chosen_address'][7] = ['email' => 'anna.werk@example.org', 'via' => 'self', 'member_id' => 7, 'name' => 'Anna'];
$_POST = ['member_id' => '7', 'amount' => '5,00'];
try {
    (new AVBK_Admin())->handle_donate_credit();
} catch (AVBK_Test_Redirect $e) {
}
check(($GLOBALS['mails'][0]['to'] ?? '') === 'anna.werk@example.org' && $GLOBALS['mail_log'] === [['credit', 7, 'anna.werk@example.org']], 'the credit donation notice goes to the chosen address and is logged with it');
$GLOBALS['mails'] = [];
$GLOBALS['chosen_address'][7] = null;
try {
    (new AVBK_Admin())->handle_donate_credit();
} catch (AVBK_Test_Redirect $e) {
}
check($GLOBALS['mails'] === [], 'nobody reachable: the credit is donated without a mail');

// A checked payment request is not sent when the address changed since the check.
$GLOBALS['chosen_address'][7] = ['email' => 'anna.werk@example.org', 'via' => 'self', 'member_id' => 7, 'name' => 'Anna'];
$compose = new ReflectionMethod(AVBK_Admin::class, 'send_composed_balance_request');
$reason = '';
try {
    $compose->invoke(new AVBK_Admin(), 'k', ['member_id' => 7, 'to' => 'anna@example.org'], ['Onderwerp', 'Tekst'], static function (string $why): void { throw new RuntimeException($why); });
} catch (RuntimeException $e) {
    $reason = $e->getMessage();
}
check($reason === 'address_changed', 'a checked payment request whose address changed is not sent');

// The penningmeester's mail goes to the address it is given and is logged with it.
$GLOBALS['mails'] = $GLOBALS['mail_log'] = [];
$send->invoke(null, (object) ['id' => 7, 'email' => 'anna.werk@example.org'], 'Betaalverzoek', '<p>Hoi</p>');
check($GLOBALS['mail_log'] === [['payment_request', 7, 'anna.werk@example.org']], 'the penningmeester mail is logged with the address it went to');

// Congress confirmation without a QR code: whom to contact to pay.
$payment = new ReflectionMethod(AVBK_Congress::class, 'render_confirmation_payment');
ob_start();
$payment->invoke(new AVBK_Congress(), (object) ['member_id' => 7], (object) ['description' => 'Congres'], 35.0, null);
$html = (string) ob_get_clean();
check(str_contains($html, 'Neem contact op met de penningmeester (penningmeester@example.org) om te betalen.'), 'the congress page names the penningmeester role address when there is no QR code');

echo $failed ? "FAIL\n" : "All role mail sender checks passed\n";
