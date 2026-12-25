<?php
/**
 * Shared WordPress and avpvh-members stand-ins for the order form tests
 * (book and T-shirt): an in-memory database, mail capture, redirects as
 * exceptions, and check()/reset_test_env(). Fictional data only.
 */
define('ABSPATH', dirname(__DIR__) . '/');
// avpvh-members' single sign-on, so the password links go to its reset page.
final class AVPVH_Nav_Auth { public static function authelia_url(): string { return 'https://auth.example.test'; } }
define('AVBK_PLUGIN_DIR', dirname(__DIR__, 2) . '/');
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
    // Known accounts (received, not assigned yet): no housemates, no partners.
    public static function get_manageable_members(int $id): array { return []; }
    public static function get_relationships(int $id): array { return []; }
    public static function has_same_address(int $a, int $b): bool { return false; }
    public static function is_parent_of(int $a, int $b): bool { return false; }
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
    public static function get_activity_types(): array { return []; }
    public static function get_extended_household(int $id): array { return $GLOBALS['test_household'][$id] ?? []; }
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
    /** The member page's QR (AVBK_Balance_Shortcode): none in these tests. */
    public static function for_member_balance(int $member_id, float $total, array $items): string { return ''; }
    public static function for_combined_balance(int $member_id, float $total, array $entries): string { return ''; }
    public static function short_reference_code(int $member_id, array $ids): string { return "PVH-$member_id-F" . implode("-", $ids); }
    public static function for_fee_item(int $member_id, object $item): string {
        return empty($GLOBALS['qr_unavailable']) ? '<svg viewBox="0 0 100 100"><rect width="100" height="100"/></svg>' : '';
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
function wp_kses_post(string $val): string { return strip_tags($val, '<p><br><em><strong><blockquote><i><b><span><hr>'); }
function wpautop(string $val): string {
    $trimmed = trim($val);
    if (str_starts_with($trimmed, '<p>') || str_contains($trimmed, '<p>')) {
        return $val;
    }
    return '<p>' . preg_replace('/\n{2,}/', "</p>\n\n<p>", nl2br($val)) . '</p>';
}
function is_email(string $val): bool { return (bool) filter_var($val, FILTER_VALIDATE_EMAIL); }
function is_wp_error($val): bool { return $val instanceof WP_Error; }
function wp_generate_password(int $len = 12, bool $special = false, bool $extra = false): string {
    return substr(bin2hex(random_bytes(ceil($len / 2))), 0, $len);
}
function get_transient(string $key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, $val, int $ttl = 0): bool { $GLOBALS['transients'][$key] = $val; return true; }
function delete_transient(string $key): bool { unset($GLOBALS['transients'][$key]); return true; }
function wp_send_json_success($data = null): void {
    $GLOBALS['json_response'] = ['success' => true, 'data' => $data];
    throw new RuntimeException("JSON success: " . json_encode($data));
}
function wp_send_json_error($data = null): void {
    $GLOBALS['json_response'] = ['success' => false, 'data' => $data];
    throw new RuntimeException("JSON error: " . json_encode($data));
}
function check_admin_referer(string $action): void {
    if (empty($GLOBALS['valid_nonce'])) throw new RuntimeException("Invalid nonce for $action");
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000000'; }
}
function wp_nonce_field(string $action): void {
    echo '<input type="hidden" name="_wpnonce" value="test-nonce">';
}
function wp_safe_redirect(string $url): void {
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
function get_permalink(): string { return 'https://example.test/jubileumboek/'; }
function esc_html(string $val): string { return htmlspecialchars($val, ENT_QUOTES, 'UTF-8'); }
function esc_attr(string $val): string { return esc_html($val); }
function esc_textarea(string $val): string { return esc_html($val); }
function esc_url(string $val): string { return esc_attr($val); }
function esc_url_raw(string $val): string { return $val; }
function wp_list_pluck(array $rows, string $key): array {
    return array_map(fn($row) => is_object($row) ? ($row->$key ?? null) : ($row[$key] ?? null), $rows);
}
function wp_mail(string $to, string $subject, string $body, $headers = []): bool {
    $GLOBALS['sent_mails'][] = compact('to', 'subject', 'body');
    return !empty($GLOBALS['mail_success']);
}
function add_action(string $tag, $callback): void {}
function remove_action(string $tag, $callback): void {}
function add_filter(string $tag, $callback, int $priority = 10, int $accepted_args = 1): void {}
function remove_filter(string $tag, $callback, int $priority = 10): bool { return true; }
function add_shortcode(string $tag, $callback): void { $GLOBALS['shortcodes'][$tag] = $callback; }
function wp_enqueue_script($handle, $src, $deps = [], $ver = false, $footer = false): void { $GLOBALS['scripts'][$handle] = ['deps' => $deps, 'footer' => $footer]; }
function wp_enqueue_style(string $handle, string $src, array $deps = [], $ver = false): void {}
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

class Mock_WPDB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $orders = [];
    public array $order_items = [];
    public array $book_orders = [];
    public array $fee_items = [];
    public array $addresses = [];
    public array $allocations = [];

    public function prepare(string $query, ...$args): string {
        $replaced = $query;
        // Like wpdb::prepare(): the values may also come as one array.
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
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
            $this->book_orders[$id] = &$this->orders[$id];
        } elseif (str_contains($table, 'avb_order_items')) {
            $this->order_items[$id] = (object) $row;
        } elseif (str_contains($table, 'avb_book_orders')) {
            $this->book_orders[$id] = (object) $row;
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
        } elseif (str_contains($table, 'avb_book_orders')) {
            $id = (int) ($where['id'] ?? 0);
            if (isset($this->book_orders[$id])) {
                foreach ($data as $k => $v) $this->book_orders[$id]->$k = $v;
                return 1;
            }
        } elseif (str_contains($table, 'avm_addresses')) {
            $id = (int) ($where['id'] ?? 0);
            if (isset($this->addresses[$id])) {
                foreach ($data as $k => $v) $this->addresses[$id]->$k = $v;
                return 1;
            }
        }
        return 0;
    }

    public function delete(string $table, array $where): int {
        if (str_contains($table, 'avb_orders') && !str_contains($table, 'order_items')) {
            $id = (int) ($where['id'] ?? 0);
            unset($this->orders[$id], $this->book_orders[$id]);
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
        // Handle confirm_order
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
        if (preg_match('/UPDATE .*avb_book_orders SET status = \'confirmed\'.*WHERE id = (\d+)/', $query, $m)) {
            $id = (int) $m[1];
            if (isset($this->book_orders[$id])) {
                $this->book_orders[$id]->status = 'confirmed';
                if (empty($this->book_orders[$id]->confirmed_at)) {
                    $this->book_orders[$id]->confirmed_at = current_time('mysql');
                }
                return 1;
            }
        }
        // Handle closing addresses: SET valid_until = ... WHERE member_id = ...
        if (preg_match('/UPDATE .*avm_addresses\s+SET valid_until = \'([^\']+)\'\s+WHERE member_id = (\d+)/', $query, $m)) {
            $valid_until = $m[1];
            $mid = (int) $m[2];
            foreach ($this->addresses as $addr) {
                if ((int) $addr->member_id === $mid && (empty($addr->valid_until) || $addr->valid_until > $valid_until)) {
                    $addr->valid_until = $valid_until;
                }
            }
            return 1;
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
        if (str_contains($query, 'avb_book_orders')) {
            if (preg_match('/WHERE id = (\d+)/', $query, $m)) {
                return $this->book_orders[(int) $m[1]] ?? null;
            }
            if (preg_match('/WHERE confirm_token = \'([^\']+)\'/', $query, $m)) {
                foreach ($this->book_orders as $o) {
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
        if (str_contains($query, 'COUNT(*)') && str_contains($query, 'avb_book_orders')) {
            $count = 0;
            foreach ($this->book_orders as $o) {
                if ($o->status === 'confirmed' && $o->distribution_status === 'pending') {
                    $count++;
                }
            }
            return $count;
        }
        if (str_contains($query, 'SELECT SUM(i.quantity)') || str_contains($query, 'SELECT SUM(quantity)')) {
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
        if (str_contains($query, 'SELECT quantity FROM') && str_contains($query, 'avb_book_orders')) {
            if (preg_match('/fee_item_id = (\d+)/', $query, $m)) {
                $fid = (int) $m[1];
                foreach ($this->book_orders as $o) {
                    if ((int) ($o->fee_item_id ?? 0) === $fid) return $o->quantity;
                }
            }
        }
        return null;
    }

    public function get_results(string $query): array {
        // AVBK_DB::get_member_balance(): the member's fee items, nothing paid yet.
        if (str_contains($query, 'AS paid_date') && preg_match('/f\.member_id = (\d+)/', $query, $m)) {
            $res = [];
            foreach ($this->fee_items as $item) {
                if ((int) ($item->member_id ?? 0) === (int) $m[1]) {
                    $res[] = (object) ((array) $item + ['paid' => 0.0, 'paid_date' => null, 'status' => 'open', 'description' => '']);
                }
            }
            return $res;
        }
        if (str_contains($query, 'avb_order_items')) {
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
        if (str_contains($query, 'avb_orders') && !str_contains($query, 'order_items')) {
            $mid_match = null;
            if (preg_match('/member_id = (\d+)/', $query, $mm)) {
                $mid_match = (int) $mm[1];
            }
            $type_match = null;
            if (preg_match('/order_type = \'([^\']+)\'/', $query, $tm)) {
                $type_match = $tm[1];
            }
            $list = [];
            foreach ($this->orders as $o) {
                if ($mid_match !== null && (int) ($o->member_id ?? 0) !== $mid_match) continue;
                if ($type_match !== null && ($o->order_type ?? 'book') !== $type_match) continue;
                $row = clone $o;
                $row->fee_amount_due = $this->fee_items[$o->fee_item_id ?? 0]->amount_due ?? $o->total_amount;
                $row->fee_status = $this->fee_items[$o->fee_item_id ?? 0]->status ?? 'open';
                $row->fee_paid = 0.0;
                $list[] = $row;
            }
            return $list;
        }
        if (str_contains($query, 'avb_book_orders')) {
            $list = [];
            foreach ($this->book_orders as $o) {
                $row = clone $o;
                $row->fee_amount_due = $this->fee_items[$o->fee_item_id ?? 0]->amount_due ?? $o->total_amount;
                $row->fee_status = $this->fee_items[$o->fee_item_id ?? 0]->status ?? 'open';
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
require_once AVBK_PLUGIN_DIR . 'includes/class-book-order.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-tshirt-order.php';

function check(bool $condition, string $msg): void {
    if (!$condition) throw new RuntimeException("FAILED: $msg");
    echo "PASS $msg\n";
}

function reset_test_env(): void {
    $GLOBALS['wpdb'] = new Mock_WPDB();
    $GLOBALS['options'] = [
        'avbk_book_title' => 'Doorgraven! - 50 jaar AV Philips van Horne',
        'avbk_book_price' => 35.00,
        'avbk_book_price_note' => AVBK_Book_Order::DEFAULT_PRICE_NOTE,
        'avbk_book_distribution_notice' => AVBK_Book_Order::DEFAULT_DISTRIBUTION_NOTICE,
        'avbk_book_presentation_notice' => AVBK_Book_Order::DEFAULT_PRESENTATION_NOTICE,
        'avbk_book_flaptekst' => AVBK_Book_Order::DEFAULT_FLAPTEKST,
    ];
    $GLOBALS['members'] = [
        1 => (object) [
            'id' => 1,
            'first_name' => 'Anna',
            'suffix' => 'van',
            'last_name' => 'Dijk',
            'email' => 'anna@example.test',
            'phone' => '0612345678',
            'status' => 'active',
        ],
    ];
    $GLOBALS['wp_user_member'] = [
        42 => $GLOBALS['members'][1],
    ];
    $GLOBALS['current_user_id'] = 0;
    $GLOBALS['is_admin'] = false;
    $GLOBALS['current_roles'] = [];
    $GLOBALS['valid_nonce'] = true;
    $GLOBALS['mail_success'] = true;
    $GLOBALS['sent_mails'] = [];
    $GLOBALS['last_redirect'] = '';
    $GLOBALS['transients'] = [];
    $GLOBALS['json_response'] = null;
    $GLOBALS['login_stats'] = [];
}

