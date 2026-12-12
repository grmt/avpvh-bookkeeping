<?php
/** Closed books do not produce stale-fee warnings. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
$GLOBALS['closed_year'] = 2025;
function get_option($name, $default = false) { return $name === 'avbk_closed_through_year' ? $GLOBALS['closed_year'] : $default; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function wp_list_pluck($list, $field) { return array_column($list, $field); }

final class AVPVH_DB {
    public static array $member_reads = [];
    public static function get_member(int $id): object {
        self::$member_reads[] = $id;
        return (object) ['id' => $id, 'is_student' => 1];
    }
    public static function get_activity(int $id): ?object {
        $year = [5 => 2025, 6 => 2026][$id] ?? null;
        return $year ? (object) ['id' => $id, 'year' => $year, 'start_date' => "$year-07-01"] : null;
    }
    public static function get_activity_by_name_year(string $name, int $year): object {
        return (object) ['id' => $year - 2020, 'year' => $year];
    }
    public static function get_flags_for_member(int $id): array { return []; }
    public static function get_participation(int $member_id, int $activity_id): ?object { return null; }
}
final class Test_Wpdb {
    public string $prefix = 'wp_';
    public array $items = [];
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_results(string $sql): array { return $this->items; }
    public function get_var(array $query): mixed { return null; }
    public function get_row(array $query): object { return (object) ['rate' => 20, 'label' => 'Studenten']; }
}
$wpdb = new Test_Wpdb();
require dirname(__DIR__) . '/includes/interface-component.php';
require dirname(__DIR__) . '/includes/class-db.php';
require dirname(__DIR__) . '/includes/class-fee-generation.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
foreach ([
    // A contribution's explicit year wins over its creation date/activity.
    [1, 'contribution', 2025, 6, '2026-08-01'],
    [2, 'contribution', 2026, 6, '2026-08-01'],
    // Camps normally have no year on the fee item: use the activity year.
    [3, 'camp', null, 5, '2026-08-01'],
    [4, 'camp', null, 6, '2026-08-01'],
    // A missing activity falls back to the fee item's creation year.
    [5, 'camp', null, 99, '2025-08-01'],
] as [$id, $type, $year, $activity_id, $created_at]) {
    $wpdb->items[] = (object) (compact('id', 'type', 'year', 'activity_id', 'created_at')
        + ['member_id' => $id, 'amount_due' => 50.0, 'status' => 'open']);
}
$before = serialize($wpdb->items);
$stale = AVBK_Fee_Generation::find_stale_fee_items();
check(array_column(array_column($stale, 'item'), 'id') === [2, 4], 'Only contributions and camps from unclosed books produce warnings');
check(array_column($stale, 'current_amount') === [20.0, 0.0], 'Student rates and camps without nights still show the correct difference');
check(AVPVH_DB::$member_reads === [2, 4], 'Closed-year items are skipped before recalculating member data');
check(serialize($wpdb->items) === $before, 'The check leaves historical amounts unchanged');

$GLOBALS['closed_year'] = 0;
check(count(AVBK_Fee_Generation::find_stale_fee_items()) === 5, 'Without a closed book year all discrepancies remain visible');
$GLOBALS['closed_year'] = 2026;
check(AVBK_Fee_Generation::find_stale_fee_items() === [], 'Closing the next year hides its discrepancies too');
$GLOBALS['closed_year'] = 2024;
check(count(AVBK_Fee_Generation::find_stale_fee_items()) === 5, 'Reopening a year makes its discrepancies visible again');

exit($failures ? 1 : 0);
