<?php
/**
 * AVBK_Reminders sending: who gets into a round, and where each reminder
 * goes (own address, or a partner's when avpvh-members names one).
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
const DAY_IN_SECONDS = 86400;
interface AVBK_Component { public function register(): void; }
function is_email($email) { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function add_action(...$args): void {}
function remove_action(...$args): void {}
$GLOBALS['failures_logged'] = [];
function avbk_log_failure(string $action, string $reason, array $context = []): void { $GLOBALS['failures_logged'][] = [$action, $reason, $context]; }
function avpvh_member_mail_recipient(int $member_id): ?array {
    return [
        1 => ['email' => 'anna@example.test', 'via' => 'self', 'member_id' => 1, 'name' => 'Anna'],
        2 => ['email' => 'cas@example.test', 'via' => 'partner', 'member_id' => 3, 'name' => 'Cas Visser'],
    ][$member_id] ?? null;
}
$GLOBALS['members'] = [
    1 => (object) ['id' => 1, 'first_name' => 'Anna', 'email' => 'anna@example.test'],
    2 => (object) ['id' => 2, 'first_name' => 'Bram', 'email' => ''],
    4 => (object) ['id' => 4, 'first_name' => 'Dirk', 'email' => ''],
];
function check_admin_referer(string $action): bool { return true; }
function current_user_can(string $cap): bool { return true; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_textarea_field($value) { return trim((string) $value); }
function admin_url(string $path): string { return "https://example.test/wp-admin/$path"; }
function add_query_arg(array $args, string $url): string { return $url . '?' . http_build_query($args); }
final class Test_Redirect extends Exception {}
function wp_safe_redirect(string $url): void { throw new Test_Redirect($url); }
final class AVPVH_DB {
    public static function get_member(int $id): ?object { return $GLOBALS['members'][$id] ?? null; }
}
final class AVBK_DB {
    public static array $finished = [];
    public static array $open = [];
    public static function get_open_items_by_member(): array { return self::$open; }
    public static function split_fee_description(string $description): array { return ['base' => $description, 'label' => '']; }
    public static function get_reminder_round(int $id): ?object { return $id === 9 ? (object) ['id' => 9, 'intro' => 'Graag nog betalen.'] : null; }
    public static function claim_pending_reminders(int $round_id, int $limit): array {
        return [
            (object) ['id' => 1, 'member_id' => 1, 'fee_item_ids' => '10'],
            (object) ['id' => 2, 'member_id' => 2, 'fee_item_ids' => '20'],
            (object) ['id' => 3, 'member_id' => 4, 'fee_item_ids' => '40'],
            (object) ['id' => 4, 'member_id' => 1, 'fee_item_ids' => '11'],
        ];
    }
    public static function finish_reminder(int $id, string $status, string $error): void { self::$finished[$id] = [$status, $error]; }
    public static array $rounds = [];
    public static function create_reminder_round(string $key, string $intro, array $reminders): int {
        self::$rounds[] = [$key, $intro, $reminders];
        return 12;
    }
    public static function reminder_counts(int $round_id): array { return ['pending' => 0, 'sending' => 0, 'sent' => 2, 'failed' => 1, 'skipped' => 1]; }
}
final class AVBK_Admin {
    public static array $sent = [];
    public static function open_items_for_reminder(int $member_id, array $ids): array {
        return $ids === [11] ? [] : array_map(static fn($id) => (object) ['id' => $id, 'remaining' => 5.0], $ids);
    }
    public static function balance_request_url(int $member_id, array $items): string { return "https://example.test/$member_id"; }
    public static function send_balance_request(object $member, array $items, array $settlement, string $url, string $subject, string $kind = '', string $intro = ''): array {
        self::$sent[] = [$member->id, $member->email, $member->mail_via['via'] ?? 'self', $kind, $intro];
        return ['sent' => true, 'error' => ''];
    }
}
require dirname(__DIR__) . '/includes/class-reminders.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

// reminders_for(): only members with open items whom a mail can reach.
$open = [1 => [(object) ['id' => 10, 'remaining' => 5.0], (object) ['id' => 12, 'remaining' => 2.5]], 2 => [(object) ['id' => 20, 'remaining' => 5.0]], 4 => [(object) ['id' => 40, 'remaining' => 5.0]]];
$round = AVBK_Reminders::reminders_for([1, 2, 4, 5], $open);
check($round === [
    ['member_id' => 1, 'fee_item_ids' => [10, 12], 'amount' => 7.5],
    ['member_id' => 2, 'fee_item_ids' => [20], 'amount' => 5.0],
], 'Own address and via partner are in the round; nobody to reach or nothing open is not');

// send_batch(): each reminder to the right address.
$counts = AVBK_Reminders::send_batch(9);
check(AVBK_Admin::$sent === [[1, 'anna@example.test', 'self', 'reminder', 'Graag nog betalen.'], [2, 'cas@example.test', 'partner', 'reminder', 'Graag nog betalen.']], 'Anna to her own address, Bram via his partner');
check(AVBK_DB::$finished === [1 => ['sent', ''], 2 => ['sent', ''], 3 => ['failed', 'geen geldig e-mailadres'], 4 => ['skipped', 'niets meer open']], 'Nobody to reach fails, nothing open is skipped');
check($GLOBALS['failures_logged'] === [['reminder', 'mail_failed', ['round' => 9, 'member' => 4]]], 'The failure is logged with ids only');
check($counts['sent'] === 2, 'The counts come back');
check(AVBK_Reminders::send_batch(8) === ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0], 'An unknown round sends nothing');

// first_mailable(): the preview and test mail use the addressed member.
$first = new ReflectionMethod(AVBK_Reminders::class, 'first_mailable');
AVBK_DB::$open = $open;
[$member, $items] = $first->invoke(null, [4, 2]);
check($member->id === 2 && $member->email === 'cas@example.test' && $member->mail_via === ['via' => 'partner', 'name' => 'Cas Visser'] && count($items) === 1, 'The first member who can be reached, addressed to the partner');
check($first->invoke(null, [4]) === [null, []], 'Nobody to reach: no preview');

// handle_start(): the round holds the reachable members, re-derived from what is open now.
$_POST = ['member_ids' => ['2', '4'], 'intro' => 'Graag nog betalen.', 'request_key' => '0b6b9f8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b'];
try {
    (new AVBK_Reminders())->handle_start();
    $redirect = '';
} catch (Test_Redirect $e) {
    $redirect = $e->getMessage();
}
check(AVBK_DB::$rounds === [['0b6b9f8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b', 'Graag nog betalen.', [['member_id' => 2, 'fee_item_ids' => [20], 'amount' => 5.0]]]], 'The round holds Bram (via partner), not Dirk');
check(str_contains($redirect, 'round=12'), 'and opens its progress page');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures ? 1 : 0);
