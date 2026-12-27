<?php
defined('ABSPATH') || exit;

/**
 * Renders admin/company-payments.php's markup.
 *
 * @param array<string, mixed> $view $company, $company_id, $year.
 */
function avbk_render_company_payments(array $view): void {
    ['company' => $company, 'company_id' => $company_id, 'year' => $year] = $view;
$payroll_payments = AVBK_Company_Payroll::payments($company_id, $year);
// Salary is shown as a balance over the year (avbk_render_company_salary_balance), not per payslip.
$payroll_payments = array_filter(array_map(fn($entries) => array_values(array_filter($entries, fn($entry) => ($entry['kind'] ?? '') !== 'payslip')), $payroll_payments));
avbk_render_company_salary_balance($company, $company_id, $year);
?>
<?php foreach (array_reverse($payroll_payments, true) as $payment_period => $period_payments) : ?>
<section class="avbk-company-card">
    <h3>Betalingen · loontijdvak <?php echo esc_html($payment_period); ?></h3>
    <details class="avbk-payroll-payments"><summary class="button">Betaalgegevens en QR-codes · <?php echo esc_html($payment_period); ?></summary>
        <p>Scan met een bankapp die SEPA-QR ondersteunt, of gebruik de getoonde betaalgegevens. Kies in je bank de rekening van <?php echo esc_html($company->name . ' (' . $company->iban . ')'); ?>. Je bevestigt de overboeking in je bank; een QR-code aanmaken registreert geen betaling.</p>
        <div class="avbk-payroll-payment-grid">
            <?php avbk_render_company_payment_cards($period_payments, $company_id); ?>
        </div>
    </details>
</section>
<?php endforeach; ?>
<?php
}

/** One card per payroll payment of a loontijdvak, with its QR code. */
function avbk_render_company_payment_cards($period_payments, $company_id): void {
    foreach ($period_payments as $payment) : $paid = $payment['state'] === 'pending' ? AVBK_Company_Payroll_Automation::paid($company_id, $payment) : null; $payload = $paid ? null : AVBK_Company_Payroll::payload($payment); $svg = $payload ? AVBK_QR::svg($payload) : null; ?>
                <?php avbk_render_company_payment_card($payment, $paid, $svg, $payload, $company_id); ?>
            <?php endforeach; ?>
<?php
}

/** One payroll payment: recipient, reference and QR code. */
function avbk_render_company_payment_card($payment, $paid, $svg, $payload, $company_id): void {
?><article class="avbk-payroll-payment-card">
                    <h4><?php echo esc_html(AVBK_Company_Payroll::KINDS[$payment['kind']]); ?> · € <?php echo esc_html(number_format($payment['amount_cents'] / 100, 2, ',', '.')); ?></h4>
                    <?php if ($payment['state'] === 'review') : ?><p class="avbk-company-notice avbk-company-error">Eerst afstemmen · geen betaal-QR</p><?php endif; ?>
                    <?php if ($paid) : ?><p class="avbk-company-notice">Betaling gevonden op <?php echo esc_html($paid->transaction_date); ?> · geen betaal-QR</p><?php endif; ?>
                    <dl><dt>Ontvanger</dt><dd><?php echo esc_html($payment['name']); ?></dd><dt>IBAN</dt><dd><?php echo esc_html($payment['iban']); ?></dd><dt><?php echo $payment['kind'] === 'payroll_tax' ? 'Betalingskenmerk' : 'Omschrijving'; ?></dt><dd><?php echo esc_html($payment['reference']); ?></dd>
                        <?php if (!empty($payment['due_date'])) : ?><dt>Uiterste betaaldatum volgens opgave</dt><dd><?php echo esc_html($payment['due_date']); ?></dd><?php endif; ?>
                    </dl>
                    <p><?php echo esc_html($payment['note'] ?? ''); ?></p>
                    <?php if ($svg) : ?><div class="avbk-payroll-qr"><?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted SVG generated locally by the QR library from validated payment data ?></div>
                    <?php elseif ($payload) : ?><p>De QR-code kon niet worden gegenereerd. Gebruik de betaalgegevens hierboven.</p><?php endif; ?>
                    <p><a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'avbk_company_document', 'company_id' => $company_id, 'document_id' => $payment['document_id']], admin_url('admin-post.php')), 'avbk_company_document')); ?>">Bronbestand downloaden</a></p>
                </article>
<?php
}

/** What salary is due now, from this year's payslips and transfers, with its QR code. */
function avbk_render_company_salary_balance(object $company, int $company_id, int $year): void {
    $date = $year === (int) wp_date('Y') ? wp_date('Y-m-d') : $year . '-12-31';
    $balance = AVBK_Company_Salary_Balance::at($company_id, $date);
    if (!$balance['months'] && !$balance['carried_cents']) {
        return;
    }
    $payment = AVBK_Company_Salary_Balance::payment($balance);
    $payload = $payment ? AVBK_Company_Payroll::payload($payment) : null;
    $svg = $payload ? AVBK_QR::svg($payload) : null;
    $qr = '';
    if ($svg) {
        $qr = '<div class="avbk-payroll-qr">' . $svg . '</div>';
    } elseif ($payload) {
        $qr = '<p>De QR-code kon niet worden gegenereerd. Gebruik de betaalgegevens hierboven.</p>';
    }
?>
<section class="avbk-company-card avbk-salary-balance">
    <p>Stand op <?php echo esc_html($date); ?>. Betaal vanaf de rekening van <?php echo esc_html($company->name . ' (' . $company->iban . ')'); ?>.</p>
    <?php echo AVBK_Company_Salary_Balance::html($balance, $qr); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped values; the QR is a trusted SVG generated locally from validated payment data ?>
</section>
<?php
}
