<?php
defined('ABSPATH') || exit;

/**
 * The company's year-end documents: an upload form and the documents per
 * financial year, each with where it came from.
 */
function avbk_render_company_annual(int $company_id, \Closure $form_start): void {
    $documents = AVBK_Company_Annual::documents($company_id);
    ?>
<section id="avbk-company-annual" class="avbk-company-card">
    <h3>Jaarstukken</h3>
    <p>Jaarrekening, aangifte vennootschapsbelasting, KvK-deponering en notulen van de AVA, per boekjaar. Bij elk stuk staat waar het vandaan komt.</p>
    <?php if (AVBK_Companies::can($company_id, 'import')) : ?>
        <?php $form_start('annual_upload', true); ?>
            <label>Soort <select name="annual_kind"><?php foreach (AVBK_Company_Annual::KINDS as $kind => $label) : ?><option value="<?php echo esc_attr($kind); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
            <label>Boekjaar <input type="number" name="annual_year" min="1900" max="2099" value="<?php echo esc_attr((string) ((int) gmdate('Y') - 1)); ?>" required></label>
            <label>Bestanden <input type="file" name="annual_documents[]" accept=".pdf,.jpg,.jpeg,.png,.webp" multiple required></label>
            <label>Herkomst <input name="annual_reference" maxlength="1500" placeholder="Bijvoorbeeld: mail van de accountant van 27-11-2025, onderwerp …"></label>
            <p>Maximaal 20 bestanden, elk maximaal 3 MB. Kies per upload één soort en één boekjaar. Bestanden worden privé bij deze administratie opgeslagen.</p>
            <button type="submit" class="button">Jaarstukken uploaden</button>
        </form>
    <?php endif; ?>
    <?php if (!$documents) : ?>
        <p>Nog geen jaarstukken opgeslagen.</p>
    <?php else : ?>
        <div class="avbk-company-scroll"><table class="widefat striped">
            <thead><tr><th>Boekjaar</th><th>Soort</th><th>Bestand</th><th>Herkomst</th></tr></thead>
            <tbody><?php foreach ($documents as $document) : ?>
                <tr><td><?php echo esc_html(substr($document->document_period, 0, 4)); ?></td>
                    <td><?php echo esc_html(AVBK_Company_Annual::KINDS[$document->document_kind] ?? $document->document_kind); ?></td>
                    <td><a href="<?php echo esc_url(wp_nonce_url(add_query_arg(['action' => 'avbk_company_document', 'company_id' => $company_id, 'document_id' => $document->id], admin_url('admin-post.php')), 'avbk_company_document')); ?>"><?php echo esc_html($document->filename); ?></a></td>
                    <td><?php echo esc_html($document->source_reference); ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
    <?php
}
