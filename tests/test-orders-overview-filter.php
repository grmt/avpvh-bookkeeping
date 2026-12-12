<?php
/** Overview links restrict both the order list and CSV export. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
function wp_unslash($value) { return $value; }
function wp_parse_id_list($value) { return array_values(array_unique(array_map('absint', is_array($value) ? $value : preg_split('/[\s,]+/', $value)))); }
function absint($value) { return abs((int) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function sanitize_text_field($value) { return trim($value); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
require dirname(__DIR__) . '/includes/interface-component.php';
require dirname(__DIR__) . '/includes/class-db.php';
require dirname(__DIR__) . '/includes/class-admin.php';
require dirname(__DIR__) . '/admin/orders.php';

final class Test_Order_Overview_DB {
    public string $prefix = 'wp_';
    public array $orders = [];
    public function prepare($sql, ...$args) { return $sql; }
    public function get_results($sql) {
        return str_contains($sql, 'FROM wp_avb_orders o') ? array_map(fn($row) => clone $row, $this->orders) : [];
    }
}
$wpdb = new Test_Order_Overview_DB();
foreach ([[1, 10, 35, 0, 'open'], [2, 11, 35, 10, 'open'], [3, 12, 35, 35, 'open'], [4, 13, 35, 0, 'waived'], [5, 14, 16, 0, 'open']] as [$id, $fee_item_id, $total_amount, $fee_paid, $fee_status]) {
    $wpdb->orders[] = (object) (compact('id', 'fee_item_id', 'total_amount', 'fee_paid', 'fee_status') + ['email_error' => '']);
}
$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    $failures += $ok ? 0 : 1;
}
$_GET = [];
check(avbk_orders_overview_filters() === [], 'Normal order pages have no overview restriction');
check(count(AVBK_DB::get_orders()) === 5, 'Normal order queries keep their full list');
$_GET = ['fee_item_ids' => '10,11,12,13,10'];
$filters = avbk_orders_overview_filters();
check($filters === ['fee_item_ids' => [10, 11, 12, 13], 'payment_status' => 'open'], 'Overview filter parses and deduplicates item IDs');
$orders = AVBK_DB::get_orders($filters);
check(array_column($orders, 'id') === [1, 2], 'Only selected unpaid orders appear; paid, waived and unrelated orders stay out');
check(round(array_sum(array_map(fn($row) => $row->total_amount - $row->fee_paid, $orders)), 2) === 60.0, 'Partially paid orders contribute only their remaining amount');
$_GET['fee_item_ids'] = '';
check(AVBK_DB::get_orders(avbk_orders_overview_filters()) === [], 'An empty filter cannot expose the full list');
$_GET['fee_item_ids'] = ['14'];
check(array_column(AVBK_DB::get_orders(avbk_orders_overview_filters()), 'id') === [5], 'Array input is supported too');
ob_start();
avbk_render_orders_overview_filter('book');
$notice = ob_get_clean();
check(str_contains($notice, 'nog te betalen posten uit het overzicht') && str_contains($notice, 'tab=book') && !str_contains($notice, 'fee_item_ids'), 'The restriction is visible with a link to clear it');
$export_filters = new ReflectionMethod(AVBK_Admin::class, 'order_export_filters');
check($export_filters->invoke(null, 'book') === ['order_type' => 'book', 'payment_status' => 'open', 'fee_item_ids' => [14]], 'CSV export uses the same item and payment filters as the page');
exit($failures ? 1 : 0);
