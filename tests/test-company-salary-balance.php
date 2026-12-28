<?php
/** Salary due is the year's net pay from the payslips minus the transfers to the salary account. */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');
define('WP_CLI', true);

$GLOBALS['can_import'] = true;
$GLOBALS['options'] = [];
function esc_html($text): string { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text): string { return esc_html($text); }
function esc_url($text): string { return esc_attr($text); }
function home_url($path = ''): string { return 'https://example.test' . $path; }
function get_option(string $name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option(string $name, $value, $autoload = null): bool { $GLOBALS['options'][$name] = $value; return true; }
function get_current_user_id(): int { return 1; }
function add_option($name, $value, $unused = '', $autoload = null): bool { if (get_option($name) !== false) return false; return update_option($name, $value); }
function add_action($hook, $callback): void {}
function remove_action($hook, $callback): void {}
function wp_tempnam($name) { return tempnam(sys_get_temp_dir(), 'avbk-salary-test-'); }
function wp_delete_file($path): void { unlink($path); }
function wp_mail($recipient, $subject, $html, $headers): bool { $GLOBALS['mails'][] = compact('recipient', 'html'); return true; }
function wp_date(string $format): string { return $format === 'Y' ? '2026' : '2026-12-27'; }
function admin_url($path): string { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url): string { return $url . '?' . http_build_query($args); }
function wp_nonce_url($url, $action): string { return $url . '&_wpnonce=synthetic'; }

class AVBK_Companies {
    public static function company(int $id, string $capability = 'view'): object {
        if ($capability === 'import' && !$GLOBALS['can_import']) throw new AVBK_Company_Exception('Geen toegang.');
        return (object) ['id' => $id, 'name' => 'Voorbeeld BV', 'iban' => 'NL91ABNA0417164300'];
    }
    public static function normalize_iban(string $iban): string { return strtoupper(preg_replace('/\s+/', '', $iban)); }
    public static function valid_iban(string $iban): bool { return (bool) preg_match('/^NL\d{2}[A-Z]{4}\d{10}$/', $iban); }
    public static function period(int $year, int $quarter): void {}
}
class AVBK_Company_Features {
    public static function enabled(int $id, string $feature): bool { return true; }
}
class AVBK_Company_Documents {
    public static function document(int $company_id, int $id): ?object {
        foreach ($GLOBALS['wpdb']->documents as $doc) if ($doc->id === $id && $doc->company_id === $company_id) return $doc;
        return null;
    }
}
class AVBK_QR {
    public static function epc_payload_to(string $iban, string $name, float $amount, string $reference, bool $structured): string { return "EPC\n$iban\n" . number_format($amount, 2, '.', '') . "\n$reference"; }
    public static function svg(string $payload): ?string { return empty($GLOBALS['qr_fails']) ? '<svg data-payload="' . esc_attr($payload) . '"></svg>' : null; }
    public static function png(?string $payload): ?string { return $payload === null ? null : 'PNG:' . $payload; }
}
class AVBK_Bank_Import_Layout {
    public static function parse_date(string $value, string $format) { return \DateTimeImmutable::createFromFormat('!' . $format, $value) ?: null; }
}

class Salary_Balance_DB {
    public string $prefix = 'wp_';
    public array $documents = [];
    public array $transactions = [];
    public bool $fail_update = false;
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_var(array $query): ?string {
        [, $args] = $query;
        $dates = array_map(fn($t) => $t->transaction_date, array_filter($this->transactions, fn($t) => $t->company_id === $args[0] && $t->transaction_date <= $args[1]));
        return $dates ? max($dates) : null;
    }
    public function get_results(array $query): array {
        [$sql, $args] = $query;
        if (str_contains($sql, 'avb_company_transactions')) {
            $rows = array_filter($this->transactions, fn($t) => $t->company_id === $args[0] && ($t->direction === 'out' || !str_contains($sql, "direction = 'out'")));
            if (str_contains($sql, 'AND amount')) $rows = array_filter($rows, fn($t) => number_format((float) $t->amount, 2, '.', '') === $args[1]);
            return array_values($rows);
        }
        $docs = array_filter($this->documents, fn($d) => $d->company_id === $args[0] && $d->document_period >= $args[1] && $d->document_period < $args[2]);
        usort($docs, fn($a, $b) => [$b->document_period, $a->document_kind, $b->id] <=> [$a->document_period, $b->document_kind, $a->id]);
        return array_values($docs);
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
require AVBK_PLUGIN_DIR . 'includes/class-company-salary-balance.php';
require AVBK_PLUGIN_DIR . 'includes/class-company-payroll-automation.php';
require AVBK_PLUGIN_DIR . 'admin/company-payments.php';

function salary_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: $message\n";
}
function salary_reject(callable $callback, string $message): void {
    try { $callback(); } catch (AVBK_Company_Exception $e) { echo "PASS: $message\n"; return; }
    throw new RuntimeException('FAIL: ' . $message);
}

const SALARY_IBAN = 'NL20INGB0001234567';
const TAX_IBAN = 'NL86INGB0002445588';

/** A company with a payslip per month of 2026 (May with holiday pay) and the salary account on file. */
function salary_db(array $transfers, ?string $no_net = null): Salary_Balance_DB {
    $db = $GLOBALS['wpdb'] = new Salary_Balance_DB();
    $GLOBALS['options'] = [];
    $id = 0;
    foreach (range(1, 12) as $m) {
        $period = sprintf('2026-%02d', $m);
        $net = $m === 5 ? '1622.31' : '856.35';
        $db->documents[] = (object) ['id' => ++$id, 'company_id' => 2, 'document_kind' => 'payslip', 'document_period' => $period . '-01', 'amount_total' => $period === $no_net ? null : $net];
    }
    $GLOBALS['options']['avbk_company_payroll_payments_2_2026'] = ['2026-10' => [
        ['kind' => 'payroll_tax', 'document_id' => 99, 'iban' => TAX_IBAN, 'name' => 'Belastingdienst', 'reference' => '1111222233334444', 'amount_cents' => 4300, 'due_date' => '2026-11-30', 'state' => 'pending'],
        ['kind' => 'payslip', 'document_id' => 10, 'iban' => SALARY_IBAN, 'name' => 'Anna Jansen', 'reference' => 'Salaris 2026-10', 'amount_cents' => 85635, 'state' => 'review'],
    ]];
    $tx = 0;
    foreach ($transfers as [$date, $amount, $iban]) {
        $db->transactions[] = (object) ['id' => ++$tx, 'company_id' => 2, 'direction' => 'out', 'transaction_date' => $date, 'amount' => $amount, 'counterparty_iban' => $iban, 'description' => $iban === TAX_IBAN ? 'Belastingdienst 1111222233334444' : 'sal'];
    }
    return $db;
}

// Paid ahead: fourteen transfers up to November, more than the net pay of the whole year.
$ahead = [['2026-01-30', '856.35', SALARY_IBAN], ['2026-03-13', '856.35', SALARY_IBAN], ['2026-04-30', '856.35', SALARY_IBAN], ['2026-04-30', '856.35', SALARY_IBAN], ['2026-04-30', '856.35', SALARY_IBAN],
    ['2026-05-29', '756.96', SALARY_IBAN], ['2026-05-30', '856.35', SALARY_IBAN], ['2026-06-30', '856.35', SALARY_IBAN], ['2026-07-30', '856.35', SALARY_IBAN], ['2026-08-30', '856.35', SALARY_IBAN],
    ['2026-09-27', '856.35', SALARY_IBAN], ['2026-09-30', '856.35', SALARY_IBAN], ['2026-10-30', '856.35', SALARY_IBAN], ['2026-11-30', '856.35', SALARY_IBAN],
    ['2026-11-30', '43.00', TAX_IBAN], ['2026-12-02', '12.10', 'NL02ABNA0123456789']];
salary_db($ahead);
$b = AVBK_Company_Salary_Balance::at(2, '2026-12-27');
salary_check($b['net_cents'] === 1104216 && $b['paid_cents'] === 1188951, 'the year adds up the net pay of twelve payslips and the transfers to the salary account only');
salary_check($b['due_cents'] === -84735 && AVBK_Company_Salary_Balance::payment($b) === null, 'paid ahead: nothing is due and there is no salary payment to make');
salary_check(count($b['months']) === 12 && $b['months']['2026-04']['paid_cents'] === 256905 && $b['months']['2026-12']['paid_cents'] === 0, 'each month shows its payslip and what was transferred in it');
salary_check($b['bank_until'] === '2026-12-02' && !$b['slip_missing'] && $b['missing'] === [], 'the balance knows how far the bank data goes');
$GLOBALS['wpdb']->transactions[] = (object) ['id' => 90, 'company_id' => 2, 'direction' => 'in', 'transaction_date' => '2026-12-10', 'amount' => '500.00', 'counterparty_iban' => 'NL02ABNA0123456789', 'description' => 'factuur'];
$GLOBALS['wpdb']->transactions[] = (object) ['id' => 91, 'company_id' => 2, 'direction' => 'in', 'transaction_date' => '2026-12-28', 'amount' => '500.00', 'counterparty_iban' => 'NL02ABNA0123456789', 'description' => 'factuur'];
$GLOBALS['wpdb']->transactions[] = (object) ['id' => 92, 'company_id' => 3, 'direction' => 'in', 'transaction_date' => '2026-12-20', 'amount' => '500.00', 'counterparty_iban' => 'NL02ABNA0123456789', 'description' => 'factuur'];
salary_check(AVBK_Company_Salary_Balance::at(2, '2026-12-27')['bank_until'] === '2026-12-10', 'an incoming payment counts for how far the bank data goes; one after the date or of another company does not');
array_splice($GLOBALS['wpdb']->transactions, -3);
$html = AVBK_Company_Salary_Balance::html($b, '<img src="cid:avbk-payroll-salary">');
salary_check(str_contains($html, 'Niets betalen') && str_contains($html, '€ 847,35') && !str_contains($html, 'cid:'), 'the mail says not to pay, how much was paid ahead, and carries no salary QR');
salary_check(str_contains($html, '€ 11.042,16') && str_contains($html, '€ 11.889,51') && str_contains($html, '€ 1.622,31'), 'the mail shows the year totals and May with its holiday pay');
salary_check(str_contains($html, 'Bankgegevens tot en met 2026-12-02') && str_contains($html, SALARY_IBAN), 'the mail says up to which date the bank data counts and which account is salary');

// Behind: no transfer since September. What is due gets a QR payment for the exact amount.
salary_db(array_slice($ahead, 0, 12));
$b = AVBK_Company_Salary_Balance::at(2, '2026-12-27');
$payment = AVBK_Company_Salary_Balance::payment($b);
salary_check($b['due_cents'] === 1104216 - 1017681 && $payment['amount_cents'] === 86535, 'behind: the difference is due');
salary_check($payment['iban'] === SALARY_IBAN && $payment['reference'] === 'Salaris 2026-12' && $payment['state'] === 'pending', 'the payment goes to the salary account with this month in the description');
salary_check(str_contains(AVBK_Company_Salary_Balance::html($b, '<img src="cid:avbk-payroll-salary">'), 'Nu te betalen: € 865,35'), 'the mail says how much to pay now, with its QR');

// Earlier in the year, a payslip not yet in, a net pay unknown, a transfer after the date.
salary_db([['2026-01-30', '856.35', SALARY_IBAN], ['2026-02-27', '856.35', SALARY_IBAN], ['2026-03-30', '856.35', SALARY_IBAN]], '2026-02');
$b = AVBK_Company_Salary_Balance::at(2, '2026-03-02');
salary_check(array_keys($b['months']) === ['2026-01', '2026-02', '2026-03'] && $b['months']['2026-02']['net_cents'] === null, 'months after the date are left out; a payslip without net pay shows as unknown');
salary_check($b['missing'] === ['2026-02'] && $b['months']['2026-03']['paid_cents'] === 0 && $b['paid_cents'] === 171270, 'the unknown payslip is listed and a transfer after the date does not count');
$html = AVBK_Company_Salary_Balance::html($b, '');
salary_check(str_contains($html, 'onbekend') && str_contains($html, 'netto bedrag onbekend') && str_contains($html, 'Lees eerst een nieuwe bank-CSV in'), 'the mail names the unknown payslip and warns that the bank data is old');

// Last year's balance carries over: December's salary paid in January.
salary_db([['2026-01-05', '856.35', SALARY_IBAN]]);
$GLOBALS['wpdb']->documents = [(object) ['id' => 50, 'company_id' => 2, 'document_kind' => 'payslip', 'document_period' => '2025-12-01', 'amount_total' => '856.35'],
    (object) ['id' => 51, 'company_id' => 2, 'document_kind' => 'payslip', 'document_period' => '2026-01-01', 'amount_total' => '856.35']];
$b = AVBK_Company_Salary_Balance::at(2, '2026-01-27');
salary_check($b['carried_cents'] === 85635 && $b['due_cents'] === 85635 && $b['paid_cents'] === 85635, 'an unpaid December carries over into the next year');
salary_check(str_contains(AVBK_Company_Salary_Balance::html($b, ''), 'Saldo uit 2025'), 'the mail shows the balance from last year');
$GLOBALS['wpdb']->transactions[] = (object) ['id' => 9, 'company_id' => 2, 'direction' => 'out', 'transaction_date' => '2025-12-30', 'amount' => '1000.00', 'counterparty_iban' => SALARY_IBAN, 'description' => 'sal'];
$b = AVBK_Company_Salary_Balance::at(2, '2026-01-27');
salary_check($b['carried_cents'] === -14365 && str_contains(AVBK_Company_Salary_Balance::html($b, ''), '€ 143,65 te veel betaald'), 'paid ahead last year carries over as paid too much');

// Current-account transfers and back pay are not salary; salary paid back is. The bank's own text around the description does not count.
salary_db([['2026-01-30', '856.35', SALARY_IBAN]]);
$GLOBALS['wpdb']->documents = [(object) ['id' => 50, 'company_id' => 2, 'document_kind' => 'payslip', 'document_period' => '2025-12-01', 'amount_total' => '824.24'],
    (object) ['id' => 51, 'company_id' => 2, 'document_kind' => 'payslip', 'document_period' => '2026-01-01', 'amount_total' => '856.35']];
$ing = fn(string $d) => 'Name: Hr Piet Jansen Description: ' . $d . ' IBAN: ' . SALARY_IBAN . ' Date/time: 15/12';
foreach ([['2025-12-15', 'out', '824.24', $ing('dec')], ['2025-12-15', 'in', '1100.00', $ing('rc')], ['2025-12-20', 'out', '73000.00', $ing('RC lening')],
    ['2025-12-21', 'out', '500.00', 'rekening-courant'], ['2025-12-22', 'out', '6436.16', $ing('loon 2023')], ['2025-12-23', 'in', '1000.00', 'Name: Hr Piet Jansen IBAN: ' . SALARY_IBAN],
    ['2026-01-31', 'in', '23.11', $ing('terugbetaling salaris 2026')], ['2026-01-31', 'in', '5.00', $ing('loon')], ['2026-01-31', 'in', '9.99', 'Name: Hr Loon IBAN: x']] as $i => [$date, $dir, $amount, $text]) {
    $GLOBALS['wpdb']->transactions[] = (object) ['id' => 70 + $i, 'company_id' => 2, 'direction' => $dir, 'transaction_date' => $date, 'amount' => $amount, 'counterparty_iban' => SALARY_IBAN, 'description' => $text];
}
$b = AVBK_Company_Salary_Balance::at(2, '2026-01-31');
salary_check($b['carried_cents'] === 0, 'last year: the salary transfer counts; rc in either direction, back pay naming an older year and an incoming line without description do not');
salary_check($b['months']['2026-01']['paid_cents'] === 85635 - 2311 - 500 && $b['due_cents'] === 2811, 'salary paid back with salaris or loon in its description lowers what was paid');
salary_check(str_contains(AVBK_Company_Salary_Balance::html($b, ''), 'behalve met'), 'the mail says which transfers do not count as salary');

// Without a salary account on file nothing counts as paid, and the mail cannot offer a QR.
salary_db([['2026-01-30', '856.35', SALARY_IBAN]]);
unset($GLOBALS['options']['avbk_company_payroll_payments_2_2026']);
$b = AVBK_Company_Salary_Balance::at(2, '2026-01-31');
salary_check($b['recipient'] === null && $b['paid_cents'] === 0 && AVBK_Company_Salary_Balance::payment($b) === null, 'without a salary account no transfer counts and there is no payment');
salary_check(str_contains(AVBK_Company_Salary_Balance::html($b, ''), 'De salarisrekening is niet bekend'), 'the mail says what is due and why there is no QR');

salary_db([]);
salary_check(str_contains(AVBK_Company_Salary_Balance::html(AVBK_Company_Salary_Balance::at(2, '2026-01-31'), ''), 'er zijn nog geen bankgegevens'), 'without bank data the mail asks to import a bank CSV first');

// Exactly paid.
salary_db([['2026-01-30', '856.35', SALARY_IBAN]]);
salary_check(str_contains(AVBK_Company_Salary_Balance::html(AVBK_Company_Salary_Balance::at(2, '2026-01-31'), ''), 'precies betaald'), 'exactly paid: nothing to pay');

// The net pay is stored on the payslip, and payslips without it are found for the collector.
$db = salary_db([], '2026-07');
salary_check(AVBK_Company_Payroll::payslips_without_net(2, 2026) === [['id' => 7, 'period' => '2026-07']], 'payslips without a net pay are listed for the collector');
AVBK_Company_Payroll::set_payslip_net(2, 7, 85635);
salary_check($db->documents[6]->amount_total === '856.35' && AVBK_Company_Payroll::payslips_without_net(2, 2026) === [], 'the net pay is stored on the payslip');
$db->documents[] = (object) ['id' => 99, 'company_id' => 2, 'document_kind' => 'payroll_tax', 'document_period' => '2026-10-01', 'amount_total' => '43.00'];
salary_reject(fn() => AVBK_Company_Payroll::set_payslip_net(2, 99, 4300), 'a net pay cannot be stored on a wage-tax statement');
salary_reject(fn() => AVBK_Company_Payroll::set_payslip_net(2, 7, 0), 'a net pay must be positive');
salary_reject(fn() => AVBK_Company_Payroll::set_payslip_net(1, 7, 85635), 'a net pay cannot be stored on another company\'s payslip');
$db->fail_update = true;
salary_reject(fn() => AVBK_Company_Payroll::set_payslip_net(2, 7, 85635), 'a failed database write is reported');
$db->fail_update = false;
$GLOBALS['can_import'] = false;
salary_reject(fn() => AVBK_Company_Payroll::set_payslip_net(2, 7, 85635), 'only someone who may import stores a net pay');
$GLOBALS['can_import'] = true;

// The reminder: salary as one balance, wage tax per statement, a QR for each payment to make.
salary_db(array_slice($ahead, 0, 12));
$GLOBALS['options']['avbk_payroll_automation_2'] = ['enabled' => true, 'recipient' => 'owner@example.test', 'day' => 27, 'hour' => 9];
$reminder = AVBK_Company_Payroll_Automation::reminder(2, '2026-12-27');
salary_check($reminder['holds'] === [] && count($reminder['items']) === 1 && $reminder['items'][0]['payment']['kind'] === 'payroll_tax', 'the reminder holds no payslip and lists the wage tax');
$to_pay = AVBK_Company_Payroll_Automation::to_pay($reminder);
salary_check(array_keys($to_pay) === ['avbk-payroll-salary', 'avbk-payroll-0'] && $to_pay['avbk-payroll-salary']['amount_cents'] === 86535, 'the salary due and the unpaid wage tax each get a QR');
$html = AVBK_Company_Payroll_Automation::html($reminder);
salary_check(str_contains($html, 'src="cid:avbk-payroll-salary"') && str_contains($html, 'src="cid:avbk-payroll-0"') && !str_contains($html, 'Eerst afstemmen'), 'the mail shows both QR codes and no longer asks to reconcile salary first');
salary_db($ahead);
$GLOBALS['options']['avbk_payroll_automation_2'] = ['enabled' => true, 'recipient' => 'owner@example.test', 'day' => 27, 'hour' => 9];
$reminder = AVBK_Company_Payroll_Automation::reminder(2, '2026-12-27');
salary_check(AVBK_Company_Payroll_Automation::to_pay($reminder) === [], 'paid ahead with the wage tax paid: no QR at all');
salary_check(str_contains(AVBK_Company_Payroll_Automation::html($reminder), 'Geen loonheffing te betalen'), 'the mail says there is no wage tax to pay');

// Sending: a QR image for the salary due and one for the unpaid wage tax; the files are removed afterwards.
salary_db(array_slice($ahead, 0, 12));
$GLOBALS['options']['avbk_payroll_automation_2'] = ['enabled' => true, 'recipient' => 'owner@example.test', 'day' => 1, 'hour' => 0];
$before = glob(sys_get_temp_dir() . '/avbk-salary-test-*');
salary_check(AVBK_Company_Payroll_Automation::send(2) === 'sent' && count($GLOBALS['mails']) === 1, 'the reminder is sent');
$sent = array_values(array_filter($GLOBALS['options'], fn($v, $k) => str_starts_with($k, 'avbk_payroll_reminder_2_'), ARRAY_FILTER_USE_BOTH))[0];
salary_check($sent['state'] === 'sent' && $sent['qr_count'] >= 1 && str_contains($GLOBALS['mails'][0]['html'], 'cid:avbk-payroll-salary'), 'the sent reminder carries the salary QR');
salary_check(glob(sys_get_temp_dir() . '/avbk-salary-test-*') === $before, 'the QR files are removed after sending');

// A wage tax under review is shown as such, without a QR.
salary_db($ahead);
$GLOBALS['options']['avbk_payroll_automation_2'] = ['enabled' => true, 'recipient' => 'owner@example.test', 'day' => 27, 'hour' => 9];
$GLOBALS['options']['avbk_company_payroll_payments_2_2026']['2026-11'] = [['kind' => 'payroll_tax', 'document_id' => 98, 'iban' => TAX_IBAN, 'name' => 'Belastingdienst', 'reference' => '5555666677778888', 'amount_cents' => 4300, 'due_date' => '2026-12-31', 'state' => 'review', 'note' => 'Nieuwe bron']];
$reminder = AVBK_Company_Payroll_Automation::reminder(2, '2026-12-27');
salary_check(count($reminder['holds']) === 1 && str_contains(AVBK_Company_Payroll_Automation::html($reminder), 'Eerst afstemmen · 2026-11'), 'a wage tax under review is held in the mail');

// No payslips at all: the salary page shows no balance.
salary_db([]);
$GLOBALS['wpdb']->documents = [];
ob_start(); avbk_render_company_payments(['company' => AVBK_Companies::company(2), 'company_id' => 2, 'year' => 2026]); $empty = ob_get_clean();
salary_check(!str_contains($empty, 'avbk-salary-balance'), 'without payslips the salary page shows no salary balance');

// The salary page: the balance with its QR, wage-tax cards, and no salary card per payslip.
salary_db(array_slice($ahead, 0, 12));
ob_start(); avbk_render_company_payments(['company' => AVBK_Companies::company(2), 'company_id' => 2, 'year' => 2026]); $page = ob_get_clean();
salary_check(str_contains($page, 'Nu te betalen: € 865,35') && str_contains($page, 'data-payload="EPC') && str_contains($page, '865.35'), 'the salary page shows what is due with a QR for that amount');
salary_check(str_contains($page, 'Belastingopgave loonheffingen') && !str_contains($page, 'Loonstrookje ·') && !str_contains($page, 'Eerst afstemmen'), 'the salary page keeps the wage-tax card and drops the per-payslip salary card');
$GLOBALS['qr_fails'] = true;
ob_start(); avbk_render_company_payments(['company' => AVBK_Companies::company(2), 'company_id' => 2, 'year' => 2026]); $page = ob_get_clean();
$GLOBALS['qr_fails'] = false;
$salary_card = substr($page, strpos($page, 'avbk-salary-balance'), strpos($page, '</section>', strpos($page, 'avbk-salary-balance')) - strpos($page, 'avbk-salary-balance'));
salary_check(str_contains($salary_card, 'De QR-code kon niet worden gegenereerd') && str_contains($salary_card, 'Nu te betalen: € 865,35'), 'when the QR cannot be made the page says so and still shows the payment details');
