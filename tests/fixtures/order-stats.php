<?php
/** Render the real order cards and tables for browser tests. Fictional data only. */
define('ABSPATH', __DIR__ . '/');
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function wp_json_encode($value) { return json_encode($value); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function home_url($path) { return 'https://example.test' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">'; }
function selected($value, $expected) { echo $value === $expected ? ' selected' : ''; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function wp_unslash($value) { return $value; }
function wp_parse_id_list($value) { return array_map('intval', explode(',', $value)); }
final class AVBK_DB {
    public static function suggest_email_fix($email) { return null; }
}
require dirname(__DIR__, 2) . '/admin/orders.php';

$_GET = empty($argv[1]) ? [] : ['fee_item_ids' => '11,12,13,14'];
$orders = [];
foreach ([[1, 'confirmed', 0, 'open', 1], [2, 'confirmed', 10, 'open', 0], [3, 'confirmed', 35, 'open', 1], [4, 'pending_confirmation', 0, 'open', 1], [5, 'confirmed', 0, 'waived', 1]] as [$id, $status, $fee_paid, $fee_status, $attend_presentation]) {
    $orders[] = (object) (compact('id', 'status', 'fee_paid', 'fee_status', 'attend_presentation') + [
        'quantity' => 1, 'total_amount' => 35.0, 'keep_updated' => 1,
        'created_at' => '2026-12-01 10:00:00', 'first_name' => 'Anna', 'suffix' => '', 'last_name' => 'Voorbeeld',
        'email' => 'anna@example.test', 'phone' => '', 'street' => '', 'house_number' => '',
        'postal_code' => '', 'city' => '', 'country' => '', 'member_id' => null, 'fee_item_id' => $id + 10,
        'distribution_status' => 'pending', 'notes' => '', 'email_error' => '', 'items' => [],
    ]);
}
avbk_render_book_order_stats(avbk_order_stats($orders));
avbk_render_book_orders_table($orders);
avbk_render_tshirt_order_stats(avbk_order_stats($orders));
avbk_render_tshirt_orders_table($orders);
