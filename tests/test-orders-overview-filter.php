<?php
/** Overview links restrict both the order list and CSV export. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_URL', 'https://example.test/wp-content/plugins/avpvh-bookkeeping/');
function wp_unslash($value) { return $value; }
function wp_parse_id_list($value) { return array_values(array_unique(array_map('absint', is_array($value) ? $value : preg_split('/[\s,]+/', $value)))); }
function absint($value) { return abs((int) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function sanitize_text_field($value) { return trim($value); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function wp_json_encode($value) { return json_encode($value); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function home_url($path) { return 'https://example.test' . $path; }
function add_query_arg($args, $url = '', $base_url = '') {
    if (!is_array($args)) {
        $args = [$args => $url];
        $url = $base_url;
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
}
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=' . $action; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">'; }
function get_option($key, $default = false) { return $default; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function selected($value, $expected) { echo $value === $expected ? ' selected' : ''; }
function wp_enqueue_style(...$args) {}
function wp_enqueue_script($handle, $src, $deps, $version, $footer) { $GLOBALS['enqueued'][$handle] = compact('src', 'deps', 'footer'); }
function avbk_asset_version($path) { return 'test'; }
require dirname(__DIR__) . '/includes/interface-component.php';
require dirname(__DIR__) . '/includes/class-db.php';
require dirname(__DIR__) . '/includes/class-admin.php';
require dirname(__DIR__) . '/includes/class-tshirt-order.php';
require dirname(__DIR__) . '/includes/class-book-order.php';
require dirname(__DIR__) . '/admin/orders.php';

final class Test_Order_Overview_DB {
    public string $prefix = 'wp_';
    public array $orders = [];
    public function prepare($sql, ...$args) {
        foreach ($args as $arg) {
            $sql = preg_replace('/%s/', "'" . $arg . "'", $sql, 1);
        }
        return $sql;
    }
    public function get_var($sql) { return 0; }
    public function get_results($sql) {
        if (!str_contains($sql, 'FROM wp_avb_orders o')) {
            return [];
        }
        $orders = $this->orders;
        if (preg_match("/o.order_type = '(book|tshirt)'/", $sql, $match)) {
            $orders = array_filter($orders, fn($row) => $row->order_type === $match[1]);
        }
        return array_values(array_map(fn($row) => clone $row, $orders));
    }
}
$wpdb = new Test_Order_Overview_DB();
foreach ([[1, 10, 35, 0, 'open'], [2, 11, 35, 10, 'open'], [3, 12, 35, 35, 'open'], [4, 13, 35, 0, 'waived'], [5, 14, 16, 0, 'open']] as [$id, $fee_item_id, $total_amount, $fee_paid, $fee_status]) {
    $wpdb->orders[] = (object) (compact('id', 'fee_item_id', 'total_amount', 'fee_paid', 'fee_status') + [
        'order_type' => 'book', 'created_at' => '2026-12-01 10:00:00',
        'first_name' => 'Anna', 'suffix' => '', 'last_name' => 'Voorbeeld',
        'email' => 'anna@example.test', 'phone' => '', 'street' => '', 'house_number' => '',
        'postal_code' => '', 'city' => '', 'country' => '', 'member_id' => null,
        'status' => 'confirmed', 'distribution_status' => 'pending', 'notes' => '', 'email_error' => '',
    ]);
}
$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    $failures += $ok ? 0 : 1;
}
$_GET = [];
(new AVBK_Admin())->enqueue_assets('bookkeeping_page_avbk-orders');
check(($GLOBALS['enqueued']['avbk-order-stats'] ?? null) === [
    'src' => AVBK_PLUGIN_URL . 'assets/order-stats.js', 'deps' => ['avpvh-sortable-table'], 'footer' => true,
], 'The order summary script loads with the shared filter component on the orders page');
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

foreach (['book', 'tshirt'] as $tab) {
    foreach ($wpdb->orders as $order) {
        $order->order_type = $tab;
    }
    // A selected fee item from the other tab must not leak into this table.
    $other_order = clone $wpdb->orders[0];
    $other_order->id = 6;
    $other_order->order_type = $tab === 'book' ? 'tshirt' : 'book';
    $wpdb->orders[] = $other_order;

    foreach ([null, '10,11,12,13,10', ''] as $selection) {
        $_GET = ['page' => 'avbk-orders', 'tab' => $tab];
        if ($selection !== null) {
            $_GET['fee_item_ids'] = $selection;
        }
        ob_start();
        if ($tab === 'book') {
            avbk_render_orders_book_tab(admin_url('admin.php?page=avbk-orders'), []);
        } else {
            avbk_render_orders_tshirt_tab(admin_url('admin.php?page=avbk-orders'), []);
        }
        $html = ob_get_clean();
        $scenario = $tab . ' / ' . ($selection === null ? 'unfiltered' : ($selection === '' ? 'empty selection' : 'overview selection'));
        preg_match_all('/<tr id="order-(\d+)"\s/', $html, $rows);
        $expected_ids = $selection === null ? [1, 2, 3, 4, 5] : ($selection === '' ? [] : [1, 2]);
        check(array_map('intval', $rows[1]) === $expected_ids, "$scenario: the rendered table contains exactly the expected orders");
        check(str_contains($html, 'nog te betalen posten uit het overzicht') === ($selection !== null), "$scenario: the restriction notice is shown only when active");
        check(str_contains($html, 'class="avbk-order-stats is-filtered"') === ($selection !== null), "$scenario: the cards visibly indicate an overview restriction");
        check(str_contains($html, 'data-order-table="' . $tab . '"') && str_contains($html, 'data-order-stats="' . $tab . '"'), "$scenario: the cards are linked to their order table");
        preg_match_all('/data-order-values="([^"]+)"/', $html, $row_values);
        $contributions = array_map(fn($value) => json_decode(html_entity_decode($value, ENT_QUOTES, 'UTF-8'), true), $row_values[1]);
        check(count($contributions) === count($expected_ids) && array_sum(array_column($contributions, 'total_orders')) === count($expected_ids), "$scenario: each rendered order supplies its numeric summary contribution");
        if ($selection !== null) {
            preg_match('/href="([^"]+)">Alle bestellingen tonen<\/a>/', $html, $clear_link);
            parse_str(parse_url(html_entity_decode($clear_link[1], ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY), $clear_args);
            check($clear_args === ['page' => 'avbk-orders', 'tab' => $tab], "$scenario: clearing the filter keeps the current tab");
        }
        if ($selection !== null && $selection !== '') {
            check(str_contains($html, 'data-order-stat="open_amount" data-order-format="money">60,00</span> nog open'), "$scenario: summary cards show the selected outstanding amount");
        }
        preg_match('/href="([^"]+)"[^>]*>[^<]*Exporteer (?:naar CSV|bestellingen \(CSV\))<\/a>/', $html, $export_link);
        parse_str(parse_url(html_entity_decode($export_link[1], ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY), $export_args);
        $expected_export_args = $_GET + ['action' => 'avbk_export_' . $tab . '_orders', '_wpnonce' => 'avbk_export_' . $tab . '_orders'];
        check($export_args === $expected_export_args, "$scenario: the order CSV link preserves the active selection");
    }
    array_pop($wpdb->orders);
}
exit($failures ? 1 : 0);
