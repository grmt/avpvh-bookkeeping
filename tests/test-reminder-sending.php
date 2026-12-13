<?php
/**
 * AVBK_Reminders sending: one mail per address. A member without an
 * address of their own goes into the mail of the partner or parent who
 * gets it; that person's own items only when they are selected too.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
const DAY_IN_SECONDS = 86400;
interface AVBK_Component { public function register(): void; }
function is_email($email) { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function check_admin_referer(string $action): bool { return true; }
function current_user_can(string $cap): bool { return true; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_textarea_field($value) { return trim((string) $value); }
function admin_url(string $path): string { return "https://example.test/wp-admin/$path"; }
function add_query_arg(array $args, string $url): string { return $url . '?' . http_build_query($args); }
function avpvh_format_name(object $member): string { return trim($member->first_name . ' ' . ($member->last_name ?? '')); }
final class Test_Redirect extends Exception {}
function wp_safe_redirect(string $url): void { throw new Test_Redirect($url); }
$GLOBALS['failures_logged'] = [];
function avbk_log_failure(string $action, string $reason, array $context = []): void { $GLOBALS['failures_logged'][] = [$action, $reason, $context]; }
$GLOBALS['logged'] = [];

// Anna has her own address. Piet is the parent of Fien and Joep, who have none.
// Bram has none and is reached via his partner Cas, who owes nothing. Dirk is reached by nobody.
$GLOBALS['members'] = [
    1 => (object) ['id' => 1, 'first_name' => 'Anna', 'last_name' => 'Smit', 'email' => 'anna@example.test'],
    2 => (object) ['id' => 2, 'first_name' => 'Piet', 'last_name' => 'Jansen', 'email' => 'piet@example.test'],
    3 => (object) ['id' => 3, 'first_name' => 'Fien', 'last_name' => 'Jansen', 'email' => ''],
    4 => (object) ['id' => 4, 'first_name' => 'Joep', 'last_name' => 'Jansen', 'email' => ''],
    5 => (object) ['id' => 5, 'first_name' => 'Bram', 'last_name' => 'Visser', 'email' => ''],
    6 => (object) ['id' => 6, 'first_name' => 'Cas', 'last_name' => 'Visser', 'email' => 'cas@example.test'],
    7 => (object) ['id' => 7, 'first_name' => 'Dirk', 'last_name' => 'Bos', 'email' => ''],
];
function avpvh_member_mail_recipient(int $member_id): ?array {
    $m = $GLOBALS['members'][$member_id] ?? null;
    if (!$m) return null;
    if ($m->email !== '') return ['email' => $m->email, 'via' => 'self', 'member_id' => $member_id, 'name' => avpvh_format_name($m)];
    $via = [3 => ['ouder', 2], 4 => ['ouder', 2], 5 => ['partner', 6]][$member_id] ?? null;
    if (!$via) return null;
    $o = $GLOBALS['members'][$via[1]];
    return ['email' => $o->email, 'via' => $via[0], 'member_id' => $via[1], 'name' => avpvh_format_name($o)];
}
final class AVPVH_DB {
    public static function get_member(int $id): ?object { return $GLOBALS['members'][$id] ?? null; }
    public static function get_activity(int $id): ?object { return null; }
}
// Fee item id => owner; 29 is already paid.
$GLOBALS['fee_items'] = [10 => 1, 20 => 2, 30 => 3, 40 => 4, 50 => 5, 70 => 7, 29 => 2];
final class AVBK_DB {
    public static array $finished = [];
    public static array $open = [];
    public static array $rounds = [];
    public static array $claimed = [];
    public static function log_mail(array $row): void { $GLOBALS['logged'][] = [$row['kind'], $row['member_id'], $row['recipient'], $row['body'], $row['is_html'], $row['status']]; }
    public static function split_fee_description(string $description): array { return ['base' => $description, 'label' => '']; }
    public static function get_open_items_by_member(): array { return self::$open; }
    public static function get_request_history(): array { return [2 => ['reminders' => 0, 'last_reminder' => null, 'last_request' => '2026-12-11 16:08:06']]; }
    public static function get_open_dispute_member_ids(): array { return []; }
    public static function get_fee_item(int $id): ?object { return isset($GLOBALS['fee_items'][$id]) ? (object) ['id' => $id, 'member_id' => $GLOBALS['fee_items'][$id]] : null; }
    public static function get_reminder_round(int $id): ?object { return $id === 9 ? (object) ['id' => 9, 'intro' => 'Graag nog betalen.'] : null; }
    public static function claim_pending_reminders(int $round_id, int $limit): array { return self::$claimed; }
    public static function finish_reminder(int $id, string $status, string $error): void { self::$finished[$id] = [$status, $error]; }
    public static function create_reminder_round(string $key, string $intro, array $reminders): int { self::$rounds[] = [$key, $intro, $reminders]; return 12; }
    public static function reminder_counts(int $round_id): array { return ['pending' => 0, 'sending' => 0, 'sent' => 2, 'failed' => 1, 'skipped' => 1]; }
}
final class AVBK_Admin {
    public static array $sent = [];
    /** Open items among $ids that belong to the allowed members; 29 is paid. */
    public static function open_items_for_reminder(int $member_id, array $ids, array $also = []): array {
        $allowed = array_merge([$member_id], $also);
        $items = [];
        foreach ($ids as $id) {
            $owner = $GLOBALS['fee_items'][$id] ?? 0;
            if ($id !== 29 && in_array($owner, $allowed, true)) {
                $items[] = (object) ['id' => $id, 'member_id' => $owner, 'remaining' => 5.0];
            }
        }
        return $items;
    }
    public static function balance_request_url(int $member_id, array $items): string { return "https://example.test/$member_id"; }
    public static function balance_request_preview(object $member, array $items, string $url, string $intro = ''): string { return "mail aan {$member->first_name}"; }
    public static function send_balance_request(object $member, array $items, array $settlement, string $url, string $subject, string $kind = '', string $intro = ''): array {
        self::$sent[] = [$member->id, $member->email, array_column($member->mail_via, 'first_name'), $member->mail_own_items, array_column($items, 'id')];
        return ['sent' => $member->id !== 99, 'error' => ''];
    }
}
require dirname(__DIR__) . '/includes/class-reminders.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
$open = fn(int ...$ids) => array_map(static fn($id) => (object) ['id' => $id, 'remaining' => 5.0], $ids);
AVBK_DB::$open = [1 => $open(10), 2 => $open(20), 3 => $open(30), 4 => $open(40), 5 => $open(50), 7 => $open(70)];

// reminders_for(): one per address, on the address owner's name.
check(AVBK_Reminders::reminders_for([3, 1, 4, 2, 5, 7, 8], AVBK_DB::$open) === [
    ['member_id' => 2, 'fee_item_ids' => [30, 40, 20], 'amount' => 15.0],
    ['member_id' => 1, 'fee_item_ids' => [10], 'amount' => 5.0],
    ['member_id' => 6, 'fee_item_ids' => [50], 'amount' => 5.0],
], 'Piet gets one mail for himself, Fien and Joep; Bram goes to Cas; Dirk and a member without items get none');
check(AVBK_Reminders::reminders_for([3, 4], AVBK_DB::$open) === [['member_id' => 2, 'fee_item_ids' => [30, 40], 'amount' => 10.0]], 'Piet not selected: only the children, still to Piet');

// mail_for(): who it goes to and whom it is about.
[$to_piet, $items] = AVBK_Reminders::mail_for($GLOBALS['members'][2], [30, 40, 20]);
check($to_piet->email === 'piet@example.test' && array_column($to_piet->mail_via, 'first_name') === ['Fien', 'Joep'] && $to_piet->mail_own_items && array_column($items, 'id') === [30, 40, 20], 'Piet: his own item and the children\'s, the mail names the children');
[$to_cas, $items] = AVBK_Reminders::mail_for($GLOBALS['members'][6], [50]);
check($to_cas->mail_via === [['via' => 'partner', 'first_name' => 'Bram', 'name' => 'Bram Visser']] && !$to_cas->mail_own_items, 'Cas: only about Bram');
[$to_anna, $items] = AVBK_Reminders::mail_for($GLOBALS['members'][1], [10, 30, 70]);
check(array_column($items, 'id') === [10] && $to_anna->mail_via === [], 'Items of members this address does not reach are left out');
check(AVBK_Reminders::mail_for($GLOBALS['members'][2], [29])[1] === [], 'Everything paid: nothing to send');
check(AVBK_Reminders::mail_for($GLOBALS['members'][7], [70]) === null && AVBK_Reminders::mail_for(null, [70]) === null, 'Nobody to reach');

// send_batch(): sends, logs the mail for each member it is about, and skips or fails the rest.
AVBK_DB::$claimed = [
    (object) ['id' => 1, 'member_id' => 2, 'fee_item_ids' => '30,40,20'],
    (object) ['id' => 2, 'member_id' => 1, 'fee_item_ids' => '10'],
    (object) ['id' => 3, 'member_id' => 7, 'fee_item_ids' => '70'],
    (object) ['id' => 4, 'member_id' => 2, 'fee_item_ids' => '29'],
];
$counts = AVBK_Reminders::send_batch(9);
check(AVBK_Admin::$sent === [[2, 'piet@example.test', ['Fien', 'Joep'], true, [30, 40, 20]], [1, 'anna@example.test', [], true, [10]]], 'One mail to Piet with all three, one to Anna');
check($GLOBALS['logged'] === [['reminder', 3, 'piet@example.test', 'mail aan Piet', true, 'sent'], ['reminder', 4, 'piet@example.test', 'mail aan Piet', true, 'sent']], 'Fien and Joep each get the mail in their log, so they count as reminded');
check(AVBK_DB::$finished === [1 => ['sent', ''], 2 => ['sent', ''], 3 => ['failed', 'geen geldig e-mailadres'], 4 => ['skipped', 'niets meer open']], 'Nobody to reach fails, nothing open is skipped');
check($GLOBALS['failures_logged'] === [['reminder', 'mail_failed', ['round' => 9, 'member' => 7]]], 'The failure is logged with ids only');
check($counts['sent'] === 2, 'The counts come back');
check(AVBK_Reminders::send_batch(8) === ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0], 'An unknown round sends nothing');

// A mail that fails is not logged for the others.
$GLOBALS['members'][99] = (object) ['id' => 99, 'first_name' => 'Els', 'email' => 'els@example.test'];
$GLOBALS['fee_items'][99] = 99;
AVBK_DB::$claimed = [(object) ['id' => 5, 'member_id' => 99, 'fee_item_ids' => '99']];
$GLOBALS['logged'] = [];
AVBK_Reminders::send_batch(9);
check(AVBK_DB::$finished[5] === ['failed', 'niet verstuurd'] && $GLOBALS['logged'] === [], 'A failed mail: failed, nothing extra logged');

// first_mailable(): the preview shows the first mail the selection sends.
$first = new ReflectionMethod(AVBK_Reminders::class, 'first_mailable');
[$member, $items] = $first->invoke(null, [7, 3, 4]);
check($member->id === 2 && $member->email === 'piet@example.test' && array_column($items, 'id') === [30, 40], 'Dirk skipped; the children\'s mail to Piet');
check($first->invoke(null, [7]) === [null, []], 'Nobody to reach: no preview');

// candidates(): a child mailed via a parent carries when that parent was last asked.
$rows = array_column(AVBK_Reminder_Rules::candidates(), null, 'member_id');
check($rows[3]['recipient_last_request'] === '2026-12-11 16:08:06' && $rows[5]['recipient_last_request'] === null && $rows[2]['recipient_last_request'] === null, 'Fien carries Piet\'s last request; Bram (Cas never asked) and Piet himself do not');
check(AVBK_Reminder_Rules::recipient_line($rows[3], AVBK_Reminder_Rules::DEFAULT_FILTERS, '2026-12-13') === 'mail gaat naar ouder Piet Jansen (kreeg 11-12-2026 zelf al een mail)', 'and the list says so under Fien\'s name');

// handle_start(): the round holds one reminder per address.
$_POST = ['member_ids' => ['3', '4', '7'], 'intro' => 'Graag nog betalen.', 'request_key' => '0b6b9f8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b'];
try {
    (new AVBK_Reminders())->handle_start();
    $redirect = '';
} catch (Test_Redirect $e) {
    $redirect = $e->getMessage();
}
check(AVBK_DB::$rounds === [['0b6b9f8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b', 'Graag nog betalen.', [['member_id' => 2, 'fee_item_ids' => [30, 40], 'amount' => 10.0]]]], 'The round holds one mail to Piet for Fien and Joep');
check(str_contains($redirect, 'round=12'), 'and opens its progress page');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures ? 1 : 0);
