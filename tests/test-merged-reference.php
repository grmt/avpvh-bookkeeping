<?php
/**
 * A short payment reference PVH-<member>-B<id> keeps working after the
 * member number in it was merged into another member: the stored
 * reference row followed the merge. A reference of a member who still
 * exists stays private to that member. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');
final class AVPVH_DB {
    /** Member ids that still exist. */
    public static array $members = [];
    public static function get_member(int $id): ?object { return in_array($id, self::$members, true) ? (object) ['id' => $id] : null; }
}
/** Answers the reference lookup from a fixed table. */
final class Test_Wpdb {
    public string $prefix = 'wp_';
    /** id => [member_id, fee_item_ids] */
    public array $references = [];
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_row(array $query): ?object {
        $id = (int) $query[1][0];
        if (!isset($this->references[$id])) return null;
        [$member_id, $fee_item_ids] = $this->references[$id];
        return (object) ['member_id' => $member_id, 'fee_item_ids' => $fee_item_ids];
    }
}
$wpdb = new Test_Wpdb();
require_once AVBK_PLUGIN_DIR . 'includes/class-db.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

// Member 41 was merged into 40; its reference row now says 40.
AVPVH_DB::$members = [40, 50];
$wpdb->references = [11 => [40, '653'], 12 => [50, '700.701']];

check(AVBK_DB::payment_reference_fee_item_ids(11, 40) === [653], 'the reference of the member itself');
check(AVBK_DB::payment_reference_fee_item_ids(11, 41) === [653], 'a merged-away member number still finds the reference');
check(AVBK_DB::payment_reference_fee_item_ids(12, 40) === [], 'another existing member cannot use the reference');
check(AVBK_DB::payment_reference_fee_item_ids(12, 50) === [700, 701], 'a reference for several items');
check(AVBK_DB::payment_reference_fee_item_ids(99, 41) === [], 'an unknown reference finds nothing');

if ($failures) { exit(1); }
echo "All merged-reference checks passed\n";
