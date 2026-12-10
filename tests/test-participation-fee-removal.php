<?php
/**
 * A participation that no longer counts loses its fee item only when
 * nothing was paid on it; the removal is written to the logboek.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');
final class AVBK_Audit {
    public static array $log = [];
    public static function log(string $action, string $object_type = '', int $object_id = 0, array $details = [], ?int $member_id = null): int {
        self::$log[] = [$action, $object_type, $object_id, $details, $member_id];
        return count(self::$log);
    }
}
/** Fee items and payments in memory, answering the few queries used here. */
final class Test_Wpdb {
    public string $prefix = 'wp_';
    /** id => fee item */
    public array $items = [];
    /** fee_item_id => paid */
    public array $paid = [];
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_row(array $query): ?object {
        [$sql, [$member_id, $activity_id]] = $query;
        $type = str_contains($sql, "type = 'camp'") ? 'camp' : 'event';
        foreach ($this->items as $item) {
            if ($item->member_id === $member_id && $item->activity_id === $activity_id && $item->type === $type) return $item;
        }
        return null;
    }
    public function get_var(array $query): float { return $this->paid[$query[1][0]] ?? 0.0; }
    public function delete(string $table, array $where): int { unset($this->items[$where['id']]); return 1; }
}
$wpdb = new Test_Wpdb();
require_once AVBK_PLUGIN_DIR . 'includes/class-db.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

$wpdb->items = [
    19 => (object) ['id' => 19, 'member_id' => 7, 'activity_id' => 2, 'type' => 'camp', 'description' => 'Kamp Zomerkamp 2026', 'amount_due' => '140.00'],
    20 => (object) ['id' => 20, 'member_id' => 8, 'activity_id' => 2, 'type' => 'camp', 'description' => 'Kamp Zomerkamp 2026', 'amount_due' => '140.00'],
    30 => (object) ['id' => 30, 'member_id' => 7, 'activity_id' => 5, 'type' => 'event', 'description' => 'Congres', 'amount_due' => '75.00'],
];
$wpdb->paid = [20 => 50.0];

check(AVBK_DB::get_activity_fee_item(7, 2)?->id === 19, 'the camp fee item of a participation');
check(AVBK_DB::get_activity_fee_item(7, 5)?->id === 30, 'the event fee item of a flat-price event');
check(AVBK_DB::get_activity_fee_item(7, 9) === null, 'no fee item for another activity');

check(AVBK_DB::remove_unpaid_activity_fee_item(7, 2, 'participation_deleted') === 'removed', 'an unpaid camp fee is removed');
check(!isset($wpdb->items[19]), 'and is gone');
check(AVBK_Audit::$log === [['fee_item.deleted', 'fee_item', 19, ['description' => 'Kamp Zomerkamp 2026', 'amount_due' => 140.0, 'activity_id' => 2, 'reason' => 'participation_deleted'], 7]], 'the logboek records what was removed and why');

check(AVBK_DB::remove_unpaid_activity_fee_item(8, 2, 'nights_zero') === 'paid', 'a fee with a payment stays');
check(isset($wpdb->items[20]) && count(AVBK_Audit::$log) === 1, 'untouched and not logged');

check(AVBK_DB::remove_unpaid_activity_fee_item(7, 5, 'participation_deleted') === 'removed', 'an unpaid event fee is removed too');
check(AVBK_DB::remove_unpaid_activity_fee_item(9, 2, 'participation_deleted') === '', 'nothing to do without a fee item');

if ($failures) { exit(1); }
echo "All participation fee removal checks passed\n";
