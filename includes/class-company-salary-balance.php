<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-exceptions.php';

/**
 * Salary owed against salary paid: the net pay of every payslip since the
 * start of last year, and the transfers to the salary account since that
 * first payslip, less salary paid back. What is left is due now, or paid in
 * advance. A transfer marked as current account ("rc") or naming a year
 * before the payslips is not salary.
 */
class AVBK_Company_Salary_Balance {
    /**
     * @return array{year: int, month: string, months: array<string, array{net_cents: ?int, paid_cents: int}>, carried_cents: int, net_cents: int, paid_cents: int, due_cents: int, bank_until: ?string, missing: list<string>, slip_missing: bool, recipient: ?array{iban: string, name: string}}
     */
    public static function at(int $company_id, string $date): array {
        $year = (int) substr($date, 0, 4); $month = substr($date, 0, 7);
        [$nets, $missing] = self::nets($company_id, $year, $month);
        $recipient = self::recipient($company_id, $year);
        $first = $nets ? array_key_first($nets) . '-01' : null;
        [$transfers, $bank_until] = self::transfers($company_id, $recipient['iban'] ?? null, $first, $date);
        [$months, $carried] = self::by_month($nets, $transfers, $year);
        $net = array_sum(array_map(fn($m) => (int) $m['net_cents'], $months));
        $paid = array_sum(array_column($months, 'paid_cents'));
        return [
            'year' => $year, 'month' => $month, 'months' => $months, 'carried_cents' => $carried,
            'net_cents' => $net, 'paid_cents' => $paid, 'due_cents' => $carried + $net - $paid,
            'bank_until' => $bank_until, 'missing' => $missing, 'slip_missing' => !array_key_exists($month, $nets),
            'recipient' => $recipient,
        ];
    }

    /**
     * Net pay in cents per payslip month of last year and this one, up to
     * $month (null when unknown), and the months whose net pay is unknown.
     * Of several versions of a month's payslip the newest counts.
     *
     * @return array{0: array<string, ?int>, 1: list<string>}
     */
    private static function nets(int $company_id, int $year, string $month): array {
        $nets = [];
        foreach ([$year - 1, $year] as $y) {
            foreach (AVBK_Company_Payroll::documents($company_id, $y) as $doc) {
                $period = substr($doc->document_period, 0, 7);
                if ($doc->document_kind === 'payslip' && $period <= $month && !array_key_exists($period, $nets)) {
                    $nets[$period] = self::cents($doc->amount_total ?? null);
                }
            }
        }
        ksort($nets);
        return [$nets, array_keys(array_filter($nets, fn($net) => $net === null))];
    }

    private static function cents($amount): ?int {
        return $amount === null || $amount === '' ? null : (int) round((float) $amount * 100);
    }

    /**
     * This year's months with their net pay and transfers, and the balance
     * of the years before (positive: still owed).
     *
     * @return array{0: array<string, array{net_cents: ?int, paid_cents: int}>, 1: int}
     */
    private static function by_month(array $nets, array $transfers, int $year): array {
        $months = []; $carried = 0; $this_year = (string) $year;
        foreach ($nets as $period => $net) {
            if (!str_starts_with($period, $this_year)) {
                $carried += (int) $net;
                continue;
            }
            $months[$period] = ['net_cents' => $net, 'paid_cents' => 0];
        }
        foreach ($transfers as $period => $cents) {
            if (!str_starts_with($period, $this_year)) {
                $carried -= $cents;
                continue;
            }
            $months[$period] ??= ['net_cents' => null, 'paid_cents' => 0];
            $months[$period]['paid_cents'] += $cents;
        }
        ksort($months);
        return [$months, $carried];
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
     * Salary transfers to and from the salary account from $first up to
     * $date, in cents per month, and the date of the latest bank
     * transaction, in or out, up to $date: how far the imported bank data goes.
     *
     * @return array{0: array<string, int>, 1: ?string}
     */
    private static function transfers(int $company_id, ?string $iban, ?string $first, string $date): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, transaction_date, amount, direction, counterparty_iban, description FROM {$wpdb->prefix}avb_company_transactions WHERE company_id = %d", $company_id));
        $latest = $wpdb->get_var($wpdb->prepare("SELECT MAX(transaction_date) FROM {$wpdb->prefix}avb_company_transactions WHERE company_id = %d AND transaction_date <= %s", $company_id, $date));
        $months = [];
        foreach ($rows as $row) {
            if ($row->transaction_date > $date || $iban === null || $first === null || $row->transaction_date < $first || AVBK_Companies::normalize_iban((string) $row->counterparty_iban) !== $iban) {
                continue;
            }
            $cents = self::salary_cents($row, (int) substr($first, 0, 4));
            if ($cents !== 0) {
                $period = substr($row->transaction_date, 0, 7);
                $months[$period] = ($months[$period] ?? 0) + $cents;
            }
        }
        return [$months, $latest ? (string) $latest : null];
    }

    /**
     * What a transfer with the salary account counts as salary: paid (out),
     * paid back (in, with "salaris" or "loon" in its description), or
     * nothing: a current-account transfer ("rc", "rekening-courant"), one
     * naming a year before $first_year (back pay), or any other incoming one.
     */
    private static function salary_cents(object $row, int $first_year): int {
        $text = self::description((string) ($row->description ?? ''));
        $years = preg_match_all('/\b(?:19|20)\d\d\b/', $text, $found) ? array_map('intval', $found[0]) : [];
        $cents = (int) round(abs((float) $row->amount) * 100);
        if (preg_match('/\b(?:rc|r\/c|rekening[- ]?courant)\b/i', $text) || ($years && min($years) < $first_year)) {
            $cents = 0;
        } elseif (($row->direction ?? 'out') !== 'out') {
            $cents = preg_match('/\b(?:salaris|loon)\b/i', $text) ? -$cents : 0;
        }
        return $cents;
    }

    /** The description field of an ING line ("Name: … Description: … IBAN: …"); empty without one, the text itself when it is not such a line. */
    private static function description(string $text): string {
        $start = strpos($text, 'Description:');
        if ($start === false) {
            return str_starts_with($text, 'Name:') ? '' : $text;
        }
        $rest = substr($text, $start + strlen('Description:'));
        return trim(preg_split('/\s(?:IBAN|Reference|Value date|Date\/time|Mandate|Creditor):/', $rest, 2)[0]);
    }

    /**
     * The salary part of the reminder mail and the salary page: what to pay
     * now and how that follows from this year's payslips and transfers.
     * $qr is the QR code's markup, shown when something is due.
     */
    public static function html(array $b, string $qr): string {
        return '<h3>Salaris</h3>' . self::headline($b, $qr) . self::table($b) . implode('', array_map(fn($note) => '<p>' . esc_html($note) . '</p>', self::notes($b)));
    }

    private static function eur(int $cents): string {
        return '€ ' . number_format($cents / 100, 2, ',', '.');
    }

    /** What to do now: pay (with the QR), or nothing. */
    private static function headline(array $b, string $qr): string {
        $payment = self::payment($b);
        $due = esc_html(self::eur(abs($b['due_cents'])));
        if ($payment) {
            $html = '<p><strong>Nu te betalen: ' . $due . '</strong><br>Ontvanger: ' . esc_html($payment['name']) . '<br>IBAN: ' . esc_html($payment['iban']) . '<br>Omschrijving: ' . esc_html($payment['reference']) . '</p>' . $qr;
        } elseif ($b['due_cents'] > 0) {
            $html = '<p><strong>Nog te betalen: ' . $due . '.</strong> De salarisrekening is niet bekend, dus er is geen QR-code.</p>';
        } elseif ($b['due_cents'] < 0) {
            $html = '<p><strong>Niets betalen.</strong> Er is al ' . $due . ' meer overgemaakt dan het netto loon tot en met ' . esc_html($b['month']) . '. Dat wordt verrekend met de volgende salarissen.</p>';
        } else {
            $html = '<p><strong>Niets betalen.</strong> Het salaris tot en met ' . esc_html($b['month']) . ' is precies betaald.</p>';
        }
        return $html;
    }

    /** Net pay and transfers per month of this year, with the year's totals. */
    private static function table(array $b): string {
        $html = '<table cellpadding="4" style="border-collapse:collapse"><thead><tr><th align="left">Maand</th><th align="right">Netto loon</th><th align="right">Overgemaakt</th></tr></thead><tbody>';
        if ($b['carried_cents'] > 0) {
            $html .= self::carried_row($b['year'] - 1, self::eur($b['carried_cents']) . ' nog te betalen');
        } elseif ($b['carried_cents'] < 0) {
            $html .= self::carried_row($b['year'] - 1, self::eur(-$b['carried_cents']) . ' te veel betaald');
        }
        foreach ($b['months'] as $period => $m) {
            $net = $m['net_cents'] === null ? 'onbekend' : self::eur($m['net_cents']);
            $paid = $m['paid_cents'] ? self::eur($m['paid_cents']) : '–';
            $html .= '<tr><td>' . esc_html($period) . '</td><td align="right">' . esc_html($net) . '</td><td align="right">' . esc_html($paid) . '</td></tr>';
        }
        return $html . '</tbody><tfoot><tr><th align="left">Totaal ' . esc_html((string) $b['year']) . '</th><th align="right">' . esc_html(self::eur($b['net_cents'])) . '</th><th align="right">' . esc_html(self::eur($b['paid_cents'])) . '</th></tr></tfoot></table>';
    }

    private static function carried_row(int $year, string $text): string {
        return '<tr><td>Saldo uit ' . esc_html((string) $year) . '</td><td align="right" colspan="2">' . esc_html($text) . '</td></tr>';
    }

    /** What the figures leave out: a payslip not yet in or without net pay, bank data that is old. */
    private static function notes(array $b): array {
        $notes = [];
        if ($b['slip_missing']) {
            $notes[] = 'De loonstrook van ' . $b['month'] . ' is nog niet binnen en telt nog niet mee.';
        }
        if ($b['missing']) {
            $notes[] = 'Van de loonstrook van ' . implode(', ', $b['missing']) . ' is het netto bedrag onbekend; die telt niet mee.';
        }
        if ($b['bank_until'] === null) {
            $notes[] = 'Let op: er zijn nog geen bankgegevens. Lees eerst een bank-CSV in, anders mist dit overzicht de overboekingen.';
        } elseif ($b['bank_until'] < $b['month'] . '-01') {
            $notes[] = 'Let op: de bankgegevens lopen tot en met ' . $b['bank_until'] . '. Lees eerst een nieuwe bank-CSV in, anders mist dit overzicht recente overboekingen.';
        } else {
            $notes[] = 'Bankgegevens tot en met ' . $b['bank_until'] . '; een overboeking daarna telt nog niet mee.';
        }
        if ($b['recipient']) {
            $notes[] = 'Elke overboeking naar ' . $b['recipient']['iban'] . ' telt als salaris, behalve met "rc" of een eerder jaar in de omschrijving. Een overboeking van die rekening met "salaris" of "loon" in de omschrijving telt als terugbetaling.';
        }
        return $notes;
    }
}
