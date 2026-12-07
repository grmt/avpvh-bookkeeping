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
final class AVBK_DB {
    public static function find_recent_donation_fee_item(int $member_id): ?object { return null; }
}

require_once dirname(__DIR__) . '/includes/interface-component.php';
require_once dirname(__DIR__) . '/includes/class-admin.php';
require_once dirname(__DIR__) . '/includes/class-congress.php';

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

// Congress confirmation without a QR code: whom to contact to pay.
$payment = new ReflectionMethod(AVBK_Congress::class, 'render_confirmation_payment');
ob_start();
$payment->invoke(new AVBK_Congress(), (object) ['member_id' => 7], (object) ['description' => 'Congres'], 35.0, null);
$html = (string) ob_get_clean();
check(str_contains($html, 'Neem contact op met de penningmeester (penningmeester@example.org) om te betalen.'), 'the congress page names the penningmeester role address when there is no QR code');

echo $failed ? "FAIL\n" : "All role mail sender checks passed\n";
