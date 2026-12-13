<?php
/**
 * Automatically generated or recalculated fees leave a trace in the
 * logboek: a new fee with its amount, a changed amount as old → new with
 * what it was based on (nights) and what started it. Saving without a
 * change writes nothing. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');
$GLOBALS['current_filter'] = '';
function current_filter() { return $GLOBALS['current_filter']; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function wp_kses($html, $allowed) { return $html; }
final class AVBK_Audit {
    public static array $log = [];
    public static function log(string $action, string $object_type = '', int $object_id = 0, array $details = [], ?int $member_id = null): int {
        self::$log[] = [$action, $object_id, $details, $member_id];
        return count(self::$log);
    }
}
/** Fee items in memory, answering the upsert queries. */
final class Test_Wpdb {
    public string $prefix = 'wp_';
    public array $items = [];
    public int $insert_id = 0;
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_row(array $query): ?object {
        [$sql, [$member_id, $key]] = $query;
        $type = str_contains($sql, "type = 'camp'") ? 'camp' : 'contribution';
        foreach ($this->items as $item) {
            $match = $type === 'camp' ? ($item->activity_id ?? null) === $key : ($item->year ?? null) === $key;
            if ($item->member_id === $member_id && $item->type === $type && $match) return clone $item;
        }
        return null;
    }
    public function update(string $table, array $data, array $where): int {
        foreach ($data as $k => $v) $this->items[$where['id']]->$k = $v;
        return 1;
    }
    public function insert(string $table, array $data): int {
        $this->insert_id = count($this->items) + 100;
        $this->items[$this->insert_id] = (object) (['id' => $this->insert_id, 'status' => 'open'] + $data);
        return 1;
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

// A camp fee generated when the participation is first saved.
$GLOBALS['current_filter'] = 'avpvh_activity_participation_saved';
$id = AVBK_DB::upsert_camp_fee_item(7, 2, 140.0, 'Kamp Zomerkamp 2026 (Volwassenen)', '', ['nights' => 7]);
check(AVBK_Audit::$log === [['fee_item.created', $id, ['amount_due' => 140.0, 'description' => 'Kamp Zomerkamp 2026 (Volwassenen)', 'nights' => 7, 'activity_id' => 2, 'via' => 'deelname opgeslagen'], 7]], 'a new camp fee is logged with its amount and nights');

// Nights from 7 to 4.
AVBK_Audit::$log = [];
AVBK_DB::upsert_camp_fee_item(7, 2, 80.0, 'Kamp Zomerkamp 2026 (Volwassenen)', '', ['nights' => 4]);
check(AVBK_Audit::$log === [['fee_item.amount', $id, ['amount_due' => [140.0, 80.0], 'description' => 'Kamp Zomerkamp 2026 (Volwassenen)', 'nights' => 4, 'via' => 'deelname opgeslagen'], 7]], 'a recalculated amount is logged as old → new, with the nights');

// Saved again without a change.
AVBK_Audit::$log = [];
AVBK_DB::upsert_camp_fee_item(7, 2, 80.0, 'Kamp Zomerkamp 2026 (Volwassenen)', '', ['nights' => 4]);
check(AVBK_Audit::$log === [], 'an unchanged amount writes nothing');

// A waived fee is never recalculated, so nothing is logged.
$wpdb->items[$id]->status = 'waived';
AVBK_DB::upsert_camp_fee_item(7, 2, 20.0, 'Kamp Zomerkamp 2026 (Volwassenen)', '', ['nights' => 1]);
check(AVBK_Audit::$log === [] && (float) $wpdb->items[$id]->amount_due === 80.0, 'a waived fee stays and is not logged');

// Contribution: the daily run creates it, a new age group changes it.
$GLOBALS['current_filter'] = 'avbk_generate_contribution_fees';
$cid = AVBK_DB::upsert_contribution_fee_item(8, 2026, 50.0, 'Contributie 2026 (Volwassenen)', 'Leeftijd niet bekend', 3);
check(AVBK_Audit::$log[0] === ['fee_item.created', $cid, ['amount_due' => 50.0, 'description' => 'Contributie 2026 (Volwassenen)', 'estimate' => 'Leeftijd niet bekend', 'via' => 'dagelijkse contributieronde'], 8], 'a new contribution is logged, with the estimate');
check((int) $wpdb->items[$cid]->is_estimated === 1 && $wpdb->items[$cid]->estimate_reason === 'Leeftijd niet bekend', 'an estimate reason marks the amount as estimated');
AVBK_Audit::$log = [];
$GLOBALS['current_filter'] = 'avpvh_mbrs_member_changed';
AVBK_DB::upsert_contribution_fee_item(8, 2026, 20.0, 'Contributie 2026 (Jeugd)');
check(AVBK_Audit::$log === [['fee_item.amount', $cid, ['amount_due' => [50.0, 20.0], 'description' => 'Contributie 2026 (Jeugd)', 'was' => 'Contributie 2026 (Volwassenen)', 'via' => 'ledengegevens gewijzigd'], 8]], 'a changed age group shows the old description');

// Outside any hook, and with an unknown hook.
AVBK_Audit::$log = [];
$GLOBALS['current_filter'] = '';
AVBK_DB::upsert_contribution_fee_item(8, 2026, 25.0, 'Contributie 2026 (Jeugd)');
check(!isset(AVBK_Audit::$log[0][2]['via']), 'no trigger outside a hook');
$GLOBALS['current_filter'] = 'some_other_hook';
AVBK_DB::upsert_contribution_fee_item(8, 2026, 30.0, 'Contributie 2026 (Jeugd)');
check((AVBK_Audit::$log[1][2]['via'] ?? '') === 'some_other_hook', 'an unknown hook is named as is');

// The logboek shows the new fields in words.
require_once AVBK_PLUGIN_DIR . 'admin/audit-log.php';
$html = avbk_audit_details_html(json_encode(['amount_due' => [140, 80], 'nights' => 4, 'was' => 'Kamp (Volwassenen)', 'estimate' => 'Leeftijd niet bekend', 'via' => 'deelname opgeslagen']));
check($html === 'bedrag: 140 → 80<br>nachten: 4<br>was: Kamp (Volwassenen)<br>schatting: Leeftijd niet bekend<br>aanleiding: deelname opgeslagen', 'the logboek labels nights, previous description, estimate and trigger');

if ($failures) { exit(1); }
echo "All fee recalculation log checks passed\n";
