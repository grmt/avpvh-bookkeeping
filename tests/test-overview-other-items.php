<?php
/** The overview's expandable rows reconcile with its open balances. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value) { return esc_html($value); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function avpvh_format_name($member, $style) { return $member->name; }
final class AVBK_DB {
    public static array $items = [];
    public static function get_member_balance(int $id): array { return ['items' => self::$items[$id] ?? []]; }
}
require dirname(__DIR__) . '/admin/overview.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    $failures += $ok ? 0 : 1;
}
function item(int $id, array $fields = []): object {
    return (object) ($fields + ['id' => $id, 'type' => 'other', 'year' => null, 'activity_id' => null,
        'created_at' => '2026-03-01', 'description' => 'Boek <voorbeeld>',
        'status' => 'open', 'remaining' => 35.0]);
}
$members = [(object) ['id' => 1, 'name' => 'Anna & Bram'], (object) ['id' => 2, 'name' => 'Cas']];
AVBK_DB::$items = [
    1 => [
        item(1, ['remaining' => 20.0]), // A partially paid order.
        item(2, ['activity_id' => 99, 'remaining' => 16.0]), // Activity no longer exists.
        item(3, ['status' => 'waived']),
        item(4, ['remaining' => 0.0]),
        item(5, ['year' => 2024]),
        item(6, ['activity_id' => 10, 'remaining' => 50.0]),
        item(7, ['year' => 2025, 'remaining' => 10.0]),
        item(10, ['category' => 'book', 'remaining' => 30.0]),
        item(11, ['category' => 'tshirt', 'remaining' => 16.0]),
    ],
    2 => [item(8, ['category' => 'book', 'remaining' => -5.0]), item(9, ['activity_id' => 11])],
];
$names = [10 => 'Kamp (2026)', 11 => 'Kamp (2025)'];
$years = [10 => 2026, 11 => 2025];
$result = avbk_overview_open_balances($members, [2026, 2025], $names, $years);
$other = 'Overige / niet aan activiteit gekoppeld';
$rows = $result['other_items_by_year'];
check(array_column(array_column($rows[2026], 'item'), 'id') === [1, 2, 10, 11, 8], 'Details include partial payments, missing activities and negative balances only in the correct year');
check(array_column(array_column($rows[2025], 'item'), 'id') === [7], 'Explicit book year takes precedence over creation date');
check($result['by_year_activity'][2026][$other] === 31.0, 'Other total includes the negative balance');
check($result['by_year'] === [2026 => 127.0, 2025 => 45.0], 'Activity and other totals still reconcile');
check($result['by_year_activity'][2026]['Bestellingen — boeken'] === 30.0 && $result['by_year_activity'][2026]['Bestellingen — lustrumkleding'] === 16.0, 'Unpaid books and clothing have distinct overview rows');
check($result['members_by_year'] === [2026 => 1, 2025 => 2], 'Only members with a positive net balance count');
foreach ($rows as $year => $year_rows) {
    $non_activity_total = $result['by_year'][$year] - ($result['by_year_activity'][$year][$names[$year === 2026 ? 10 : 11]] ?? 0);
    check(array_sum(array_map(fn($row) => $row['item']->remaining, $year_rows)) === $non_activity_total, "Detail rows reconcile for $year");
}
$links = ['Kamp (2026)' => 'https://example.test/activity/10'];
ob_start();
avbk_render_overview_year_table($result['by_year_activity'], 2026, $links, $result['by_year'], $rows[2026]);
$html = ob_get_clean();
check(substr_count($html, '<details>') === 1 && str_contains($html, '(3 posten)</summary>'), 'Other row has one expandable item list');
check(str_contains($html, 'https://example.test/activity/10'), 'Existing activity links remain usable');
check(str_contains($html, 'Anna &amp; Bram') && str_contains($html, 'Boek &lt;voorbeeld&gt;'), 'Member names and descriptions are escaped');
check(str_contains($html, 'member_id=1&amp;per_year=1&amp;show_all_years=1'), 'Member links also reveal previous and closed years');
check(str_contains($html, '-5,00'), 'Negative detail amounts are visible');
check(str_contains($html, 'tab=book&amp;f_betaling=Open&amp;fee_item_ids=10'), 'Books link to exactly the unpaid book items behind the row');
check(str_contains($html, 'tab=tshirt&amp;f_betaling=Open&amp;fee_item_ids=11'), 'Clothing links to exactly the unpaid clothing items behind the row');
ob_start();
avbk_render_overview_year_table([2026 => []], 2026, [], [2026 => 0], []);
$empty = ob_get_clean();
check(str_contains($empty, 'Niets openstaand.') && !str_contains($empty, '<details>'), 'An empty year has no disclosure');
exit($failures ? 1 : 0);
