<?php
/** Wage-tax statements are linked to their bank payment by payment reference. */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

$GLOBALS['payroll_enabled'] = true;
$GLOBALS['can_import'] = true;
function esc_html($text): string { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text): string { return esc_html($text); }
function wp_date(string $format, int $time): string { return gmdate($format, $time); }

class AVBK_Companies {
    public static function company(int $id, string $capability = 'view'): object {
        if ($capability === 'import' && !$GLOBALS['can_import']) throw new AVBK_Company_Exception('Geen toegang.');
        return (object) ['id' => $id];
    }
    public static function can(int $id, string $capability): bool { return $GLOBALS['can_import']; }
}
class AVBK_Company_Features {
    public static function enabled(int $id, string $feature): bool { return $GLOBALS['payroll_enabled']; }
}
class AVBK_Company_Documents {
    public static function document(int $company_id, int $id): ?object {
        foreach ($GLOBALS['wpdb']->documents as $doc) if ($doc->id === $id && $doc->company_id === $company_id) return $doc;
        return null;
    }
}

class Tax_Link_DB {
    public string $prefix = 'wp_';
    public array $documents = [];
    public array $transactions = [];
    public bool $fail_update = false;
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_results(array $query): array {
        [$sql, $args] = $query;
        if (str_contains($sql, 'avb_company_transactions')) {
            return array_values(array_filter($this->transactions, fn($t) => $t->company_id === $args[0] && $t->direction === 'out'));
        }
        return array_values(array_filter($this->documents, fn($d) => $d->company_id === $args[0] && $d->document_kind === 'payroll_tax' && $d->transaction_id === null && $d->payment_reference !== ''));
    }
    public function get_col(array $query): array {
        [, $args] = $query;
        return array_values(array_map(fn($d) => $d->transaction_id, array_filter($this->documents, fn($d) => $d->company_id === $args[0] && $d->document_kind === 'payroll_tax' && $d->transaction_id !== null)));
    }
    public function update(string $table, array $row, array $where) {
        if ($this->fail_update) return false;
        foreach ($this->documents as $doc) {
            if ($doc->id === $where['id'] && $doc->company_id === $where['company_id']) {
                foreach ($row as $key => $value) $doc->$key = $value;
                return 1;
            }
        }
        return false;
    }
}

require AVBK_PLUGIN_DIR . 'includes/class-exceptions.php';
require AVBK_PLUGIN_DIR . 'includes/class-company-payroll.php';
require AVBK_PLUGIN_DIR . 'admin/company-payroll.php';

function tax_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: $message\n";
}
function tax_reject(callable $callback, string $message): void {
    try { $callback(); } catch (AVBK_Company_Exception $e) { echo "PASS: $message\n"; return; }
    throw new RuntimeException('FAIL: ' . $message);
}
function statement(int $id, string $reference = '', int $company = 2, string $kind = 'payroll_tax'): object {
    return (object) ['id' => $id, 'company_id' => $company, 'document_kind' => $kind, 'payment_reference' => $reference, 'transaction_id' => null, 'paid_at' => null, 'due_date' => null, 'amount_total' => null];
}
function payment(int $id, string $date, string $description, int $company = 2, string $direction = 'out'): object {
    return (object) ['id' => $id, 'company_id' => $company, 'direction' => $direction, 'transaction_date' => $date, 'description' => $description];
}
function fresh_db(): Tax_Link_DB {
    $GLOBALS['wpdb'] = new Tax_Link_DB();
    return $GLOBALS['wpdb'];
}

// A payment carrying the reference, with or without bank spacing, links to its statement.
$db = fresh_db();
$db->documents = [statement(1, '6809484356601060'), statement(2, '2809484356601070'), statement(3, '7809484356601110')];
$db->transactions = [
    payment(40, '2026-07-25', 'Name: BELASTINGDIENST Description: 6809484356601060 IBAN: NL04RABO0200112244'),
    payment(31, '2026-09-01', 'Belastingdienst 2809 4843 5660 1070'),
    payment(50, '2026-09-02', 'Andere betaling van 43,00'),
    payment(51, '2026-09-03', '7809484356601110', 1),
    payment(52, '2026-09-04', '7809484356601110', 2, 'in'),
];
tax_check(AVBK_Company_Payroll::link_tax_payments(2) === 2, 'two statements are linked to the payments carrying their reference');
tax_check($db->documents[0]->transaction_id === 40 && $db->documents[0]->paid_at === '2026-07-25 00:00:00', 'the link records the bank payment and its date');
tax_check($db->documents[1]->transaction_id === 31, 'bank spacing inside the reference still matches');
tax_check($db->documents[2]->transaction_id === null, 'a payment of another company or an incoming one does not count');
tax_check(AVBK_Company_Payroll::link_tax_payments(2) === 0, 'linking again changes nothing');

// Statements without a reference are left alone.
$db = fresh_db();
$db->documents = [statement(1)];
$db->transactions = [payment(40, '2026-07-25', '6809484356601060')];
tax_check(AVBK_Company_Payroll::link_tax_payments(2) === 0 && $db->documents[0]->transaction_id === null, 'a statement without a reference is not linked');

// Ambiguous or partial matches stay unlinked.
$db = fresh_db();
$db->documents = [statement(1, '5809484356601090'), statement(2, '0809484356601100')];
$db->transactions = [
    payment(27, '2026-09-27', '5809484356601090'),
    payment(28, '2026-09-28', 'nogmaals 5809484356601090'),
    payment(29, '2026-11-30', 'kenmerk 108094843566011005'),
];
tax_check(AVBK_Company_Payroll::link_tax_payments(2) === 0, 'two payments with the same reference, or the reference inside a longer number, link nothing');

// A payment already linked to one statement is not used for another.
$db = fresh_db();
$linked = statement(1, '4809484356601010');
$linked->transaction_id = 89;
$db->documents = [$linked, statement(2, '4809484356601010')];
$db->transactions = [payment(89, '2026-01-30', '4809484356601010')];
tax_check(AVBK_Company_Payroll::link_tax_payments(2) === 0 && $db->documents[1]->transaction_id === null, 'a payment links to one statement only');

// Without payroll, nothing is linked.
$db = fresh_db();
$db->documents = [statement(1, '6809484356601060')];
$db->transactions = [payment(40, '2026-07-25', '6809484356601060')];
$GLOBALS['payroll_enabled'] = false;
tax_check(AVBK_Company_Payroll::link_tax_payments(2) === 0, 'a company without payroll links nothing');
$GLOBALS['payroll_enabled'] = true;

// Recording a reference stores the statement's details and links it at once.
$db = fresh_db();
$db->documents = [statement(1), statement(2, '', 2, 'payslip')];
$db->transactions = [payment(94, '2026-06-25', '1809484356601050'), payment(95, '2026-07-01', '1809484356601051')];
AVBK_Company_Payroll::set_tax_details(2, 1, '1809 4843 5660 1050', '2026-06-30', 12400);
$statement = $db->documents[0];
tax_check($statement->payment_reference === '1809484356601050' && $statement->due_date === '2026-06-30' && $statement->amount_total === '124.00', 'the reference is stored without spaces, with deadline and amount');
tax_check($statement->transaction_id === 94, 'recording the reference links the payment at once');
AVBK_Company_Payroll::set_tax_details(2, 1, '1809484356601051');
tax_check($statement->transaction_id === 95 && $statement->due_date === '2026-06-30', 'a corrected reference drops the old link, links the right payment and keeps the deadline');
tax_reject(fn() => AVBK_Company_Payroll::set_tax_details(2, 1, '180948435660105'), 'a reference needs all 16 digits');
tax_reject(fn() => AVBK_Company_Payroll::set_tax_details(2, 2, '1809484356601050'), 'a payslip has no payment reference');
tax_reject(fn() => AVBK_Company_Payroll::set_tax_details(2, 9, '1809484356601050'), 'an unknown document is refused');
$db->fail_update = true;
tax_reject(fn() => AVBK_Company_Payroll::set_tax_details(2, 1, '1809484356601052'), 'a failed save of the reference is reported');
$db->documents[0]->transaction_id = null;
tax_reject(fn() => AVBK_Company_Payroll::link_tax_payments(2), 'a failed save of the link is reported');
$db->fail_update = false;
$GLOBALS['can_import'] = false;
tax_reject(fn() => AVBK_Company_Payroll::set_tax_details(2, 1, '1809484356601050'), 'a user who cannot import cannot record a reference');
$GLOBALS['can_import'] = true;

// The payroll page shows the reference and the payment, or asks for the reference.
$form = function (string $operation, bool $upload = false, string $class = '') { echo '<form class="' . esc_attr($class) . '"><input type="hidden" name="operation" value="' . esc_attr($operation) . '">'; };
$paid = statement(1, '2809484356601070');
$paid->due_date = '2026-08-31'; $paid->amount_total = '43.00'; $paid->transaction_id = 31; $paid->paid_at = '2026-09-01 00:00:00';
ob_start(); avbk_render_company_tax_payment($paid, 2, $form); $html = ob_get_clean();
tax_check(str_contains($html, 'Kenmerk 2809484356601070 · € 43,00 · uiterlijk 31-08-2026') && str_contains($html, 'Betaald op 01-09-2026, na de uiterste datum'), 'a late payment shows its date and that it came after the deadline');
$open = statement(2, '7809484356601110');
ob_start(); avbk_render_company_tax_payment($open, 2, $form); $html = ob_get_clean();
tax_check(str_contains($html, 'Nog geen bankbetaling met dit kenmerk'), 'an unpaid statement says no payment with its reference was found');
ob_start(); avbk_render_company_tax_payment(statement(3), 2, $form); $html = ob_get_clean();
tax_check(str_contains($html, 'value="payroll_tax_reference"') && str_contains($html, 'name="payment_reference"'), 'a statement without reference offers a field to enter it');
$GLOBALS['can_import'] = false;
ob_start(); avbk_render_company_tax_payment(statement(3), 2, $form); $html = ob_get_clean();
tax_check(!str_contains($html, '<form') && str_contains($html, 'nog niet vastgelegd'), 'a read-only user sees that the reference is missing, without a form');
