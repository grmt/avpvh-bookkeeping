<?php
defined('ABSPATH') || exit;

/**
 * Renders admin/company-payroll.php's markup.
 *
 * @param array<string, mixed> $view $company, $company_id, $form_start, $year.
 */
function avbk_render_company_payroll(array $view): void {
    ['company' => $company, 'company_id' => $company_id, 'form_start' => $form_start, 'year' => $year] = $view;
if (!AVBK_Company_Payroll::enabled($company_id)) {
    return;
}
$payroll_documents = AVBK_Company_Payroll::documents($company_id, $year);
?>
<section id="avbk-company-payroll" class="avbk-company-card">
    <h3>Loonadministratie · <?php echo esc_html($year); ?></h3>
    <p>Loonstrookjes en belastingopgaven voor <?php echo esc_html($company->name); ?>, voor alle maanden van dit boekjaar. De maand hieronder is het loontijdvak. Controleer de uiterste betaaldatum en het betalingskenmerk op de belastingopgave. Deze documenten staan los van de BTW-berekening.</p>
    <?php if (AVBK_Companies::can($company_id, 'import')) : ?>
        <?php $form_start('payroll_upload', true); ?>
            <label>Documentsoort <select name="payroll_kind"><?php foreach (AVBK_Company_Payroll::KINDS as $kind => $label) : ?><option value="<?php echo esc_attr($kind); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
            <label>Loontijdvak (maand) <input type="month" name="payroll_period" min="<?php echo esc_attr($year . '-01'); ?>" max="<?php echo esc_attr($year . '-12'); ?>" required></label>
            <label>Bestanden <input type="file" name="payroll_documents[]" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple required></label>
            <p>Maximaal 20 bestanden, elk maximaal 3 MB en samen maximaal 20 MB. Kies per upload één documentsoort en één maand. Bestanden worden privé bij deze administratie opgeslagen.</p>
            <label>Toelichting / verwijzing <input name="payroll_reference" maxlength="1500"></label>
            <button type="submit" class="button">Loondocumenten uploaden</button>
        </form>
    <?php endif; ?>
    <?php if (!$payroll_documents) : ?>
        <p>Nog geen loonstrookjes of belastingopgaven voor dit boekjaar opgeslagen.</p>
    <?php else : ?>
        <div class="avbk-company-scroll"><table class="widefat striped">
            <thead><tr><th>Loontijdvak</th><th>Documentsoort</th><th>Bestand</th><th>Bron / opgave / betalingscontrole</th></tr></thead>
            <tbody><?php foreach ($payroll_documents as $payroll_document) : ?>
                <tr><td><?php echo esc_html(substr($payroll_document->document_period, 0, 7)); ?></td>
                    <td><?php echo esc_html(AVBK_Company_Payroll::KINDS[$payroll_document->document_kind]); ?></td>
                    <td><a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'avbk_company_document', 'company_id' => $company_id, 'document_id' => $payroll_document->id], admin_url('admin-post.php')), 'avbk_company_document')); ?>"><?php echo esc_html($payroll_document->filename); ?></a></td>
                    <td><?php echo esc_html($payroll_document->source_reference); ?>
                        <?php if ($payroll_document->document_kind === 'payroll_tax') { avbk_render_company_tax_payment($payroll_document, $company_id, $form_start); } ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
    <p>Een belastingopgave is geen bewijs van betaling. Na elke bankimport wordt de betaling met hetzelfde betalingskenmerk aan de opgave gekoppeld.</p>
</section>
<?php
}

/**
 * A wage-tax statement's payment: its reference, deadline and amount, and
 * the bank payment carrying that reference, or a field to enter it.
 */
function avbk_render_company_tax_payment(object $statement, int $company_id, \Closure $form_start): void {
    $reference = (string) ($statement->payment_reference ?? '');
    if ($reference === '') {
        if (AVBK_Companies::can($company_id, 'import')) {
            $form_start('payroll_tax_reference', false, 'avbk-payroll-tax-reference'); ?>
                <input type="hidden" name="document_id" value="<?php echo esc_attr($statement->id); ?>">
                <label>Betalingskenmerk <input name="payment_reference" inputmode="numeric" pattern="[0-9 .\-]{16,24}" maxlength="24" required></label>
                <button type="submit" class="button">Opslaan en koppelen</button>
            </form>
        <?php } else { ?>
            <p class="avbk-payroll-tax-payment">Betalingskenmerk nog niet vastgelegd.</p>
        <?php }
        return;
    }
    $details = ['Kenmerk ' . $reference];
    if (!empty($statement->amount_total)) {
        $details[] = '€ ' . number_format((float) $statement->amount_total, 2, ',', '.');
    }
    if (!empty($statement->due_date)) {
        $details[] = 'uiterlijk ' . wp_date('d-m-Y', strtotime($statement->due_date));
    }
    if (!empty($statement->transaction_id)) {
        $paid = substr((string) $statement->paid_at, 0, 10);
        $late = !empty($statement->due_date) && $paid > $statement->due_date;
        $status = 'Betaald op ' . wp_date('d-m-Y', strtotime($paid)) . ($late ? ', na de uiterste datum' : '');
    } else {
        $status = 'Nog geen bankbetaling met dit kenmerk';
    }
    ?><p class="avbk-payroll-tax-payment"><?php echo esc_html(implode(' · ', $details)); ?><br><strong><?php echo esc_html($status); ?></strong></p><?php
}
