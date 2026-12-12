<?php
/**
 * avpvh-members deletes a participation through two hooks: the books
 * refuse while money was paid on its fee, and drop the unpaid fee once
 * the participation is gone. Nights back to 0 drops an unpaid fee too;
 * a paid one shows among the stale fee items. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
$GLOBALS['hooks'] = [];
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook] = $callback; }
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook] = $callback; }
function current_time($format) { return $format === 'Y' ? '2026' : '2026-12-10'; }
function get_option($name, $default = false) { return $default; }
final class WP_Error {
    public function __construct(public string $code = '', public string $message = '') {}
    public function get_error_message(): string { return $this->message; }
}
final class AVPVH_DB {
    public static array $participations = [];
    public static function get_participation_by_id(int $id): ?object { return self::$participations[$id] ?? null; }
    public static function get_participation_for_activity(int $activity_id): array {
        return array_values(array_filter(self::$participations, fn($p) => $p->activity_id === $activity_id));
    }
    public static function get_participation(int $member_id, int $activity_id): ?object {
        foreach (self::$participations as $p) if ($p->member_id === $member_id && $p->activity_id === $activity_id) return $p;
        return null;
    }
    public static function get_member(int $id): object { return (object) ['id' => $id]; }
    public static function get_activity(int $id): object { return (object) ['id' => $id, 'name' => 'Zomerkamp', 'year' => 2026, 'start_date' => '2026-07-01']; }
}
final class AVBK_DB {
    /** [member_id, activity_id] key => fee item */
    public static array $items = [];
    public static array $paid = [];
    public static array $removed = [];
    public static function get_activity_fee_item(int $member_id, int $activity_id): ?object { return self::$items["$member_id:$activity_id"] ?? null; }
    public static function get_fee_item_paid(int $id): float { return self::$paid[$id] ?? 0.0; }
    public static function remove_unpaid_activity_fee_item(int $member_id, int $activity_id, string $reason): string {
        $item = self::get_activity_fee_item($member_id, $activity_id);
        if (!$item) return '';
        if (self::get_fee_item_paid((int) $item->id) > 0.005) return 'paid';
        self::$removed[] = [(int) $item->id, $reason];
        unset(self::$items["$member_id:$activity_id"]);
        return 'removed';
    }
    public static function get_open_contribution_and_camp_fee_items(): array { return array_values(self::$items); }
}
require dirname(__DIR__) . '/includes/interface-component.php';
require dirname(__DIR__) . '/includes/class-fee-generation.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
function camp_fee(int $id, int $member_id, float $amount): object {
    return (object) ['id' => $id, 'member_id' => $member_id, 'activity_id' => 2, 'type' => 'camp', 'description' => 'Kamp Zomerkamp 2026', 'amount_due' => $amount];
}

$generation = new AVBK_Fee_Generation();
$generation->register();
$blocked = $GLOBALS['hooks']['avpvh_activity_participation_delete_blocked'];
$deleted = $GLOBALS['hooks']['avpvh_activity_participation_deleted'];

// Deleting a participation.
AVBK_DB::$items = ['7:2' => camp_fee(19, 7, 140.0), '8:2' => camp_fee(20, 8, 140.0)];
AVBK_DB::$paid = [20 => 50.0];
$unpaid = (object) ['id' => 60, 'member_id' => 7, 'activity_id' => 2, 'nights' => 7];
$paid = (object) ['id' => 61, 'member_id' => 8, 'activity_id' => 2, 'nights' => 7];
check($blocked(false, $unpaid) === false, 'a participation without payments may be deleted');
$refusal = $blocked(false, $paid);
check($refusal instanceof WP_Error && $refusal->get_error_message() === 'Er is al € 50,00 betaald; betaal dat eerst terug of verreken het.', 'a paid participation is refused, with the amount');
$earlier = new WP_Error('other', 'Eerder geweigerd.');
check($blocked($earlier, $unpaid) === $earlier, 'an earlier refusal stands');
check($blocked(false, (object) ['id' => 62, 'member_id' => 9, 'activity_id' => 2, 'nights' => 3]) === false, 'no fee item, nothing to refuse');

$deleted(7, 2, 60);
check(AVBK_DB::$removed === [[19, 'participation_deleted']], 'the deleted participation takes its unpaid fee along');

// Nights back to 0.
AVBK_DB::$removed = [];
AVBK_DB::$items = ['7:2' => camp_fee(19, 7, 140.0)];
AVPVH_DB::$participations = [60 => (object) ['id' => 60, 'member_id' => 7, 'activity_id' => 2, 'nights' => 0]];
$generation->on_activity_participation_saved(7, 2, 60);
check(AVBK_DB::$removed === [[19, 'nights_zero']], 'saving 0 nights removes the unpaid fee');

AVBK_DB::$removed = [];
AVBK_DB::$items = ['7:2' => camp_fee(19, 7, 140.0)];
check(AVBK_Fee_Generation::generate_camp_fees(2) === 1 && AVBK_DB::$removed === [[19, 'nights_zero']], 'regenerating the camp fees clears it as well');

AVBK_DB::$items = ['8:2' => camp_fee(20, 8, 140.0)];
AVPVH_DB::$participations = [61 => (object) ['id' => 61, 'member_id' => 8, 'activity_id' => 2, 'nights' => null]];
$generation->on_activity_participation_saved(8, 2, 61);
check(isset(AVBK_DB::$items['8:2']), 'a paid fee stays when nights go to 0');
$stale = AVBK_Fee_Generation::find_stale_fee_items();
check(count($stale) === 1 && $stale[0]->item->id === 20 && $stale[0]->current_amount === 0.0, 'and is listed as stale at € 0');

$generation->on_activity_participation_saved(8, 2, 999);
check(isset(AVBK_DB::$items['8:2']), 'an unknown participation changes nothing');

if ($failures) { exit(1); }
echo "All participation delete hook checks passed\n";
