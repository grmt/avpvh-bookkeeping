<?php
/**
 * Te controleren: symmetric "Markeer als teruggestort" action linking an
 * incoming unallocated payment to an already-imported outgoing transfer.
 * Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

final class Redirected extends Exception {}
function add_action(...$args): void {}
function check_admin_referer($action) { return true; }
function current_user_can($cap) { return $GLOBALS['can_manage'] ?? true; }
function wp_die($message, $code = 0) { throw new RuntimeException((string) $message); }
function wp_safe_redirect($url) {
    $GLOBALS['redirect'] = $url;
    if ($GLOBALS['throw_on_redirect'] ?? true) {
        throw new Redirected();
    }
}
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function wp_unslash($v) { return $v; }
function sanitize_textarea_field($v) { return trim((string) $v); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_url($v) { return (string) $v; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . $action . '">'; }
function submit_button($text, ...$args) { echo '<button type="submit">' . $text . '</button>'; }
function avbk_log_failure(string $where, string $reason, array $ids = []): void { $GLOBALS['logged'][] = "$where: $reason"; }

final class AVPVH_Roles { public static function current_user_has_role($role) { return $GLOBALS['can_manage'] ?? true; } }
final class AVBK_Matcher {
    public static function strip_name_field(string $d): string { return $d; }
}
final class AVBK_DB {
    public static array $transactions = [];
    public static array $outgoing_candidates = [];
    public static array $inserted_expenses = [];
    public static function get_transaction(int $id): ?object { return self::$transactions[$id] ?? null; }
    public static function get_expense_for_transaction(int $id): ?object { return null; }
    public static function get_document_request_for_transaction(int $id): ?object { return null; }
    public static function is_returned_payment(int $id): bool { return false; }
    public static function get_dispute(int $id): ?object { return null; }
    public static function insert_expense(array $data): int { self::$inserted_expenses[] = $data; return count(self::$inserted_expenses); }
    public static function get_outgoing_return_candidates(object $incoming): array { return self::$outgoing_candidates; }
}

require AVBK_PLUGIN_DIR . 'includes/class-expenses.php';
require AVBK_PLUGIN_DIR . 'admin/review-queue.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

$incoming = (object) ['id' => 255, 'direction' => 'in', 'amount' => 32.0, 'transaction_date' => '2026-10-10', 'status' => 'suggested', 'duplicate_of' => null, 'counterparty_iban' => 'NL00TEST0000000001'];
$outgoing_other = (object) ['id' => 287, 'direction' => 'out', 'amount' => 32.0, 'transaction_date' => '2026-11-12', 'status' => 'ignored', 'duplicate_of' => null, 'counterparty_iban' => 'NL00TEST0000000099', 'counterparty_name' => 'A. Jansen', 'description' => 'Terugbetaling dubbel betaalde t-shirts'];
$outgoing_same = (object) ['id' => 286, 'direction' => 'out', 'amount' => 32.0, 'transaction_date' => '2026-11-10', 'status' => 'ignored', 'duplicate_of' => null, 'counterparty_iban' => 'NL00TEST0000000001', 'counterparty_name' => 'B. Jansen', 'description' => 'Terugstorting'];
$outgoing_wrong = (object) ['id' => 288, 'direction' => 'out', 'amount' => 75.0, 'transaction_date' => '2026-11-15', 'status' => 'ignored', 'duplicate_of' => null, 'counterparty_iban' => 'NL00TEST0000000001', 'counterparty_name' => 'B. Jansen', 'description' => 'Anders'];
AVBK_DB::$transactions = [255 => $incoming, 286 => $outgoing_same, 287 => $outgoing_other, 288 => $outgoing_wrong];

// 1. Form hidden when there are no matching outgoing candidates
AVBK_DB::$outgoing_candidates = [];
ob_start();
avbk_render_review_returned_form($incoming);
check(ob_get_clean() === '', 'Form is omitted when no matching outgoing transfer exists');

// 2. Form shows same-IBAN candidate first, other-IBAN candidate marked
AVBK_DB::$outgoing_candidates = [$outgoing_other, $outgoing_same];
ob_start();
avbk_render_review_returned_form($incoming);
$form = (string) ob_get_clean();
check(str_contains($form, 'action" value="avbk_mark_transaction_returned"') && str_contains($form, 'Markeer als teruggestort'), 'Form posts to avbk_mark_transaction_returned');
check(strpos($form, 'value="286"') < strpos($form, 'value="287"'), 'Same-account outgoing transfer is ranked before other-account transfer');
check(str_contains($form, '#287 — 12-11-2026 — € 32,00 — A. Jansen — Terugbetaling dubbel betaalde t-shirts · andere rekening'), 'Other-account candidate shows counterparty name and andere rekening');

// 3. Handler links valid pair and rejects mismatched amount
function submit_mark(array $post): string {
    $_POST = $post;
    try {
        (new AVBK_Expenses())->handle_mark_returned();
    } catch (Redirected $r) {
        return $GLOBALS['redirect'];
    }
    return '';
}
$ok_url = submit_mark(['transaction_id' => 255, 'outgoing_transaction_id' => 287, 'note' => 'Dubbele t-shirts']);
check(str_contains($ok_url, 'page=avbk-review') && str_contains($ok_url, 'returned_marked=1'), 'Valid link redirects to Te controleren with success');
check(count(AVBK_DB::$inserted_expenses) === 1 && AVBK_DB::$inserted_expenses[0]['transaction_id'] === 287 && AVBK_DB::$inserted_expenses[0]['related_transaction_id'] === 255 && AVBK_DB::$inserted_expenses[0]['kind'] === 'returned_payment' && AVBK_DB::$inserted_expenses[0]['note'] === 'Dubbele t-shirts', 'Saves returned_payment expense tying outgoing to incoming');

$bad_url = submit_mark(['transaction_id' => 255, 'outgoing_transaction_id' => 288]);
check(str_contains($bad_url, 'returned_marked=0') && str_ends_with($bad_url, '#tx-255'), 'Mismatched amount is refused and redirects back to the row');
check(count(AVBK_DB::$inserted_expenses) === 1 && in_array('review mark returned: amount_mismatch', $GLOBALS['logged'] ?? [], true), 'Refusal logs reason and writes nothing');

// 3b. register() hooks the action and unauthorized requests are rejected
(new AVBK_Expenses())->register();
$GLOBALS['can_manage'] = false;
$denied = false;
try {
    (new AVBK_Expenses())->handle_mark_returned();
} catch (RuntimeException $e) {
    $denied = $e->getMessage() === 'Geen toegang.';
}
$GLOBALS['can_manage'] = true;
check($denied, 'Unauthorized user is rejected by handle_mark_returned()');

// 4. Notices
$_GET = ['returned_marked' => '1'];
ob_start();
avbk_render_review_queue_status_notices();
check(str_contains((string) ob_get_clean(), 'gemarkeerd als teruggestort'), 'Success notice renders');

$_GET = ['returned_marked' => '0'];
ob_start();
avbk_render_review_queue_status_notices();
check(str_contains((string) ob_get_clean(), 'kon niet als teruggestort worden gemarkeerd'), 'Error notice renders');

if ($failures) {
    exit(1);
}

// Exercise the post-redirect exit; in handle_mark_returned() as the final step.
$GLOBALS['throw_on_redirect'] = false;
$_POST = ['transaction_id' => 255, 'outgoing_transaction_id' => 287, 'note' => ''];
(new AVBK_Expenses())->handle_mark_returned();
