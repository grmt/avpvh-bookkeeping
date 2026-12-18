<?php
/**
 * Eerdere rondes lists the reminder rounds and the days payment requests
 * went out, each day linking to Verzonden mails filtered on that day; the
 * mail log reads and keeps that day filter. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
const AVBK_MAIL_KINDS = ['payment_request' => 'Betaalverzoek', 'reminder' => 'Herinnering'];

function current_user_can($cap) { return true; }
function wp_die($msg) { throw new RuntimeException($msg); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url = '') { return is_array($args) ? $url . '?' . http_build_query($args) : '?' . $args . '=' . $url; }
function remove_query_arg($keys) { return 'https://example.test/wp-admin/admin.php?page=avbk-mail-log&kind=payment_request'; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }
function sanitize_text_field($text) { return trim((string) $text); }
function wp_unslash($value) { return $value; }
function selected($a, $b) { echo (string) $a === (string) $b ? ' selected="selected"' : ''; }
function get_userdata($id) { return (object) ['display_name' => 'Penningmeester']; }
function avpvh_format_name($member, $style) { return $member->first_name; }

final class AVPVH_Roles {
    public static function current_user_has_role(string $role): bool { return true; }
}
final class AVPVH_DB {
    public static function get_member(int $id): ?object { return (object) ['id' => $id, 'first_name' => 'Anna']; }
}
final class AVBK_DB {
    public static array $rounds = [];
    public static array $days = [];
    public static array $filters = [];
    public static function get_reminder_rounds(int $limit = 20): array { return self::$rounds; }
    public static function get_payment_request_days(int $limit = 20): array { return self::$days; }
    public static function count_mail_log(array $filters): int { self::$filters = $filters; return 1; }
    public static function get_mail_log(array $filters, int $limit = 50, int $offset = 0): array {
        return [(object) ['id' => 5, 'sent_at' => '2026-12-11 18:10:00', 'kind' => 'payment_request', 'member_id' => 1, 'recipient' => 'anna@example.test', 'subject' => 'Openstaande betaling', 'status' => 'sent', 'error' => '', 'sent_by' => 2]];
    }
}

require dirname(__DIR__) . '/admin/reminders.php';
require dirname(__DIR__) . '/admin/mail-log.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
function render(callable $fn): string {
    ob_start();
    $fn();
    return (string) ob_get_clean();
}

// Nothing sent at all.
$html = render('avbk_render_reminder_rounds');
check(str_contains($html, 'Nog geen betaalverzoeken of herinneringen verstuurd.'), 'Nothing sent: one line');
check(!str_contains($html, '<table'), 'and no tables');

// Payment requests, but no rounds.
AVBK_DB::$days = [
    (object) ['day' => '2026-12-11', 'sent' => '21', 'failed' => '0'],
    (object) ['day' => '2026-10-18', 'sent' => '11', 'failed' => '2'],
];
$html = render('avbk_render_reminder_rounds');
check(str_contains($html, 'Nog geen herinneringsrondes gestart.'), 'No rounds yet, said as such');
check(str_contains($html, '<h2>Betaalverzoeken</h2>') && str_contains($html, 'eerste herinnering in de kolom Herinnerd'), 'The payment requests, and why they are here');
check(str_contains($html, 'page=avbk-mail-log&kind=payment_request&day=2026-12-11">11-12-2026</a>'), 'A day links to that day in Verzonden mails');
check(str_contains($html, '<td>21</td>') && str_contains($html, '<td style="color:#b32d2e">2</td>'), 'Sent per day, failures in red');
check(str_contains($html, '<td>0</td>'), 'no failures not in red');

// Rounds and payment requests.
AVBK_DB::$rounds = [(object) ['id' => 4, 'created_at' => '2026-12-12 09:30:00', 'created_by' => 2, 'counts' => ['pending' => 1, 'sending' => 1, 'sent' => 8, 'failed' => 1, 'skipped' => 3]]];
$html = render('avbk_render_reminder_rounds');
check(str_contains($html, 'page=avbk-reminders&round=4">12-12-2026 09:30</a>'), 'A round links to itself');
check(str_contains($html, '<td>Penningmeester</td>') && str_contains($html, '<td>8</td>') && str_contains($html, '<td>2</td>'), 'Who started it, sent, and still to go');
check(!str_contains($html, 'Nog geen herinneringsrondes'), 'No "no rounds" line');
check(strpos($html, 'Herinneringsrondes') < strpos($html, 'Betaalverzoeken'), 'Rounds first');

// Rounds only: no payment request table.
AVBK_DB::$days = [];
$html = render('avbk_render_reminder_rounds');
check(!str_contains($html, 'Betaalverzoeken'), 'No payment requests: no table for them');

// The mail log: the day filter.
$_GET = ['page' => 'avbk-mail-log', 'kind' => 'payment_request', 'day' => '2026-12-11'];
check(avbk_mail_log_filters()['day'] === '2026-12-11', 'The day is read');
$_GET['day'] = '11-12-2026';
check(avbk_mail_log_filters()['day'] === '', 'A malformed day is dropped');

$_GET['day'] = '2026-12-11';
$html = render('avbk_render_mail_log');
check(AVBK_DB::$filters['day'] === '2026-12-11' && AVBK_DB::$filters['kind'] === 'payment_request', 'The page filters on the day and kind');
check(str_contains($html, 'Mails van <strong>11-12-2026</strong>') && str_contains($html, 'Toon alle dagen'), 'It names the day, with a way back');
check(str_contains($html, '<input type="hidden" name="day" value="2026-12-11">'), 'The filter form keeps the day');

$_GET = ['page' => 'avbk-mail-log'];
$html = render('avbk_render_mail_log');
check(!str_contains($html, 'Mails van <strong>') && !str_contains($html, 'name="day"'), 'Without a day: no day line, no hidden field');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
