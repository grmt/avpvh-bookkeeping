<?php
/**
 * AVBK_Reminders: which members are shown and ticked for a reminder.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
const DAY_IN_SECONDS = 86400;
interface AVBK_Component { public function register(): void; }
function is_email($email) { return (bool) filter_var($email, FILTER_VALIDATE_EMAIL); }
function add_action(...$args): void {}
function remove_action(...$args): void {}
final class AVBK_DB {
    public static function split_fee_description(string $description): array {
        return preg_match('/^(.*)\s\(([^)]+)\)$/', $description, $m) ? ['base' => $m[1], 'label' => $m[2]] : ['base' => $description, 'label' => ''];
    }
}
require dirname(__DIR__) . '/includes/class-reminders.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

$item = fn(int $id, float $remaining, string $created, int $estimated = 0) => (object) ['id' => $id, 'remaining' => $remaining, 'created_at' => "$created 10:00:00", 'is_estimated' => $estimated];
$anna = (object) ['id' => 1, 'email' => 'anna@example.test'];
$today = '2026-11-19';
$filters = AVBK_Reminder_Rules::DEFAULT_FILTERS;

// candidate()
$row = AVBK_Reminder_Rules::candidate(1, $anna, [$item(10, 50.0, '2026-01-05'), $item(11, 32.0, '2026-09-01')], ['reminders' => 2, 'last_reminder' => '2026-10-01 09:00:00', 'last_request' => '2026-10-01 09:00:00'], false);
check($row['amount'] === 82.0 && $row['count'] === 2 && $row['fee_item_ids'] === [10, 11], 'Amount, count and items');
check($row['oldest'] === '2026-01-05', 'Oldest item');
check($row['reminders'] === 2 && $row['warnings'] === [], 'History, no warnings');

$warned = AVBK_Reminder_Rules::candidate(2, (object) ['email' => 'lid@avpvh.local'], [$item(12, 10.0, '2026-02-01', 1)], [], true);
check($warned['warnings'] === ['geen geldig e-mailadres', 'open bericht', 'leeftijd onbekend'], 'Placeholder address, open dispute and unknown age are warned');
$by_year = (object) ['id' => 13, 'remaining' => 20.0, 'created_at' => '2026-02-01 10:00:00', 'is_estimated' => 1, 'estimate_reason' => 'Alleen geboortejaar 2009 bekend — leeftijd bij benadering (17 jaar).'];
check(AVBK_Reminder_Rules::estimate_warnings([$by_year]) === ['alleen geboortejaar bekend'], 'Only a birth year is named as such');
check(AVBK_Reminder_Rules::estimate_warnings([$by_year, $item(14, 5.0, '2026-02-01', 1), $item(15, 5.0, '2026-02-01', 1)]) === ['alleen geboortejaar bekend', 'leeftijd onbekend'], 'Both kinds, each once');
check(!AVBK_Reminder_Rules::has_mail_address(null) && !AVBK_Reminder_Rules::has_mail_address((object) ['email' => 'geen-adres']), 'No member or no valid address');

// item_label() and the labels of a row
$contribution = (object) ['name' => 'Contributie', 'year' => 2026];
$camp = (object) ['name' => 'Zonneveld', 'year' => 2026];
$congress = (object) ['name' => 'Reünie 2026', 'year' => 2026];
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'contribution'], $contribution) === 'Contributie 2026', 'Activity name with its year');
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'camp'], $camp) === 'Kamp Zonneveld 2026', 'A camp says Kamp');
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'event'], $congress) === 'Reünie 2026', 'No year twice');
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'other', 'category' => 'book', 'description' => 'Boek (2 stuks)'], null) === 'Boekbestelling', 'A book order');
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'other', 'category' => 'tshirt', 'description' => '1x Shirt (M)'], null) === 'Kledingbestelling', 'A clothing order');
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'other', 'category' => 'Schenking', 'description' => 'Schenking'], null) === 'Schenking', 'Another category as it is');
check(AVBK_Reminder_Rules::item_label((object) ['type' => 'other', 'category' => '', 'description' => 'Losse post (extra)'], null) === 'Losse post', 'Otherwise the description without its detail');
$labelled = AVBK_Reminder_Rules::candidate(3, $anna, [
    (object) ['id' => 20, 'remaining' => 50.0, 'created_at' => '2026-01-05 10:00:00', 'type' => 'contribution', 'activity_id' => 3],
    (object) ['id' => 21, 'remaining' => 16.0, 'created_at' => '2026-03-05 10:00:00', 'type' => 'other', 'category' => 'tshirt', 'description' => '1x Shirt (M)'],
    (object) ['id' => 22, 'remaining' => 16.0, 'created_at' => '2026-03-06 10:00:00', 'type' => 'other', 'category' => 'tshirt', 'description' => '1x Shirt (L)'],
], [], false, [3 => $contribution]);
check($labelled['labels'] === ['Contributie 2026', 'Kledingbestelling'], 'Each label once, sorted');
check($row['labels'] === [], 'An item without activity, category or description gives no empty label');

// matches()
check(AVBK_Reminder_Rules::matches($row, $filters, $today), 'Shown with default filters');
check(!AVBK_Reminder_Rules::matches($row, ['min_amount' => 100.0] + $filters, $today), 'Below the minimum amount');
check(AVBK_Reminder_Rules::matches($row, ['older_than_days' => 300] + $filters, $today), 'Oldest item 318 days old passes 300');
check(!AVBK_Reminder_Rules::matches($row, ['older_than_days' => 400] + $filters, $today), 'but not 400');

// selected_by_default()
check(AVBK_Reminder_Rules::selected_by_default($row, $filters, $today), 'Last asked 49 days ago: ticked');
check(!AVBK_Reminder_Rules::selected_by_default($row, ['not_reminded_days' => 60] + $filters, $today), 'Not ticked when asked within 60 days');
$recent = ['last_request' => '2026-11-12 08:00:00'] + $row;
check(!AVBK_Reminder_Rules::selected_by_default($recent, $filters, $today), 'Asked a week ago: not ticked');
$never = ['last_request' => null] + $row;
check(AVBK_Reminder_Rules::selected_by_default($never, $filters, $today), 'Never asked: ticked');
check(!AVBK_Reminder_Rules::selected_by_default($warned, $filters, $today), 'A warning keeps it unticked');

// subject()
check(AVBK_Reminder_Rules::subject([1]) === 'Herinnering: openstaande betaling' && AVBK_Reminder_Rules::subject([1, 2]) === 'Herinnering: openstaande betalingen', 'Subject singular and plural');

// mail_recipient(): without avpvh-members' helper, only the member's own address.
$bram = (object) ['id' => 5, 'first_name' => 'Bram', 'last_name' => 'Visser', 'email' => ''];
check(AVBK_Reminder_Rules::mail_recipient(null) === null, 'No member, no recipient');
check(AVBK_Reminder_Rules::mail_recipient($bram) === null, 'Without the helper, no address means no recipient');
check(AVBK_Reminder_Rules::mail_recipient((object) ['id' => 1, 'email' => 'anna@example.test']) === ['email' => 'anna@example.test', 'via' => 'self', 'member_id' => 1, 'name' => ''], 'Without the helper, the own address');

// With the helper: a partner or parent, or nobody.
$GLOBALS['recipients'] = [
    5 => ['email' => 'cas@example.test', 'via' => 'partner', 'member_id' => 6, 'name' => 'Cas Visser'],
    7 => ['email' => 'piet@example.test', 'via' => 'ouder', 'member_id' => 8, 'name' => 'Piet Jansen'],
    9 => ['email' => 'kapot', 'via' => 'partner', 'member_id' => 10, 'name' => 'Dirk'],
];
if (!function_exists('avpvh_member_mail_recipient')) {
    // Defined here, at run time, so the checks above ran without it.
    function avpvh_member_mail_recipient(int $member_id): ?array { return $GLOBALS['recipients'][$member_id] ?? null; }
}
$via_partner = AVBK_Reminder_Rules::mail_recipient($bram);
check($via_partner === $GLOBALS['recipients'][5], 'A partner\'s address is used');
check(AVBK_Reminder_Rules::mail_recipient((object) ['id' => 9]) === null, 'An invalid address from the helper counts as none');
check(AVBK_Reminder_Rules::mail_recipient((object) ['id' => 11]) === null, 'Nobody to reach');

$row = AVBK_Reminder_Rules::candidate(5, $bram, [$item(16, 5.0, '2026-02-01')], [], false);
check($row['warnings'] === [] && $row['via'] === 'via partner: Cas Visser' && $row['via_kind'] === 'via partner', 'Shown as via partner, not as a missing address');
check(AVBK_Reminder_Rules::selected_by_default($row, $filters, $today), 'and still ticked');
$nobody = AVBK_Reminder_Rules::candidate(11, (object) ['id' => 11], [$item(17, 5.0, '2026-02-01')], [], false);
check($nobody['warnings'] === ['geen geldig e-mailadres'] && $nobody['via'] === '', 'Nobody to reach: geen geldig e-mailadres');

// via_note(): whom a mail to a partner or parent is (also) about.
$fien = ['via' => 'ouder', 'first_name' => 'Fien', 'name' => 'Fien Jansen'];
$joep = ['via' => 'ouder', 'first_name' => 'Joep', 'name' => 'Joep Jansen'];
check(AVBK_Reminder_Rules::via_note((object) ['mail_via' => [$fien], 'mail_own_items' => false]) === 'Deze herinnering gaat over Fien Jansen. We sturen hem naar jou als ouder, omdat we van Fien geen e-mailadres hebben.', 'Only about a child');
check(AVBK_Reminder_Rules::via_note((object) ['mail_via' => [$fien, $joep], 'mail_own_items' => true]) === 'Deze herinnering gaat ook over Fien Jansen en Joep Jansen. We sturen hem naar jou als ouder, omdat we van Fien en Joep geen e-mailadres hebben.', 'Also about two children');
check(str_contains(AVBK_Reminder_Rules::via_note((object) ['mail_via' => [$fien, ['via' => 'partner', 'first_name' => 'Cas', 'name' => 'Cas Visser'], $joep]]), 'Fien Jansen, Cas Visser en Joep Jansen. We sturen hem naar jou als partner of ouder'), 'Partner and children');
check(AVBK_Reminder_Rules::via_note((object) ['mail_via' => []]) === '' && AVBK_Reminder_Rules::via_note((object) []) === '', 'Only about the reader: no extra line');

// The tick and the line under the name when the partner or parent was asked recently.
$kid = AVBK_Reminder_Rules::candidate(5, $bram, [$item(18, 5.0, '2026-02-01')], [], false);
$kid['recipient_last_request'] = '2026-11-10 21:41:52';
check(!AVBK_Reminder_Rules::selected_by_default($kid, $filters, $today), 'Partner asked 9 days ago: not ticked');
check(AVBK_Reminder_Rules::recipient_line($kid, $filters, $today) === 'mail gaat naar partner Cas Visser (kreeg 10-11-2026 zelf al een mail)', 'and the line says so');
$kid['recipient_last_request'] = '2026-10-01 10:00:00';
check(AVBK_Reminder_Rules::selected_by_default($kid, $filters, $today) && AVBK_Reminder_Rules::recipient_line($kid, $filters, $today) === 'mail gaat naar partner Cas Visser', 'Asked long ago: ticked, plain line');
$self = AVBK_Reminder_Rules::candidate(1, (object) ['id' => 1, 'email' => 'anna@example.test'], [$item(19, 5.0, '2026-02-01')], [], false);
check(AVBK_Reminder_Rules::recipient_line($self, $filters, $today) === '', 'Own address: no line');

exit($failures ? 1 : 0);
