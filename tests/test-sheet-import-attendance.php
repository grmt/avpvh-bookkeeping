<?php
/**
 * Sheet import: attendance_column skips non-attending ("Nee") rows for
 * participation and fee items while still applying newsletter opt-in for
 * matched members. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

$GLOBALS['options'] = [];
$GLOBALS['sheet_body'] = '';
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option($name, $value) { $GLOBALS['options'][$name] = $value; return true; }
function remove_accents($s) { return (string) $s; }
function wp_timezone() { return new DateTimeZone('Europe/Amsterdam'); }
function current_time($format) { return '2026-10-15 12:00:00'; }
function mysql2date($format, $date) { return (string) $date; }
function wp_safe_remote_get($url, $args = []) { return ['url' => $url]; }
function is_wp_error($v) { return false; }
function wp_remote_retrieve_response_code($r) { return 200; }
function wp_remote_retrieve_body($r) { return $GLOBALS['sheet_body']; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function selected($a, $b) { echo (string) $a === (string) $b ? 'selected="selected"' : ''; }
function avpvh_format_name($m, $style = '') { return $m->last_name . ', ' . $m->first_name; }

final class AVPVH_DB {
    public static array $members = [];
    public static array $saved_participations = [];
    public static array $flags = [];
    public static function get_activity(int $id): ?object { return (object) ['id' => $id, 'name' => 'Congres', 'year' => 2026]; }
    public static function get_members(array $args = []): array { return self::$members; }
    public static function get_member_by_email(string $email): ?object {
        foreach (self::$members as $member) {
            if (strcasecmp($member->email, $email) === 0) {
                return $member;
            }
        }
        return null;
    }
    public static function find_members_by_name(string $name): array { return []; }
    public static function get_member_emails(int $member_id): array { return []; }
    public static function get_participation(int $member_id, int $activity_id): ?object { return null; }
    public static function get_participation_for_activity(int $activity_id): array { return []; }
    public static function save_participation(int $member_id, int $activity_id, array $data): void {
        self::$saved_participations[$member_id] = $data;
    }
    public static function set_member_flag_by_slug(int $member_id, string $slug, bool $value): void {
        self::$flags[$member_id][$slug] = $value;
    }
}
final class AVBK_DB {
    public static array $fee_items = [];
    public static array $metas = [];
    public static function get_sheet_participation_meta(int $activity_id, int $member_id): ?object { return null; }
    public static function update_sheet_participation_snapshot(int $activity_id, int $member_id, ?string $diet, ?string $notes): void {}
    public static function save_sheet_participation_meta(int $activity_id, int $member_id, ?string $registered_at, string $source_timestamp): void {
        self::$metas[$member_id] = $source_timestamp;
    }
    public static function upsert_event_fee_item(int $member_id, string $description, float $amount, int $activity_id): int {
        self::$fee_items[$member_id] = ['description' => $description, 'amount' => $amount, 'activity_id' => $activity_id];
        return $member_id;
    }
}
final class AVBK_Fee_Generation {
    public static function event_price_for_member(int $member_id, int $activity_id, float $fallback): float { return $fallback; }
}
final class AVBK_Matcher {
    public static function parse_amount(string $raw): float { return 0.0; }
}

require AVBK_PLUGIN_DIR . 'includes/class-sheet-import.php';
require AVBK_PLUGIN_DIR . 'admin/activity-payments.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

// 1. Answer parsing
check(AVBK_Sheet_Import::is_attending_answer('') === true, 'Blank attendance counts as attending');
check(AVBK_Sheet_Import::is_attending_answer('Ja') === true, 'Ja counts as attending');
check(AVBK_Sheet_Import::is_attending_answer('Ja, alleen avond') === true, 'Affirmative with detail counts as attending');
check(AVBK_Sheet_Import::is_attending_answer('Natuurlijk') === true, 'Word starting with n is not mistaken for no');
check(AVBK_Sheet_Import::is_attending_answer('Nee') === false, 'Nee is not attending');
check(AVBK_Sheet_Import::is_attending_answer('nee, helaas niet') === false, 'Nee with explanation is not attending');
check(AVBK_Sheet_Import::is_attending_answer('No') === false, 'No is not attending');
check(AVBK_Sheet_Import::is_attending_answer('Niet') === false, 'Niet is not attending');
check(AVBK_Sheet_Import::is_attending_answer('n') === false, 'Single n is not attending');

// 2. Full import with attendance_column configured
AVPVH_DB::$members = [
    (object) ['id' => 10, 'first_name' => 'Anna', 'suffix' => '', 'last_name' => 'Jansen', 'email' => 'anna@example.test', 'status' => 'active'],
    (object) ['id' => 11, 'first_name' => 'Bram', 'suffix' => '', 'last_name' => 'Bakker', 'email' => 'bram@example.test', 'status' => 'inactive'],
];
AVBK_Sheet_Import::save_config(8, [
    'sheet_url'         => 'https://docs.google.com/spreadsheets/d/test-sheet-id/edit',
    'header_row'        => 1,
    'timestamp_column'  => 'A',
    'attendance_column' => 'D',
    'price_per_person'  => 75.0,
    'slots'             => [
        ['name' => 'B', 'email' => 'C', 'diet' => '', 'notes' => '', 'amount' => '', 'newsletter' => 'E'],
    ],
]);
$GLOBALS['sheet_body'] = implode("\n", [
    'Timestamp,Naam,E-mail,Ben je erbij?,Nieuwsbrief',
    '10/1/2026 10:00:00,Anna Jansen,anna@example.test,Ja,Ja',
    '10/2/2026 11:08:49,Bram Bakker,bram@example.test,Nee,Ja',
    '10/3/2026 12:00:00,Cas Pieters,cas@example.test,Nee,Ja',
]);

$result = AVBK_Sheet_Import::import(8);
check($result['errors'] === [], 'Import completes without errors');
check(count($result['matched']) === 1 && $result['matched'][0]['member_id'] === 10, 'Only the attending respondent is matched as a participant');
check($result['unmatched'] === [], 'Non-attending unknown respondent is not queued as unmatched');
check(isset(AVPVH_DB::$saved_participations[10]) && !isset(AVPVH_DB::$saved_participations[11]), 'Participation is saved only for attending respondent');
check(isset(AVBK_DB::$fee_items[10]) && !isset(AVBK_DB::$fee_items[11]), 'Fee item is created only for attending respondent');
check((AVPVH_DB::$flags[10]['nieuwsbrief'] ?? false) === true && (AVPVH_DB::$flags[11]['nieuwsbrief'] ?? false) === true, 'Newsletter preference is still applied for the non-attending matched member');

// 2b. Non-attending row when no newsletter column is configured
AVPVH_DB::$flags = [];
AVBK_Sheet_Import::save_config(8, [
    'sheet_url'         => 'https://docs.google.com/spreadsheets/d/test-sheet-id/edit',
    'header_row'        => 1,
    'timestamp_column'  => 'A',
    'attendance_column' => 'D',
    'price_per_person'  => 75.0,
    'slots'             => [
        ['name' => 'B', 'email' => 'C', 'diet' => '', 'notes' => '', 'amount' => '', 'newsletter' => ''],
    ],
]);
$no_nl = AVBK_Sheet_Import::import(8);
check(count($no_nl['matched']) === 1 && AVPVH_DB::$flags === [], 'Without a newsletter column, non-attending rows touch neither participation nor flags');

// 2c. A "Nee" or blank newsletter answer never switches the flag off, attending or not
AVPVH_DB::$flags = [];
AVBK_Sheet_Import::save_config(8, [
    'sheet_url'         => 'https://docs.google.com/spreadsheets/d/test-sheet-id/edit',
    'header_row'        => 1,
    'timestamp_column'  => 'A',
    'attendance_column' => 'D',
    'price_per_person'  => 75.0,
    'slots'             => [
        ['name' => 'B', 'email' => 'C', 'diet' => '', 'notes' => '', 'amount' => '', 'newsletter' => 'E'],
    ],
]);
$GLOBALS['sheet_body'] = implode("\n", [
    'Timestamp,Naam,E-mail,Ben je erbij?,Nieuwsbrief',
    '10/1/2026 10:00:00,Anna Jansen,anna@example.test,Ja,Nee',
    '10/2/2026 11:08:49,Bram Bakker,bram@example.test,Nee,',
]);
$no_answers = AVBK_Sheet_Import::import(8);
check($no_answers['errors'] === [] && count($no_answers['matched']) === 1, 'Import with Nee and blank newsletter answers completes');
check(AVPVH_DB::$flags === [], 'A Nee or blank newsletter answer leaves the flag as it is, for attending and non-attending members');
$GLOBALS['sheet_body'] = implode("\n", [
    'Timestamp,Naam,E-mail,Ben je erbij?,Nieuwsbrief',
    '10/1/2026 10:00:00,Anna Jansen,anna@example.test,Ja,Stuur mij de nieuwsbrief',
]);
AVBK_Sheet_Import::import(8);
check(AVPVH_DB::$flags === [10 => ['nieuwsbrief' => true]], 'A checked box with its own label switches the flag on');

// 3. Settings form renders the attendance_column dropdown and fallback input
ob_start();
avbk_render_activity_sheet_settings(AVBK_Sheet_Import::get_config(8), ['A' => 'Timestamp', 'D' => 'Ben je erbij?'], [], 8);
$with_headers = (string) ob_get_clean();
check(str_contains($with_headers, 'name="attendance_column"') && str_contains($with_headers, 'D — Ben je erbij?') && str_contains($with_headers, 'value="D" selected="selected"'), 'Settings render attendance_column select with headers');

ob_start();
avbk_render_activity_sheet_settings(['price_per_person' => 0, 'timestamp_column' => '', 'attendance_column' => 'D', 'timestamp_format' => 'mdy', 'match_activity_id' => 0], [], [], 8);
$without_headers = (string) ob_get_clean();
check(str_contains($without_headers, '<input type="text" id="attendance_column" name="attendance_column" value="D"'), 'Settings render attendance_column text input without headers');

// 4. Linking an unmatched sign-up by hand carries only a yes to the newsletter
foreach ([[true, true], [false, false], [null, false]] as [$answer, $expected]) {
    ob_start();
    avbk_render_activity_person_extra_fields(['newsletter' => $answer]);
    $hidden = ob_get_clean();
    check(str_contains($hidden, 'name="newsletter" value="1"') === $expected && !str_contains($hidden, 'value="0"'), 'Hidden newsletter field for answer ' . var_export($answer, true) . ' only says yes');
}

AVPVH_DB::$flags = [];
AVBK_Sheet_Import::opt_in_newsletter(10, false);
check(AVPVH_DB::$flags === [], 'Linking by hand without a yes leaves the flag as it is');
AVBK_Sheet_Import::opt_in_newsletter(10, true);
check(AVPVH_DB::$flags === [10 => ['nieuwsbrief' => true]], 'Linking by hand with a yes switches the flag on');

exit($failures ? 1 : 0);
