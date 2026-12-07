<?php
/**
 * Real AVBK_DB expense/dispute/return queries and migration 1.59, plus
 * bidirectional links in Tweede controle & Alle transacties and saving
 * attendance_column in AVBK_Admin. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

final class Redirected extends Exception {}
$GLOBALS['options'] = ['avbk_db_version' => '1.58'];
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option($name, $value) { $GLOBALS['options'][$name] = $value; return true; }
function current_time($format) { return '2026-11-20 10:00:00'; }
function get_current_user_id() { return 7; }
function current_user_can($cap) { return true; }
function check_admin_referer($action) { return true; }
function wp_die($message = '', $code = 0) { throw new RuntimeException((string) $message); }
function wp_safe_redirect($url) { $GLOBALS['redirect'] = $url; throw new Redirected(); }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args); }
function wp_unslash($v) { return $v; }
function sanitize_text_field($v) { return trim((string) $v); }
function wp_date($format, $ts) { return gmdate($format, $ts); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_url($v) { return (string) $v; }
function wp_nonce_field($a) {}
function submit_button($text, ...$a) { echo '<button>' . $text . '</button>'; }
function get_userdata($id) { return (object) ['display_name' => 'Penningmeester']; }
function avpvh_format_name($m, $style = '') { return $m->last_name . ', ' . $m->first_name; }

final class AVPVH_Roles { public static function current_user_has_role($role): bool { return true; } }
final class AVPVH_DB {
    public static function get_activity(int $id): ?object { return (object) ['id' => $id, 'name' => 'Congres', 'type_name' => 'Congres', 'year' => 2026]; }
    public static function get_member(int $id): ?object { return (object) ['id' => $id, 'first_name' => 'Anna', 'last_name' => 'Jansen']; }
}
final class AVBK_Audit {
    public static array $entries = [];
    public static function log(string $action, string $object_type = '', int $object_id = 0, array $details = [], ?int $member_id = null): int {
        self::$entries[] = [$action, $object_type, $object_id, $details];
        return count(self::$entries);
    }
}
final class AVBK_Matcher {
    public static function strip_name_field(string $d): string { return $d; }
    public static function format_description_html(string $d): string { return htmlspecialchars($d, ENT_QUOTES, 'UTF-8'); }
}

final class Test_Expense_Return_Wpdb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public bool $has_dispute_col = false;
    public array $transactions = [];
    public array $expenses = [];
    public array $disputes = [];

    public function prepare(string $sql, ...$args): array {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        return [$sql, $args];
    }

    public function query($sql): int|bool {
        $text = is_array($sql) ? $sql[0] : (string) $sql;
        if (str_contains($text, 'ADD COLUMN dispute_id')) {
            $this->has_dispute_col = true;
        }
        return 1;
    }

    public function insert(string $table, array $data): int {
        $id = ++$this->insert_id;
        if (str_ends_with($table, 'avb_expenses')) {
            $this->expenses[$id] = (object) ($data + ['id' => $id, 'document_path' => '', 'dispute_id' => null, 'related_transaction_id' => null, 'reimbursement_id' => null, 'supplier' => '', 'category' => '', 'note' => '']);
        }
        return 1;
    }

    public function update(string $table, array $data, array $where): int {
        $store = str_ends_with($table, 'avb_expenses') ? 'expenses' : 'transactions';
        $id = (int) ($where['id'] ?? 0);
        if (!isset($this->{$store}[$id])) {
            return 0;
        }
        foreach ($data as $k => $v) {
            $this->{$store}[$id]->$k = $v;
        }
        return 1;
    }

    public function delete(string $table, array $where): int {
        $id = (int) ($where['id'] ?? 0);
        if (str_ends_with($table, 'avb_expenses') && isset($this->expenses[$id])) {
            unset($this->expenses[$id]);
            return 1;
        }
        return 0;
    }

    public function get_row($query): ?object {
        if (!is_array($query)) {
            if (str_contains((string) $query, "LIKE 'dispute_id'")) {
                return $this->has_dispute_col ? (object) ['Field' => 'dispute_id'] : null;
            }
            return null;
        }
        [$sql, $args] = $query;
        if (str_contains($sql, 'FROM wp_avb_transactions WHERE id = %d')) {
            return $this->transactions[(int) $args[0]] ?? null;
        }
        if (str_contains($sql, 'FROM wp_avb_expenses WHERE id = %d')) {
            return $this->expenses[(int) $args[0]] ?? null;
        }
        if (str_contains($sql, 'FROM wp_avb_expenses WHERE transaction_id = %d')) {
            foreach ($this->expenses as $e) {
                if ((int) $e->transaction_id === (int) $args[0]) {
                    return $e;
                }
            }
            return null;
        }
        if (str_contains($sql, 'FROM wp_avb_expenses WHERE related_transaction_id = %d')) {
            foreach ($this->expenses as $e) {
                if ((int) ($e->related_transaction_id ?? 0) === (int) $args[0]) {
                    return $e;
                }
            }
            return null;
        }
        return null;
    }

    public function get_results($query): array {
        if (!is_array($query)) {
            return str_contains((string) $query, 'FROM wp_avb_disputes') ? array_values($this->disputes) : [];
        }
        [$sql, $args] = $query;
        if (str_contains($sql, 'WHERE e.dispute_id = %d')) {
            $out = [];
            foreach ($this->expenses as $e) {
                if ((int) ($e->dispute_id ?? 0) === (int) $args[0] && isset($this->transactions[(int) $e->transaction_id])) {
                    $t = $this->transactions[(int) $e->transaction_id];
                    $out[] = (object) ['id' => $e->id, 'transaction_id' => $e->transaction_id, 'related_transaction_id' => $e->related_transaction_id, 'kind' => $e->kind, 'transaction_date' => $t->transaction_date, 'amount' => $t->amount, 'counterparty_name' => $t->counterparty_name, 'second_approved_by' => $t->second_approved_by ?? null];
                }
            }
            return $out;
        }
        if (str_contains($sql, "WHERE t.direction = 'in'")) {
            return array_values(array_filter($this->transactions, static fn($t) => $t->direction === 'in'));
        }
        if (str_contains($sql, "WHERE t.direction = 'out'")) {
            return array_values(array_filter($this->transactions, static fn($t) => $t->direction === 'out'));
        }
        return [];
    }
}

$wpdb = new Test_Expense_Return_Wpdb();
require_once AVBK_PLUGIN_DIR . 'includes/class-db.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-expenses.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-sheet-import.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-admin.php';
require_once AVBK_PLUGIN_DIR . 'admin/second-approval.php';
require_once AVBK_PLUGIN_DIR . 'admin/transactions.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

// 1. DB upgrade 1.59 adds dispute_id to avb_expenses
AVBK_DB::maybe_upgrade();
check($GLOBALS['options']['avbk_db_version'] === '1.59' && $wpdb->has_dispute_col, 'DB upgrade 1.59 adds dispute_id column to avb_expenses');

// 2. Disputes, return candidates, insert/update/delete expense with duplicate restore
$wpdb->disputes[3] = (object) ['id' => 3, 'member_id' => 45, 'subject' => 'Dubbele betaling', 'created_at' => '2026-10-11 08:00:00'];
$wpdb->transactions[255] = (object) ['id' => 255, 'direction' => 'in', 'amount' => 32.0, 'transaction_date' => '2026-10-10', 'status' => 'duplicate', 'ignore_reason' => '', 'duplicate_of' => 268, 'counterparty_name' => 'A. Jansen', 'counterparty_iban' => 'NL00TEST0000000001', 'description' => 'T-shirts'];
$wpdb->transactions[287] = (object) ['id' => 287, 'direction' => 'out', 'amount' => 32.0, 'transaction_date' => '2026-11-12', 'status' => 'ignored', 'ignore_reason' => 'import_outgoing', 'duplicate_of' => null, 'counterparty_name' => 'B. Jansen', 'counterparty_iban' => 'NL00TEST0000000099', 'description' => 'Terugbetaling', 'confirmed_by' => 9, 'second_approved_by' => null, 'source_row' => 2, 'import_batch_id' => 1];

check(count(AVBK_DB::get_all_disputes()) === 1, 'get_all_disputes returns stored conversations');
check(AVBK_DB::get_expenses_for_dispute(0) === [], 'get_expenses_for_dispute(0) returns empty');
check(count(AVBK_DB::get_returned_payment_candidates($wpdb->transactions[287])) === 1, 'get_returned_payment_candidates queries incoming candidates');
check(count(AVBK_DB::get_outgoing_return_candidates($wpdb->transactions[255])) === 1, 'get_outgoing_return_candidates queries outgoing candidates');

$expense_id = AVBK_DB::insert_expense([
    'transaction_id'         => 287,
    'kind'                   => 'returned_payment',
    'related_transaction_id' => 255,
    'dispute_id'             => 3,
    'note'                   => 'Dubbele betaling',
]);
check($expense_id === 1 && $wpdb->expenses[1]->related_previous === 'duplicate::268', 'insert_expense records duplicate_of in related_previous');
check($wpdb->transactions[255]->status === 'ignored' && $wpdb->transactions[255]->ignore_reason === 'returned' && $wpdb->transactions[255]->duplicate_of === null, 'insert_expense clears duplicate_of and marks incoming as returned');
check(count(AVBK_DB::get_expenses_for_dispute(3)) === 1, 'get_expenses_for_dispute returns the linked expense');
check(AVBK_DB::update_expense(1, ['dispute_id' => 3]), 'update_expense allows updating dispute_id');

// 3. Rendered links in Tweede controle & Alle transacties
ob_start();
avbk_render_second_approval_card($wpdb->transactions[287], 7, false);
$approval_html = (string) ob_get_clean();
check(str_contains($approval_html, 'page=avbk-transactions&show_all_years=1#tx-287">12-11-2026 (#287)</a>') && str_contains($approval_html, 'page=avbk-disputes&dispute_id=3#avbk-dispute-3">bericht #3</a>'), 'Tweede controle links to Alle transacties and the linked conversation');

ob_start();
avbk_render_transaction_refunds($wpdb->transactions[287]);
$tx_out_html = (string) ob_get_clean();
check(str_contains($tx_out_html, 'page=avbk-disputes&dispute_id=3#avbk-dispute-3">bericht #3</a>'), 'Alle transacties outgoing row links to the linked conversation');

ob_start();
avbk_render_transaction_returned_by($wpdb->transactions[255]);
$tx_in_html = (string) ob_get_clean();
check(str_contains($tx_in_html, 'teruggestort via <a href="#tx-287">#287</a>') && str_contains($tx_in_html, 'page=avbk-disputes&dispute_id=3#avbk-dispute-3">bericht #3</a>'), 'Alle transacties returned incoming row links to outgoing transfer and conversation');

// 4. Deleting the expense restores the previous duplicate mark
check(AVBK_DB::delete_expense(1) === '', 'delete_expense removes the explanation');
check($wpdb->transactions[255]->status === 'duplicate' && $wpdb->transactions[255]->ignore_reason === '' && $wpdb->transactions[255]->duplicate_of === 268, 'delete_expense restores duplicate status and duplicate_of');

// 5. AVBK_Admin::handle_save_sheet_import_config saves attendance_column
$_POST = [
    'activity_id'       => '8',
    'timestamp_format'  => 'mdy',
    'header_row'        => '1',
    'price_per_person'  => '75,00',
    'timestamp_column'  => 'A',
    'attendance_column' => 'D',
    'match_activity_id' => '0',
    'slot_name'         => ['B'],
];
try {
    (new AVBK_Admin())->handle_save_sheet_import_config();
} catch (Redirected $r) {
    // expected redirect
}
check((AVBK_Sheet_Import::get_config(8)['attendance_column'] ?? '') === 'D', 'handle_save_sheet_import_config persists attendance_column');

exit($failures ? 1 : 0);
