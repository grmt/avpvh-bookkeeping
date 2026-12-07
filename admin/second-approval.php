<?php
defined('ABSPATH') || exit;

/** Renders the admin/second-approval.php page. */
function avbk_render_second_approval(): void {
if (!current_user_can('manage_options') && !AVPVH_Roles::current_user_has_role('penningmeester')) {
    wp_die('Geen toegang.');
}

$closed_through_year = (int) get_option('avbk_closed_through_year', 0);
$show_all_years = !empty($_GET['show_all_years']);
$pending = AVBK_DB::get_transactions_pending_second_approval($show_all_years || !$closed_through_year ? 0 : $closed_through_year + 1);
$current_user_id = get_current_user_id();
?>
<div class="wrap">
    <h1>Tweede controle</h1>
    <p class="description">Vier-ogen-principe: elke gekoppelde betaling moet, naast degene die 'm heeft bevestigd, ook door een <strong>andere</strong> persoon worden goedgekeurd. Dit verandert niets aan de betaling zelf &mdash; die is al verwerkt.</p>
    <?php avbk_render_second_approval_closed_years($closed_through_year, $show_all_years); ?>

    <?php if (isset($_GET['approved'])) : ?>
        <div class="notice notice-success is-dismissible"><p>Goedgekeurd.</p></div>
    <?php endif; ?>
    <?php if (isset($_GET['approve_error'])) : ?>
        <div class="notice notice-error is-dismissible"><p>Kon niet goedkeuren &mdash; waarschijnlijk ben jij zelf degene die deze betaling heeft bevestigd.</p></div>
    <?php endif; ?>
    <?php if (isset($_GET['reverted'])) : ?>
        <div class="notice notice-success is-dismissible"><p>Teruggezet naar "Te controleren" &mdash; de toewijzing is ongedaan gemaakt.</p></div>
    <?php endif; ?>

    <h2>Wachten op tweede akkoord (<?php echo esc_html(count($pending)); ?>)</h2>
    <?php if (!$pending) : ?>
        <p>Niets wachtend op een tweede akkoord.</p>
    <?php else : foreach ($pending as $tx) : ?>
        <?php avbk_render_second_approval_card($tx, $current_user_id, $show_all_years); ?>
        <hr>
    <?php endforeach; endif; ?>
</div>
<?php
}

/** Notice about hidden closed years. */
function avbk_render_second_approval_closed_years($closed_through_year, $show_all_years): void {
    if ($closed_through_year) : ?>
        <p class="description">
            <?php if ($show_all_years) : ?>
                Toont ook betalingen tot en met <?php echo esc_html($closed_through_year); ?> (afgesloten).
                <a href="<?php echo esc_url(remove_query_arg('show_all_years')); ?>">Verberg afgesloten jaren</a>.
            <?php else : ?>
                Betalingen tot en met <?php echo esc_html($closed_through_year); ?> zijn afgesloten en worden hier verborgen.
                <a href="<?php echo esc_url(add_query_arg('show_all_years', '1')); ?>">Toon oudere jaren</a>.
            <?php endif; ?>
        </p>
    <?php endif; ?>
<?php
}

/** One payment awaiting second approval, with its allocations and forms. */
function avbk_render_second_approval_card($tx, $current_user_id, $show_all_years): void {
    $confirmer = $tx->confirmed_by ? get_userdata((int) $tx->confirmed_by) : null;
    $is_own = $tx->confirmed_by && (int) $tx->confirmed_by === $current_user_id;
    $allocations = AVBK_DB::get_allocations_for_transaction((int) $tx->id);
    $allocated = 0.0;
    foreach ($allocations as $a) {
        $allocated += (float) $a->amount;
    }
    $shortfall = $tx->direction === 'in' ? round((float) $tx->amount - $allocated, 2) : 0.0;
?><div class="avbk-review-row" id="tx-<?php echo esc_attr($tx->id); ?>"<?php echo $shortfall > 0.005 ? ' style="background:#fcf0f1"' : ''; ?>>
            <table class="wp-list-table widefat striped" style="max-width:700px">
                <tbody>
                    <tr><th>Excel regel</th><td><?php echo $tx->source_row ? esc_html($tx->source_row) : '&mdash;'; ?></td></tr>
                    <tr><th>Import</th><td>
                        <?php avbk_render_second_approval_import($tx); ?>
                    </td></tr>
                    <tr><th>Datum</th><td><a href="<?php echo esc_url(add_query_arg(['page' => 'avbk-transactions', 'show_all_years' => '1'], admin_url('admin.php')) . '#tx-' . (int) $tx->id); ?>"><?php echo esc_html(wp_date('d-m-Y', strtotime($tx->transaction_date))); ?> (#<?php echo esc_html((int) $tx->id); ?>)</a></td></tr>
                    <tr><th>Bedrag</th><td>&euro; <?php echo esc_html(number_format((float) $tx->amount, 2, ',', '.')); ?></td></tr>
                    <tr><th>Naam</th><td><?php echo esc_html($tx->counterparty_name); ?></td></tr>
                    <tr><th>Omschrijving</th><td><?php echo AVBK_Matcher::format_description_html(AVBK_Matcher::strip_name_field($tx->description)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_description_html() esc_html()'s the raw text first, then only wraps already-safe hardcoded labels in <strong>. ?></td></tr>
                    <tr><th>Bevestigd door</th><td><?php echo $confirmer ? esc_html($confirmer->display_name) : '&mdash; (automatisch bij import, of van vóór deze functie)'; ?></td></tr>
                    <?php if ($tx->direction === 'out') : ?>
                    <tr><th>Verantwoording</th><td>
                        <?php avbk_render_second_approval_refunds($tx); ?>
                    </td></tr>
                    <?php else : ?>
                    <tr><th>Toegewezen aan</th><td>
                        <?php avbk_render_second_approval_allocations($allocations, $shortfall, $tx, $allocated); ?>
                    </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php avbk_render_second_approval_actions($is_own, $tx, $show_all_years); ?>
        </div>
<?php
}

/** The import batch a payment came from. */
function avbk_render_second_approval_import($tx): void {
    if ($tx->import_batch_id) : ?>
                            <a href="<?php echo esc_url(add_query_arg(['page' => 'avbk-import'], admin_url('admin.php'))); ?>">#<?php echo esc_html($tx->import_batch_id); ?></a>
                            <?php if (!empty($tx->import_uploaded_at)) : ?> &mdash; <?php echo esc_html(wp_date('d-m-Y', strtotime($tx->import_uploaded_at))); ?><?php endif; ?>
                            <?php if (!empty($tx->import_filename)) : ?><br><span class="description"><?php echo esc_html($tx->import_filename); ?></span><?php endif; ?>
                        <?php else : ?>&mdash;<?php endif; ?>
<?php
}

/** The fee items an outgoing transaction refunds, with what was paid for each. */
function avbk_render_second_approval_refunds($tx): void {
    $refunds = AVBK_DB::get_refunds_for_transaction((int) $tx->id);
    $expense = AVBK_DB::get_expense_for_transaction((int) $tx->id);
    if ($expense) {
        echo esc_html(AVBK_Expenses::summary($expense));
        if ($expense->document_path !== '') {
            echo ' (<a href="' . esc_url(AVBK_Expenses::document_url($expense)) . '" target="_blank" rel="noopener">document</a>)';
        }
        if (!empty($expense->dispute_id)) {
            echo ' (<a href="' . esc_url(AVBK_Expenses::dispute_url((int) $expense->dispute_id)) . '">bericht #' . esc_html((int) $expense->dispute_id) . '</a>)';
        }
        echo '<br>';
    }
    if (!$refunds && !$expense) {
        echo '&mdash;';
        return;
    }
    foreach ($refunds as $refund) {
        echo 'Terugbetaling: ';
        $member = AVPVH_DB::get_member((int) $refund->member_id);
        $fee_item = $refund->fee_item_id ? AVBK_DB::get_fee_item((int) $refund->fee_item_id) : null;
        $origin = $fee_item
            ? ' (betaald: € ' . number_format(AVBK_DB::get_fee_item_paid((int) $refund->fee_item_id), 2, ',', '.') . ')'
            : ' (uit tegoed van transactie #' . (int) $refund->credit_transaction_id . ')';
        echo esc_html(
            ($member ? avpvh_format_name($member, 'list') : 'onbekend lid')
            . ($fee_item ? ' — ' . $fee_item->description : ' — tegoed')
            . ': € ' . number_format((float) $refund->amount, 2, ',', '.')
            . $origin
        );
        echo '<br>';
    }
}

/** Allocations of a payment, with a warning when it is not fully allocated. */
function avbk_render_second_approval_allocations($allocations, $shortfall, $tx, $allocated): void {
    if (!$allocations) : ?>
                            &mdash;
                        <?php else : foreach ($allocations as $a) :
                            $member = AVPVH_DB::get_member((int) $a->member_id);
                            $fee_item = AVBK_DB::get_fee_item((int) $a->fee_item_id);
                            ?>
                            <?php echo esc_html(($member ? avpvh_format_name($member, 'list') : 'onbekend lid') . ($fee_item ? ' — ' . $fee_item->description : '') . ': € ' . number_format((float) $a->amount, 2, ',', '.')); ?><br>
                        <?php endforeach; endif; ?>
                        <?php if ($shortfall > 0.005) :
                            $transactions_url = add_query_arg(['page' => 'avbk-transactions', 'show_all_years' => '1'], admin_url('admin.php')) . '#tx-' . (int) $tx->id;
                            ?>
                            <a href="<?php echo esc_url($transactions_url); ?>" style="color:#a00">&euro; <?php echo esc_html(number_format($allocated, 2, ',', '.')); ?> van &euro; <?php echo esc_html(number_format((float) $tx->amount, 2, ',', '.')); ?> &mdash; niet volledig toegewezen (verschil: &euro; <?php echo esc_html(number_format($shortfall, 2, ',', '.')); ?>)</a>
                        <?php endif; ?>
<?php
}

/** Approve and revert forms of a payment awaiting second approval. */
function avbk_render_second_approval_actions($is_own, $tx, $show_all_years): void {
    if ($is_own) : ?>
                <p class="description">Jij hebt deze betaling zelf bevestigd &mdash; een andere penningmeester/bestuurslid moet 'm goedkeuren.</p>
            <?php else : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                    <?php wp_nonce_field('avbk_second_approve_transaction'); ?>
                    <input type="hidden" name="action" value="avbk_second_approve_transaction">
                    <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                    <?php submit_button('Akkoord', 'primary', 'submit', false); ?>
                </form>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                <?php wp_nonce_field('avbk_revert_transaction_to_review'); ?>
                <input type="hidden" name="action" value="avbk_revert_transaction_to_review">
                <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                <?php if ($show_all_years) : ?><input type="hidden" name="show_all_years" value="1"><?php endif; ?>
                <?php if ($tx->direction === 'out') : ?>
                    <?php submit_button('Verantwoording ongedaan maken', 'secondary', 'submit', false, ['onclick' => "return confirm('Deze verantwoording ongedaan maken? De betaling komt weer bij Uitgaven te staan.');"]); ?>
                <?php else : ?>
                    <?php submit_button('Terugzetten voor correctie', 'secondary', 'submit', false, ['onclick' => "return confirm('Toewijzing ongedaan maken en terugzetten naar \\'Te controleren\\'?');"]); ?>
                <?php endif; ?>
            </form>
<?php
}
