<?php
defined('ABSPATH') || exit;

function avbk_member_select(string $name, array $members, int $selected_id = 0): void {
    $selected_label = '';
    if ($selected_id) {
        foreach ($members as $m) {
            if ((int) $m->id === $selected_id) {
                $selected_label = avpvh_format_name($m, 'list');
                break;
            }
        }
    }
    ?>
    <div class="avbk-member-combo">
        <input type="hidden" name="<?php echo esc_attr($name); ?>" class="avbk-member-combo-value" value="<?php echo esc_attr($selected_id ?: ''); ?>">
        <input type="text" class="avbk-member-combo-input" autocomplete="off" placeholder="&mdash; kies lid &mdash;" value="<?php echo esc_attr($selected_label); ?>" aria-label="Selecteer lid">
        <div class="avbk-member-combo-list" hidden></div>
    </div>
    <a href="<?php echo esc_url($selected_id ? AVBK_DB::member_edit_url($selected_id) : '#'); ?>" target="_blank" class="avbk-detail-member-link"<?php echo $selected_id ? '' : ' style="display:none"'; ?>>bewerk lid</a>
    <?php
}

/** "bedrag bewerken" behind a row's amount: the member's balance page, where the post's amount can be changed. */
function avbk_member_balance_link(int $selected_id = 0): void {
    ?><a href="<?php echo esc_url($selected_id ? add_query_arg(['page' => 'avbk-members', 'member_id' => $selected_id], admin_url('admin.php')) : '#'); ?>" target="_blank" class="avbk-detail-member-balance-link"<?php echo $selected_id ? '' : ' style="display:none"'; ?>>bedrag bewerken</a><?php
}

/**
 * $recent_activities: concrete avm_activities rows (id/name/year) from the
 * past two years, one per Contributie/Kamp/Congres instance — value
 * "a<id>", matched unambiguously against that one activiteit's own open fee
 * item. $other_type_names: everything else (Drank/Eten/.../Overig), not
 * tied to a dated activiteit — value is the bare type name, and creates a
 * brand new one-off regel instead of matching an existing one.
 */
function avbk_activity_select(string $name, array $recent_activities, array $other_type_names, string $selected = '', int $member_id = 0): void {
    ?>
    <select name="<?php echo esc_attr($name); ?>" class="avbk-activity-select" aria-label="Selecteer activiteit of bestelling">
        <option value="">&mdash; activiteit of bestelling &mdash;</option>
        <?php
        $open_fee_items = $member_id ? AVBK_DB::get_payable_fee_items_for_member($member_id) : [];
        $selected_fee_shown = false;
        if ($open_fee_items) :
            [$order_items, $other_items] = avbk_split_order_items($open_fee_items);
            ?>
            <?php $selected_fee_shown = avbk_activity_select_fee_group($order_items, 'Openstaande bestellingen', 'avbk-member-open-orders-group', 'Bestelling #', $selected) || $selected_fee_shown; ?>
            <?php $selected_fee_shown = avbk_activity_select_fee_group($other_items, 'Openstaande posten lid', 'avbk-member-open-fees-group', 'Post #', $selected) || $selected_fee_shown; ?>
        <?php endif; ?>
        <?php avbk_activity_select_missing_fee_option($selected_fee_shown, $selected); ?>
        <?php if ($recent_activities) : ?>
        <optgroup label="Activiteiten">
            <?php foreach ($recent_activities as $a) :
                $value = 'a' . $a->id;
                ?>
                <option value="<?php echo esc_attr($value); ?>" <?php selected($selected, $value); ?>>
                    <?php echo esc_html($a->name . ' (' . $a->year . ')'); ?>
                </option>
            <?php endforeach; ?>
        </optgroup>
        <?php endif; ?>
        <optgroup label="Overig">
            <?php foreach ($other_type_names as $type_name) : ?>
                <option value="<?php echo esc_attr($type_name); ?>" <?php selected($selected, $type_name); ?>>
                    <?php echo esc_html($type_name); ?>
                </option>
            <?php endforeach; ?>
        </optgroup>
    </select>
    <?php
}

/** The selected item when it is no longer among the member's open items. */
function avbk_activity_select_missing_fee_option($selected_fee_shown, $selected): void {
    if (!$selected_fee_shown && preg_match('/^f(\d+)$/', $selected, $fee_match)) :
            $exact_item = AVBK_DB::get_fee_item((int) $fee_match[1]);
            $is_order = $exact_item && in_array($exact_item->category ?? '', ['tshirt', 'book'], true);
            $prefix = $is_order ? 'Bestelling #' : 'Post #';
            $desc = $exact_item->description ?? ($is_order ? 'Ontbrekende bestelling' : 'Ontbrekende post');
            ?>
            <option value="<?php echo esc_attr($selected); ?>" selected>
                <?php echo esc_html($prefix . $fee_match[1] . ' — ' . $desc); ?>
            </option>
        <?php endif; ?>
<?php
}

/**
 * Splits fee items into merchandise orders (T-shirt, book) and the rest.
 *
 * @return array{0: object[], 1: object[]}
 */
function avbk_split_order_items(array $fee_items): array {
    $order_items = [];
    $other_items = [];
    foreach ($fee_items as $ofi) {
        if (in_array($ofi->category ?? '', ['tshirt', 'book'], true)) {
            $order_items[] = $ofi;
        } else {
            $other_items[] = $ofi;
        }
    }
    return [$order_items, $other_items];
}

/**
 * One optgroup of a member's open orders or open items. Returns whether the
 * selected value was among them.
 */
function avbk_activity_select_fee_group(array $items, string $group_label, string $group_class, string $prefix, string $selected): bool {
    if (!$items) {
        return false;
    }
    $selected_fee_shown = false;
    ?>
            <optgroup label="<?php echo esc_attr($group_label); ?>" class="<?php echo esc_attr($group_class); ?>">
                <?php foreach ($items as $ofi) :
                    $val = 'f' . $ofi->id;
                    if ($selected === $val) {
                        $selected_fee_shown = true;
                    }
                    $rem = AVBK_DB::get_fee_item_remaining($ofi);
                    $label = $prefix . $ofi->id . ' — ' . $ofi->description . ' (open: € ' . number_format($rem, 2, ',', '.') . ')';
                    ?>
                    <option value="<?php echo esc_attr($val); ?>" <?php selected($selected, $val); ?>>
                        <?php echo esc_html($label); ?>
                    </option>
                <?php endforeach; ?>
            </optgroup>
            <?php
    return $selected_fee_shown;
}

/**
 * One row's "detail" — the live fragments (age/nights, estimated-amount
 * warning) shown next to its amount. A concrete avm_activities pick
 * ("a<id>") gets the full tarief-based detail (bedrag + age/nights); a
 * one-off category (Drank, Weekend, Overig, ...) has no tarief to compute
 * from, but still gets the member's scholier/student status as a hint —
 * see AVBK_DB::get_member_status_detail().
 */
function avbk_row_detail(array $row): ?array {
    $member_id = (int) ($row['member_id'] ?? 0);
    if (!$member_id) {
        return null;
    }
    $activity = (string) ($row['activity'] ?? '');
    if (preg_match('/^f(\d+)$/', $activity, $m)) {
        $item = AVBK_DB::get_fee_item((int) $m[1]);
        $closed_year = (int) get_option('avbk_closed_through_year', 0);
        $payable = $item && (int) $item->member_id === $member_id && $item->status === 'open'
            && (!$closed_year || AVBK_DB::fee_item_book_year($item) > $closed_year);
        return [
            'share' => $payable ? max(0, AVBK_DB::get_fee_item_remaining($item)) : 0.0,
            'found' => true,
            'fragments_html' => esc_html($item ? 'Boekjaar ' . AVBK_DB::fee_item_book_year($item) . ' — bestaande post #' . $item->id : 'Post bestaat niet meer.'),
            'estimated_text' => '', 'estimated_warning' => false,
        ];
    }
    if (preg_match('/^a(\d+)$/', $activity, $m)) {
        return AVBK_DB::get_member_fee_detail_for_activity($member_id, (int) $m[1]);
    }
    return AVBK_DB::get_member_status_detail($member_id);
}

/** Renders the admin/review-queue.php page. */
function avbk_render_review_queue(): void {
if (!current_user_can('manage_options') && !AVPVH_Roles::current_user_has_role('penningmeester')) {
    wp_die('Geen toegang.');
}

$review_order = get_user_meta(get_current_user_id(), 'avbk_review_order', true) === 'desc' ? 'desc' : 'asc';
$closed_through_year = (int) get_option('avbk_closed_through_year', 0);
$show_all_years = !empty($_GET['show_all_years']);
$queue = AVBK_DB::get_review_queue($review_order, $show_all_years || !$closed_through_year ? 0 : $closed_through_year + 1);
// A duplicate payment is, in practice, always close in time to the
// original — going back to December of last year (not just this year) is
// a buffer for an original that landed right at the turn of the year,
// without dragging in the club's entire multi-year transaction history as
// noise to scroll/filter through.
$duplicate_cutoff = ((int) current_time('Y') - 1) . '-12-01';
$duplicate_candidates = array_values(array_filter(
    AVBK_DB::get_transactions(),
    fn($candidate) => $candidate->direction === 'in' && empty($candidate->duplicate_of)
        && $candidate->transaction_date >= $duplicate_cutoff
));
$duplicate_involved = AVBK_DB::get_members_involved_in_transactions(array_map(static fn($c) => (int) $c->id, $duplicate_candidates));
$all_members = AVBK_DB::get_payable_members();

// Rendered inline on the transaction's own row below (not as a page-top
// banner) — a treasurer scrolling through a long queue shouldn't have to
// jump back up top to read why confirming just failed, then scroll back
// down again to actually fix it.
$confirm_failed_tx_id = isset($_GET['confirm_failed']) ? (int) ($_GET['confirm_failed_tx'] ?? 0) : 0;
$confirm_errors = $confirm_failed_tx_id ? get_transient('avbk_confirm_errors_' . get_current_user_id()) : null;
if ($confirm_failed_tx_id) {
    delete_transient('avbk_confirm_errors_' . get_current_user_id());
}

// Every regel picks its own activiteit — no transactie-brede "Type" meer.
// Contributie/Kamp/Congres (AVBK_DB::activity_fee_type_map()'s keys) match
// against an existing, already-generated bijdrage-regel — but "Kamp" alone
// is ambiguous once there's more than one kamp in the list (this year's,
// last year's, ...), so the dropdown offers the concrete, dated activiteit
// ("Kamp Zonneveld (2026)") instead of the bare type; picking one matches
// unambiguously via that activiteit's own id. Recent = the past two years,
// since older activiteiten are already settled and just clutter the list.
// Every other type name (Drank, Eten, Weekend, ..., Overig) isn't tied to
// a specific dated activiteit at all — it creates a brand new, already-paid
// regel on the spot instead, same as before.
$fee_type_map = AVBK_DB::activity_fee_type_map();
$recent_activity_cutoff_year = (int) current_time('Y') - 1;
$recent_activities = array_values(array_filter(
    AVPVH_DB::get_activities(),
    fn($a) => (int) $a->year >= $recent_activity_cutoff_year
));
$other_activity_type_names = array_values(array_diff(
    wp_list_pluck(AVPVH_DB::get_activity_types(), 'name'),
    array_keys($fee_type_map)
));
$other_activity_type_names[] = 'Overig'; // fixed fallback (auto-vult de omschrijving met de bank-omschrijving), niet uit de tabel
// fixed fallback for "Markeer rest als schenking" (review-queue.js) — a
// real category, not just a free-text label, so it's counted by
// AVBK_DB::get_total_donations() and the "Schenking"-filter on Alle
// transacties (incident 2026-10-19: used to fall into the generic
// "Anders"-categorie and was invisible in both places).
$other_activity_type_names[] = 'Schenking';
$context = compact('all_members', 'recent_activities', 'other_activity_type_names', 'confirm_failed_tx_id', 'confirm_errors', 'duplicate_candidates', 'duplicate_involved');


?>
<?php avbk_render_review_config($all_members, $duplicate_candidates); ?>
<div class="wrap">
    <h1>Te controleren transacties<?php if (!empty($queue)) : ?> (<?php echo esc_html(count($queue)); ?>)<?php endif; ?></h1>

    <?php avbk_render_review_closed_years($closed_through_year, $show_all_years); ?>

    <?php avbk_render_review_order_form($review_order); ?>

    <?php avbk_render_review_queue_notices($confirm_failed_tx_id); ?>

    <?php if ($queue) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:1rem">
            <?php wp_nonce_field('avbk_recompute_suggestions'); ?>
            <input type="hidden" name="action" value="avbk_recompute_suggestions">
            <button type="submit" class="button button-small">Suggesties opnieuw berekenen</button>
            <span class="description">Gebruik dit na een verbetering aan de koppel-logica &mdash; werkt de suggesties hieronder bij zonder het bankbestand opnieuw te hoeven uploaden. Een opgeslagen concept blijft ongewijzigd.</span>
        </form>
        <p class="description">Tip: klik op "bewerk lid" om iemands gegevens (o.a. scholier/student-status, geboortedatum) te wijzigen, of op de inschrijvingsgegevens ("inschrijving: ... nachten") om de overnachtingen van een kamp te wijzigen.</p>
    <?php else : ?>
        <p>Niets te controleren &mdash; alles is automatisch gekoppeld of er is nog niets geïmporteerd.</p>
    <?php endif; ?>

    <?php foreach ($queue as $tx) : ?>
        <?php avbk_render_review_card($tx, $context); ?>
    <?php endforeach; ?>
</div>
<?php
}

/**
 * One transaction in the review queue: header, the split rows to confirm and
 * the ignore/duplicate forms.
 *
 * @param array<string, mixed> $context $all_members, $recent_activities, $other_activity_type_names, $confirm_failed_tx_id, $confirm_errors.
 */
function avbk_render_review_card(object $tx, array $context): void {
    ['confirm_failed_tx_id' => $confirm_failed_tx_id, 'confirm_errors' => $confirm_errors] = $context;
    $select_lists = array_intersect_key($context, array_flip(['all_members', 'recent_activities', 'other_activity_type_names']));
    $suggested_ids = array_filter(array_map('intval', explode(',', $tx->suggested_member_ids)));
    $suggested_types = array_values(array_filter(explode(',', $tx->suggested_type))); // activiteit-namen, bijv. ['Kamp','Contributie']
    $draft = AVBK_DB::get_transaction_draft((int) $tx->id);
    $exact_review = AVBK_Import::get_exact_reference_review((string) $tx->description);

    if ($draft !== null) {
        // A saved concept is a deliberate choice — never silently
        // replaced by a fresh suggestion computation.
        $rows = $draft;
    } elseif ($exact_review['ids']) {
        $rows = $exact_review['rows'];
    } else {
        [$rows, $suggested_ids, $suggested_types] = avbk_review_suggested_rows($tx, $suggested_ids);
    }

?><div class="avbk-review-row" id="tx-<?php echo esc_attr($tx->id); ?>">
            <?php avbk_render_review_header($tx, $suggested_ids, $suggested_types, $draft); ?>
            <?php avbk_render_review_confirm_errors($tx, $confirm_failed_tx_id, $confirm_errors); ?>
            <div class="avbk-review-bank">
                <span class="avbk-review-label">Omschrijving bij de bank</span>
                <?php echo AVBK_Matcher::format_description_html(AVBK_Matcher::strip_name_field($tx->description)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_description_html() esc_html()'s the raw text first (see its own docblock), then only wraps already-safe hardcoded labels in <strong>. ?>
            </div>

            <?php $clean_tx_description = AVBK_Matcher::extract_beneficiary_text($tx->description) ?: $tx->description; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="avbk-review-form" data-tx-amount="<?php echo esc_attr(number_format((float) $tx->amount, 2, '.', '')); ?>" data-tx-description="<?php echo esc_attr($clean_tx_description); ?>">
                <?php wp_nonce_field('avbk_transaction_row'); ?>
                <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                <?php avbk_render_review_exact_notice($exact_review, $tx, $draft); ?>

                <h3 class="avbk-review-step">Waar hoort deze betaling bij?</h3>
                <p class="avbk-review-help">Kies per regel het lid en de post. Het bedrag staat op wat er nog openstaat; samen moeten de regels de hele betaling dekken. Betaalt iemand voor meer posten of personen, voeg dan een regel toe.</p>
                <?php ob_start(); $already_paid = false; ?>
                <?php foreach ($rows as $row) : ?>
                    <?php $already_paid = avbk_render_review_split_row($row, $select_lists) || $already_paid; ?>
                <?php endforeach; ?>
                <?php $split_rows_html = (string) ob_get_clean(); ?>
                <?php if ($already_paid) : ?>
                    <div class="notice notice-warning inline avbk-review-already-paid">
                        <p><strong>Deze post is al betaald</strong> via een andere transactie (zie hieronder). Is dit een tweede betaling van hetzelfde? Kies dan onderaan <em>Dubbele betaling</em>. Hoort het geld bij iets anders, kies dan een andere post.</p>
                    </div>
                <?php endif; ?>

                <table class="avbk-review-split">
                    <thead><tr><th scope="col">Persoon</th><th scope="col">Activiteit / bestelling</th><th scope="col">Bedrag</th><th scope="col"><span class="screen-reader-text">Acties</span></th></tr></thead>
                    <tbody>
                    <?php echo $split_rows_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered just above by avbk_render_review_split_row(), which escapes its own output. ?>
                    </tbody>
                </table>
                <p><button type="button" class="button button-small avbk-add-row">+ voeg regel toe</button></p>

                <!-- Cloned by review-queue.js when "+ voeg regel toe" is clicked. -->
                <?php avbk_render_review_row_template($select_lists); ?>

                <p class="avbk-review-total">
                    Verdeeld: <span class="avbk-review-total-sum">&euro; 0,00</span>
                    van <span class="avbk-review-total-tx">&euro; <?php echo esc_html(number_format((float) $tx->amount, 2, ',', '.')); ?></span>
                    <span class="avbk-review-total-diff"></span>
                </p>
                <p class="avbk-review-donation" hidden>
                    <button type="button" class="button button-small avbk-donation-btn">Markeer rest als schenking</button>
                    <label class="avbk-donation-email-label"><input type="checkbox" class="avbk-donation-email-toggle"> stuur een mail hierover</label>
                </p>

                <div class="avbk-review-actions">
                    <button type="submit" name="action" value="avbk_confirm_transaction" class="button button-primary">Bevestigen</button>
                    <button type="submit" name="action" value="avbk_save_transaction_draft" class="button">Opslaan als concept</button>
                    <span class="avbk-review-help">Bevestigen verwerkt de betaling. Een concept bewaart je keuze om later af te maken.</span>
                </div>
            </form>
            <details class="avbk-review-other"<?php echo $already_paid ? ' open' : ''; ?>>
                <summary>Hoort niet bij een bijdrage, dubbel betaald of al teruggestort?</summary>
                <?php avbk_render_review_secondary_forms($tx, avbk_review_family_duplicates($tx, $suggested_ids, $context)); ?>
            </details>
        </div>
<?php
}

/**
 * Suggested split rows for a transaction without a draft or exact reference.
 *
 * Activity names and the matching rules can change after a transaction was
 * imported. Re-evaluate the description when rendering the queue so a stale,
 * empty stored type does not leave an obvious current match (for example
 * "weekend") unselected. Member suggestions remain stored; a saved draft
 * remains an explicit treasurer choice.
 *
 * Default each candidate's split to what they actually owe (nights x
 * day-rate for a camp, hun leeftijdstarief voor contributie) rather than
 * blindly splitting the payment evenly. A description can name more than one
 * activiteit at once ("KAMP EN CONTRIBUTIE 2026") — one row per (lid,
 * activiteit) match, not one blended amount per lid, so kamp en contributie
 * voor dezelfde persoon apart blijven staan. A bare type name ("Kamp") is
 * resolved to that type's current (most recent) concrete activiteit. A losse
 * kostenpost-naam (Drank/Eten/...) heeft geen bijdrage-regel om tegen te
 * matchen, dus het bedrag blijft een gok (evenredig deel van het restbedrag)
 * — maar de activiteit zelf hoeft niet leeg te blijven staan als de
 * omschrijving 'm al met naam noemt.
 *
 * @param int[] $suggested_ids
 * @return array{0: array<int, array<string, mixed>>, 1: int[], 2: string[]} Rows, member ids, activity names.
 */
function avbk_review_suggested_rows(object $tx, array $suggested_ids): array {
    $suggested_types = AVBK_Matcher::classify_types((string) $tx->description);
    $suggested_ids = avbk_review_order_member_ids($tx, $suggested_ids, $suggested_types);
    $rows = [];
    foreach ($suggested_ids as $member_id) {
        array_push($rows, ...avbk_review_member_rows($member_id, $suggested_types, $tx));
    }
    return [avbk_review_distribute_unknown_amounts($rows, (float) $tx->amount), $suggested_ids, $suggested_types];
}

/**
 * For a payment that only names orders (T-shirt, Boek), the suggested members
 * who have such an order open; else fresh candidates with one; else the
 * stored suggestion.
 *
 * @param int[]    $suggested_ids
 * @param string[] $suggested_types
 * @return int[]
 */
function avbk_review_order_member_ids(object $tx, array $suggested_ids, array $suggested_types): array {
    $order_types = array_values(array_intersect($suggested_types, ['T-shirt', 'Boek']));
    if (!$order_types || array_diff($suggested_types, ['T-shirt', 'Boek'])) {
        return $suggested_ids;
    }
    $ids_with_order = array_values(array_filter(
        $suggested_ids,
        fn($id) => AVBK_Import::member_has_open_order((int) $id, $order_types)
    ));
    if ($ids_with_order) {
        return $ids_with_order;
    }
    $fresh = AVBK_Import::find_candidates_for_row(
        (string) $tx->counterparty_iban,
        (string) $tx->counterparty_name,
        (string) $tx->description,
        $suggested_types
    );
    $fresh_ids = array_values(array_filter(
        array_map(fn($c) => (int) $c['member']->id, $fresh),
        fn($id) => AVBK_Import::member_has_open_order($id, $order_types)
    ));
    return $fresh_ids ?: $suggested_ids;
}

/**
 * A member's suggested rows: one per recognised activity, else their only
 * open item when it matches the amount exactly, else an empty row.
 *
 * @param string[] $activity_names
 * @return array<int, array<string, mixed>>
 */
function avbk_review_member_rows($member_id, array $activity_names, object $tx): array {
    $rows = [];
    foreach ($activity_names as $activity_name) {
        $row = avbk_review_activity_row($member_id, $activity_name);
        if ($row) {
            $rows[] = $row;
        }
    }
    if ($rows) {
        return $rows;
    }
    return [avbk_review_single_open_item_row($member_id, $tx) ?? ['member_id' => $member_id, 'activity' => '', 'description' => '', 'amount' => null]];
}

/**
 * The row for one recognised activity name, or null when nothing matches.
 *
 * Automatic matching is only against a concrete, registered activity. Loose
 * categories remain in the dropdown for an explicit human choice, but a mere
 * activity-type name never creates a suggestion.
 *
 * @return array<string, mixed>|null
 */
function avbk_review_activity_row($member_id, string $activity_name): ?array {
    $order_row = avbk_review_open_order_row($member_id, $activity_name);
    if ($order_row) {
        return $order_row;
    }
    $activity_obj = AVBK_DB::get_current_activity_for_type_name($activity_name);
    if (!$activity_obj) {
        return AVBK_Matcher::is_personal_one_off_type($activity_name)
            ? ['member_id' => $member_id, 'activity' => $activity_name, 'description' => '', 'amount' => null]
            : null;
    }
    $detail = AVBK_DB::get_member_fee_detail_for_activity($member_id, (int) $activity_obj->id);
    // Found: show the full open charge. When the bank payment is smaller,
    // the explicit total warning lets the treasurer see both what was owed
    // and what was actually received before reducing the allocation.
    // Not found: a registered Weekend/Feest can intentionally start without
    // a sheet or participant fee item. Keep the concrete activity suggestion
    // anyway; its unknown amount is filled from the remaining transaction
    // total, and confirmation creates the participation + paid fee item.
    return ['member_id' => $member_id, 'activity' => 'a' . $activity_obj->id, 'description' => '', 'amount' => $detail['found'] ? $detail['share'] : null];
}

/** The open T-shirt or book order row of a member, or null. */
function avbk_review_open_order_row($member_id, string $activity_name): ?array {
    $fee_item = match ($activity_name) {
        'T-shirt' => AVBK_DB::get_open_tshirt_fee_item($member_id),
        'Boek' => AVBK_DB::get_open_book_fee_item($member_id),
        default => null,
    };
    if (!$fee_item) {
        return null;
    }
    $rem = max(0.0, AVBK_DB::get_fee_item_remaining($fee_item));
    return $rem > 0.005 ? ['member_id' => $member_id, 'activity' => 'f' . $fee_item->id, 'description' => '', 'amount' => $rem] : null;
}

/** The member's only open item, when its remaining amount equals the payment. */
function avbk_review_single_open_item_row($member_id, object $tx): ?array {
    $open_items = AVBK_DB::get_payable_fee_items_for_member($member_id);
    if (count($open_items) !== 1) {
        return null;
    }
    $rem = max(0.0, AVBK_DB::get_fee_item_remaining($open_items[0]));
    return abs($rem - (float) $tx->amount) < 0.01
        ? ['member_id' => $member_id, 'activity' => 'f' . $open_items[0]->id, 'description' => '', 'amount' => $rem]
        : null;
}

/**
 * Splits what is left of the payment after the known amounts evenly over the
 * rows without an amount; the last row gets the rounding remainder.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function avbk_review_distribute_unknown_amounts(array $rows, float $tx_amount): array {
    $unknown_indexes = array_keys(array_filter($rows, fn($r) => $r['amount'] === null));
    if (!$unknown_indexes) {
        return $rows;
    }
    $known_amount_sum = 0.0;
    foreach ($rows as $r) {
        if ($r['amount'] !== null) {
            $known_amount_sum += $r['amount'];
        }
    }
    $remaining = max(0, round($tx_amount - $known_amount_sum, 2));
    $even_share = round($remaining / count($unknown_indexes), 2);
    $distributed = 0.0;
    foreach ($unknown_indexes as $position => $i) {
        $share = $position === count($unknown_indexes) - 1 ? round($remaining - $distributed, 2) : min($even_share, max(0, round($remaining - $distributed, 2)));
        $rows[$i]['amount'] = $share;
        $distributed += $share;
    }
    return $rows;
}

/** Config for review-queue.js: URLs, nonce, members and duplicate candidates. */
function avbk_render_review_config($all_members, $duplicate_candidates): void {
?><script type="application/json" id="avbk-review-config"><?php echo wp_json_encode([
    'ajaxUrl'          => admin_url('admin-ajax.php'),
    'nonce'            => wp_create_nonce('avbk_review_queue'),
    // Source of truth for the lid-naamfilter (see wireMemberFilter() in
    // review-queue.js) — filtering rebuilds the plain option list from
    // this static array instead of hiding <option> nodes in place, since
    // hidden/display:none on an <option> isn't reliably honoured inside a
    // native <select> popup across browsers.
    'allMembers'       => array_map(fn($m) => [
        'id'    => (int) $m->id,
        'label' => avpvh_format_name($m, 'list'),
        'first' => $m->first_name,
        'last'  => $m->last_name,
    ], $all_members),
    'duplicateCandidates' => array_map(fn($candidate) => [
        'id'     => (int) $candidate->id,
        'amount' => number_format((float) $candidate->amount, 2, '.', ''),
        'label' => '#' . $candidate->id . ' — ' . wp_date('d-m-Y', strtotime($candidate->transaction_date))
            . ' — € ' . number_format((float) $candidate->amount, 2, ',', '.') . ' — ' . $candidate->counterparty_name,
    ], $duplicate_candidates),
]); ?></script>
<?php
}

/** Notice about hidden closed years. */
function avbk_render_review_closed_years($closed_through_year, $show_all_years): void {
    if ($closed_through_year) : ?>
        <p class="description">
            <?php if ($show_all_years) : ?>
                Toont ook transacties tot en met <?php echo esc_html($closed_through_year); ?> (afgesloten).
                <a href="<?php echo esc_url(remove_query_arg('show_all_years')); ?>">Verberg afgesloten jaren</a>.
            <?php else : ?>
                Transacties tot en met <?php echo esc_html($closed_through_year); ?> zijn afgesloten en worden hier verborgen.
                <a href="<?php echo esc_url(add_query_arg('show_all_years', '1')); ?>">Toon oudere jaren</a>.
            <?php endif; ?>
        </p>
    <?php endif; ?>
<?php
}

/** The oldest/newest-first order setting. */
function avbk_render_review_order_form($review_order): void {
?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0.75rem 0 1rem">
        <?php wp_nonce_field('avbk_save_review_order'); ?>
        <input type="hidden" name="action" value="avbk_save_review_order">
        <label for="avbk-review-order"><strong>Volgorde:</strong></label>
        <select id="avbk-review-order" name="review_order" onchange="this.form.submit()">
            <option value="asc" <?php selected($review_order, 'asc'); ?>>Oudste eerst</option>
            <option value="desc" <?php selected($review_order, 'desc'); ?>>Nieuwste eerst</option>
        </select>
        <noscript><button type="submit" class="button">Toepassen</button></noscript>
        <span class="description">Oudste eerst voorkomt dat een oudere betaling per ongeluk wordt afgeboekt op posten die pas later zijn ontstaan.</span>
    </form>
<?php
}

/** Result notices of the review actions. */
function avbk_render_review_queue_notices($confirm_failed_tx_id): void {
    if (isset($_GET['reset_year'])) : ?>
        <div class="notice notice-success">
            <p><?php echo esc_html((int) ($_GET['reset_count'] ?? 0)); ?> betaling(en) uit <?php echo esc_html((int) $_GET['reset_year']); ?> zijn teruggezet en kunnen hieronder opnieuw worden toegewezen.</p>
        </div>
    <?php elseif (isset($_GET['imported'])) : ?>
        <div class="notice notice-success">
            <p><?php echo esc_html((int) ($_GET['row_count'] ?? 0)); ?> nieuwe transactie(s) geïmporteerd,
               <?php echo esc_html((int) ($_GET['matched_count'] ?? 0)); ?> daarvan automatisch gekoppeld.</p>
        </div>
    <?php elseif (isset($_GET['confirmed'])) : ?>
        <?php avbk_render_review_confirmed_notice(); ?>
    <?php elseif (isset($_GET['confirm_failed'])) : ?>
        <div class="notice notice-error">
            <p>Niet bevestigd — je invoer is bewaard als concept, maar er is nog niets verwerkt. Zie de melding bij de transactie hieronder<?php echo $confirm_failed_tx_id ? '' : ' (kon de precieze regel niet meer terugvinden)'; ?>.</p>
        </div>
    <?php else : avbk_render_review_queue_status_notices(); endif; ?>
<?php
}

/** Result notices of drafts, ignoring, duplicates, restoring and recomputing. */
function avbk_render_review_queue_status_notices(): void {
    if (isset($_GET['draft_saved'])) : ?>
        <div class="notice notice-success"><p>Concept opgeslagen.</p></div>
    <?php elseif (isset($_GET['draft_cleared'])) : ?>
        <div class="notice notice-success"><p>Concept gewist.</p></div>
    <?php elseif (isset($_GET['ignored'])) : ?>
        <div class="notice notice-success"><p>Transactie genegeerd.</p></div>
    <?php elseif (isset($_GET['duplicate_marked'])) : ?>
        <div class="notice <?php echo $_GET['duplicate_marked'] === '1' ? 'notice-success' : 'notice-error'; ?>"><p><?php echo $_GET['duplicate_marked'] === '1' ? 'Transactie als dubbele betaling gemarkeerd.' : 'Transactie kon niet als dubbele betaling worden gemarkeerd.'; ?></p></div>
    <?php elseif (isset($_GET['duplicate_unmarked'])) : ?>
        <div class="notice notice-success"><p>Markering als dubbele betaling ongedaan gemaakt; de transactie staat weer hieronder.</p></div>
    <?php elseif (isset($_GET['returned_marked'])) : ?>
        <div class="notice <?php echo $_GET['returned_marked'] === '1' ? 'notice-success' : 'notice-error'; ?>"><p><?php echo $_GET['returned_marked'] === '1' ? 'Transactie gemarkeerd als teruggestort; de bijbehorende uitgaande betaling staat nu bij Uitgaven (Verantwoord) en Tweede controle.' : 'Transactie kon niet als teruggestort worden gemarkeerd.'; ?></p></div>
    <?php elseif (isset($_GET['restored'])) : ?>
        <div class="notice notice-success"><p>Genegeerde transactie is teruggezet voor controle.</p></div>
    <?php elseif (isset($_GET['recomputed'])) : ?>
        <div class="notice notice-success"><p><?php echo esc_html((int) $_GET['recomputed']); ?> transactie(s) opnieuw beoordeeld.</p></div>
    <?php endif;
}

/** Result notice after confirming, with under-, over- and partial payment details. */
function avbk_render_review_confirmed_notice(): void {
    if (!empty($_GET['underpaid'])) : ?>
            <div class="notice notice-error is-dismissible"><p>
                <strong>Onderbetaling verwerkt.</strong>
                Ontvangen &euro; <?php echo esc_html(number_format((float) ($_GET['requested_total'] ?? 0) - (float) ($_GET['underpaid'] ?? 0), 2, ',', '.')); ?>;
                geselecteerde openstaande bijdragen &euro; <?php echo esc_html(number_format((float) ($_GET['requested_total'] ?? 0), 2, ',', '.')); ?>.
                Er blijft &euro; <?php echo esc_html(number_format((float) $_GET['underpaid'], 2, ',', '.')); ?> openstaan.
                Het ontvangen bedrag is van boven naar beneden over de gekozen regels verdeeld.
            </p></div>
        <?php elseif (!empty($_GET['remaining_open']) && !empty($_GET['unassigned'])) : ?>
            <div class="notice notice-error is-dismissible"><p>
                <strong>Gedeeltelijke verwerking.</strong>
                Van de ontvangen betaling is &euro; <?php echo esc_html(number_format((float) $_GET['unassigned'], 2, ',', '.')); ?> niet toegewezen;
                op de gekozen bijdragen blijft &euro; <?php echo esc_html(number_format((float) $_GET['remaining_open'], 2, ',', '.')); ?> openstaan.
            </p></div>
        <?php elseif (!empty($_GET['remaining_open'])) : ?>
            <div class="notice notice-error is-dismissible"><p>
                <strong>Gedeeltelijke betaling verwerkt.</strong>
                De ontvangen betaling is volledig toegewezen, maar van de geselecteerde bijdragen blijft
                &euro; <?php echo esc_html(number_format((float) $_GET['remaining_open'], 2, ',', '.')); ?> openstaan.
            </p></div>
        <?php elseif (!empty($_GET['unassigned'])) : ?>
            <div class="notice notice-error is-dismissible"><p>
                <strong>Overbetaling verwerkt.</strong>
                De gekozen bijdragen zijn afgeboekt; van de ontvangen betaling kon
                &euro; <?php echo esc_html(number_format((float) $_GET['unassigned'], 2, ',', '.')); ?> niet aan een bijdrage worden toegewezen.
            </p></div>
        <?php else : ?>
            <div class="notice notice-success"><p>Transactie bevestigd.</p></div>
        <?php endif; ?>
<?php
}

/** Where a transaction came from: "Import #28 · file.csv · regel 6", or '' when unknown. */
function avbk_review_source_line(object $tx): string {
    $parts = [];
    if ($tx->import_batch_id) {
        $parts[] = 'Import #' . (int) $tx->import_batch_id;
        if (!empty($tx->import_filename)) {
            $parts[] = (string) $tx->import_filename;
        }
    }
    if ($tx->source_row) {
        $parts[] = 'regel ' . (int) $tx->source_row;
    }
    return implode(' · ', $parts);
}

/** Date, amount, counterparty, import and draft badge of a transaction. */
function avbk_render_review_header($tx, $suggested_ids, $suggested_types, $draft): void {
?><div class="avbk-review-row-header">
                <div class="avbk-review-headline">
                    <span class="avbk-review-amount">&euro; <?php echo esc_html(number_format((float) $tx->amount, 2, ',', '.')); ?></span>
                    <span class="avbk-review-payer"><?php echo esc_html((string) $tx->counterparty_name ?: 'Onbekende betaler'); ?></span>
                    <span class="avbk-review-date"><?php echo esc_html(wp_date('D d M Y', strtotime($tx->transaction_date))); ?></span>
                    <?php if (!$suggested_ids && !$suggested_types && $draft === null) : ?><span class="avbk-badge avbk-badge-warn">geen suggestie</span><?php endif; ?>
                    <?php if ($draft !== null) : ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                            <?php wp_nonce_field('avbk_transaction_row'); ?>
                            <input type="hidden" name="action" value="avbk_clear_transaction_draft">
                            <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                            <button type="submit" class="avbk-badge avbk-badge-draft" title="Klik om het concept te wissen — terug naar de automatische suggestie">concept &times;</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php $source = avbk_review_source_line($tx); ?>
                <?php if ($source !== '') : ?>
                    <div class="avbk-review-source"><?php echo esc_html($source); ?></div>
                <?php endif; ?>
            </div>
<?php
}

/** Why confirming this transaction failed, shown on its own row. */
function avbk_render_review_confirm_errors($tx, $confirm_failed_tx_id, $confirm_errors): void {
    if ((int) $tx->id === $confirm_failed_tx_id && $confirm_errors) : ?>
                <div class="notice notice-error inline" style="margin:.5rem 0">
                    <p>Niet bevestigd — je invoer is bewaard als concept, maar er is nog niets verwerkt:</p>
                    <ul style="list-style:disc;margin-left:1.5em">
                        <?php foreach ((array) $confirm_errors as $error) : ?>
                            <li><?php echo wp_kses((string) $error, [
                                'a' => ['href' => true, 'target' => true, 'rel' => true],
                            ]); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
<?php
}

/** Notice for a payment with an exact payment reference: what was recognised, whether the amount fits, and what to do if not. */
function avbk_render_review_exact_notice($exact_review, $tx, $draft): void {
    if (!$exact_review['ids']) {
        return;
    }
    $received = (float) $tx->amount;
    $open = (float) $exact_review['remaining'];
    $difference = round($received - $open, 2);
    $euro = static fn(float $amount): string => '€ ' . number_format(abs($amount), 2, ',', '.');
    if (abs($difference) <= 0.005) {
        $fit = 'Het bedrag klopt precies met wat er op deze posten openstaat (' . $euro($open) . ').';
        $todo = '';
    } elseif ($difference < 0) {
        $fit = 'Er kwam ' . $euro($received) . ' binnen, maar op deze posten staat ' . $euro($open) . ' open: ' . $euro($difference) . ' te weinig.';
        $todo = 'Verlaag het bedrag bij de post die nog niet (helemaal) betaald is; wat overblijft, blijft gewoon openstaan. Kijk eerst of er al een andere betaling voor deze posten is.';
    } else {
        $fit = 'Er kwam ' . $euro($received) . ' binnen, ' . $euro($difference) . ' meer dan er op deze posten openstaat (' . $euro($open) . ').';
        $todo = 'Hoort het verschil bij iets anders, voeg dan een regel toe. Anders kun je de rest als schenking markeren.';
    }
    ?>
                    <div class="notice notice-warning inline avbk-review-exact">
                        <p><strong>Betaald met het kenmerk van een betaalverzoek.</strong> Hieronder staan daarom precies de posten uit dat verzoek<?php echo $draft !== null ? ', zoals je ze als concept hebt opgeslagen' : ''; ?>.</p>
                        <p><?php echo esc_html($fit); ?><?php echo $todo !== '' ? ' ' . esc_html($todo) : ''; ?></p>
                        <?php if ($exact_review['warnings']) : ?>
                            <ul class="avbk-review-exact-warnings">
                                <?php foreach ($exact_review['warnings'] as $warning) : ?><li><?php echo esc_html($warning); ?></li><?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
<?php
}

/**
 * One split row: member, activity, amount and description.
 * Returns whether its post is already paid in full by another transaction.
 *
 * @param array<string, mixed> $select_lists $all_members, $recent_activities, $other_activity_type_names.
 */
function avbk_render_review_split_row(array $row, array $select_lists): bool {
    ['all_members' => $all_members, 'recent_activities' => $recent_activities, 'other_activity_type_names' => $other_activity_type_names] = $select_lists;
    $d = avbk_row_detail($row);
    $is_matched_activity = (bool) preg_match('/^[af]\d+$/', (string) ($row['activity'] ?? ''));
    $row_amount = (float) ($row['amount'] ?? 0);
    $open_amount = !empty($d['found']) ? (float) $d['share'] : 0.0;
    $row_shortfall = max(0, round($open_amount - $row_amount, 2));
?><tr>
                            <td data-label="Persoon"><?php avbk_member_select('member_id[]', $all_members, (int) $row['member_id']); ?></td>
                            <td data-label="Activiteit / bestelling"><?php avbk_activity_select('activity[]', $recent_activities, $other_activity_type_names, (string) $row['activity'], (int) ($row['member_id'] ?? 0)); ?></td>
                            <td data-label="Bedrag">
                                &euro; <input type="text" name="amount[]" class="avbk-amount-input" data-known="<?php echo !empty($d['found']) ? '1' : '0'; ?>" data-open-amount="<?php echo !empty($d['found']) ? esc_attr(number_format($open_amount, 2, '.', '')) : ''; ?>" value="<?php echo esc_attr(number_format($row_amount, 2, ',', '')); ?>" size="6" aria-label="Bedrag voor regel">
                                <?php avbk_member_balance_link((int) $row['member_id']); ?>
                                <input type="text" name="description[]" class="avbk-row-description" placeholder="Omschrijving (optioneel)" value="<?php echo esc_attr($row['description'] ?? ''); ?>"<?php echo $is_matched_activity ? ' style="display:none"' : ''; ?> aria-label="Omschrijving voor regel">
                                <span class="avbk-detail-fragments description"><?php echo $d['fragments_html'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built entirely from esc_html()'d/esc_url()'d fragments in AVBK_DB::get_member_fee_detail() (see that method's own comment), never raw input. ?></span>
                                <span class="avbk-detail-estimated<?php echo !empty($d['estimated_warning']) ? ' avbk-detail-estimated-warning' : ''; ?>"><?php echo esc_html($d['estimated_text'] ?? ''); ?></span>
                                <span class="avbk-detail-shortfall"><?php echo $row_shortfall > 0.005 ? esc_html('⚠ Gedeeltelijke betaling: € ' . number_format($row_shortfall, 2, ',', '.') . ' blijft voor deze bijdrage open.') : ''; ?></span>
                                <input type="hidden" name="donation_email[]" class="avbk-donation-email-flag" value="">
                            </td>
                            <td class="avbk-review-remove-cell"><button type="button" class="button-link avbk-remove-row" title="Verwijder regel &mdash; het bedrag wordt herverdeeld over de overige regels" aria-label="Verwijder regel">&times;</button></td>
                        </tr>
<?php
    return !empty($d['found']) && $open_amount <= 0.005 && str_contains((string) ($d['fragments_html'] ?? ''), 'al betaald');
}

/** The empty split row that review-queue.js clones for "+ voeg regel toe". */
function avbk_render_review_row_template(array $select_lists): void {
    ['all_members' => $all_members, 'recent_activities' => $recent_activities, 'other_activity_type_names' => $other_activity_type_names] = $select_lists;
?><template class="avbk-row-template">
                    <tr>
                        <td data-label="Persoon"><?php avbk_member_select('member_id[]', $all_members); ?></td>
                        <td data-label="Activiteit / bestelling"><?php avbk_activity_select('activity[]', $recent_activities, $other_activity_type_names); ?></td>
                        <td data-label="Bedrag">
                            &euro; <input type="text" name="amount[]" class="avbk-amount-input" data-known="0" value="" size="6" placeholder="0,00" aria-label="Bedrag voor regel">
                            <?php avbk_member_balance_link(); ?>
                            <input type="text" name="description[]" class="avbk-row-description" placeholder="Omschrijving (optioneel)" value="" aria-label="Omschrijving voor regel">
                            <span class="avbk-detail-fragments description"></span>
                            <span class="avbk-detail-estimated"></span>
                            <span class="avbk-detail-shortfall"></span>
                            <input type="hidden" name="donation_email[]" class="avbk-donation-email-flag" value="">
                        </td>
                        <td class="avbk-review-remove-cell"><button type="button" class="button-link avbk-remove-row" title="Verwijder regel &mdash; het bedrag wordt herverdeeld over de overige regels" aria-label="Verwijder regel">&times;</button></td>
                    </tr>
                </template>
<?php
}

/**
 * The earlier payments of this payment's family, to offer first as the
 * original of a double payment; see AVBK_Duplicate_Candidates.
 *
 * @param int[] $suggested_ids
 * @return int[]
 */
function avbk_review_family_duplicates(object $tx, array $suggested_ids, array $context): array {
    static $households = [];
    $household_of = static function (int $member_id) use (&$households): array {
        $households[$member_id] ??= array_map('intval', wp_list_pluck(AVPVH_DB::get_extended_household($member_id), 'id'));
        return $households[$member_id];
    };
    $family = AVBK_Duplicate_Candidates::relatives(
        array_merge($suggested_ids, AVBK_DB::get_member_ids_by_iban((string) $tx->counterparty_iban)),
        $household_of
    );
    return AVBK_Duplicate_Candidates::preferred($context['duplicate_candidates'], $context['duplicate_involved'], $family, (int) $tx->id, (float) $tx->amount);
}

/**
 * The ignore and mark-as-duplicate forms of a transaction.
 *
 * @param int[] $family_duplicates Candidate ids to list first.
 */
function avbk_render_review_secondary_forms($tx, array $family_duplicates = []): void {
?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="avbk-review-ignore-form">
                <?php wp_nonce_field('avbk_ignore_transaction'); ?>
                <input type="hidden" name="action" value="avbk_ignore_transaction">
                <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                <?php submit_button('Negeren (geen bijdrage)', 'secondary', 'submit', false); ?>
                <span class="description">Voor geld dat niets met een bijdrage te maken heeft, zoals een verkeerd bijgeschreven bedrag. Er wordt niets aangemaakt of afgeboekt.</span>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="avbk-review-ignore-form">
                <?php wp_nonce_field('avbk_mark_transaction_duplicate'); ?>
                <input type="hidden" name="action" value="avbk_mark_transaction_duplicate">
                <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                <label>Dubbele betaling van
                    <div class="avbk-duplicate-combo" data-exclude-id="<?php echo esc_attr($tx->id); ?>" data-amount="<?php echo esc_attr(number_format((float) $tx->amount, 2, '.', '')); ?>" data-family="<?php echo esc_attr(implode(',', $family_duplicates)); ?>">
                        <input type="hidden" name="duplicate_of" class="avbk-duplicate-combo-value" value="">
                        <input type="text" class="avbk-duplicate-combo-input" autocomplete="off" placeholder="&mdash; kies de oorspronkelijke transactie &mdash;" value="">
                        <div class="avbk-duplicate-combo-list" hidden></div>
                    </div>
                </label>
                <?php submit_button('Markeer als dubbele betaling', 'secondary', 'submit', false); ?>
                <span class="description">Iemand heeft hetzelfde twee keer betaald. Kies de eerste betaling; deze blijft in Alle transacties staan als duplicaat.</span>
            </form>
            <?php avbk_render_review_returned_form($tx); ?>
<?php
}

/** Symmetric counterpart of Uitgaven -> Teruggestorte betaling: link an incoming payment to an already-imported outgoing refund transfer. */
function avbk_render_review_returned_form(object $tx): void {
    $raw_candidates = AVBK_DB::get_outgoing_return_candidates($tx);
    if (!$raw_candidates) {
        return;
    }
    $candidates = AVBK_Expenses::rank_returned_candidates(
        $raw_candidates,
        (float) $tx->amount,
        (string) $tx->counterparty_iban
    );
    $incoming_iban = strtoupper(str_replace(' ', '', (string) $tx->counterparty_iban));
    ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="avbk-review-ignore-form">
                <?php wp_nonce_field('avbk_mark_transaction_returned'); ?>
                <input type="hidden" name="action" value="avbk_mark_transaction_returned">
                <input type="hidden" name="transaction_id" value="<?php echo esc_attr($tx->id); ?>">
                <label>Al teruggestort via
                    <select name="outgoing_transaction_id" style="max-width:34em" required>
                        <?php foreach ($candidates as $out) : ?>
                            <option value="<?php echo esc_attr($out->id); ?>"><?php echo esc_html(avbk_review_returned_option_label($out, $incoming_iban)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <input type="text" name="note" placeholder="Toelichting (optioneel)" style="width:18em" aria-label="Toelichting bij teruggestorte betaling">
                <?php submit_button('Markeer als teruggestort', 'secondary', 'submit', false); ?>
                <span class="description">Het geld is al teruggeboekt. De gekozen uitgaande betaling wordt verantwoord als terugbetaling (Uitgaven en Tweede controle).</span>
            </form>
<?php
}

/** One option label for a candidate outgoing return transfer on Te controleren. */
function avbk_review_returned_option_label(object $out, string $incoming_iban): string {
    $out_iban = strtoupper(str_replace(' ', '', (string) ($out->counterparty_iban ?? '')));
    $other_account = $incoming_iban !== '' && $out_iban !== '' && $out_iban !== $incoming_iban;
    $parts = [
        '#' . (int) $out->id,
        wp_date('d-m-Y', strtotime($out->transaction_date)),
        '€ ' . number_format((float) $out->amount, 2, ',', '.'),
    ];
    if (!empty($out->counterparty_name)) {
        $parts[] = (string) $out->counterparty_name;
    }
    $desc = mb_strimwidth(AVBK_Matcher::strip_name_field((string) $out->description), 0, 50, '…');
    if ($desc !== '') {
        $parts[] = $desc;
    }
    return implode(' — ', $parts) . ($other_account ? ' · andere rekening' : '');
}
