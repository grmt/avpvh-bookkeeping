<?php
defined('ABSPATH') || exit;

/** Renders the admin/overview.php page. */
function avbk_render_overview(): void {
if (!current_user_can('manage_options') && !AVPVH_Roles::current_user_has_role('penningmeester')) {
    wp_die('Geen toegang.');
}

$review_queue = AVBK_DB::get_review_queue();
$batches = AVBK_DB::get_import_batches(10);
$closed_through_year = (int) get_option('avbk_closed_through_year', 0);
$show_all_years = !empty($_GET['show_all_years']);
$camps_without_rate = AVBK_DB::get_camps_without_rate($show_all_years || !$closed_through_year ? 0 : $closed_through_year + 1);

$members = AVPVH_DB::get_members(['status' => 'active']);
$current_book_year = (int) current_time('Y');
$previous_book_year = $current_book_year - 1;
$shown_book_years = [$current_book_year, $previous_book_year];
// Het vorige boekjaar krijgt zijn eigen rij tegels zodra de kalender al
// verder is dan dat jaar zelf, maar de penningmeester het nog niet heeft
// afgesloten (avbk_closed_through_year) — anders verdwijnt het nog
// openstaande saldo van dat jaar na 1 januari stilletjes uit beeld.
$show_previous_year_blocks = $previous_book_year > $closed_through_year;
['names' => $activity_names, 'years' => $activity_years, 'links' => $activity_links] = avbk_overview_activities();
['by_year' => $open_by_year, 'by_year_activity' => $open_by_year_activity, 'members_by_year' => $members_with_balance_by_year, 'other_items_by_year' => $other_items_by_year]
    = avbk_overview_open_balances($members, $shown_book_years, $activity_names, $activity_years);
// Contribution and camp fee items both need an age bracket. A birth *year*
// alone (no exact date) still gets a real, if approximate, age — only a
// member with neither falls back to the "assume adult" estimate this
// warning is really about.
$members_without_birth_date = array_values(array_filter($members, fn($m) => empty($m->birth_date) && empty($m->birth_year)));
$last_payment_dates = AVBK_DB::get_last_payment_dates(wp_list_pluck($members_without_birth_date, 'id'));
$stale_fee_items = AVBK_Fee_Generation::find_stale_fee_items();
$assigned_payment_counts = AVBK_DB::get_assigned_payment_counts_by_year();
$transaction_date_ranges = AVBK_DB::get_transaction_date_ranges_by_year();
$total_credit = round(array_sum(array_map(fn($m) => AVBK_DB::get_total_credit_for_member((int) $m->id), $members)), 2);
$total_donations = AVBK_DB::get_total_donations();
$outgoing = AVBK_DB::get_outgoing_summary($current_book_year);
$waiting_messages = AVBK_DB::count_open_disputes();
$pending_reimbursements = AVBK_DB::get_pending_reimbursements_summary();
?>
<div class="wrap">
    <h1>AV-PvH Boekhouding &mdash; Overzicht</h1>

    <div class="avbk-stat-grid">
        <a class="avbk-stat-tile" href="<?php echo esc_url(admin_url('admin.php?page=avbk-members')); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($open_by_year[$current_book_year], 2, ',', '.')); ?></span>
            <span class="avbk-stat-label">Openstaand <?php echo esc_html($current_book_year); ?></span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(admin_url('admin.php?page=avbk-members')); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value"><?php echo esc_html($members_with_balance_by_year[$current_book_year]); ?></span>
            <span class="avbk-stat-label">Leden met openstaand saldo <?php echo esc_html($current_book_year); ?></span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(admin_url('admin.php?page=avbk-review')); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value"><?php echo esc_html(count($review_queue)); ?></span>
            <span class="avbk-stat-label">Transacties te controleren</span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(add_query_arg(['page' => 'avbk-transactions', 'show_all_years' => '1', 'f_toegewezen' => 'niet'], admin_url('admin.php'))); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($total_credit, 2, ',', '.')); ?></span>
            <span class="avbk-stat-label">Totaal aan tegoeden</span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(add_query_arg(['page' => 'avbk-transactions', 'show_all_years' => '1', 'f_activiteit' => 'Schenking'], admin_url('admin.php'))); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($total_donations, 2, ',', '.')); ?></span>
            <span class="avbk-stat-label">Totaal geschonken</span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(add_query_arg(['page' => 'avbk-expenses', 'tab' => 'explained', 'year' => $current_book_year], admin_url('admin.php'))); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($outgoing['total'], 2, ',', '.')); ?></span>
            <span class="avbk-stat-label">Uitgaven <?php echo esc_html($current_book_year); ?></span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(add_query_arg(['page' => 'avbk-expenses'], admin_url('admin.php'))); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value"><?php echo esc_html($outgoing['open_count']); ?></span>
            <span class="avbk-stat-label">Uitgaven te verantwoorden<?php echo $outgoing['open_count'] ? esc_html(' (€ ' . number_format($outgoing['open_amount'], 2, ',', '.') . ')') : ''; ?></span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(add_query_arg(['page' => 'avbk-disputes'], admin_url('admin.php'))); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value"><?php echo esc_html($waiting_messages); ?></span>
            <span class="avbk-stat-label">Berichten wachten op jou</span>
        </a>
        <a class="avbk-stat-tile" href="<?php echo esc_url(add_query_arg(['page' => 'avbk-reimbursements'], admin_url('admin.php'))); ?>" style="color:inherit;text-decoration:none">
            <span class="avbk-stat-value"><?php echo esc_html($pending_reimbursements['count']); ?></span>
            <span class="avbk-stat-label">Declaraties wachten op betaling<?php echo $pending_reimbursements['count'] ? esc_html(' (€ ' . number_format($pending_reimbursements['amount'], 2, ',', '.') . ')') : ''; ?></span>
        </a>
    </div>

    <?php avbk_render_overview_previous_year_tiles($show_previous_year_blocks, $open_by_year, $previous_book_year, $members_with_balance_by_year); ?>

    <h2>Openstaand per boekjaar en activiteit</h2>
    <?php foreach ($shown_book_years as $book_year) : ?>
        <h3><?php echo esc_html($book_year); ?></h3>
        <?php avbk_render_overview_year_coverage($transaction_date_ranges[$book_year] ?? null, (int) $book_year); ?>
        <?php avbk_render_overview_year_table($open_by_year_activity, $book_year, $activity_links, $open_by_year, $other_items_by_year[$book_year]); ?>
    <?php endforeach; ?>

    <?php if ($review_queue) : ?>
        <div class="notice notice-warning">
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=avbk-review')); ?>">
                <?php echo esc_html(count($review_queue)); ?> transactie(s) wachten op controle &rarr;
            </a></p>
        </div>
    <?php endif; ?>

    <?php avbk_render_overview_missing_birth_dates($members_without_birth_date, $last_payment_dates); ?>

    <?php avbk_render_overview_stale_fee_items($stale_fee_items); ?>

    <?php avbk_render_overview_camps_without_rate($camps_without_rate, $closed_through_year, $show_all_years); ?>

    <?php avbk_render_overview_imports($batches); ?>

    <?php avbk_render_overview_close_year($closed_through_year); ?>

    <?php avbk_render_overview_reassign($assigned_payment_counts); ?>
</div>
<?php
}

/** Tiles for a previous book year that is not closed yet. */
function avbk_render_overview_previous_year_tiles($show_previous_year_blocks, $open_by_year, $previous_book_year, $members_with_balance_by_year): void {
    if ($show_previous_year_blocks) : ?>
        <div class="avbk-stat-grid">
            <a class="avbk-stat-tile" href="<?php echo esc_url(admin_url('admin.php?page=avbk-members')); ?>" style="color:inherit;text-decoration:none">
                <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($open_by_year[$previous_book_year], 2, ',', '.')); ?></span>
                <span class="avbk-stat-label">Openstaand <?php echo esc_html($previous_book_year); ?> (nog niet afgesloten)</span>
            </a>
            <a class="avbk-stat-tile" href="<?php echo esc_url(admin_url('admin.php?page=avbk-members')); ?>" style="color:inherit;text-decoration:none">
                <span class="avbk-stat-value"><?php echo esc_html($members_with_balance_by_year[$previous_book_year]); ?></span>
                <span class="avbk-stat-label">Leden met openstaand saldo <?php echo esc_html($previous_book_year); ?></span>
            </a>
        </div>
    <?php endif; ?>
<?php
}

/** Which period of a book year the bank transactions cover. */
function avbk_render_overview_year_coverage(?object $transaction_range, int $book_year): void {
    $range_from = $transaction_range ? ($transaction_range->covered_from ?? $transaction_range->first_date) : null;
    $range_until = $transaction_range ? ($transaction_range->covered_until ?? $transaction_range->last_date) : null;
    $has_export_coverage = $transaction_range && !empty($transaction_range->covered_from);
    $starts_at_year_beginning = $range_from === $book_year . '-01-01';
    ?>
        <div style="max-width:728px;margin:.5rem 0;padding:.65rem .9rem;border-left:4px solid <?php echo $starts_at_year_beginning ? '#00a32a' : '#d63638'; ?>;background:<?php echo $starts_at_year_beginning ? '#edfaef' : '#fcf0f1'; ?>">
            <?php if ($range_from && $range_until) : ?>
                <?php echo $has_export_coverage ? 'Bankexport verwerkt voor de periode' : 'Transacties aanwezig van'; ?>
                <strong><?php echo esc_html(wp_date('d-m-Y', strtotime($range_from))); ?></strong>
                tot en met <strong><?php echo esc_html(wp_date('d-m-Y', strtotime($range_until))); ?></strong>.
                <?php if (!$starts_at_year_beginning) : ?>
                    <strong>Dit boekjaar is niet vanaf 1 januari verwerkt.</strong>
                <?php endif; ?>
            <?php else : ?>
                <strong>Voor dit boekjaar zijn nog geen transacties verwerkt.</strong>
            <?php endif; ?>
        </div>
<?php
}

/** Open amounts of one book year per activity. */
function avbk_render_overview_year_table($open_by_year_activity, $book_year, $activity_links, $open_by_year, array $other_items = []): void {
    foreach (avbk_overview_order_labels() as $category => $label) {
        $ids = [];
        foreach ($other_items as $row) {
            if (avbk_overview_order_category($row['item']) === $category) {
                $ids[] = (int) $row['item']->id;
            }
        }
        if ($ids) {
            $activity_links[$label] = add_query_arg([
                'page' => 'avbk-orders', 'tab' => $category, 'f_betaling' => 'Open',
                'fee_item_ids' => implode(',', $ids),
            ], admin_url('admin.php'));
        }
    }
    $other_items = array_values(array_filter($other_items, static fn($row) => avbk_overview_order_category($row['item']) === ''));
?><table class="wp-list-table widefat striped" style="max-width:760px;margin-bottom:1rem">
            <thead><tr><th scope="col">Activiteit</th><th scope="col" style="width:12em">Openstaand</th></tr></thead>
            <tbody>
            <?php if (!$open_by_year_activity[$book_year]) : ?>
                <tr><td colspan="2">Niets openstaand.</td></tr>
            <?php else : foreach ($open_by_year_activity[$book_year] as $label => $amount) : ?>
                <tr><td><?php if (isset($activity_links[$label])) : ?><a href="<?php echo esc_url($activity_links[$label]); ?>"><?php echo esc_html($label); ?></a><?php elseif ($other_items) : ?>
                    <?php avbk_render_overview_other_items($label, $other_items); ?>
                <?php else : echo esc_html($label); endif; ?></td><td>&euro; <?php echo esc_html(number_format((float) $amount, 2, ',', '.')); ?></td></tr>
            <?php endforeach; endif; ?>
            </tbody>
            <tfoot><tr><th scope="row">Totaal <?php echo esc_html($book_year); ?></th><td>&euro; <?php echo esc_html(number_format($open_by_year[$book_year], 2, ',', '.')); ?></td></tr></tfoot>
        </table>
<?php
}

/** Book and clothing orders get their own rows and link to Bestellingen. */
function avbk_overview_order_labels(): array {
    return ['book' => 'Bestellingen — boeken', 'tshirt' => 'Bestellingen — lustrumkleding'];
}

/** Only positive, unpaid order items belong in the unpaid orders filter. */
function avbk_overview_order_category(object $item): string {
    $category = (string) ($item->category ?? '');
    return $item->type === 'other' && (float) $item->remaining > 0.005 && isset(avbk_overview_order_labels()[$category]) ? $category : '';
}

/** The individual open items behind the row without an activity link. */
function avbk_render_overview_other_items(string $label, array $rows): void {
    ?>
    <details>
        <summary style="cursor:pointer;color:#2271b1"><?php echo esc_html($label . ' (' . count($rows) . ' posten)'); ?></summary>
        <p>Openstaande posten zonder koppeling aan een bestaande activiteit. Klik op een lid om de rekening te bekijken.</p>
        <table class="widefat striped">
            <thead><tr><th scope="col">Lid</th><th scope="col">Omschrijving</th><th scope="col">Openstaand</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row) :
                $member = $row['member'];
                $item = $row['item'];
                $url = add_query_arg(['page' => 'avbk-members', 'member_id' => (int) $member->id, 'per_year' => '1', 'show_all_years' => '1'], admin_url('admin.php'));
                ?>
                <tr>
                    <td><a href="<?php echo esc_url($url); ?>"><?php echo esc_html(avpvh_format_name($member, 'list')); ?></a></td>
                    <td><?php echo esc_html($item->description); ?></td>
                    <td>&euro; <?php echo esc_html(number_format((float) $item->remaining, 2, ',', '.')); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </details>
    <?php
}

/** Warning about members without a birth date. */
function avbk_render_overview_missing_birth_dates($members_without_birth_date, $last_payment_dates): void {
    if ($members_without_birth_date) : ?>
        <div class="notice notice-warning">
            <details>
                <summary><?php echo esc_html(count($members_without_birth_date)); ?> <?php echo count($members_without_birth_date) === 1 ? 'lid' : 'leden'; ?> zonder geboortedatum &mdash; hun contributie/kampbijdrage wordt gegenereerd met het volwassen tarief als aanname (gemarkeerd in rood bij hun bijdrage). Voeg de geboortedatum toe en genereer opnieuw om dit te corrigeren.</summary>
                <table class="wp-list-table widefat striped" style="margin-top:.75rem;max-width:700px">
                    <thead><tr><th>Naam</th><th>E-mail</th><th>Laatste betaling</th></tr></thead>
                    <tbody>
                    <?php foreach ($members_without_birth_date as $m) :
                        $last_payment = $last_payment_dates[(int) $m->id] ?? null;
                        ?>
                        <tr>
                            <td><a href="<?php echo esc_url(admin_url('admin.php?page=avpvh-member-detail&id=' . $m->id)); ?>" target="_blank"><?php echo esc_html(avpvh_format_name($m, 'list')); ?></a></td>
                            <td><?php echo $m->email ? esc_html($m->email) : '&mdash;'; ?></td>
                            <td><?php echo $last_payment ? esc_html(wp_date('d-m-Y', strtotime($last_payment))) : '&mdash;'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        </div>
    <?php endif; ?>
<?php
}

/** Warning about fee items whose amount no longer matches a fresh calculation. */
function avbk_render_overview_stale_fee_items($stale_fee_items): void {
    if ($stale_fee_items) : ?>
        <div class="notice notice-warning">
            <p><?php echo esc_html(count($stale_fee_items)); ?> bijdrage-regel(s) zijn mogelijk verouderd &mdash; het bedrag in het systeem komt niet meer overeen met een verse berekening op basis van de huidige gegevens (bijv. geboortedatum of aantal nachten gewijzigd nadat de bijdrage werd berekend). Genereer opnieuw via <a href="<?php echo esc_url(admin_url('admin.php?page=avbk-rates')); ?>">Tarieven</a> om te corrigeren:</p>
            <ul style="margin-left:1.5em;list-style:disc">
                <?php foreach ($stale_fee_items as $s) : ?>
                    <li>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=avpvh-member-detail&id=' . $s->member->id)); ?>" target="_blank"><?php echo esc_html(avpvh_format_name($s->member, 'list')); ?></a>
                        &mdash; <?php echo esc_html($s->item->description); ?>:
                        systeem &euro;<?php echo esc_html(number_format((float) $s->item->amount_due, 2, ',', '.')); ?>,
                        nu zou dat &euro;<?php echo esc_html(number_format($s->current_amount, 2, ',', '.')); ?> zijn
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
<?php
}

/** Warning about camps without a fee rate. */
function avbk_render_overview_camps_without_rate($camps_without_rate, $closed_through_year, $show_all_years): void {
    if ($camps_without_rate) : ?>
        <div class="notice notice-warning">
            <p>Geen kampbijdrage-tarief ingesteld voor:
                <?php echo esc_html(implode(', ', array_map(fn($c) => "{$c->name} ({$c->year})", $camps_without_rate))); ?>
                &mdash; <a href="<?php echo esc_url(admin_url('admin.php?page=avbk-rates')); ?>">tarief instellen</a>.
                Kampbijdragen voor deze kampen worden niet gegenereerd totdat dit is ingesteld.
                <?php if ($closed_through_year) : ?>
                    <?php if ($show_all_years) : ?>
                        <br>Toont ook kampen tot en met <?php echo esc_html($closed_through_year); ?> (afgesloten boekjaar).
                        <a href="<?php echo esc_url(remove_query_arg('show_all_years')); ?>">Verberg afgesloten jaren</a>.
                    <?php else : ?>
                        <br>Kampen tot en met <?php echo esc_html($closed_through_year); ?> (afgesloten boekjaar) worden hier niet getoond.
                        <a href="<?php echo esc_url(add_query_arg('show_all_years', '1')); ?>">Toon oudere jaren</a>.
                    <?php endif; ?>
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>
<?php
}

/** The ten most recent imports. */
function avbk_render_overview_imports($batches): void {
?><h2>Recente imports</h2>
    <table class="wp-list-table widefat striped">
        <thead><tr><th>Bestand</th><th>Datum</th><th>Rijen</th><th>Automatisch gematcht</th></tr></thead>
        <tbody>
        <?php if (!$batches) : ?>
            <tr><td colspan="4">Nog geen bankexport geüpload. <a href="<?php echo esc_url(admin_url('admin.php?page=avbk-import')); ?>">Upload er een</a>.</td></tr>
        <?php else : foreach ($batches as $b) : ?>
            <tr>
                <td><?php echo esc_html($b->filename); ?></td>
                <td><?php echo esc_html(wp_date('D d M Y H:i', strtotime($b->uploaded_at))); ?></td>
                <td><?php echo esc_html($b->row_count); ?></td>
                <td><?php echo esc_html($b->matched_count); ?></td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
<?php
}

/** The closed-through-year setting. */
function avbk_render_overview_close_year($closed_through_year): void {
?><h2>Boekjaar afsluiten</h2>
    <?php if (isset($_GET['year_closed'])) : ?>
        <div class="notice notice-success is-dismissible"><p>Opgeslagen.</p></div>
    <?php endif; ?>
    <p class="description">
        <?php if ($closed_through_year) : ?>
            Boekjaren tot en met <strong><?php echo esc_html($closed_through_year); ?></strong> zijn afgesloten &mdash;
            betalingen uit die jaren worden niet meer standaard getoond bij "Alle transacties" en op de profielpagina
            van leden. Er wordt niets vergrendeld of verwijderd; je kunt dit altijd terugzetten of verder ophogen.
        <?php else : ?>
            Nog geen boekjaar afgesloten &mdash; alle jaren worden overal getoond.
        <?php endif; ?>
    </p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('avbk_set_closed_through_year'); ?>
        <input type="hidden" name="action" value="avbk_set_closed_through_year">
        <label>Afgesloten tot en met jaar:
            <input type="number" name="closed_through_year" value="<?php echo esc_attr($closed_through_year ?: ''); ?>" placeholder="bijv. 2025" style="width:6em">
        </label>
        <?php submit_button('Opslaan', 'secondary', 'submit', false); ?>
    </form>
<?php
}

/** Per year, a form that reverts all assigned incoming payments to review. */
function avbk_render_overview_reassign($assigned_payment_counts): void {
?><h2>Betalingen opnieuw toewijzen</h2>
    <?php if (isset($_GET['reset_error'])) : ?>
        <div class="notice notice-error"><p>Niet teruggezet: vul ter bevestiging exact hetzelfde jaartal in.</p></div>
    <?php endif; ?>
    <p class="description">
        Hiermee verwijder je alle bestaande toewijzingen en eerste/tweede goedkeuringen van inkomende betalingen uit één jaar.
        De banktransacties zelf blijven bewaard en verschijnen daarna opnieuw bij <em>Te controleren</em>, oudste eerst.
        Uitgaande betalingen en als duplicaat gemarkeerde imports blijven onaangetast.
    </p>
    <?php if (!$assigned_payment_counts) : ?>
        <p>Er zijn momenteel geen toegewezen inkomende betalingen.</p>
    <?php else : ?>
        <?php foreach ($assigned_payment_counts as $payment_year => $payment_count) : ?>
            <details style="margin-top:.75rem;max-width:760px">
                <summary><strong><?php echo esc_html($payment_year); ?></strong> &mdash; <?php echo esc_html($payment_count); ?> toegewezen betaling(en)</summary>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:1rem 0;padding:1rem;border-left:4px solid #d63638;background:#fff">
                    <?php wp_nonce_field('avbk_revert_year_payments_to_review'); ?>
                    <input type="hidden" name="action" value="avbk_revert_year_payments_to_review">
                    <input type="hidden" name="payment_year" value="<?php echo esc_attr($payment_year); ?>">
                    <p><strong>Dit maakt alle <?php echo esc_html($payment_count); ?> toewijzingen uit <?php echo esc_html($payment_year); ?> ongedaan.</strong></p>
                    <label>Typ <strong><?php echo esc_html($payment_year); ?></strong> om te bevestigen:
                        <input type="number" name="confirm_payment_year" required autocomplete="off" style="width:7em">
                    </label>
                    <?php submit_button('Alle betalingen uit ' . $payment_year . ' opnieuw toewijzen', 'delete', 'submit', false); ?>
                </form>
            </details>
        <?php endforeach; ?>
    <?php endif; ?>
<?php
}

/**
 * Name, year and payments-page link of every activity.
 *
 * @return array{names: array<int, string>, years: array<int, int>, links: array<string, string>}
 */
function avbk_overview_activities(): array {
    $names = [];
    $years = [];
    $links = [];
    foreach (AVPVH_DB::get_activities() as $activity) {
        $activity_id = (int) $activity->id;
        $names[$activity_id] = trim((string) $activity->name . (!empty($activity->year) ? ' (' . (int) $activity->year . ')' : ''));
        $years[$activity_id] = (int) ($activity->year ?? 0);
        $links[$names[$activity_id]] = add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id], admin_url('admin.php'));
    }
    return ['names' => $names, 'years' => $years, 'links' => $links];
}

/**
 * The book year of a fee item: its own year, else its activity's year, else
 * the year it was created.
 *
 * @param array<int, int> $activity_years
 */
function avbk_overview_item_book_year(object $item, array $activity_years): int {
    $activity_id = (int) ($item->activity_id ?? 0);
    $book_year = (int) ($item->year ?? 0);
    if (!$book_year && $activity_id) {
        $book_year = $activity_years[$activity_id] ?? 0;
    }
    if (!$book_year && !empty($item->created_at)) {
        $book_year = (int) wp_date('Y', strtotime($item->created_at));
    }
    return $book_year;
}

/**
 * A member's open fee items in the shown book years, as [book year, activity
 * label, remaining amount, fee item].
 *
 * @param int[]              $shown_book_years
 * @param array<int, string> $activity_names
 * @param array<int, int>    $activity_years
 * @return array<int, array{0: int, 1: string, 2: float, 3: object}>
 */
function avbk_overview_open_items(int $member_id, array $shown_book_years, array $activity_names, array $activity_years): array {
    $open = [];
    foreach (AVBK_DB::get_member_balance($member_id)['items'] as $item) {
        if ($item->status === 'waived' || abs((float) $item->remaining) <= 0.005) {
            continue;
        }
        $book_year = avbk_overview_item_book_year($item, $activity_years);
        if (!in_array($book_year, $shown_book_years, true)) {
            continue;
        }
        $activity_id = (int) ($item->activity_id ?? 0);
        $label = $activity_id && isset($activity_names[$activity_id])
            ? $activity_names[$activity_id]
            : (avbk_overview_order_labels()[avbk_overview_order_category($item)] ?? 'Overige / niet aan activiteit gekoppeld');
        $open[] = [$book_year, $label, (float) $item->remaining, $item];
    }
    return $open;
}

/**
 * Open amounts of the shown book years: in total, per activity (largest
 * first) and the number of members with an open balance.
 *
 * @param object[]              $members
 * @param int[]                 $shown_book_years
 * @param array<int, string>    $activity_names
 * @param array<int, int>       $activity_years
 * @return array{by_year: array<int, float>, by_year_activity: array<int, array<string, float>>, members_by_year: array<int, int>, other_items_by_year: array<int, array<int, array{member: object, item: object}>>}
 */
function avbk_overview_open_balances(array $members, array $shown_book_years, array $activity_names, array $activity_years): array {
    $open_by_year = array_fill_keys($shown_book_years, 0.0);
    $open_by_year_activity = array_fill_keys($shown_book_years, []);
    $members_with_balance_by_year = array_fill_keys($shown_book_years, 0);
    $other_items_by_year = array_fill_keys($shown_book_years, []);
    foreach ($members as $m) {
        $member_open_by_year = array_fill_keys($shown_book_years, 0.0);
        foreach (avbk_overview_open_items((int) $m->id, $shown_book_years, $activity_names, $activity_years) as [$book_year, $label, $remaining, $item]) {
            $open_by_year[$book_year] += $remaining;
            $open_by_year_activity[$book_year][$label] = ($open_by_year_activity[$book_year][$label] ?? 0.0) + $remaining;
            $member_open_by_year[$book_year] += $remaining;
            if (!isset($activity_names[(int) ($item->activity_id ?? 0)])) {
                $other_items_by_year[$book_year][] = ['member' => $m, 'item' => $item];
            }
        }
        foreach ($shown_book_years as $year) {
            if ($member_open_by_year[$year] > 0.005) {
                $members_with_balance_by_year[$year]++;
            }
        }
    }
    foreach ($open_by_year_activity as &$activity_amounts) {
        uasort($activity_amounts, static fn($a, $b) => abs($b) <=> abs($a));
    }
    unset($activity_amounts);
    return ['by_year' => $open_by_year, 'by_year_activity' => $open_by_year_activity, 'members_by_year' => $members_with_balance_by_year, 'other_items_by_year' => $other_items_by_year];
}
