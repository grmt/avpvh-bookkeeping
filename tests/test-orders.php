<?php
/**
 * Standalone test suite for generalized orders (avb_orders, avb_order_items),
 * multi-item T-shirt orders, and the purchasing inkoopmatrix.
 * No real names in tests or test data (see AGENTS.md).
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');
define('AVBK_PLUGIN_URL', 'https://example.test/wp-content/plugins/avpvh-bookkeeping/');

class WP_Error {
    public function __construct(private string $code, private string $message) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

class AVPVH_Roles {
    public static function current_user_has_role(string $role): bool {
        return !empty($GLOBALS['current_roles'][$role]);
    }
}

class AVPVH_DB {
    public static function get_member(int $id): ?object {
        return $GLOBALS['members'][$id] ?? null;
    }
    public static function get_member_by_email(string $email): ?object {
        foreach ($GLOBALS['members'] as $m) {
            if (strcasecmp($m->email, $email) === 0) return $m;
        }
        return null;
    }
    public static function get_identity_by_email(string $email): ?object {
        return null;
    }
    public static function get_login_stats_for_email(string $email): object {
        $first = $GLOBALS['login_stats'][$email]['first_login'] ?? null;
        $last  = $GLOBALS['login_stats'][$email]['last_login'] ?? null;
        return (object) ['first_login' => $first, 'last_login' => $last];
    }
    public static function find_members_by_name(string $first, string $last): array {
        $found = [];
        foreach ($GLOBALS['members'] as $m) {
            if (strcasecmp($m->first_name, $first) === 0 && strcasecmp($m->last_name, $last) === 0) {
                $found[] = $m;
            }
        }
        return $found;
    }
    public static function ensure_identity(int $member_id, string $type, string $val): bool { return true; }
    public static function create_member(string $uid, string $first, string $suffix, string $last, $birth, string $status): int {
        static $auto_id = 100;
        $id = ++$auto_id;
        $GLOBALS['members'][$id] = (object) [
            'id' => $id,
            'first_name' => $first,
            'suffix' => $suffix,
            'last_name' => $last,
            'email' => $GLOBALS['pending_member_email'] ?? '',
            'status' => $status,
        ];
        return $id;
    }
    public static function update_member_with_audit(int $id, array $data, array $fmt): void {
        if (isset($GLOBALS['members'][$id])) {
            foreach ($data as $k => $v) $GLOBALS['members'][$id]->$k = $v;
        }
    }
    public static function get_participation(int $member_id, int $activity_id): ?object { return null; }
    public static function get_activity(int $activity_id): ?object { return null; }
    public static function get_all_flags(): array { return []; }
    public static function get_activities(): array { return []; }
}

class AVPVH_Directory {
    public static function user_exists(string $uid): bool { return false; }
    public static function create_user(string $uid, string $email, string $name): bool {
        $GLOBALS['pending_member_email'] = $email;
        return true;
    }
}

class AVBK_QR {
    public const UNSUPPORTED_BANKS_NOTE = 'De apps van Rabobank, ABN AMRO en Triodos kunnen deze QR-code niet lezen.';
    public static function svg(string $payload): string { return '<svg data-url="' . htmlspecialchars($payload, ENT_QUOTES) . '"></svg>'; }
    public static function for_fee_item(int $member_id, object $item): string {
        return '<svg viewBox="0 0 100 100"><rect width="100" height="100"/></svg>';
    }
    public static function manual_transfer_html(int $member_id, object $item): string {
        return '<p class="avbk-book-qr-ref">Referentie: PVH-' . $member_id . ': ' . htmlspecialchars($item->description) . '</p>';
    }
}

function avpvh_format_name(object $member, string $format = ''): string {
    return trim($member->first_name . ' ' . ($member->suffix ?? '')) . ' ' . $member->last_name;
}
function avpvh_get_member_by_wp_user(int $user_id): ?object {
    return $GLOBALS['wp_user_member'][$user_id] ?? null;
}
function avbk_asset_version(string $path): string { return '1.0'; }

function current_user_can(string $cap): bool { return !empty($GLOBALS['is_admin']); }
function get_current_user_id(): int { return $GLOBALS['current_user_id'] ?? 0; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function current_time(string $type): string {
    return $type === 'mysql' ? '2026-10-09 10:00:00' : '2026-10-09';
}
function wp_date(string $fmt, int $ts): string { return date($fmt, $ts); }
function get_option(string $name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option(string $name, $value): bool { $GLOBALS['options'][$name] = $value; return true; }
function sanitize_email(string $val): string { return trim($val); }
function sanitize_text_field(string $val): string { return trim(strip_tags($val)); }
function sanitize_textarea_field(string $val): string { return trim(strip_tags($val)); }
function sanitize_key(string $val): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($val)); }
function wp_unslash($val) { return $val; }
function wp_parse_url($url) { return parse_url($url); }
function is_email(string $val): bool { return (bool) filter_var($val, FILTER_VALIDATE_EMAIL); }
function is_wp_error($val): bool { return $val instanceof WP_Error; }
function wp_generate_password(int $len = 12, bool $special = false, bool $extra = false): string {
    return substr(bin2hex(random_bytes(ceil($len / 2))), 0, $len);
}
function wp_json_encode($data): string { return json_encode($data); }
function get_transient(string $key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, $val, int $ttl = 0): bool { $GLOBALS['transients'][$key] = $val; return true; }
function delete_transient(string $key): bool { unset($GLOBALS['transients'][$key]); return true; }
function wp_verify_nonce(string $nonce, string $action = ''): bool { return !empty($GLOBALS['valid_nonce']); }
function check_admin_referer(string $action): void {
    if (empty($GLOBALS['valid_nonce'])) throw new RuntimeException("Invalid nonce for $action");
}
function wp_nonce_field(string $action): void {
    echo '<input type="hidden" name="_wpnonce" value="test-nonce">';
}
function wp_safe_redirect(string $url): void {
    if (!empty($GLOBALS['really_exit'])) {
        $GLOBALS['redirected_to'] = $url;
        return;
    }
    $GLOBALS['last_redirect'] = $url;
    throw new RuntimeException("Redirect: $url");
}
function add_query_arg(...$args): string {
    if (count($args) === 1) {
        return '?' . http_build_query($args[0]);
    }
    if (count($args) === 2) {
        if (is_array($args[0])) {
            $url = $args[1];
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . http_build_query($args[0]);
        }
        return '?' . http_build_query([$args[0] => $args[1]]);
    }
    if (count($args) === 3) {
        $url = $args[2];
        $sep = str_contains($url, '?') ? '&' : '?';
        return $url . $sep . http_build_query([$args[0] => $args[1]]);
    }
    return '';
}
function remove_query_arg($keys, string $url = ''): string {
    if (!$url) return '';
    $parts = parse_url($url);
    if (!isset($parts['query'])) return $url;
    parse_str($parts['query'], $query);
    foreach ((array) $keys as $k) unset($query[$k]);
    $new_query = http_build_query($query);
    $res = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
    return $new_query ? $res . '?' . $new_query : $res;
}
function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . $path; }
function home_url(string $path = ''): string { return 'https://example.test' . $path; }
function get_permalink(): string { return 'https://example.test/tshirt/'; }
function esc_html(string $val): string { return htmlspecialchars($val, ENT_QUOTES, 'UTF-8'); }
function esc_attr(string $val): string { return esc_html($val); }
function esc_textarea(string $val): string { return esc_html($val); }
function esc_url(string $val): string { return esc_attr($val); }
function esc_url_raw(string $val): string { return $val; }
function wp_mail(string $to, string $subject, string $body, $headers = []): bool {
    $GLOBALS['sent_mails'][] = compact('to', 'subject', 'body');
    return !empty($GLOBALS['mail_success']);
}
function add_action(string $tag, $callback): void {}
function remove_action(string $tag, $callback): void {}
function add_filter(string $tag, $callback, int $priority = 10, int $accepted_args = 1): void {}
function remove_filter(string $tag, $callback, int $priority = 10): bool { return true; }
function add_shortcode(string $tag, $callback): void { $GLOBALS['shortcodes'][$tag] = $callback; }
function wp_enqueue_style(string $handle, string $src, array $deps = [], $ver = false): void {}
function wp_enqueue_script(string $handle, string $src, array $deps = [], $ver = false, bool $in_footer = false): void { $GLOBALS['scripts'][$handle] = ['deps' => $deps, 'footer' => $in_footer]; }
function selected($val, $current, bool $echo = true) {
    $res = ((string) $val === (string) $current) ? ' selected="selected"' : '';
    if ($echo) echo $res;
    return $res;
}
function checked($val, $current = true, bool $echo = true) {
    $res = ((bool) $val === (bool) $current) ? ' checked="checked"' : '';
    if ($echo) echo $res;
    return $res;
}
function submit_button(string $text = 'Opslaan'): void {
    echo '<button type="submit">' . esc_html($text) . '</button>';
}
function add_menu_page(...$args): void {}
function add_submenu_page(...$args): void {}
function wp_die(string $msg = '', int $code = 403): void {
    throw new RuntimeException("wp_die: $msg ($code)");
}

class Mock_Orders_WPDB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $orders = [];
    public array $order_items = [];
    public array $fee_items = [];
    /** Paid per fee item id, for the allocations SUM query. */
    public array $paid = [];
    public array $addresses = [];

    public function prepare(string $query, ...$args): string {
        $replaced = $query;
        foreach ($args as $arg) {
            $val = is_numeric($arg) ? $arg : "'" . addslashes((string) $arg) . "'";
            $replaced = preg_replace('/%[sdf]/', (string) $val, $replaced, 1);
        }
        return $replaced;
    }

    public function esc_like(string $val): string { return addcslashes($val, '_%\\'); }
    public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }

    public function insert(string $table, array $data): int {
        $this->insert_id++;
        $id = $this->insert_id;
        $row = array_merge(['id' => $id, 'created_at' => current_time('mysql')], $data);

        if (str_contains($table, 'avb_orders') && !str_contains($table, 'order_items')) {
            $this->orders[$id] = (object) $row;
        } elseif (str_contains($table, 'avb_order_items')) {
            $this->order_items[$id] = (object) $row;
        } elseif (str_contains($table, 'avb_fee_items')) {
            $this->fee_items[$id] = (object) $row;
        } elseif (str_contains($table, 'avm_addresses')) {
            $this->addresses[$id] = (object) $row;
        }
        return 1;
    }

    public function update(string $table, array $data, array $where): int {
        if (str_contains($table, 'avb_orders') && !str_contains($table, 'order_items')) {
            $id = (int) ($where['id'] ?? 0);
            if (isset($this->orders[$id])) {
                foreach ($data as $k => $v) $this->orders[$id]->$k = $v;
                return 1;
            }
        }
        return 0;
    }

    public function delete(string $table, array $where): int {
        if (str_contains($table, 'avb_orders') && !str_contains($table, 'order_items')) {
            $id = (int) ($where['id'] ?? 0);
            unset($this->orders[$id]);
            return 1;
        } elseif (str_contains($table, 'avb_order_items')) {
            $order_id = (int) ($where['order_id'] ?? 0);
            foreach ($this->order_items as $k => $item) {
                if ((int) ($item->order_id ?? 0) === $order_id) {
                    unset($this->order_items[$k]);
                }
            }
            return 1;
        } elseif (str_contains($table, 'avb_fee_items')) {
            $id = (int) ($where['id'] ?? 0);
            unset($this->fee_items[$id]);
            return 1;
        }
        return 0;
    }

    public function query(string $query): int {
        if (preg_match('/UPDATE .*avb_orders SET status = \'confirmed\'.*WHERE id = (\d+)/', $query, $m)) {
            $id = (int) $m[1];
            if (isset($this->orders[$id])) {
                $this->orders[$id]->status = 'confirmed';
                if (empty($this->orders[$id]->confirmed_at)) {
                    $this->orders[$id]->confirmed_at = current_time('mysql');
                }
                return 1;
            }
        }
        return 1;
    }

    public function get_row(string $query): ?object {
        if (str_contains($query, 'avb_orders') && !str_contains($query, 'order_items')) {
            if (preg_match('/WHERE id = (\d+)/', $query, $m)) {
                return $this->orders[(int) $m[1]] ?? null;
            }
            if (preg_match('/WHERE confirm_token = \'([^\']+)\'/', $query, $m)) {
                foreach ($this->orders as $o) {
                    if ($o->confirm_token === $m[1]) return $o;
                }
            }
        }
        if (str_contains($query, 'avb_fee_items')) {
            if (preg_match('/WHERE id = (\d+)/', $query, $m)) {
                return $this->fee_items[(int) $m[1]] ?? null;
            }
        }
        if (str_contains($query, 'avm_addresses')) {
            if (preg_match('/WHERE member_id = (\d+)/', $query, $m)) {
                $mid = (int) $m[1];
                $active = [];
                foreach ($this->addresses as $a) {
                    if ((int) $a->member_id === $mid && (empty($a->valid_until) || $a->valid_until >= current_time('Y-m-d'))) {
                        $active[] = $a;
                    }
                }
                return end($active) ?: null;
            }
        }
        return null;
    }

    public function get_var(string $query) {
        if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) return 1;
        if (str_contains($query, 'avb_transaction_allocations') && preg_match('/fee_item_id = (\d+)/', $query, $pm)) {
            return (string) ($this->paid[(int) $pm[1]] ?? 0);
        }
        if (str_contains($query, 'COUNT(*)') && str_contains($query, 'avb_orders')) {
            $count = 0;
            $type_match = null;
            if (preg_match('/order_type = \'([^\']+)\'/', $query, $tm)) {
                $type_match = $tm[1];
            }
            foreach ($this->orders as $o) {
                if ($o->status === 'confirmed' && $o->distribution_status === 'pending') {
                    if ($type_match === null || $o->order_type === $type_match) {
                        $count++;
                    }
                }
            }
            return $count;
        }
        if (str_contains($query, 'SELECT SUM(i.quantity)')) {
            if (preg_match('/fee_item_id = (\d+)/', $query, $m)) {
                $fid = (int) $m[1];
                $sum = 0;
                foreach ($this->orders as $o) {
                    if ((int) ($o->fee_item_id ?? 0) === $fid) {
                        foreach ($this->order_items as $item) {
                            if ((int) $item->order_id === (int) $o->id) {
                                $sum += (int) $item->quantity;
                            }
                        }
                    }
                }
                return $sum > 0 ? $sum : null;
            }
        }
        return null;
    }

    public function get_results(string $query): array {
        if (str_contains($query, 'avb_order_items') && !str_contains($query, 'SUM(i.quantity)')) {
            if (preg_match('/WHERE order_id = (\d+)/', $query, $m)) {
                $oid = (int) $m[1];
                $res = [];
                foreach ($this->order_items as $item) {
                    if ((int) $item->order_id === $oid) $res[] = $item;
                }
                return $res;
            }
            if (preg_match('/WHERE order_id IN \(([^)]+)\)/', $query, $m)) {
                $oids = array_map('intval', explode(',', $m[1]));
                $res = [];
                foreach ($this->order_items as $item) {
                    if (in_array((int) $item->order_id, $oids, true)) $res[] = $item;
                }
                return $res;
            }
        }

        // Matrix aggregation query
        if (str_contains($query, 'SUM(i.quantity) AS qty') && str_contains($query, 'avb_order_items')) {
            $type_match = 'tshirt';
            if (preg_match('/o.order_type = \'([^\']+)\'/', $query, $m)) {
                $type_match = $m[1];
            }

            // Aggregate items of confirmed orders of this type
            $grouped = [];
            foreach ($this->order_items as $it) {
                $order = $this->orders[$it->order_id] ?? null;
                if ($order && $order->order_type === $type_match && $order->status === 'confirmed') {
                    $key = $it->title . '|' . $it->variant;
                    if (!isset($grouped[$key])) {
                        $grouped[$key] = [
                            'title'   => $it->title,
                            'variant' => $it->variant,
                            'qty'     => 0,
                            'eur'     => 0.0,
                        ];
                    }
                    $grouped[$key]['qty'] += (int) $it->quantity;
                    $grouped[$key]['eur'] += (float) $it->total_price;
                }
            }
            return array_values(array_map(fn($g) => (object) $g, $grouped));
        }

        if (str_contains($query, 'avb_orders') && !str_contains($query, 'order_items')) {
            $list = [];
            $type_match = null;
            if (preg_match('/o.order_type = \'([^\']+)\'/', $query, $m)) {
                $type_match = $m[1];
            }
            foreach ($this->orders as $o) {
                if ($type_match !== null && $o->order_type !== $type_match) {
                    continue;
                }
                $row = clone $o;
                $row->fee_amount_due = $this->fee_items[$o->fee_item_id]->amount_due ?? $o->total_amount;
                $row->fee_status = $this->fee_items[$o->fee_item_id]->status ?? 'open';
                $row->fee_paid = 0.0;
                $list[] = $row;
            }
            return $list;
        }

        return [];
    }
}

require_once AVBK_PLUGIN_DIR . '/includes/interface-component.php';

require_once AVBK_PLUGIN_DIR . 'includes/class-product-payment.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-db.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-tshirt-order.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-admin.php';
defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
require_once AVBK_PLUGIN_DIR . 'includes/class-mail-compose.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-book-order.php';
if (!function_exists('wp_kses_post')) {
    function wp_kses_post($html) { return preg_replace('#<script\b[^>]*>.*?</script>#is', '', (string) $html); }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text) { return strip_tags((string) $text); }
}
if (!function_exists('avbk_log_failure')) {
    function avbk_log_failure(string $action, string $reason, array $context = []): void { $GLOBALS['failures_logged'][] = "$action: $reason"; }
}

function check(bool $condition, string $msg): void {
    if (!$condition) throw new RuntimeException("FAILED: $msg");
    echo "PASS $msg\n";
}

function reset_test_env(): void {
    $GLOBALS['wpdb'] = new Mock_Orders_WPDB();
    $GLOBALS['options'] = [
        'avbk_tshirt_title'               => 'Lustrum T-shirts 50 jaar AV Philips van Horne',
        'avbk_tshirt_price'               => 21.00,
        'avbk_tshirt_price_note'          => AVBK_Tshirt_Order::DEFAULT_PRICE_NOTE,
        'avbk_tshirt_intro'               => 'Kies je model en maat.',
        'avbk_tshirt_distribution_notice' => 'T-shirts worden uitgereikt tijdens het lustrum.',
        'avbk_tshirt_sizes'               => 'S, M, L, XL, XXL, 3XL',
        'avbk_tshirt_designs'             => AVBK_Tshirt_Order::DEFAULT_DESIGNS,
    ];
    $GLOBALS['members'] = [
        1 => (object) [
            'id' => 1,
            'first_name' => 'Bram',
            'suffix' => '',
            'last_name' => 'Jansen',
            'email' => 'bram@example.test',
            'phone' => '0612345678',
            'status' => 'active',
        ],
    ];
    $GLOBALS['valid_nonce'] = true;
    $GLOBALS['is_admin'] = false;
    $GLOBALS['current_roles'] = [];
    $GLOBALS['current_user_id'] = 0;
    $GLOBALS['mail_success'] = true;
    $GLOBALS['sent_mails'] = [];
}

// -------------------------------------------------------------
// Test 1: Direct unified order creation with multiple line items
// -------------------------------------------------------------
reset_test_env();

$order_data = [
    'order_type'   => 'tshirt',
    'first_name'   => 'Cas',
    'last_name'    => 'Peters',
    'email'        => 'cas@example.test',
    'street'       => 'Kerkstraat',
    'house_number' => '10',
    'postal_code'  => '6001AA',
    'city'         => 'Weert',
    'status'       => 'confirmed',
];

$items = [
    [
        'item_key'    => 'jubileum_zwart',
        'title'       => 'Jubileumlogo 50 jaar (Zwart)',
        'variant'     => 'L',
        'quantity'    => 2,
        'unit_price'  => 17.50,
        'total_price' => 35.00,
    ],
    [
        'item_key'    => 'dgeen_wit',
        'title'       => 'DGéén Doorgraven! (Wit)',
        'variant'     => 'M',
        'quantity'    => 1,
        'unit_price'  => 17.50,
        'total_price' => 17.50,
    ],
];

$res = AVBK_DB::create_order($order_data, $items);
check($res['id'] > 0, 'Unified order created with ID');
check(strlen($res['token']) === 43, 'Unique 43-character token generated');

$fetched = AVBK_DB::get_order($res['id']);
check($fetched !== null, 'Order fetched by ID');
check($fetched->order_type === 'tshirt', 'Order type is tshirt');
check((int) $fetched->quantity === 3, 'Total order quantity calculated as 3');
check((float) $fetched->total_amount === 52.50, 'Total order amount calculated as 52.50');
check(count($fetched->items) === 2, 'Two distinct line items attached');
check($fetched->items[0]->variant === 'L' && (int) $fetched->items[0]->quantity === 2, 'Item 1: 2x Size L');
check($fetched->items[1]->variant === 'M' && (int) $fetched->items[1]->quantity === 1, 'Item 2: 1x Size M');

// -------------------------------------------------------------
// Test 2: Inkoopmatrix calculation
// -------------------------------------------------------------
// Add a second confirmed order
$order_data2 = [
    'order_type' => 'tshirt',
    'first_name' => 'Dirk',
    'last_name'  => 'Verhoeven',
    'email'      => 'dirk@example.test',
    'status'     => 'confirmed',
];
$items2 = [
    [
        'item_key'    => 'jubileum_zwart',
        'title'       => 'Jubileumlogo 50 jaar (Zwart)',
        'variant'     => 'L',
        'quantity'    => 1,
        'unit_price'  => 17.50,
        'total_price' => 17.50,
    ],
    [
        'item_key'    => 'jubileum_zwart',
        'title'       => 'Jubileumlogo 50 jaar (Zwart)',
        'variant'     => 'XL',
        'quantity'    => 2,
        'unit_price'  => 17.50,
        'total_price' => 35.00,
    ],
];
AVBK_DB::create_order($order_data2, $items2);

$matrix = AVBK_DB::get_order_matrix('tshirt');
check(is_array($matrix['designs']), 'Matrix returns designs array');
check(in_array('S', $matrix['variants'], true) && in_array('L', $matrix['variants'], true), 'Matrix contains standard sizes');
// Jubileum zwart in size L: 2 from order 1 + 1 from order 2 = 3
check(($matrix['cells']['Jubileumlogo 50 jaar (Zwart)']['L'] ?? 0) === 3, 'Inkoopmatrix: 3x Jubileum Zwart in size L');
// Jubileum zwart in size XL: 2 from order 2 = 2
check(($matrix['cells']['Jubileumlogo 50 jaar (Zwart)']['XL'] ?? 0) === 2, 'Inkoopmatrix: 2x Jubileum Zwart in size XL');
// DGéén wit in size M: 1 from order 1 = 1
check(($matrix['cells']['DGéén Doorgraven! (Wit)']['M'] ?? 0) === 1, 'Inkoopmatrix: 1x DGéén Wit in size M');
// Grand total = 3 + 2 + 1 = 6 shirts
check($matrix['grand_total'] === 6, 'Inkoopmatrix grand total is 6 shirts');
check((float) $matrix['total_revenue'] === 105.00, 'Inkoopmatrix total revenue is 105.00 EUR');

// -------------------------------------------------------------
// Test 3: fee_item_quantity_label for tshirt
// -------------------------------------------------------------
$tshirt_fee_id = AVBK_DB::create_tshirt_fee_item(1, 3, 52.50, 'Lustrum T-shirts');
check($tshirt_fee_id > 0, 'T-shirt fee item created');
$tshirt_fee = $GLOBALS['wpdb']->fee_items[$tshirt_fee_id];
check($tshirt_fee->category === 'tshirt', 'Fee item category is tshirt');

// Link order 1 to fee item
$GLOBALS['wpdb']->orders[$res['id']]->fee_item_id = $tshirt_fee_id;
$label = AVBK_DB::fee_item_quantity_label($tshirt_fee);
check($label === '3 shirts', 'fee_item_quantity_label returns "3 shirts" for multiple');

$single_tshirt_fee_id = AVBK_DB::create_tshirt_fee_item(1, 1, 17.50);
$single_tshirt_order = AVBK_DB::create_order([
    'order_type'  => 'tshirt',
    'fee_item_id' => $single_tshirt_fee_id,
], [
    ['title' => 'Shirt', 'variant' => 'M', 'quantity' => 1, 'unit_price' => 17.50],
]);
$single_fee_item = $GLOBALS['wpdb']->fee_items[$single_tshirt_fee_id];
check(AVBK_DB::fee_item_quantity_label($single_fee_item) === '1 shirt', 'fee_item_quantity_label returns "1 shirt" for singular');

// -------------------------------------------------------------
// Test 4: Frontend T-shirt shortcode form rendering
// -------------------------------------------------------------
reset_test_env();
$controller = new AVBK_Tshirt_Order(); $controller->register();
$controller->enqueue_assets();
check(($GLOBALS['scripts']['avbk-order-email-links'] ?? null) === ['deps' => [], 'footer' => true] && $GLOBALS['scripts']['avbk-tshirt-order'] === ['deps' => ['avbk-order-email-links'], 'footer' => true], 'T-shirt page: the e-mail link helper loads in the footer, before the form script');
$html = $controller->render();

check(str_contains($html, 'Lustrum T-shirts 50 jaar'), 'Form contains title heading');
check(str_contains($html, 'Bekijk de designs'), 'Form displays designs gallery');
check(str_contains($html, 'Design 1 (Kampenlijst)'), 'Form lists active design 1');
check(str_contains($html, 'avbk-tshirt-items-table'), 'Form renders line items table repeater');
check(str_contains($html, 'avbk-add-shirt-btn'), 'Form contains "+ Extra kledingstuk toevoegen" button');
check(str_contains($html, 'avbk-book-check-email-box'), 'Form contains email check banner for guests');
check(str_contains($html, 'redirect_to='), 'Form login link contains redirect_to parameter');
check(str_contains($html, 'Bestellen betekent betalen') || str_contains($html, 'betaalverplichting'), 'Form mentions payment obligation');
check(str_contains($html, 'Bestelling plaatsen (met betaalverplichting)'), 'Submit button mentions payment obligation');
check(!str_contains($html, 'Let op: bestellen verplicht tot betaling.'), 'Redundant Let op removed from price box');
check(str_contains($html, 'avbk-tshirt-type-select'), 'Form contains garment type selection column');
check(str_contains($html, 'avbk-tshirt-color-select'), 'Form contains color selection column');
check(str_contains($html, 'avbk-tshirt-size-select'), 'Form contains size selection column');
check(str_contains($html, 'Vanaf &euro;&nbsp;21,00 per kledingstuk'), 'Form contains correct starting price');
check(str_contains($html, 'zonder btw') && !str_contains($html, '21% btw'), 'Form mentions VAT notice (zonder btw and no 21% btw)');
check(str_contains($html, 'Stukprijs'), 'Repeater table header has Stukprijs');
check(!str_contains($html, 'Stukprijs (incl. btw)'), 'Repeater table header does not mention incl. btw');
check(str_contains($html, '1. Kies design *'), 'Repeater table header has step 1 Kies design');
check(str_contains($html, '2. Kledingstuk *'), 'Repeater table header has step 2 Kledingstuk');
check(str_contains($html, '3. Kleur *'), 'Repeater table header has step 3 Kleur');
check(str_contains($html, '4. Maat *'), 'Repeater table header has step 4 Maat');

// -------------------------------------------------------------
// Test 5: Guest checkout with line items (with colors and per-design prices)
// -------------------------------------------------------------
$_POST = [
    '_wpnonce'     => 'test-nonce',
    'first_name'   => 'Emma',
    'suffix'       => '',
    'last_name'    => 'Smeets',
    'email'        => 'emma@example.test',
    'phone'        => '0698765432',
    'street'       => 'Beekstraat',
    'house_number' => '5',
    'postal_code'  => '6001BB',
    'city'         => 'Weert',
    'country'      => 'Nederland',
    'items'        => [
        [
            'design'       => 'design_1',
            'product_type' => 'tshirt',
            'color'        => 'Zwart',
            'size'         => 'M',
            'quantity'     => '1',
        ],
        [
            'design'       => 'design_2',
            'product_type' => 'tshirt',
            'color'        => 'Donkergroen',
            'size'         => 'S',
            'quantity'     => '2',
        ],
    ],
];

try {
    $controller->handle_order();
    check(false, 'Expected redirect after order');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'tshirt_ordered=1'), 'Guest redirected to thank you verification screen');
}

check(count($GLOBALS['sent_mails']) === 1, 'Verification email sent to guest');
$mail = end($GLOBALS['sent_mails']);
check($mail['to'] === 'emma@example.test', 'Email sent to correct guest address');
check(str_contains($mail['body'], 'tshirt_token='), 'Email contains unique confirmation link with tshirt_token');
check(str_contains($mail['body'], '3 kledingstuk(ken)'), 'Email mentions 3 kledingstuk(ken)');
check(str_contains($mail['body'], 'bestellen betekent betalen'), 'Email reminds of payment obligation');
check(str_contains($mail['body'], 'zonder btw') && !str_contains($mail['body'], '21% btw'), 'Email mentions VAT notice (zonder btw and no 21% btw)');

$last_order = end($GLOBALS['wpdb']->orders);
check($last_order->status === 'pending_confirmation', 'Guest order starts as pending_confirmation');
check((int) $last_order->quantity === 3, 'Guest order quantity is 3');
check((float) $last_order->total_amount === 63.00, 'Guest order total amount is 63.00 (1x21 + 2x21)');

// -------------------------------------------------------------
// Test 6: Confirming order via token
// -------------------------------------------------------------
$_GET['tshirt_token'] = $last_order->confirm_token;
$confirm_html = $controller->render();
unset($_GET['tshirt_token']);

check(str_contains($confirm_html, 'Bestelling bevestigd'), 'Confirmation screen rendered');
check(str_contains($confirm_html, 'Emma'), 'Confirmation greets customer');
check(str_contains($confirm_html, 'Beekstraat 5'), 'Registered address displayed');
check(str_contains($confirm_html, 'Design 1 (Kampenlijst) — T-shirt (Zwart)'), 'Summary table shows item 1 with color');
check(str_contains($confirm_html, 'Design 2') && str_contains($confirm_html, 'T-shirt (Donkergroen)'), 'Summary table shows item 2 with color');
check(str_contains($confirm_html, 'Bestellen betekent betalen'), 'Confirmation states payment commitment');
check(str_contains($confirm_html, 'Totaalbedrag:'), 'Confirmation summary shows total');
check(str_contains($confirm_html, 'zonder btw'), 'Confirmation summary shows VAT notice');
check($last_order->status === 'confirmed', 'Visiting confirmation link confirms order in database');

// Shared payment request has no amount in its URL; the order supplies the amount.
$GLOBALS['options']['avbk_product_payment_tshirt'] = ['url' => 'https://pay.example.test/tshirt', 'attachment_id' => 0];
$_GET = ['tshirt_token' => $last_order->confirm_token];
$request_html = $controller->render();
check(str_contains($request_html, 'href="https://pay.example.test/tshirt"'), 'Product payment request shown on confirmed order');
check(str_contains($request_html, 'Vul in het betaalverzoek zelf') && str_contains($request_html, number_format((float) $last_order->total_amount, 2, ',', '.')), 'Order amount shown for manual entry');
check(!str_contains($request_html, 'niet met de camera app'), 'Shared request replaces EPC instructions');
$payment_fee_id = (int) $last_order->fee_item_id;
$GLOBALS['wpdb']->fee_items[$payment_fee_id]->status = 'waived';
$settled_html = $controller->render();
check(str_contains($settled_html, 'Betaald!') && !str_contains($settled_html, 'pay.example.test'), 'Settled order has no payment request');
$GLOBALS['wpdb']->fee_items[$payment_fee_id]->status = 'pending';
unset($GLOBALS['options']['avbk_product_payment_tshirt']);
$_GET = [];


// -------------------------------------------------------------
// Test 7: Logged-in member checkout with line items
// -------------------------------------------------------------
$GLOBALS['current_user_id'] = 1;
$GLOBALS['wp_user_member'][1] = $GLOBALS['members'][1]; // Bram Jansen

// A pre-existing registered address for the logged-in member — the order's
// own (different) address fields must be treated as a one-off shipping
// address for this order and must not overwrite this record.
$GLOBALS['wpdb']->insert('wp_avm_addresses', [
    'member_id'    => 1,
    'street'       => 'Kerkstraat',
    'house_number' => '1',
    'postal_code'  => '6000AA',
    'city'         => 'Weert',
    'country'      => 'Nederland',
    'valid_until'  => null,
]);
$addresses_before = count($GLOBALS['wpdb']->addresses);

$_POST = [
    '_wpnonce'     => 'test-nonce',
    'street'       => 'Molenstraat',
    'house_number' => '12',
    'postal_code'  => '6001CC',
    'city'         => 'Weert',
    'country'      => 'Nederland',
    'items'        => [
        [
            'design'       => 'design_1',
            'product_type' => 'tshirt',
            'color'        => 'Wit',
            'size'         => 'XL',
            'quantity'     => '2',
        ],
    ],
];

try {
    $controller->handle_order();
    check(false, 'Expected redirect after member order');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'tshirt_token='), 'Member redirected immediately to confirmation page');
}

$member_order = end($GLOBALS['wpdb']->orders);
check($member_order->status === 'confirmed', 'Member order confirmed immediately');
check((int) $member_order->quantity === 2, 'Member order quantity is 2');
check((float) $member_order->total_amount === 42.00, 'Member order total amount is 42.00 (fallback unit price)');
check((int) $member_order->member_id === 1, 'Order linked to member ID 1');
check($member_order->street === 'Molenstraat', "Order keeps the submitted address as this order's own shipping address");
check(count($GLOBALS['wpdb']->addresses) === $addresses_before, 'Logged-in member order does not add a registered-address row');
check(AVBK_DB::get_member_active_address(1)->street === 'Kerkstraat', "Logged-in member's registered address is left untouched by the order's shipping address");

// -------------------------------------------------------------
// Test 8: Admin distribution update and settings handlers
// -------------------------------------------------------------
$admin = new AVBK_Admin(); $admin->register();
$GLOBALS['is_admin'] = true;

$_POST = [
    '_wpnonce'            => 'test-nonce',
    'action'              => 'avbk_update_order_distribution',
    'order_id'            => (string) $member_order->id,
    'distribution_status' => 'collected',
];

try {
    $admin->handle_update_order_distribution();
    check(false, 'Expected redirect after distribution update');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'distribution_updated=1'), 'Admin redirected with distribution_updated parameter');
}
check($member_order->distribution_status === 'collected', 'Order distribution status updated to collected');

// -------------------------------------------------------------
// Test 9: Guest order with empty address succeeds (address is optional)
// -------------------------------------------------------------
$GLOBALS['current_user_id'] = 0;
$_POST = [
    '_wpnonce'     => 'test-nonce',
    'first_name'   => 'Fleur',
    'suffix'       => '',
    'last_name'    => 'Willems',
    'email'        => 'fleur@example.test',
    'street'       => '',
    'house_number' => '',
    'postal_code'  => '',
    'city'         => '',
    'items'        => [
        [
            'design'       => 'design_1',
            'product_type' => 'hoodie',
            'color'        => 'Beige',
            'size'         => 'L',
            'quantity'     => '1',
        ],
    ],
];

try {
    $controller->handle_order();
    check(false, 'Expected redirect after guest order without address');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'tshirt_ordered=1'), 'Guest order without address succeeds');
}

$no_addr_order = end($GLOBALS['wpdb']->orders);
check(empty($no_addr_order->street), 'Order has empty street');
check((float) $no_addr_order->total_amount === 35.00, 'Hoodie price is 35.00');

// Confirmation view without address does not render address row
$_GET['tshirt_token'] = $no_addr_order->confirm_token;
$no_addr_confirm = $controller->render();
unset($_GET['tshirt_token']);
check(!str_contains($no_addr_confirm, 'Geregistreerd adres:'), 'Confirmation view omits address row when address is empty');
check(str_contains($no_addr_confirm, 'Design 1 (Kampenlijst) — Hoodie (Beige)'), 'Confirmation summary shows Hoodie title');

// -------------------------------------------------------------
// Test 10: Guest order fails when name or email is missing
// -------------------------------------------------------------
$_POST = [
    '_wpnonce'     => 'test-nonce',
    'first_name'   => '',
    'last_name'    => 'Willems',
    'email'        => 'fleur@example.test',
    'items'        => [
        ['design' => 'jubileum_zwart', 'size' => 'M', 'quantity' => '1'],
    ],
];

try {
    $controller->handle_order();
    check(false, 'Expected redirect on missing first_name');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'tshirt_error=missing_fields'), 'Guest order fails when first_name is empty');
}

$_POST['first_name'] = 'Fleur';
$_POST['email'] = 'invalid-email';

try {
    $controller->handle_order();
    check(false, 'Expected redirect on invalid email');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'tshirt_error=invalid_email'), 'Guest order fails when email is invalid');
}

// -------------------------------------------------------------
// Test 11: Deleting orders (with and without notification email)
// -------------------------------------------------------------
$del_order = AVBK_DB::create_order([
    'order_type'    => 'tshirt',
    'first_name'    => 'Hans',
    'last_name'     => 'Vermeer',
    'email'         => 'hans@example.test',
    'total_amount'  => 42.00,
    'quantity'      => 2,
    'fee_item_id'   => 123,
    'items'         => [
        ['design' => 'jubileum_zwart', 'variant' => 'L', 'quantity' => 2, 'unit_price' => 21.00, 'total_price' => 42.00, 'title' => 'Shirt'],
    ],
]);
$del_order_id = (int) $del_order['id'];
$GLOBALS['wpdb']->fee_items[123] = (object) ['id' => 123, 'amount' => 42.00, 'status' => 'pending'];

// 11a: Delete without sending email
$GLOBALS['sent_mails'] = [];
$res_del = AVBK_DB::delete_order($del_order_id, false);
check(!empty($res_del['success']), 'Order deletion succeeds');
check(AVBK_DB::get_order($del_order_id) === null, 'Order row deleted from database');
check(empty($GLOBALS['wpdb']->fee_items[123]), 'Associated fee item removed when unpaid');
check(count($GLOBALS['sent_mails']) === 0, 'No email sent when send_email is false');

// 11b: Delete with notification email
$del_order_2 = AVBK_DB::create_order([
    'order_type'    => 'tshirt',
    'first_name'    => 'Piet',
    'last_name'     => 'Jansen',
    'email'         => 'piet@example.test',
    'total_amount'  => 21.00,
    'quantity'      => 1,
    'items'         => [
        ['design' => 'jubileum_zwart', 'variant' => 'M', 'quantity' => 1, 'unit_price' => 21.00, 'total_price' => 21.00, 'title' => 'Shirt'],
    ],
]);
$del_order_id_2 = (int) $del_order_2['id'];
$GLOBALS['sent_mails'] = [];
$res_del_2 = AVBK_DB::delete_order($del_order_id_2, true);
check(!empty($res_del_2['success']), 'Second order deletion succeeds');
check(count($GLOBALS['sent_mails']) === 1, 'Cancellation email sent when send_email is true');
check($GLOBALS['sent_mails'][0]['to'] === 'piet@example.test', 'Cancellation email sent to correct recipient');
check(str_contains($GLOBALS['sent_mails'][0]['subject'], '—') && !str_contains($GLOBALS['sent_mails'][0]['subject'], '&mdash;'), 'Cancellation email subject contains UTF-8 em dash and no raw HTML entity');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'geannuleerd'), 'Cancellation email body states order is cancelled');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'de jubileumkleding'), 'Cancellation email body mentions de jubileumkleding');
check(str_contains($GLOBALS['sent_mails'][0]['body'], '<!doctype html>'), 'Cancellation email body has HTML document structure');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'Je hoeft hiervoor dus niets te betalen.'), 'Nothing paid: the mail says nothing has to be paid');
check($res_del_2['mail_sent'] === true, 'delete_order reports the mail as sent');

// 11c: The default mail only says "niets te betalen" when nothing was paid
$paid_order = (object) ['id' => 501, 'order_type' => 'book', 'first_name' => 'Anna', 'fee_item_id' => 777];
$GLOBALS['wpdb']->paid[777] = 35.0;
[$paid_subject, $paid_body] = AVBK_DB::order_cancellation_mail($paid_order);
check($paid_subject === 'Bestelling geannuleerd — Jubileumboek' && str_contains($paid_body, 'het jubileumboek'), 'Book order: subject and body name the book');
check(!str_contains($paid_body, 'niets te betalen'), 'Already paid: the mail does not say nothing has to be paid');
$GLOBALS['wpdb']->paid[777] = 0;
check(str_contains(AVBK_DB::order_cancellation_mail($paid_order)[1], 'niets te betalen'), 'Unpaid fee item: the mail says nothing has to be paid');

// 11d: An edited mail (Mail controleren) is sent as given, and a failed send is reported
$del_order_3 = AVBK_DB::create_order([
    'order_type'    => 'book',
    'first_name'    => 'Cas',
    'last_name'     => 'Jansen',
    'email'         => 'cas@example.test',
    'total_amount'  => 35.00,
    'quantity'      => 1,
    'items'         => [['design' => 'book', 'variant' => '', 'quantity' => 1, 'unit_price' => 35.00, 'total_price' => 35.00, 'title' => 'Boek']],
]);
$GLOBALS['sent_mails'] = [];
$res_del_3 = AVBK_DB::delete_order((int) $del_order_3['id'], true, ['Eigen onderwerp', '<!doctype html><html><body><p>Eigen tekst</p></body></html>']);
check(count($GLOBALS['sent_mails']) === 1 && $GLOBALS['sent_mails'][0]['subject'] === 'Eigen onderwerp' && str_contains($GLOBALS['sent_mails'][0]['body'], 'Eigen tekst'), 'The edited subject and body are sent');
$del_order_4 = AVBK_DB::create_order([
    'order_type' => 'book', 'first_name' => 'Cas', 'last_name' => 'Jansen', 'email' => 'cas@example.test',
    'total_amount' => 35.00, 'quantity' => 1,
    'items' => [['design' => 'book', 'variant' => '', 'quantity' => 1, 'unit_price' => 35.00, 'total_price' => 35.00, 'title' => 'Boek']],
]);
$mail_success_before = $GLOBALS['mail_success'] ?? null;
$GLOBALS['mail_success'] = false;
$res_del_4 = AVBK_DB::delete_order((int) $del_order_4['id'], true);
$GLOBALS['mail_success'] = $mail_success_before;
check(!empty($res_del_4['success']) && $res_del_4['mail_sent'] === false, 'A failed cancellation mail is reported, the order is still deleted');
check(AVBK_DB::delete_order((int) $del_order_4['id'], false)['success'] === false, 'Deleting a deleted order fails');

// -------------------------------------------------------------
// Test 12: E-mailadres bestelling verwerken: the mail is checked first
// -------------------------------------------------------------
$GLOBALS['is_admin'] = true;
$orders_url = 'https://example.test/wp-admin/admin.php?page=avbk-orders&tab=book';
$bounced = AVBK_DB::create_order([
    'order_type' => 'book', 'first_name' => 'Dirk', 'last_name' => 'Jansen', 'email' => 'brma@example.test',
    'total_amount' => 35.00, 'quantity' => 1,
    'items' => [['design' => 'book', 'variant' => '', 'quantity' => 1, 'unit_price' => 35.00, 'total_price' => 35.00, 'title' => 'Boek']],
]);
$bounced_id = (int) $bounced['id'];
/** Calls an admin-post handler; returns the redirect URL. */
$post_handler = static function (string $method, array $post) use ($admin): string {
    $_POST = $post + ['_wpnonce' => 'test-nonce'];
    try {
        $admin->$method();
    } catch (RuntimeException $e) {
        return str_starts_with($e->getMessage(), 'Redirect: ') ? substr($e->getMessage(), 10) : $e->getMessage();
    }
    return '';
};
$draft_key = static function (string $url): string {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    return (string) ($q['draft'] ?? '');
};

$GLOBALS['sent_mails'] = [];
$url = $post_handler('handle_process_order_email', [
    'order_id' => (string) $bounced_id, 'email' => 'bram@example.test', 'member_id' => '1',
    'confirm_order' => '1', 'resend_email' => '1', 'redirect_url' => $orders_url,
]);
$key = $draft_key($url);
$draft = AVBK_Mail_Compose::load_draft($key);
check(str_contains($url, 'page=avbk-compose-mail') && $draft !== null, 'Versturen opens Mail controleren instead of sending');
check($GLOBALS['sent_mails'] === [], 'Nothing is sent before Verstuur');
check(AVBK_DB::get_order($bounced_id)->email === 'bram@example.test' && (int) AVBK_DB::get_order($bounced_id)->member_id === 1, 'The address and member link are saved right away');
check($draft['kind'] === 'order_confirm' && $draft['to'] === 'bram@example.test' && (int) $draft['order_id'] === $bounced_id && $draft['return_url'] === $orders_url, 'The draft: kind, recipient, order and way back');
check(str_contains($draft['subject'], 'Doorgraven') || str_contains($draft['subject'], 'bestelling'), 'The draft has the order mail subject');
check(str_contains($draft['body'], 'Beste Dirk'), 'The draft has the order mail body');

$url = $post_handler('handle_send_composed_mail', ['draft' => $key, 'mail_subject' => 'Gecontroleerd onderwerp', 'mail_body' => '<p>Gecontroleerde tekst</p>']);
check(count($GLOBALS['sent_mails']) === 1 && $GLOBALS['sent_mails'][0]['to'] === 'bram@example.test'
    && $GLOBALS['sent_mails'][0]['subject'] === 'Gecontroleerd onderwerp' && str_contains($GLOBALS['sent_mails'][0]['body'], 'Gecontroleerde tekst'), 'Verstuur sends the checked mail to the checked address');
check(str_starts_with($url, $orders_url) && str_contains($url, 'order_email_processed=' . $bounced_id) && str_contains($url, 'mail_sent=1'), 'Back to Bestellingen with the result');
check(AVBK_Mail_Compose::load_draft($key) === null, 'A sent draft is gone');

// The order's address changed after the check: nothing is sent.
$url = $post_handler('handle_process_order_email', ['order_id' => (string) $bounced_id, 'email' => 'bram@example.test', 'resend_email' => '1', 'redirect_url' => $orders_url]);
$key = $draft_key($url);
AVBK_DB::update_order_email($bounced_id, 'ander@example.test');
$GLOBALS['sent_mails'] = [];
$url = $post_handler('handle_send_composed_mail', ['draft' => $key, 'mail_subject' => 'X', 'mail_body' => '<p>Tekst</p>']);
check(str_contains($url, 'send_failed=order_changed') && $GLOBALS['sent_mails'] === [], 'Address changed since the check: refused, nothing sent');

// The order is gone, or the mail fails.
$key = AVBK_Mail_Compose::save_draft(['kind' => 'order_confirm', 'to' => 'x@example.test', 'subject' => 'S', 'html' => '<p>T</p>', 'return_url' => $orders_url, 'order_id' => 99999]);
check(str_contains($post_handler('handle_send_composed_mail', ['draft' => $key, 'mail_subject' => 'S', 'mail_body' => '<p>T</p>']), 'send_failed=no_order'), 'Order gone: refused');
$url = $post_handler('handle_process_order_email', ['order_id' => (string) $bounced_id, 'email' => 'bram@example.test', 'resend_email' => '1', 'redirect_url' => $orders_url]);
$key = $draft_key($url);
$GLOBALS['mail_success'] = false;
$url = $post_handler('handle_send_composed_mail', ['draft' => $key, 'mail_subject' => 'S', 'mail_body' => '<p>T</p>']);
$GLOBALS['mail_success'] = $mail_success_before;
check(str_contains($url, 'mail_sent=0') && str_contains($url, 'process_error='), 'A failed send is reported on Bestellingen');

// Without "versturen": saved, no mail, no Mail controleren.
$GLOBALS['sent_mails'] = [];
$url = $post_handler('handle_process_order_email', ['order_id' => (string) $bounced_id, 'email' => 'bram@example.test', 'redirect_url' => $orders_url]);
check(str_contains($url, 'order_email_processed=' . $bounced_id) && str_contains($url, 'mail_sent=0') && !str_contains($url, 'avbk-compose-mail') && $GLOBALS['sent_mails'] === [], 'Without versturen: only saved');

// An order type without a mail of its own.
$GLOBALS['wpdb']->orders[$bounced_id]->order_type = 'other';
$url = $post_handler('handle_process_order_email', ['order_id' => (string) $bounced_id, 'email' => 'bram@example.test', 'resend_email' => '1', 'redirect_url' => $orders_url]);
check(str_contains($url, 'process_error=') && !str_contains($url, 'avbk-compose-mail'), 'No mail for this order type: reported, no draft');
check(AVBK_DB::order_mail(AVBK_DB::get_order($bounced_id)) === null && AVBK_DB::resend_order_email($bounced_id)['success'] === false, 'AVBK_DB has no mail for an unknown order type');
check(AVBK_DB::resend_order_email(99999)['success'] === false, 'Resending for a missing order fails');

// An order mail to an invalid address is refused, for both order types.
$invalid = (object) ['id' => 999999, 'email' => 'geen-adres', 'order_type' => 'book', 'status' => 'confirmed', 'first_name' => 'X', 'quantity' => 1, 'total_amount' => 35.0, 'confirm_token' => 't'];
check(AVBK_DB::send_order_mail($invalid, AVBK_Book_Order::order_mail($invalid))['error'] === 'Ongeldig e-mailadres.', 'Order mail: invalid address refused');
$invalid->items = [];
check(str_contains(AVBK_Tshirt_Order::order_mail($invalid)[1], '1&times;</strong> T-shirt'), 'T-shirt mail without item lines lists the order as one line');

echo "\nAll generalized order and T-shirt tests passed cleanly!\n";

// Last: sending the checked mail really ends the request (exit), as in WordPress.
$GLOBALS['wpdb']->orders[$bounced_id]->order_type = 'book';
$GLOBALS['wpdb']->orders[$bounced_id]->email = 'bram@example.test';
$exit_key = AVBK_Mail_Compose::save_draft(['kind' => 'order_confirm', 'to' => 'bram@example.test', 'subject' => 'S', 'html' => '<p>T</p>', 'return_url' => $orders_url, 'order_id' => $bounced_id]);
$GLOBALS['really_exit'] = true;
$_POST = ['_wpnonce' => 'test-nonce', 'draft' => $exit_key, 'mail_subject' => 'S', 'mail_body' => '<p>T</p>'];
register_shutdown_function(static function () use ($orders_url, $bounced_id): void {
    $ok = str_starts_with($GLOBALS['redirected_to'] ?? '', $orders_url) && str_contains($GLOBALS['redirected_to'], 'order_email_processed=' . $bounced_id);
    echo ($ok ? 'PASS' : 'FAIL') . " Sending the checked mail ends the request with the redirect\n";
});
$admin->handle_send_composed_mail();
echo "FAIL Still running after the redirect\n";

