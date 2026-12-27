<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-exceptions.php';

/** Company-scoped payroll evidence, separate from invoice and VAT calculations. */
class AVBK_Company_Payroll {
    public const KINDS = ['payslip' => 'Loonstrookje', 'payroll_tax' => 'Belastingopgave loonheffingen'];

    public static function enabled(int $company_id): bool {
        return AVBK_Company_Features::enabled($company_id, 'payroll');
    }

    public static function configure(int $company_id, bool $enabled): void {
        $features = AVBK_Company_Features::get($company_id);
        $features['payroll'] = $enabled;
        AVBK_Company_Features::save($company_id, $features);
    }

    public static function period(string $value): string {
        if (!preg_match('/^(20\d{2}|2100)-(0[1-9]|1[0-2])$/D', $value)) {
            throw new AVBK_Company_Exception('Kies de maand waarop het loonstrookje of de belastingopgave betrekking heeft.');
        }
        return $value . '-01';
    }

    public static function documents(int $company_id, int $year): array {
        global $wpdb;
        AVBK_Companies::company($company_id);
        AVBK_Companies::period($year, 1);
        if (!self::enabled($company_id)) {
            return [];
        }
        return $wpdb->get_results($wpdb->prepare("SELECT id, source_reference, filename, document_kind, document_period, added_at, payment_reference, due_date, amount_total, transaction_id, paid_at FROM {$wpdb->prefix}avb_company_documents WHERE company_id = %d AND document_kind IN ('payslip','payroll_tax') AND document_period >= %s AND document_period < %s ORDER BY document_period DESC, document_kind, id DESC LIMIT 500", $company_id, $year . '-01-01', ($year + 1) . '-01-01'));
    }

    public static function save_payments(int $company_id, string $period, array $entries): void {
        AVBK_Companies::company($company_id, 'import');
        $date = self::period($period);
        if (!self::enabled($company_id) || !$entries || count($entries) > 20) {
            throw new AVBK_Company_Exception('Ongeldige loonbetalingen.');
        }
        foreach ($entries as &$entry) {
            $doc = AVBK_Company_Documents::document($company_id, (int) ($entry['document_id'] ?? 0));
            $kind = $entry['kind'] ?? '';
            $iban = AVBK_Companies::normalize_iban((string) ($entry['iban'] ?? ''));
            $name = trim((string) ($entry['name'] ?? '')); $reference = trim((string) ($entry['reference'] ?? ''));
            if (!isset(self::KINDS[$kind]) || $doc->document_kind !== $kind || $doc->document_period !== $date
                || !AVBK_Companies::valid_iban($iban) || $name === '' || mb_strlen($name) > 70 || $reference === '' || mb_strlen($reference) > 140
                || preg_match('/[\x00-\x1f\x7f]/', $name . $reference) || !is_int($entry['amount_cents'] ?? null) || $entry['amount_cents'] <= 0 || $entry['amount_cents'] > 99999999999
                || !in_array($entry['state'] ?? '', ['pending', 'review'], true) || mb_strlen($entry['note'] ?? '') > 2000) {
                throw new AVBK_Company_Exception('Controleer bron, ontvanger, IBAN, bedrag en betalingskenmerk.');
            }
            if ($kind === 'payroll_tax' && !preg_match('/^\d{16}$/D', $reference)) {
                throw new AVBK_Company_Exception('Gebruik het volledige 16-cijferige betalingskenmerk van de belastingopgave.');
            }
            if (!empty($entry['due_date']) && !AVBK_Bank_Import_Layout::parse_date($entry['due_date'], 'Y-m-d')) {
                throw new AVBK_Company_Exception('Ongeldige uiterste betaaldatum.');
            }
            $entry['iban'] = $iban; $entry['name'] = $name; $entry['reference'] = $reference;
            $entry['prepared_by'] = get_current_user_id(); $entry['prepared_at'] = gmdate('Y-m-d H:i:s') . ' UTC';
        }
        unset($entry);
        $key = 'avbk_company_payroll_payments_' . $company_id . '_' . substr($period, 0, 4);
        $payments = get_option($key, []); $payments[$period] = $entries;
        if (!update_option($key, $payments, false) && get_option($key) !== $payments) {
            throw new AVBK_Company_Exception('De betaalgegevens konden niet worden opgeslagen.');
        }
        self::store_tax_details($company_id, $entries);
    }

    /** A prepared wage-tax payment carries its statement's reference, deadline and amount. */
    private static function store_tax_details(int $company_id, array $entries): void {
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'payroll_tax') {
                self::set_tax_details($company_id, (int) $entry['document_id'], $entry['reference'], $entry['due_date'] ?? null, $entry['amount_cents']);
            }
        }
    }

    /**
     * Records a payslip's net pay, read from the payslip by the mail
     * collector, so the salary balance can add up the year.
     */
    public static function set_payslip_net(int $company_id, int $document_id, int $amount_cents): void {
        global $wpdb;
        AVBK_Companies::company($company_id, 'import');
        $document = AVBK_Company_Documents::document($company_id, $document_id);
        if (!$document || $document->document_kind !== 'payslip' || $amount_cents <= 0 || $amount_cents > 99999999999) {
            throw new AVBK_Company_Exception('Een netto loon hoort bij een loonstrookje en is groter dan nul.');
        }
        if ($wpdb->update($wpdb->prefix . 'avb_company_documents', ['amount_total' => number_format($amount_cents / 100, 2, '.', '')], ['id' => $document_id, 'company_id' => $company_id]) === false) {
            throw new AVBK_Company_Exception('Het netto loon kon niet worden opgeslagen.');
        }
    }

    /**
     * Payslips of $year and the year before without a net pay, so the mail
     * collector can read it from their PDF.
     *
     * @return list<array{id: int, period: string}>
     */
    public static function payslips_without_net(int $company_id, int $year): array {
        $found = [];
        foreach ([$year - 1, $year] as $y) {
            foreach (self::documents($company_id, $y) as $doc) {
                if ($doc->document_kind === 'payslip' && (($doc->amount_total ?? null) === null || $doc->amount_total === '')) {
                    $found[] = ['id' => (int) $doc->id, 'period' => substr($doc->document_period, 0, 7)];
                }
            }
        }
        return $found;
    }

    /**
     * Matches a wage-tax payment reference in a bank description: the 16
     * digits in order, bank spacing allowed, not part of a longer number.
     */
    public static function reference_pattern(string $reference): string {
        return '/(?<!\d)' . implode('[\s.-]*', str_split($reference)) . '(?!\d)/';
    }

    /**
     * Records a wage-tax statement's payment reference (and, when known,
     * deadline and amount), then links it to its bank payment.
     * A changed reference drops an earlier link.
     */
    public static function set_tax_details(int $company_id, int $document_id, string $reference, ?string $due_date = null, ?int $amount_cents = null): void {
        global $wpdb;
        AVBK_Companies::company($company_id, 'import');
        $reference = preg_replace('/[\s.-]+/', '', $reference);
        if (!preg_match('/^\d{16}$/D', $reference)) {
            throw new AVBK_Company_Exception('Gebruik het volledige 16-cijferige betalingskenmerk van de belastingopgave.');
        }
        $document = AVBK_Company_Documents::document($company_id, $document_id);
        if (!$document || $document->document_kind !== 'payroll_tax') {
            throw new AVBK_Company_Exception('Een betalingskenmerk hoort bij een belastingopgave loonheffingen.');
        }
        $row = ['payment_reference' => $reference];
        if ($due_date !== null && $due_date !== '') {
            $row['due_date'] = $due_date;
        }
        if ($amount_cents !== null) {
            $row['amount_total'] = number_format($amount_cents / 100, 2, '.', '');
        }
        if (($document->payment_reference ?? '') !== '' && $document->payment_reference !== $reference) {
            $row['transaction_id'] = null;
            $row['paid_at'] = null;
        }
        if ($wpdb->update($wpdb->prefix . 'avb_company_documents', $row, ['id' => $document_id, 'company_id' => $company_id]) === false) {
            throw new AVBK_Company_Exception('Het betalingskenmerk kon niet worden opgeslagen.');
        }
        self::link_tax_payments($company_id);
    }

    /**
     * Links every wage-tax statement with a payment reference to the one
     * outgoing bank payment that carries that reference. A statement with
     * no or several matching payments stays unlinked, and a payment links
     * to one statement only. Returns how many statements were linked.
     */
    public static function link_tax_payments(int $company_id): int {
        global $wpdb;
        AVBK_Companies::company($company_id);
        if (!self::enabled($company_id)) {
            return 0;
        }
        $statements = $wpdb->get_results($wpdb->prepare("SELECT id, payment_reference FROM {$wpdb->prefix}avb_company_documents WHERE company_id = %d AND document_kind = 'payroll_tax' AND transaction_id IS NULL AND payment_reference <> ''", $company_id));
        if (!$statements) {
            return 0;
        }
        $taken = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT transaction_id FROM {$wpdb->prefix}avb_company_documents WHERE company_id = %d AND document_kind = 'payroll_tax' AND transaction_id IS NOT NULL", $company_id)));
        $payments = $wpdb->get_results($wpdb->prepare("SELECT id, transaction_date, description FROM {$wpdb->prefix}avb_company_transactions WHERE company_id = %d AND direction = 'out'", $company_id));
        $linked = 0;
        foreach ($statements as $statement) {
            $pattern = self::reference_pattern($statement->payment_reference);
            $matches = array_values(array_filter($payments, fn($payment) => !in_array((int) $payment->id, $taken, true) && preg_match($pattern, (string) $payment->description)));
            if (count($matches) !== 1) {
                continue;
            }
            $payment = $matches[0];
            $ok = $wpdb->update($wpdb->prefix . 'avb_company_documents', ['transaction_id' => (int) $payment->id, 'paid_at' => $payment->transaction_date . ' 00:00:00'], ['id' => (int) $statement->id, 'company_id' => $company_id]);
            if ($ok === false) {
                throw new AVBK_Company_Exception('De betaling kon niet aan de belastingopgave worden gekoppeld.');
            }
            $taken[] = (int) $payment->id;
            $linked++;
        }
        return $linked;
    }

    public static function payments(int $company_id, int $year): array {
        AVBK_Companies::company($company_id);
        AVBK_Companies::period($year, 1);
        return self::enabled($company_id) ? get_option('avbk_company_payroll_payments_' . $company_id . '_' . $year, []) : [];
    }

    public static function payload(array $payment): ?string {
        if ($payment['state'] !== 'pending') {
            return null;
        }
        // The Belastingdienst's betalingskenmerk goes in the structured field, a salary's omschrijving in the free text.
        return AVBK_QR::epc_payload_to($payment['iban'], $payment['name'], $payment['amount_cents'] / 100, $payment['reference'], ($payment['kind'] ?? '') === 'payroll_tax');
    }
}
