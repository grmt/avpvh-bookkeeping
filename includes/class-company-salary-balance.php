<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-exceptions.php';

/**
 * Salary owed against salary paid: the net pay of every payslip since the
 * start of last year, and every outgoing transfer to the salary account
 * since that first payslip. What is left is due now, or paid in advance.
 */
class AVBK_Company_Salary_Balance {
    /**
     * @return array{year: int, month: string, months: array<string, array{net_cents: ?int, paid_cents: int}>, carried_cents: int, net_cents: int, paid_cents: int, due_cents: int, bank_until: ?string, missing: list<string>, slip_missing: bool, recipient: ?array{iban: string, name: string}}
     */
    public static function at(int $company_id, string $date): array {
        $year = (int) substr($date, 0, 4); $month = substr($date, 0, 7);
        $nets = []; $missing = [];
        foreach ([$year - 1, $year] as $y) {
            foreach (AVBK_Company_Payroll::documents($company_id, $y) as $doc) {
                $period = substr($doc->document_period, 0, 7);
                if ($doc->document_kind !== 'payslip' || $period > $month || array_key_exists($period, $nets)) {
                    continue;
                }
                $nets[$period] = ($doc->amount_total ?? null) === null || $doc->amount_total === '' ? null : (int) round((float) $doc->amount_total * 100);
                if ($nets[$period] === null) {
                    $missing[] = $period;
                }
            }
        }
        ksort($nets); sort($missing);
        $recipient = self::recipient($company_id, $year);
        $first = $nets ? array_key_first($nets) . '-01' : null;
        [$transfers, $bank_until] = self::transfers($company_id, $recipient['iban'] ?? null, $first, $date);
        $months = []; $carried = 0;
        foreach ($nets as $period => $net) {
            if ((int) substr($period, 0, 4) < $year) {
                $carried += (int) $net;
            } else {
                $months[$period] = ['net_cents' => $net, 'paid_cents' => 0];
            }
        }
        foreach ($transfers as $period => $cents) {
            if ((int) substr($period, 0, 4) < $year) {
                $carried -= $cents;
            } else {
                $months[$period] ??= ['net_cents' => null, 'paid_cents' => 0];
                $months[$period]['paid_cents'] += $cents;
            }
        }
        ksort($months);
        $net = array_sum(array_map(fn($m) => (int) $m['net_cents'], $months));
        $paid = array_sum(array_column($months, 'paid_cents'));
        return [
            'year' => $year, 'month' => $month, 'months' => $months, 'carried_cents' => $carried,
            'net_cents' => $net, 'paid_cents' => $paid, 'due_cents' => $carried + $net - $paid,
            'bank_until' => $bank_until, 'missing' => $missing, 'slip_missing' => !array_key_exists($month, $nets),
            'recipient' => $recipient,
        ];
    }

    /** The salary payment for what is due, for a QR code; null when nothing is due. */
    public static function payment(array $balance): ?array {
        if ($balance['due_cents'] <= 0 || !$balance['recipient']) {
            return null;
        }
        return ['kind' => 'payslip', 'state' => 'pending', 'iban' => $balance['recipient']['iban'], 'name' => $balance['recipient']['name'], 'amount_cents' => $balance['due_cents'], 'reference' => 'Salaris ' . $balance['month']];
    }

    /** The salary account and name of the latest prepared salary payment. */
    private static function recipient(int $company_id, int $year): ?array {
        $found = null;
        foreach ([$year - 1, $year] as $y) {
            $payments = AVBK_Company_Payroll::payments($company_id, $y);
            ksort($payments);
            foreach ($payments as $entries) {
                foreach ($entries as $entry) {
                    if (($entry['kind'] ?? '') === 'payslip' && !empty($entry['iban'])) {
                        $found = ['iban' => AVBK_Companies::normalize_iban($entry['iban']), 'name' => (string) $entry['name']];
                    }
                }
            }
        }
        return $found;
    }

    /**
     * Outgoing transfers to the salary account from $first up to $date, in
     * cents per month, and the date of the latest outgoing bank transaction.
     *
     * @return array{0: array<string, int>, 1: ?string}
     */
    private static function transfers(int $company_id, ?string $iban, ?string $first, string $date): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, transaction_date, amount, counterparty_iban FROM {$wpdb->prefix}avb_company_transactions WHERE company_id = %d AND direction = 'out'", $company_id));
        $months = []; $latest = null;
        foreach ($rows as $row) {
            if ($row->transaction_date > $date) {
                continue;
            }
            $latest = max($latest ?? '', (string) $row->transaction_date);
            if ($iban === null || $first === null || $row->transaction_date < $first || AVBK_Companies::normalize_iban((string) $row->counterparty_iban) !== $iban) {
                continue;
            }
            $period = substr($row->transaction_date, 0, 7);
            $months[$period] = ($months[$period] ?? 0) + (int) round(abs((float) $row->amount) * 100);
        }
        return [$months, $latest];
    }

    /**
     * The salary part of the reminder mail and the salary page: what to pay
     * now and how that follows from this year's payslips and transfers.
     * $qr is the QR code's markup, shown when something is due.
     */
    public static function html(array $b, string $qr): string {
        $eur = fn(int $cents) => '€ ' . number_format($cents / 100, 2, ',', '.');
        $html = '<h3>Salaris</h3>';
        $payment = self::payment($b);
        if ($payment) {
            $html .= '<p><strong>Nu te betalen: ' . esc_html($eur($b['due_cents'])) . '</strong><br>Ontvanger: ' . esc_html($payment['name']) . '<br>IBAN: ' . esc_html($payment['iban']) . '<br>Omschrijving: ' . esc_html($payment['reference']) . '</p>' . $qr;
        } elseif ($b['due_cents'] < 0) {
            $html .= '<p><strong>Niets betalen.</strong> Er is al ' . esc_html($eur(-$b['due_cents'])) . ' meer overgemaakt dan het netto loon tot en met ' . esc_html($b['month']) . '. Dat wordt verrekend met de volgende salarissen.</p>';
        } elseif ($b['due_cents'] > 0) {
            $html .= '<p><strong>Nog te betalen: ' . esc_html($eur($b['due_cents'])) . '.</strong> De salarisrekening is niet bekend, dus er is geen QR-code.</p>';
        } else {
            $html .= '<p><strong>Niets betalen.</strong> Het salaris tot en met ' . esc_html($b['month']) . ' is precies betaald.</p>';
        }
        $html .= '<table cellpadding="4" style="border-collapse:collapse"><thead><tr><th align="left">Maand</th><th align="right">Netto loon</th><th align="right">Overgemaakt</th></tr></thead><tbody>';
        if ($b['carried_cents'] !== 0) {
            $html .= '<tr><td>Saldo uit ' . esc_html((string) ($b['year'] - 1)) . '</td><td align="right" colspan="2">' . esc_html($b['carried_cents'] > 0 ? $eur($b['carried_cents']) . ' nog te betalen' : $eur(-$b['carried_cents']) . ' te veel betaald') . '</td></tr>';
        }
        foreach ($b['months'] as $period => $m) {
            $html .= '<tr><td>' . esc_html($period) . '</td><td align="right">' . esc_html($m['net_cents'] === null ? 'onbekend' : $eur($m['net_cents'])) . '</td><td align="right">' . esc_html($m['paid_cents'] ? $eur($m['paid_cents']) : '–') . '</td></tr>';
        }
        $html .= '</tbody><tfoot><tr><th align="left">Totaal ' . esc_html((string) $b['year']) . '</th><th align="right">' . esc_html($eur($b['net_cents'])) . '</th><th align="right">' . esc_html($eur($b['paid_cents'])) . '</th></tr></tfoot></table>';
        $notes = [];
        if ($b['slip_missing']) {
            $notes[] = 'De loonstrook van ' . $b['month'] . ' is nog niet binnen en telt nog niet mee.';
        }
        if ($b['missing']) {
            $notes[] = 'Van de loonstrook van ' . implode(', ', $b['missing']) . ' is het netto bedrag onbekend; die telt niet mee.';
        }
        if ($b['bank_until'] === null || $b['bank_until'] < $b['month'] . '-01') {
            $notes[] = 'Let op: de bankgegevens lopen ' . ($b['bank_until'] ? 'tot en met ' . $b['bank_until'] : 'nog nergens') . '. Lees eerst een nieuwe bank-CSV in, anders mist dit overzicht recente overboekingen.';
        } else {
            $notes[] = 'Bankgegevens tot en met ' . $b['bank_until'] . '; een overboeking daarna telt nog niet mee.';
        }
        if ($b['recipient']) {
            $notes[] = 'Elke overboeking naar ' . $b['recipient']['iban'] . ' telt als salaris.';
        }
        foreach ($notes as $note) {
            $html .= '<p>' . esc_html($note) . '</p>';
        }
        return $html;
    }
}
