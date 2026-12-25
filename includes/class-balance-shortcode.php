<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-document-requests.php';
require_once __DIR__ . '/class-reimbursements.php';
require_once __DIR__ . '/functions-mail.php';

/**
 * [avpvh_bk_balance] — full itemized fee history + running balance, meant
 * to sit right after [avpvh_member_profile] on the profile page (that
 * shortcode's class has no hook to inject into, so this is its own
 * separate shortcode rather than a patch to class-member-profile-form.php).
 *
 * Access mirrors the profile page plus one step further: a viewer sees
 * their own data, or a household/family member's or that household's own
 * partners' (AVPVH_DB::get_extended_household() — one hop wider than the
 * profile form's own get_manageable_members(), e.g. a housemate's
 * boyfriend/girlfriend who isn't blood family and may not even be a full
 * member), or — via ?member_id= — any member if they're bestuur
 * (penningmeester included, since AVPVH_Roles folds officer roles into
 * bestuur) or a real WP admin.
 */
class AVBK_Balance_Shortcode implements AVBK_Component {

    /**
     * Pseudo fee-item id for the "Tegoed" row injected into the table
     * below — a real fee_item.id is always a positive DB auto-increment,
     * so a negative sentinel can never collide with one.
     */
    private const CREDIT_ROW_ID = -1;

    public function register(): void {
        add_shortcode('avpvh_bk_balance', [$this, 'render']);
        add_action('wp_enqueue_scripts', function () {
            // avpvh-members registers 'avpvh-sortable-table' on its own
            // wp_enqueue_scripts callback at priority 5, ahead of this
            // default-priority one — see enqueue_assets() in class-admin.php.
            wp_enqueue_style('avbk-balance', AVBK_PLUGIN_URL . 'assets/balance.css', ['avpvh-sortable-table'], avbk_asset_version('assets/balance.css'));
            wp_enqueue_script('avbk-balance', AVBK_PLUGIN_URL . 'assets/balance.js', ['avpvh-sortable-table'], avbk_asset_version('assets/balance.js'), true);
        });
        add_action('admin_post_avbk_apply_balance_selection', [$this, 'handle_apply_balance_selection']);
    }

    public function render(): string {
        if (!is_user_logged_in()) {
            return '';
        }
        $own_member = avpvh_get_member_by_wp_user(get_current_user_id());
        if (!$own_member) {
            return '';
        }

        $target_id = (int) $own_member->id;
        $requested_id = isset($_GET['member_id']) ? (int) $_GET['member_id'] : 0;

        if ($requested_id && $requested_id !== $target_id) {
            $can_view_any = current_user_can('manage_options') || AVPVH_Roles::current_user_has_role('bestuur');
            $allowed_ids = wp_list_pluck(AVPVH_DB::get_extended_household((int) $own_member->id), 'id');
            if ($can_view_any || in_array($requested_id, array_map('intval', $allowed_ids), true)) {
                $target_id = $requested_id;
            }
            // Otherwise silently fall back to the viewer's own data rather
            // than revealing whether that member_id exists.
        }

        $target_member = AVPVH_DB::get_member($target_id);
        if (!$target_member) {
            return '';
        }

        // "Betaal ook voor" — fold a household/family member's open items
        // into this same view + a single combined QR, for the common
        // real-world case of one bank transfer covering a whole family
        // (see AVBK_Matcher's docblock: "Lidgeld Anna, Bram en Cas").
        // Candidates are $target_member's own household, not
        // the viewer's — the two only differ when bestuur/admin is viewing
        // someone else's page via ?member_id=, and it's that person's
        // household that makes sense to combine with. With avpvh-members
        // 1.0.201+ also adult children elsewhere and their partners; of
        // those only the open items are shown ($payment_only_ids).
        [$household, $payment_only_ids] = self::pay_also_candidates($target_id);
        $requested_also = array_map('intval', (array) ($_GET['also'] ?? []));
        $also_ids = array_values(array_intersect($requested_also, wp_list_pluck($household, 'id')));

        $combined_ids = array_merge([$target_id], $also_ids);
        $combined_members = [$target_id => $target_member];
        foreach ($household as $hm) {
            if (in_array((int) $hm->id, $also_ids, true)) {
                $combined_members[(int) $hm->id] = $hm;
            }
        }
        $show_member_column = count($combined_ids) > 1;

        // A closed year is (by definition) fully settled — hide its items
        // here entirely, from both the itemized list and the totals, so
        // what a member sees always matches what they're shown they owe.
        // Nothing is deleted or locked: AVBK_DB::get_member_balance() and
        // "Alle transacties" (with "toon oudere jaren") still have it all.
        // AVBK_DB::get_member_balance_excluding_closed() is the one shared
        // place this filtering happens — every other spot that shows a
        // member's balance (admin/members-balance.php, class-fee-popup.php)
        // calls it too, so a bug like fee-popup.php once having its own
        // unfiltered copy can't happen again by drifting out of sync here.
        $items = [];
        $total_due = 0.0;
        $total_paid = 0.0;
        foreach ($combined_ids as $mid) {
            $b = AVBK_DB::get_member_balance_excluding_closed($mid);
            $open_only = in_array($mid, $payment_only_ids, true);
            foreach ($b['items'] as $item) {
                if ($open_only && ($item->status === 'waived' || (float) $item->remaining <= 0.005)) {
                    continue;
                }
                $items[] = $item;
                $total_due += $item->status === 'waived' ? 0.0 : (float) $item->amount_due;
                $total_paid += $item->status === 'waived' ? 0.0 : $item->paid;
            }
        }
        $balance = [
            'items'      => $items,
            'total_due'  => round($total_due, 2),
            'total_paid' => round($total_paid, 2),
            'balance'    => round($total_due - $total_paid, 2),
        ];

        // An explicit pay[] selection is used by the treasurer's payment-
        // request link and by the checkboxes below. With no parameter, all
        // open items stay selected, preserving the original whole-balance
        // behavior. IDs are intersected with the already access-checked
        // combined item list, so a crafted URL cannot expose/pay another
        // member's fee item.
        $open_item_ids = array_map(
            fn($item) => (int) $item->id,
            array_values(array_filter($items, fn($item) => $item->status !== 'waived' && $item->remaining > 0.005))
        );
        $has_open_items = (bool) $open_item_ids;

        // Credit (teveel betaald, nog te verrekenen) — always the viewer's
        // own, but (like paying a partner's camp fee) spendable on any open
        // item in this same combined view, own or a household member's: see
        // AVBK_DB::apply_credit(), which checks the fee item's member_id
        // against the credit owner's own AVPVH_DB::get_extended_household().
        // Shown as a negative-amount row in the same table as every other
        // item, selectable with the same checkbox, so verrekenen is just
        // "tick this plus whatever it covers" instead of a separate form —
        // only when there's actually something open (own or combined-in) to
        // net it against; AVBK_QR::remittance_for_balance()/
        // remittance_for_combined() already skip any item (real or this
        // one) with remaining <= 0.005, so a negative row never leaks into
        // the QR description or reference code on its own.
        $available_credit = AVBK_DB::get_total_credit_for_member($target_id);
        // A joint ("en/of") account's leftover is one shared pot that every
        // co-owner independently sees as "their" credit (see
        // AVBK_DB::get_credit_transactions_for_member()) — applying it is
        // already safe (whoever does it first shrinks what the other still
        // sees), but it must stay a deliberate choice: never pre-ticked by
        // default like a solo credit is, and called out by name, so two
        // household members don't each casually "verreken" it via an
        // unrelated QR-update click without realizing it's the same money.
        $credit_coowner_ids = [];
        foreach (AVBK_DB::get_credit_transactions_for_member($target_id) as $credit_row) {
            foreach ($credit_row->shared_with_ids as $coowner_id) {
                $credit_coowner_ids[$coowner_id] = true;
            }
        }
        $credit_coowners = array_filter(array_map(
            fn($id) => AVPVH_DB::get_member($id),
            array_keys($credit_coowner_ids)
        ));
        $credit_item = null;
        if ($available_credit > 0.005 && $target_id === (int) $own_member->id && $has_open_items) {
            $credit_item = (object) [
                'id'              => self::CREDIT_ROW_ID,
                'member_id'       => $target_id,
                'description'     => 'Tegoed (eerder teveel betaald)',
                'type'            => '',
                'category'        => '',
                'activity_id'     => 0,
                'amount_due'      => -$available_credit,
                'paid'            => 0.0,
                'remaining'       => -$available_credit,
                'status'          => 'open',
                'is_estimated'    => 0,
                'estimate_reason' => '',
            ];
        }
        $display_items = $credit_item ? array_merge($items, [$credit_item]) : $items;

        $default_pay_ids = $open_item_ids;
        if ($credit_item) {
            $open_item_ids[] = self::CREDIT_ROW_ID;
            if (!$credit_coowners) {
                $default_pay_ids[] = self::CREDIT_ROW_ID;
            }
        }
        $requested_pay_ids = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) ($_GET['pay'] ?? [])
        ))));
        $selected_pay_ids = isset($_GET['pay'])
            ? array_values(array_intersect($requested_pay_ids, $open_item_ids))
            : $default_pay_ids;
        $selected_items = array_values(array_filter(
            $display_items,
            fn($item) => in_array((int) $item->id, $selected_pay_ids, true)
        ));
        $selected_total = round(array_sum(array_map(fn($item) => (float) $item->remaining, $selected_items)), 2);

        ob_start();
        ?>
        <div class="avbk-balance" id="bijdrage">
            <h2>Financiële zaken &mdash; <?php echo esc_html(avpvh_format_name($target_member)); ?></h2>

            <?php AVBK_Reimbursements::render_member_notices($own_member, $target_member, $requested_id ? add_query_arg('member_id', $target_id, get_permalink()) : (string) get_permalink()); ?>
            <?php AVBK_Document_Requests::render_member_todos($target_member, $requested_id ? add_query_arg('member_id', $target_id, get_permalink()) : (string) get_permalink()); ?>
            <p class="avbk-balance-processed">Betalingen zijn verwerkt tot en met <?php echo esc_html(wp_date('d-m-Y', strtotime(AVBK_DB::get_last_processed_date()))); ?>.</p>
            <?php self::render_received_unassigned(AVBK_DB::get_unassigned_incoming_for_member((int) $target_id), $target_id === (int) $own_member->id); ?>

            <?php if (!empty($_GET['credit_applied'])) : ?>
                <p class="avbk-balance-notice">Tegoed verrekend.</p>
            <?php endif; ?>
            <?php if ($available_credit > 0.005 && $target_id === (int) $own_member->id && !$has_open_items) : ?>
                <p class="avbk-balance-credit">Je hebt <strong>&euro; <?php echo esc_html(number_format($available_credit, 2, ',', '.')); ?> tegoed</strong> (van een eerdere betaling die meer was dan op dat moment openstond). Er staat op dit moment niets open om dit mee te verrekenen.
                <?php if ($credit_coowners) : ?>Dit komt van een rekening die ook op naam staat van <?php echo esc_html(implode(', ', array_map('avpvh_format_name', $credit_coowners))); ?> &mdash; die/diegene ziet dit bedrag ook, het is maar één keer te verrekenen.<?php endif; ?></p>
            <?php endif; ?>
            <?php if ($available_credit > 0.005 && $target_id !== (int) $own_member->id) : ?>
                <p class="avbk-balance-credit"><?php echo esc_html(avpvh_format_name($target_member)); ?> heeft <strong>&euro; <?php echo esc_html(number_format($available_credit, 2, ',', '.')); ?> tegoed</strong> (van een eerdere betaling die meer was dan op dat moment openstond).
                <?php if ($credit_coowners) : ?> Dit komt van een rekening die ook op naam staat van <?php echo esc_html(implode(', ', array_map('avpvh_format_name', $credit_coowners))); ?>.<?php endif; ?>
                Dit lid (of een huisgenoot, via hun eigen overzicht) kan dit zelf verrekenen &mdash; vanuit dit beheerdersoverzicht (via <code>?member_id=</code>) kan het niet worden toegepast.</p>
            <?php endif; ?>
            <?php if ($credit_item && $credit_coowners) : ?>
                <p class="avbk-balance-credit">Het tegoed hieronder komt van een rekening die ook op naam staat van <strong><?php echo esc_html(implode(', ', array_map('avpvh_format_name', $credit_coowners))); ?></strong> &mdash; die/diegene ziet dit bedrag ook op hun eigen overzicht. Het is maar één keer te verrekenen, dus de regel staat hieronder niet automatisch aangevinkt &mdash; stem eerst af wie het gebruikt.</p>
            <?php endif; ?>

            <?php
            $target_book_orders = AVBK_DB::get_book_orders_for_member((int) $target_id);
            $active_target_book_orders = array_values(array_filter($target_book_orders, fn($o) => $o->status !== 'cancelled'));
            if (!empty($active_target_book_orders)) :
                $total_ordered_books = array_sum(array_column($active_target_book_orders, 'quantity'));
                $book_title = get_option('avbk_book_title', 'Doorgraven! - 50 jaar AV Philips van Horne') ?: 'Doorgraven! - 50 jaar AV Philips van Horne';
            ?>
                <div class="avbk-profile-book-card">
                    <div class="avbk-profile-book-content">
                        <span class="avbk-profile-book-icon" aria-hidden="true">&#128214;</span>
                        <div class="avbk-profile-book-text">
                            <strong>Jubileumboek:</strong>
                            Je hebt <strong><?php echo (int) $total_ordered_books; ?> exempla<?php echo (int) $total_ordered_books === 1 ? 'ar' : 'ren'; ?></strong> van <em><?php echo esc_html($book_title); ?></em> besteld.
                            <div class="avbk-profile-book-action">
                                <a href="<?php echo esc_url(home_url('/boek/')); ?>">Bestelling bekijken, opmerking toevoegen of bijbestellen &rarr;</a>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($household) : ?>
                <form method="get" class="avbk-balance-also-form" action="#bijdrage">
                    <?php if ($requested_id) : ?><input type="hidden" name="member_id" value="<?php echo esc_attr($target_id); ?>"><?php endif; ?>
                    <fieldset>
                        <legend>Betaal ook voor:</legend>
                        <?php foreach ($household as $hm) : ?>
                            <label>
                                <input type="checkbox" name="also[]" value="<?php echo esc_attr($hm->id); ?>" <?php checked(in_array((int) $hm->id, $also_ids, true)); ?> onchange="this.form.requestSubmit()">
                                <?php echo esc_html(avpvh_format_name($hm)); ?>
                            </label>
                        <?php endforeach; ?>
                        <noscript><button type="submit" class="button button-small">Toepassen</button></noscript>
                    </fieldset>
                </form>
            <?php endif; ?>

            <div data-avpvh-sortable>
            <div class="avpvh-table-tools">
                <button type="button" class="button button-small avpvh-col-toggle-btn">Kolommen</button>
                <span class="avpvh-col-toggle-panel" hidden></span>
            </div>
            <div class="avpvh-table-wrap">
            <table class="avpvh-sortable-table" data-storage-key="avbk_balance_hidden_cols">
                <thead>
                    <tr>
                        <?php if ($balance['balance'] > 0.005) : ?><th scope="col" data-col="betalen">Betalen</th><?php endif; ?>
                        <?php if ($show_member_column) : ?><th scope="col" data-col="lid" data-filter="select">Lid</th><?php endif; ?>
                        <th scope="col" data-col="omschrijving">Omschrijving</th>
                        <th scope="col" data-col="tarief" class="avpvh-col-optional">Tarief</th>
                        <th scope="col" data-col="aantal" class="avpvh-col-optional">Aantal</th>
                        <th scope="col" data-col="bedrag" data-type="number">Bedrag</th>
                        <th scope="col" data-col="betaald" data-type="number" class="avpvh-col-optional">Betaald</th>
                        <th scope="col" data-col="openstaand" data-type="number">Openstaand</th>
                        <th scope="col" data-col="status" data-filter="select">Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php $credit_refunds = self::credit_refunds_shown(array_values(array_diff($combined_ids, $payment_only_ids))); ?>
                <?php if (!$display_items && !$credit_refunds) : ?>
                    <tr><td colspan="<?php echo ($show_member_column ? 8 : 7) + ($balance['balance'] > 0.005 ? 1 : 0); ?>">Nog geen bijdragen geregistreerd.</td></tr>
                <?php else : foreach ($display_items as $item) :
                    $is_credit_row = (int) $item->id === self::CREDIT_ROW_ID;
                    $status = $is_credit_row
                        ? 'Tegoed'
                        : ($item->status === 'waived' ? 'Kwijtgescholden' : ($item->remaining <= 0.005 ? 'Betaald' : 'Open'));
                    $status_class = $is_credit_row
                        ? 'avbk-status-credit'
                        : ($item->status === 'waived' ? 'avbk-status-waived' : ($item->remaining <= 0.005 ? 'avbk-status-paid' : 'avbk-status-open'));
                    $parts = AVBK_DB::split_fee_description((string) $item->description);
                    $qty = AVBK_DB::fee_item_quantity_label($item);
                    ?>
                    <tr class="<?php echo esc_attr($status_class); ?>">
                        <?php if ($balance['balance'] > 0.005) : ?>
                            <td data-col="betalen">
                                <?php if ($is_credit_row || ($item->status !== 'waived' && $item->remaining > 0.005)) : ?>
                                    <label class="screen-reader-text" for="avbk-pay-<?php echo esc_attr($item->id); ?>"><?php echo esc_html(sprintf('Selecteer %s voor betaling', $parts['base'])); ?></label>
                                    <input type="checkbox" name="pay[]" id="avbk-pay-<?php echo esc_attr($item->id); ?>" value="<?php echo esc_attr($item->id); ?>" form="avbk-balance-payment-selection" <?php checked(in_array((int) $item->id, $selected_pay_ids, true)); ?>>
                                <?php else : ?>&mdash;<?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <?php if ($show_member_column) : ?>
                            <td data-col="lid" class="avbk-cell-wrap-words"><?php echo esc_html(avpvh_format_name($combined_members[(int) $item->member_id] ?? $target_member)); ?></td>
                        <?php endif; ?>
                        <td data-col="omschrijving" class="avbk-col-description">
                            <?php echo esc_html($parts['base']); ?>
                            <?php if (!empty($item->is_estimated)) : ?>
                                <button type="button" class="avbk-estimate-flag" aria-describedby="avbk-estimate-<?php echo esc_attr($item->id); ?>">
                                    <span aria-hidden="true">&#9888;</span><span class="screen-reader-text">Geschat bedrag</span>
                                    <span class="avbk-estimate-tooltip" role="tooltip" id="avbk-estimate-<?php echo esc_attr($item->id); ?>"><?php echo esc_html($item->estimate_reason ?: 'Geschat bedrag.'); ?></span>
                                </button>
                            <?php endif; ?>
                        </td>
                        <td data-col="tarief"><?php echo $parts['label'] !== '' ? esc_html($parts['label']) : '&mdash;'; ?></td>
                        <td data-col="aantal"><?php echo $qty !== '' ? esc_html($qty) : '&mdash;'; ?></td>
                        <td data-col="bedrag" class="avbk-cell-nowrap">&euro; <?php echo esc_html(number_format((float) $item->amount_due, 2, ',', '.')); ?></td>
                        <td data-col="betaald" class="avbk-cell-nowrap">&euro; <?php echo esc_html(number_format((float) $item->paid, 2, ',', '.')); ?></td>
                        <td data-col="openstaand" class="avbk-cell-nowrap">&euro; <?php echo esc_html(number_format((float) $item->remaining, 2, ',', '.')); ?></td>
                        <td data-col="status"><?php echo self::status_cell_html($status, $item); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status_cell_html(). ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                <?php self::render_credit_refund_rows($credit_refunds, $balance['balance'] > 0.005, $show_member_column, $combined_members, $target_member); ?>
                </tbody>
                <tfoot>
                    <?php
                    // One cell per logical column (no colspan) so this row
                    // lines up correctly with thead/tbody regardless of
                    // which columns the visitor has hidden — colspan cells
                    // don't collapse cleanly across columns hidden via
                    // display:none and end up drifting out of alignment.
                    ?>
                    <tr>
                        <?php if ($balance['balance'] > 0.005) : ?><td data-col="betalen"></td><?php endif; ?>
                        <?php if ($show_member_column) : ?><th scope="row" data-col="lid">Totaal</th><?php else : ?><th scope="row" data-col="omschrijving" class="avbk-col-description">Totaal</th><?php endif; ?>
                        <?php if ($show_member_column) : ?><td data-col="omschrijving" class="avbk-col-description"></td><?php endif; ?>
                        <td data-col="tarief" class="avpvh-col-optional"></td>
                        <td data-col="aantal" class="avpvh-col-optional"></td>
                        <td data-col="bedrag"></td>
                        <td data-col="betaald" class="avpvh-col-optional"></td>
                        <td data-col="openstaand" class="avbk-cell-nowrap">&euro; <?php echo esc_html(number_format((float) $balance['balance'], 2, ',', '.')); ?></td>
                        <td data-col="status"></td>
                    </tr>
                </tfoot>
            </table>
            </div>
            </div>
            <?php if ($balance['balance'] > 0.005) : ?>
                <form id="avbk-balance-payment-selection" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="avbk-balance-also-form">
                    <?php wp_nonce_field('avbk_apply_balance_selection'); ?>
                    <input type="hidden" name="action" value="avbk_apply_balance_selection">
                    <input type="hidden" name="redirect_url" value="<?php echo esc_url(get_permalink()); ?>">
                    <input type="hidden" name="member_id" value="<?php echo esc_attr($target_id); ?>">
                    <?php foreach ($also_ids as $also_id) : ?>
                        <input type="hidden" name="also[]" value="<?php echo esc_attr($also_id); ?>">
                    <?php endforeach; ?>
                    <button type="submit" class="button">QR voor selectie bijwerken</button>
                    <span>Geselecteerd: &euro; <?php echo esc_html(number_format($selected_total, 2, ',', '.')); ?></span>
                    <?php if ($credit_item) : ?>
                        <p class="description">Vink je tegoed aan samen met andere posten? Dan wordt het automatisch verrekend; de penningmeester krijgt hier een melding van.</p>
                    <?php endif; ?>
                </form>
                <?php
                if ($show_member_column) {
                    $entries = [];
                    foreach ($selected_items as $item) {
                        $entries[] = ['item' => $item, 'name' => ($combined_members[(int) $item->member_id] ?? $target_member)->first_name];
                    }
                    $qr = AVBK_QR::for_combined_balance($target_id, $selected_total, $entries);
                } else {
                    $qr = AVBK_QR::for_member_balance($target_id, $selected_total, $selected_items);
                }
                ?>
                <?php if ($qr) : ?>
                    <div class="avbk-balance-qr"><?php echo $qr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- server-rendered SVG from chillerlan/php-qrcode, not user input; esc_html() would break the markup. ?></div>
                    <p class="avbk-balance-qr-hint">Gebruik de QR-code met de scanfunctie in je <strong>bankieren-app</strong>, niet met de camera-app, om de betaling klaar te zetten.<br><?php echo esc_html(AVBK_QR::UNSUPPORTED_BANKS_NOTE); ?></p>
                    <?php
                    // Same layout and omschrijving as the payment request mail
                    // (AVBK_Admin::balance_request_mail_html()): only the short
                    // reference code, which is all the matcher needs.
                    $club_iban = trim((string) get_option('avbk_club_iban', ''));
                    $payment_details = [
                        'IBAN'         => $club_iban !== '' ? trim(chunk_split($club_iban, 4, ' ')) : '',
                        'Ten name van' => trim((string) get_option('avbk_club_name', 'Archeologische Vereniging Philips van Horne')),
                        'Bedrag'       => '€ ' . number_format($selected_total, 2, ',', '.'),
                        'Omschrijving' => AVBK_QR::short_reference_code($target_id, array_map(
                            static fn($item) => (int) $item->id,
                            array_filter($selected_items, static fn($item) => $item->status !== 'waived' && $item->remaining > 0.005)
                        )),
                    ];
                    ?>
                    <p class="avbk-balance-qr-ref">Wil je de boeking zelf doen? Overmaken kan naar:</p>
                    <table class="avbk-balance-payment-details">
                        <?php foreach (array_filter($payment_details) as $label => $value) : ?>
                            <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo $label === 'Omschrijving' ? '<strong>' . esc_html($value) . '</strong>' : esc_html($value); ?></td></tr>
                        <?php endforeach; ?>
                    </table>
                    <p>Met dat kenmerk herkennen we je betaling automatisch.</p>
                <?php endif; ?>
            <?php endif; ?>

            <?php
            require_once AVBK_PLUGIN_DIR . 'includes/messages-section.php';
            avbk_render_member_messages(
                $own_member,
                $target_member,
                array_values(array_filter($items, static fn($item) => (int) $item->member_id === $target_id)),
                $requested_id ? add_query_arg('member_id', $target_id, get_permalink()) : (string) get_permalink()
            );
            ?>

            <?php AVBK_Reimbursements::render_member_summary($own_member, $target_member); ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Whom "Betaal ook voor" offers on $target_id's page, without $target_id:
     * their household (AVPVH_DB::get_extended_household()) and, with
     * avpvh-members 1.0.201+ (avpvh_mbrs_payment_family()), also their
     * active children at any age and address and those children's
     * partners, unless one of them turned that off. Only for paying: the
     * second list holds the ids outside the household, of whom only open
     * items are shown. Opening someone's page (?member_id=) and settling
     * credit stay within the household.
     *
     * @return array{0: object[], 1: int[]}
     */
    public static function pay_also_candidates(int $target_id): array {
        $household = AVPVH_DB::get_extended_household($target_id);
        $household_ids = array_map('intval', wp_list_pluck($household, 'id'));
        $family = function_exists('avpvh_mbrs_payment_family') ? (array) avpvh_mbrs_payment_family($target_id) : $household;
        $candidates = array_values(array_filter($family, static fn($m) => is_object($m) && (int) $m->id !== $target_id));
        $payment_only_ids = array_values(array_diff(array_map('intval', wp_list_pluck($candidates, 'id')), $household_ids));
        return [$candidates, $payment_only_ids];
    }

    /**
     * Payments received from a known account but not processed yet: only
     * date and amount (the bank's description holds account numbers, and
     * the suggestion may still change), so nobody pays twice.
     *
     * @param object[] $payments AVBK_DB::get_unassigned_incoming_for_member().
     */
    public static function render_received_unassigned(array $payments, bool $own): void {
        if (!$payments) {
            return;
        }
        $parts = array_map(static fn($tx) => '€ ' . number_format((float) $tx->amount, 2, ',', '.') . ' (' . wp_date('d-m-Y', strtotime((string) $tx->transaction_date)) . ')', $payments);
        $list = count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ' en ' . end($parts) : $parts[0];
        $one = count($payments) === 1;
        ?>
            <p class="avbk-balance-notice avbk-balance-received"><?php echo esc_html(($own ? 'We hebben ' . $list . ' van je ontvangen. ' : 'Er is ' . $list . ' ontvangen. ')
                . ($one ? 'Die betaling is' : 'Die betalingen zijn') . ' nog niet verwerkt, dus hieronder staat het bedrag nog open.'
                . ($own ? ' Je hoeft niet opnieuw te betalen.' : '')); ?></p>
        <?php
    }

    /** The status badge, with the payment date (paid_on_label()) next to it. */
    public static function status_cell_html(string $status, object $item): string {
        $html = '<span class="avbk-status-badge">' . esc_html($status) . '</span>';
        $paid_on = self::paid_on_label($item);
        if ($paid_on !== '') {
            $html .= ' <small class="avbk-paid-date">' . esc_html($paid_on) . '</small>';
        }
        return $html;
    }

    /**
     * The date next to the status of a paid item ("12-12-2026", the badge
     * already says Betaald), or "deels betaald op 12-12-2026" next to Open,
     * from the latest transaction allocated to it; '' when nothing is paid.
     */
    public static function paid_on_label(object $item): string {
        if (empty($item->paid_date) || (float) ($item->paid ?? 0) <= 0.005) {
            return '';
        }
        $date = wp_date('d-m-Y', strtotime((string) $item->paid_date));
        return $item->remaining > 0.005 ? 'deels betaald op ' . $date : $date;
    }

    /**
     * Credit the penningmeester paid back (AVBK_Refunds::add_credit()) to
     * the members in this view, one entry per bank transfer, outside
     * closed years like the rest of the page.
     *
     * @param int[] $member_ids
     * @return array<string, object> Each with ->member_id, ->transaction_date, ->amount.
     */
    private static function credit_refunds_shown(array $member_ids): array {
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        $shown = [];
        foreach ($member_ids as $member_id) {
            foreach (AVBK_DB::get_credit_refunds_for_member((int) $member_id) as $refund) {
                if ((int) substr((string) $refund->transaction_date, 0, 4) <= $closed_through_year) {
                    continue;
                }
                $key = $refund->transaction_id . '-' . $refund->member_id;
                $shown[$key] ??= (object) ['member_id' => (int) $refund->member_id, 'transaction_date' => $refund->transaction_date, 'amount' => 0.0];
                $shown[$key]->amount = round($shown[$key]->amount + (float) $refund->amount, 2);
            }
        }
        return $shown;
    }

    /**
     * "Tegoed terugbetaald" rows: informational, never selectable and not
     * in the total (the credit they paid back was never in it either).
     *
     * @param object[] $refunds credit_refunds_shown()
     * @param array<int, object> $combined_members
     */
    private static function render_credit_refund_rows(array $refunds, bool $has_pay_column, bool $show_member_column, array $combined_members, object $target_member): void {
        foreach ($refunds as $refund) : ?>
                    <tr class="avbk-status-paid avbk-refund-row">
                        <?php if ($has_pay_column) : ?><td data-col="betalen">&mdash;</td><?php endif; ?>
                        <?php if ($show_member_column) : ?>
                            <td data-col="lid" class="avbk-cell-wrap-words"><?php echo esc_html(avpvh_format_name($combined_members[$refund->member_id] ?? $target_member)); ?></td>
                        <?php endif; ?>
                        <td data-col="omschrijving" class="avbk-col-description">Tegoed terugbetaald (<?php echo esc_html(wp_date('d-m-Y', strtotime((string) $refund->transaction_date))); ?>)</td>
                        <td data-col="tarief">&mdash;</td>
                        <td data-col="aantal">&mdash;</td>
                        <td data-col="bedrag" class="avbk-cell-nowrap">&mdash;</td>
                        <td data-col="betaald" class="avbk-cell-nowrap">&minus;&euro; <?php echo esc_html(number_format((float) $refund->amount, 2, ',', '.')); ?></td>
                        <td data-col="openstaand" class="avbk-cell-nowrap">&mdash;</td>
                        <td data-col="status"><span class="avbk-status-badge">Terugbetaald</span></td>
                    </tr>
        <?php endforeach;
    }

    /**
     * The balance page's single "QR voor selectie bijwerken" form posts
     * here with whatever was checked. Most submissions are a plain
     * selection update (no DB change — just which items the QR/total
     * below should reflect), but when the synthetic "Tegoed" row
     * (self::CREDIT_ROW_ID) is among the checked ids, this also applies
     * that credit — oldest-transaction-first via AVBK_DB::apply_credit_fifo()
     * — to the other checked, still-open items before redirecting, so
     * ticking the credit row alongside what it should cover is itself the
     * "verrekenen" action. Always the logged-in member's own credit, but —
     * same as paying a partner's camp fee — spendable on their own items or
     * a household member's checked-in-via-"Betaal ook voor" items alike;
     * AVBK_DB::apply_credit() independently re-checks that household
     * membership itself. The penningmeester gets a mailtje whenever credit
     * was actually applied, same as the self-service flow this replaces.
     */
    public function handle_apply_balance_selection(): void {
        check_admin_referer('avbk_apply_balance_selection');
        if (!is_user_logged_in()) {
            wp_die('Je moet ingelogd zijn.', 'Fout', ['response' => 403]);
        }
        $redirect_url = esc_url_raw(wp_unslash($_POST['redirect_url'] ?? '')) ?: home_url('/');
        $own_member = avpvh_get_member_by_wp_user(get_current_user_id());
        if (!$own_member) {
            wp_safe_redirect($redirect_url);
            exit;
        }

        $member_id = (int) ($_POST['member_id'] ?? $own_member->id);
        $also_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['also'] ?? [])))));
        $requested_pay_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['pay'] ?? [])))));
        $credit_selected = in_array(self::CREDIT_ROW_ID, $requested_pay_ids, true);
        $real_pay_ids = array_values(array_filter($requested_pay_ids, fn($id) => $id !== self::CREDIT_ROW_ID));

        $applied_total = 0.0;
        $applied_count = 0;
        if ($credit_selected) {
            // Same household boundary as the "Betaal ook voor" picker
            // (AVPVH_DB::get_extended_household()) — a parent's leftover
            // credit can settle a partner's or housemate's checked item
            // too, not just the credit owner's own, exactly like paying a
            // partner's camp fee already works. $also_ids is re-validated
            // against the credit owner's own real household rather than
            // trusted from the POST, same as render() does for $target_id.
            $household = AVPVH_DB::get_extended_household((int) $own_member->id);
            $allowed_also_ids = array_values(array_intersect($also_ids, wp_list_pluck($household, 'id')));
            $combined_ids = array_merge([(int) $own_member->id], $allowed_also_ids);
            $combined_open_items = [];
            foreach ($combined_ids as $mid) {
                $b = AVBK_DB::get_member_balance_excluding_closed((int) $mid);
                foreach ($b['items'] as $item) {
                    if (in_array((int) $item->id, $real_pay_ids, true) && $item->status !== 'waived' && (float) $item->remaining > 0.005) {
                        $combined_open_items[] = $item;
                    }
                }
            }
            foreach ($combined_open_items as $item) {
                $available = AVBK_DB::get_total_credit_for_member((int) $own_member->id);
                if ($available <= 0.005) {
                    break;
                }
                $applied = AVBK_DB::apply_credit_fifo((int) $own_member->id, (int) $item->id, min($available, (float) $item->remaining));
                if ($applied > 0.005) {
                    $applied_total = round($applied_total + $applied, 2);
                    $applied_count++;
                }
            }
            if ($applied_total > 0.005) {
                $to = avbk_role_email('penningmeester');
                $subject = sprintf('[AV-PvH] %s heeft tegoed verrekend', avpvh_format_name($own_member));
                $body = sprintf(
                    "%s heeft zelf € %s tegoed verrekend met %d openstaande post(en).\n\nOverzicht: %s",
                    avpvh_format_name($own_member),
                    number_format($applied_total, 2, ',', '.'),
                    $applied_count,
                    admin_url('admin.php?page=avbk-members&member_id=' . $own_member->id)
                );
                avbk_mail('treasurer_notice', (int) $own_member->id, $to, $subject, $body);
            }
        }

        $redirect = add_query_arg(array_filter([
            'member_id' => $member_id,
            'also'      => $also_ids ?: null,
            'pay'       => $real_pay_ids ?: null,
        ]), $redirect_url);
        if ($applied_total > 0.005) {
            $redirect = add_query_arg('credit_applied', '1', $redirect);
        }
        wp_safe_redirect($redirect . '#bijdrage');
        exit;
    }
}
