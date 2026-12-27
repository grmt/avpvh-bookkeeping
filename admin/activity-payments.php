<?php
defined('ABSPATH') || exit;

/** Renders the admin/activity-payments.php page. */
function avbk_render_activity_payments(): void {
if (!current_user_can('manage_options') && !AVPVH_Roles::current_user_has_role('penningmeester')) {
    wp_die('Geen toegang.');
}

$activities = AVPVH_DB::get_activities();
$current_user_id = get_current_user_id();
['activity_id' => $activity_id, 'activity' => $activity, 'filter_year' => $filter_year, 'filter_type' => $filter_type, 'filtered_activities' => $filtered_activities]
    = avbk_activity_payments_selection($activities, $current_user_id);
if ($activity) {
    update_user_meta($current_user_id, 'avbk_last_activity_payments_id', $activity_id);
}
$is_camp = $activity && ($activity->type_name ?? '') === 'Kamp';
$config = $activity_id ? AVBK_Sheet_Import::get_config($activity_id) : AVBK_Sheet_Import::DEFAULT_CONFIG;
$import_result = get_transient(AVBK_Sheet_Import::result_transient_key($activity_id));
$participants = $activity_id ? AVPVH_DB::get_participation_for_activity($activity_id) : [];
?>
<script type="application/json" id="avbk-activity-picker-config"><?php echo wp_json_encode([
    'activities' => array_map(fn($a) => [
        'id'    => (int) $a->id,
        'year'  => (int) $a->year,
        'type'  => (string) ($a->type_name ?? ''),
        'label' => $a->name . ' (' . $a->year . ')',
    ], $activities),
]); ?></script>
<div class="wrap">
    <h1>Deelname en betalingen</h1>
    <p class="description">Verwerk deelnemers uit het bij de activiteit passende bronbestand en beheer de bijbehorende betalingen.</p>

    <?php avbk_render_activity_picker($activities, $filter_year, $filter_type, $filtered_activities, $activity_id); ?>

    <?php if (!$activity) : ?>
        <?php avbk_render_activity_none_notice($activities, $filtered_activities); ?>
    <?php else : ?>
        <h2><?php echo esc_html('Deelname en betalingen — ' . $activity->name . ' (' . $activity->year . ')'); ?></h2>

        <?php avbk_render_activity_notices(); ?>

        <h2>Aanmeldingen &mdash; bron</h2>
        <?php if ($is_camp) : ?>
            <?php avbk_render_activity_camp_source($activity_id); ?>
        <?php else : ?>
        <?php avbk_render_activity_sheet_source($activity_id, $config, $import_result, $activities); ?>
        <?php endif; ?>

        <?php avbk_render_activity_import_result($import_result, $activity_id); ?>

        <?php avbk_render_activity_participants_section($activity, $participants, $activity_id, $config); ?>
    <?php endif; ?>
    <style>
        .avbk-collapsible-block { margin: 1rem 0; border: 1px solid #ccd0d4; background: #fff; }
        .avbk-collapsible-block > summary { cursor: pointer; padding: .7rem 1rem; font-weight: 600; }
        .avbk-collapsible-block > .avbk-collapsible-content { padding: 0 1rem 1rem; }
    </style>
    <?php avbk_render_activity_payments_script(); ?>
</div>
<?php
}

/** Why no activity is shown: none exist, none chosen, or none match the filter. */
function avbk_render_activity_none_notice($activities, $filtered_activities): void {
?><div class="notice notice-info inline"><p><?php echo esc_html(!$activities
            ? 'Nog geen activiteit aangemaakt in AV-PvH Leden → Activiteiten.'
            : ($filtered_activities ? 'Kies hierboven een activiteit om de deelnemers en betalingen te bekijken.' : 'Geen activiteiten gevonden voor dit jaar en type. Pas je filters aan.')); ?></p></div>
<?php
}

/** Result of the last sheet import: status, warnings, unmatched rows and conflicts. */
function avbk_render_activity_import_result($import_result, $activity_id): void {
    if ($import_result) : ?>
            <?php avbk_render_activity_import_status($import_result); ?>

            <?php avbk_render_activity_date_warnings($import_result); ?>

            <?php avbk_render_activity_unmatched_rows($import_result, $activity_id); ?>
        <?php endif; ?>

        <?php avbk_render_activity_unmatched_summary($import_result); ?>

        <?php avbk_render_activity_import_conflicts($import_result); ?>
<?php
}

/** The participants of the activity with their payments. */
function avbk_render_activity_participants_section($activity, $participants, $activity_id, $config): void {
?><h2>Deelnemers <?php echo esc_html($activity->name); ?> (<?php echo esc_html(count($participants)); ?>)</h2>
        <p class="description">Betalingen zijn verwerkt tot en met <?php echo esc_html(wp_date('d-m-Y', strtotime(AVBK_DB::get_last_processed_date()))); ?>.</p>
        <p class="description"><strong>Ingeschreven op</strong> is uitsluitend de oorspronkelijke formulierdatum van een daadwerkelijke deelname aan deze activiteit. Er wordt geen datum uit een betaling, ledenrecord of koppelactiviteit afgeleid.</p>
        <?php avbk_render_activity_payment_request_notices(); ?>
        <?php if (!$participants) : ?>
            <p>Nog geen deelnemers.</p>
        <?php else : ?>
            <?php avbk_render_activity_participants_table($activity_id, $participants, $config); ?>
        <?php endif; ?>
<?php
}

/**
 * The activity to show and the year/type filter around it.
 *
 * @return array{activity_id: int, activity: ?object, filter_year: int, filter_type: string, filtered_activities: object[]}
 */
function avbk_activity_payments_selection(array $activities, int $current_user_id): array {
    $activity_id = avbk_activity_payments_requested_id($activities, $current_user_id);
    $activity = $activity_id ? AVPVH_DB::get_activity($activity_id) : null;
    $filter_year = isset($_GET['activity_year']) ? absint(wp_unslash($_GET['activity_year'])) : (int) ($activity->year ?? 0);
    $filter_type = isset($_GET['activity_type'])
        ? sanitize_text_field(wp_unslash($_GET['activity_type']))
        : (string) ($activity->type_name ?? '');
    $filtered_activities = avbk_activity_payments_filtered($activities, $filter_year, $filter_type);
    $matching_ids = array_map(fn($candidate) => (int) $candidate->id, $filtered_activities);
    if (!$activity || !in_array($activity_id, $matching_ids, true)) {
        $activity_id = count($filtered_activities) === 1 ? (int) $filtered_activities[0]->id : 0;
        $activity = $activity_id ? AVPVH_DB::get_activity($activity_id) : null;
    }
    return ['activity_id' => $activity_id, 'activity' => $activity, 'filter_year' => $filter_year, 'filter_type' => $filter_type, 'filtered_activities' => $filtered_activities];
}

/**
 * The requested activity; without any selection or filter in the URL, the
 * remembered one, else the current one. A cleared/filter-only selection
 * must not revive an unrelated remembered activity.
 */
function avbk_activity_payments_requested_id(array $activities, int $current_user_id): int {
    $activity_id = absint(wp_unslash($_GET['activity_id'] ?? 0));
    if (isset($_GET['activity_id']) || isset($_GET['activity_year']) || isset($_GET['activity_type'])) {
        return $activity_id;
    }
    $remembered_id = (int) get_user_meta($current_user_id, 'avbk_last_activity_payments_id', true);
    if ($remembered_id && array_filter($activities, fn($a) => (int) $a->id === $remembered_id)) {
        return $remembered_id;
    }
    $current = AVPVH_DB::get_current_activity();
    return $current ? (int) $current->id : ($activities ? (int) $activities[0]->id : 0);
}

/** The activities of the chosen year and type ("__none__" = without a type). */
function avbk_activity_payments_filtered(array $activities, int $filter_year, string $filter_type): array {
    return array_values(array_filter($activities, static function ($candidate) use ($filter_year, $filter_type) {
        $type = (string) ($candidate->type_name ?? '');
        return (!$filter_year || (int) $candidate->year === $filter_year)
            && ($filter_type === '' || ($filter_type === '__none__' ? $type === '' : $type === $filter_type));
    }));
}

/**
 * Each preview row as a possible header row: its cells by column letter,
 * keyed by row number.
 *
 * @return array<int, array<string, string>>
 */
function avbk_activity_preview_header_candidates(array $raw_preview_rows): array {
    $candidates = [];
    foreach ($raw_preview_rows as $preview_row) {
        $candidate_headers = [];
        foreach (($preview_row['cells'] ?? []) as $index => $cell) {
            $candidate_headers[AVBK_Sheet_Import::index_to_letter((int) $index)] = trim((string) $cell);
        }
        $candidates[(int) ($preview_row['row_number'] ?? 0)] = $candidate_headers;
    }
    return $candidates;
}

/** Year, type and activity selection. */
function avbk_render_activity_picker($activities, $filter_year, $filter_type, $filtered_activities, $activity_id): void {
    $activity_years = array_values(array_unique(array_map(fn($a) => (int) $a->year, $activities)));
    rsort($activity_years);
    $activity_types = array_values(array_unique(array_map(fn($a) => (string) ($a->type_name ?? ''), $activities)));
    sort($activity_types);
?><form method="get" class="avbk-activity-picker" id="avbk-activity-picker-form">
        <input type="hidden" name="page" value="avbk-activity-payments">
        <div class="avbk-activity-picker__fields">
            <label for="avbk-activity-year-filter">Jaar
                <select name="activity_year" id="avbk-activity-year-filter">
                    <option value="0">Alle jaren</option>
                    <?php foreach ($activity_years as $year) : ?>
                        <option value="<?php echo esc_attr($year); ?>" <?php selected($filter_year, $year); ?>><?php echo esc_html((string) $year); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label for="avbk-activity-type-filter">Type
                <select name="activity_type" id="avbk-activity-type-filter">
                    <option value="">Alle types</option>
                    <?php foreach ($activity_types as $type) : ?>
                        <option value="<?php echo esc_attr($type !== '' ? $type : '__none__'); ?>" <?php selected($filter_type, $type !== '' ? $type : '__none__'); ?>><?php echo esc_html($type !== '' ? $type : '(geen type)'); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label for="avbk-activity-name-filter" class="avbk-activity-picker__search" hidden>Zoek activiteit
                <input type="search" id="avbk-activity-name-filter" placeholder="Zoek op naam">
            </label>
            <label for="avbk-activity-select" class="avbk-activity-picker__selection">Activiteit
                <select name="activity_id" id="avbk-activity-select" data-placeholder="Kies een activiteit…" data-empty="Geen activiteiten gevonden">
                    <option value="0"><?php echo $filtered_activities ? 'Kies een activiteit…' : 'Geen activiteiten gevonden'; ?></option>
                    <?php foreach ($filtered_activities as $option) : ?>
                        <option value="<?php echo esc_attr($option->id); ?>" <?php selected($activity_id, $option->id); ?>><?php echo esc_html($option->name . ' (' . $option->year . ')'); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="button">Bekijken</button>
        </div>
        <p class="description">Jaar en type bepalen welke activiteiten je kunt kiezen. Kies daarna een activiteit om de deelnemers en betalingen te bekijken.</p>
    </form>
<?php
}

/** For a sheet-based activity: the sheet link or upload, preview, column mapping and header choice. */
function avbk_render_activity_sheet_source($activity_id, $config, $import_result, $activities): void {
    $preview_result = AVBK_Sheet_Import::fetch_preview($config['sheet_url'], (int) $config['header_row']);
    $headers_result = ['headers' => $preview_result['headers'], 'error' => $preview_result['error']];
    // A live sheet-link fetch wins when there is one; otherwise fall back to
    // whatever the last successful fetch/upload saw, so a file-upload-only
    // source (no link to re-fetch from) still gets a real-heading dropdown.
    $sheet_headers = $headers_result['headers'] ?: $config['header_cache'];
    $raw_preview_rows = $preview_result['raw_rows'] ?: ($import_result['preview']['raw_rows'] ?? []);
    $preview_header_candidates = avbk_activity_preview_header_candidates($raw_preview_rows);
?><p class="description">
            De aanmeldingen komen ofwel uit een <strong>live Google Sheet-link</strong> (kies dit als het Google
            Form/Sheet blijft bestaan — elke keer op "Ververs" klikken haalt de nieuwste stand op), ofwel uit een
            <strong>los Excel-bestand</strong> dat je zelf van iemand krijgt toegestuurd (elke keer dat je een nieuwe
            versie krijgt, upload je die opnieuw). Beide leveren dezelfde soort tabel op; je hoeft er maar één van te gebruiken.
        </p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:0.5rem">
            <?php wp_nonce_field('avbk_save_sheet_url'); ?>
            <input type="hidden" name="action" value="avbk_save_sheet_url">
            <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
            <input type="hidden" name="preview_header_candidates" value="<?php echo esc_attr(wp_json_encode($preview_header_candidates)); ?>">
            <input type="hidden" id="avbk_source_match_activity_id" name="match_activity_id" value="<?php echo esc_attr((int) ($config['match_activity_id'] ?? 0)); ?>">
            <?php avbk_render_activity_source_settings($config); ?>
            <?php submit_button('Link opslaan', 'secondary', 'submit', false); ?>
            <?php if ($config['sheet_url']) : ?>
                <button type="submit" name="refresh_after_save" value="1" class="button button-primary">Opslaan en verversen vanuit Google Sheet</button>
            <?php endif; ?>
        </form>

        <?php avbk_render_activity_upload_form($activity_id); ?>

        <?php avbk_render_activity_raw_preview($raw_preview_rows); ?>

        <h2>Kolomindeling</h2>
        <p class="description">
            Eén "slot" hieronder = één persoon die in een enkele rij van het formulier genoemd kan worden.
            De meeste formulieren (boek, t-shirt, kamp) hebben maar 1 persoon per rij — dan vul je alleen
            <strong>Persoon 1</strong> in. Per persoon is <strong>Naam of E-mail</strong> verplicht; beide invullen geeft de betrouwbaarste koppeling. Een formulier waarbij je in één keer meerdere mensen tegelijk kunt
            aanmelden (zoals "wil je nog iemand aanmelden?") heeft per mogelijke extra persoon een eigen slot nodig —
            vul dan ook Persoon 2, 3, ... in. Een leeg slot wordt genegeerd.
        </p>
        <?php avbk_render_activity_headers_notice($headers_result, $sheet_headers); ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('avbk_save_sheet_import_config'); ?>
            <input type="hidden" name="action" value="avbk_save_sheet_import_config">
            <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
            <input type="hidden" id="avbk_config_header_row" name="header_row" value="<?php echo esc_attr(max(1, (int) $config['header_row'])); ?>">
            <input type="hidden" name="preview_header_candidates" value="<?php echo esc_attr(wp_json_encode($preview_header_candidates)); ?>">
            <?php avbk_render_activity_sheet_settings($config, $sheet_headers, $activities, $activity_id); ?>
            <?php avbk_render_activity_column_mapping($config, $sheet_headers); ?>
            <p class="description">
                Vul een "Bedrag"-kolom alleen in als het bedrag per persoon verschilt (bijv. een drankrekening) — anders het vaste bedrag hierboven gebruiken.
                Vul een "Nieuwsbrief"-kolom alleen in als het formulier een nieuwsbrief-vraag bevat &mdash; wie &ldquo;Ja&rdquo; antwoordt (of het vakje aanvinkt), krijgt dan het kenmerk "nieuwsbrief". &ldquo;Nee&rdquo; of leeg verandert niets: alleen het lid zelf zet het kenmerk uit, op het profiel.
            </p>
            <?php submit_button($config['sheet_url'] ? 'Instellingen opslaan en Google Sheet opnieuw verwerken' : 'Instellingen opslaan'); ?>
        </form>

        <?php avbk_render_activity_header_candidates($preview_header_candidates); ?>
<?php
}

/** Result notices of the activity actions. */
function avbk_render_activity_notices(): void {
    if (isset($_GET['config_saved'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Instellingen opgeslagen.</p></div>
        <?php endif; ?>
        <?php if (isset($_GET['linked'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Gekoppeld en verwerkt.</p></div>
        <?php endif; ?>
        <?php if (isset($_GET['source_ignored'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Bronregel genegeerd. Deze wordt bij volgende verversingen niet opnieuw als deelnemer aangeboden.</p></div>
        <?php endif; ?>
        <?php if (isset($_GET['email_added'])) : ?>
            <div class="notice notice-success is-dismissible"><p>E-mailadres toegevoegd aan de ledenadministratie.</p></div>
        <?php elseif (isset($_GET['email_add_failed'])) : ?>
            <div class="notice notice-error"><p>E-mailadres kon niet worden toegevoegd. Het adres is mogelijk al aan een ander lid gekoppeld, ongeldig, of dit lid heeft al het maximumaantal adressen.</p></div>
        <?php endif; ?>
<?php
}

/** For a camp: upload the registration export or sync from the form. */
function avbk_render_activity_camp_source($activity_id): void {
?><p class="description">
                Voor een kamp wordt automatisch de speciale indeling van het werkblad
                <code>totaal inschrijvingen</code> gebruikt. Je hoeft daarom geen kopregel of kolomindeling in te stellen.
                Namen staan in D, kampdagen in E–T en nawacht, opmerkingen en dieet in W–Z.
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" style="margin:1rem 0 1.5rem">
                <?php wp_nonce_field('avbk_sheet_import_upload'); ?>
                <input type="hidden" name="action" value="avbk_sheet_import_upload">
                <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                <div class="avbk-dropzone" style="max-width:32em">
                    <span class="avbk-dropzone-text">Sleep het bijgewerkte kampbestand (.xlsx) hierheen, of klik om te kiezen</span>
                    <input type="file" name="sheet_file" accept=".xlsx" aria-label="Kampbestand (.xlsx)" required>
                </div>
                <p class="description">
                    Herkende deelnemers en hun dagen worden bijgewerkt; de kampperiode volgt de datums in het bestand.
                    Niet-herkende namen komen hieronder ter beoordeling. Deelnemers die niet meer in het bestand staan worden niet automatisch verwijderd.
                </p>
                <?php submit_button('Kampbestand verwerken', 'primary', 'submit', false); ?>
            </form>
            <p class="description">Of gebruik een Google Sheets-link (moet op "Anyone with the link can view" staan):</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0 0 1.5rem">
                <?php wp_nonce_field('avbk_camp_sheet_import_from_url'); ?>
                <input type="hidden" name="action" value="avbk_camp_sheet_import_from_url">
                <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                <input type="url" name="camp_sheet_url" class="regular-text" style="width:32em" placeholder="https://docs.google.com/spreadsheets/d/..." aria-label="Google Sheets URL voor kampbestand">
                <?php submit_button('Ophalen en verwerken', 'secondary', 'submit', false); ?>
            </form>
<?php
}

/** Where the registrations come from: sheet URL and tab. */
function avbk_render_activity_source_settings($config): void {
?><table class="form-table" style="max-width:700px">
                <tr>
                    <th><label for="sheet_url">Sheet-link</label></th>
                    <td><input type="url" id="sheet_url" name="sheet_url" class="regular-text" value="<?php echo esc_attr($config['sheet_url']); ?>" style="width:32em">
                        <p class="description">De "Delen"-link van de Google Sheet (moet op "Iedereen met de link kan bekijken" staan). Leeg laten als je in plaats daarvan Excel-bestanden gaat uploaden.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="header_row">Rij met kolomkoppen</label></th>
                    <td><input type="number" id="header_row" name="header_row" min="1" step="1" value="<?php echo esc_attr(max(1, (int) $config['header_row'])); ?>" style="width:6em">
                        <p class="description">Het rijnummer waarin de kopjes staan, bijvoorbeeld <strong>3</strong> als de eerste twee rijen een titel of uitleg bevatten. Geldt voor zowel Google Sheets als Excel-upload.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="last_data_row">Laatste gegevensrij</label></th>
                    <td><input type="number" id="last_data_row" name="last_data_row" min="0" step="1" value="<?php echo esc_attr((int) ($config['last_data_row'] ?? 0) ?: ''); ?>" style="width:6em" placeholder="automatisch">
                        <p class="description">Optioneel Excel/Sheet-rijnummer. Laat leeg voor automatisch: de import stopt bij de eerste rij met “Totaal”.</p>
                    </td>
                </tr>
            </table>
<?php
}

/** The form for uploading the sheet as a file. */
function avbk_render_activity_upload_form($activity_id): void {
?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" style="margin:1rem 0 1.5rem">
            <?php wp_nonce_field('avbk_sheet_import_upload'); ?>
            <input type="hidden" name="action" value="avbk_sheet_import_upload">
            <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
            <p class="description">Of upload een Excel-bestand (.xlsx) met dezelfde kolomindeling als hieronder ingesteld:</p>
            <div class="avbk-dropzone" style="max-width:32em">
                <span class="avbk-dropzone-text">Sleep een .xlsx-bestand hierheen, of klik om te kiezen</span>
                <input type="file" name="sheet_file" accept=".xlsx" aria-label="Excel-bestand (.xlsx)" required>
            </div>
            <?php submit_button('Upload en verwerk', 'secondary', 'submit', false); ?>
        </form>
<?php
}

/** The first rows of the sheet as they were read. */
function avbk_render_activity_raw_preview($raw_preview_rows): void {
    if ($raw_preview_rows) : ?>
            <h2>Eerste drie regels bronbestand</h2>
            <p class="description">De eerste drie niet-lege regels uit de Google Sheet of het Excel-bestand. Zo kun je controleren op welke rij de kolomkoppen staan.</p>
            <div style="max-width:100%;overflow:auto;margin-bottom:1.5rem">
                <table class="wp-list-table widefat striped" style="width:max-content;min-width:100%">
                    <thead><tr>
                        <th scope="col">Rij</th>
                        <?php
                        $preview_column_count = max(array_map(fn($row) => $row['cells'] ? max(array_keys($row['cells'])) + 1 : 0, $raw_preview_rows));
                        for ($preview_column = 0; $preview_column < $preview_column_count; $preview_column++) : ?>
                            <th scope="col" style="min-width:10em"><?php echo esc_html(AVBK_Sheet_Import::index_to_letter($preview_column)); ?></th>
                        <?php endfor; ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($raw_preview_rows as $preview_row) : ?><tr>
                            <th scope="row"><?php echo esc_html($preview_row['row_number']); ?></th>
                            <?php for ($preview_column = 0; $preview_column < $preview_column_count; $preview_column++) : ?>
                                <td><?php echo esc_html(mb_strimwidth((string) ($preview_row['cells'][$preview_column] ?? ''), 0, 120, '…')); ?></td>
                            <?php endfor; ?>
                        </tr><?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
<?php
}

/** Why the sheet columns could not be read. */
function avbk_render_activity_headers_notice($headers_result, $sheet_headers): void {
    if ($headers_result['error']) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html($headers_result['error']); ?></p></div>
        <?php elseif (!$sheet_headers) : ?>
            <p class="description"><em>Vul hierboven een sheet-link in en sla op, óf upload eenmalig een Excel-bestand — de pagina laadt dan opnieuw en toont hierna een keuzelijst met de echte kolomkoppen, in plaats van kolomletters.</em></p>
        <?php endif; ?>
<?php
}

/** Settings of the sheet import: header row, price and options. */
function avbk_render_activity_sheet_settings($config, $sheet_headers, $activities, $activity_id): void {
?><table class="form-table" style="max-width:700px">
                <tr>
                    <th><label for="price_per_person">Vast bedrag per persoon</label></th>
                    <td>&euro; <input type="text" id="price_per_person" name="price_per_person" value="<?php echo esc_attr($config['price_per_person'] ? number_format((float) $config['price_per_person'], 2, ',', '') : ''); ?>" style="width:6em" placeholder="0,00">
                        <p class="description">Leeg of 0 laten als er geen automatische bijdrage per persoon aangemaakt hoeft te worden (alleen deelname registreren). Wordt genegeerd voor een slot met een eigen "Bedrag-kolom" hieronder (bijv. een drankrekening waar iedereen een ander bedrag heeft).</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="timestamp_column">Inschrijfdatum</label></th>
                    <td>
                        <?php if ($sheet_headers) : ?>
                            <select id="timestamp_column" name="timestamp_column" data-avbk-column-select style="max-width:28em">
                                <option value="">&mdash; niet gebruikt &mdash;</option>
                                <?php foreach ($sheet_headers as $letter => $header_text) : ?>
                                    <option value="<?php echo esc_attr($letter); ?>" <?php selected($config['timestamp_column'], $letter); ?>>
                                        <?php echo esc_html($letter . ' — ' . ($header_text !== '' ? $header_text : '(lege kolomkop)')); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else : ?>
                            <input type="text" id="timestamp_column" name="timestamp_column" value="<?php echo esc_attr($config['timestamp_column']); ?>" style="width:5em" placeholder="bijv. A">
                        <?php endif; ?>
                        <p class="description">Kies de Google Forms-kolom “Tijdstempel”/“Timestamp”. Deze oorspronkelijke formulierdatum blijft bewaard bij latere verversingen.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="timestamp_format">Datumformaat inschrijfdatum</label></th>
                    <td>
                        <select id="timestamp_format" name="timestamp_format">
                            <option value="mdy" <?php selected($config['timestamp_format'] ?? 'mdy', 'mdy'); ?>>Maand/dag/jaar (Google Forms-standaard)</option>
                            <option value="dmy" <?php selected($config['timestamp_format'] ?? 'mdy', 'dmy'); ?>>Dag/maand/jaar</option>
                        </select>
                        <p class="description">Google Forms schrijft de tijdstempel altijd als maand/dag/jaar, ongeacht de taal van het formulier — laat dit op de standaard staan tenzij de bron iets anders is. Bij een datum als 9/11 kan de code dit niet zelf aan losse rijen zien (9 en 11 zijn allebei een geldige dag én maand), vandaar deze instelling in plaats van gokken.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="attendance_column">Aanwezig-kolom (optioneel)</label></th>
                    <td>
                        <?php if ($sheet_headers) : ?>
                            <select id="attendance_column" name="attendance_column" data-avbk-column-select style="max-width:28em">
                                <option value="">&mdash; niet gebruikt (elke rij is deelnemer) &mdash;</option>
                                <?php foreach ($sheet_headers as $letter => $header_text) : ?>
                                    <option value="<?php echo esc_attr($letter); ?>" <?php selected($config['attendance_column'] ?? '', $letter); ?>>
                                        <?php echo esc_html($letter . ' — ' . ($header_text !== '' ? $header_text : '(lege kolomkop)')); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else : ?>
                            <input type="text" id="attendance_column" name="attendance_column" value="<?php echo esc_attr($config['attendance_column'] ?? ''); ?>" style="width:5em" placeholder="bijv. D">
                        <?php endif; ?>
                        <p class="description">Voor formulieren met een vraag als &ldquo;Ben je erbij?&rdquo;: rijen met &ldquo;Nee&rdquo; worden niet als deelnemer of bijdrage geïmporteerd (een &ldquo;Ja&rdquo; op de nieuwsbrief zet het kenmerk wel aan).</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="match_activity_id">Koppelen via deelnemers van</label></th>
                    <td>
                        <select id="match_activity_id" name="match_activity_id" style="max-width:28em">
                            <option value="0">&mdash; alleen deze activiteit &mdash;</option>
                            <?php foreach ($activities as $matching_activity) :
                                if ((int) $matching_activity->id === $activity_id) {
                                    continue;
                                }
                                ?>
                                <option value="<?php echo esc_attr($matching_activity->id); ?>" <?php selected((int) ($config['match_activity_id'] ?? 0), (int) $matching_activity->id); ?>>
                                    <?php echo esc_html($matching_activity->name . ' (' . $matching_activity->year . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">Gebruik bijvoorbeeld bij “Drankrekening Kamp” de deelnemers van het bijbehorende archeologiekamp. Bij meerdere actieve leden met dezelfde voornaam geeft één inschrijving in die activiteit de doorslag.</p>
                    </td>
                </tr>
            </table>
<?php
}

/** The column mapping table of the sheet. */
function avbk_render_activity_column_mapping($config, $sheet_headers): void {
?><table class="wp-list-table widefat striped" style="max-width:1200px">
                <thead><tr><th scope="col">Slot</th><th scope="col">Naam <em>(of e-mail)</em></th><th scope="col">E-mail <em>(of naam)</em></th><th scope="col">Allergie/notitie</th><th scope="col">Overige notitie</th><th scope="col">Bedrag <em>(optioneel)</em></th><th scope="col">Nieuwsbrief <em>(optioneel)</em></th></tr></thead>
                <tbody>
                <?php
                $slot_field_labels = [
                    'slot_name'       => 'Naam',
                    'slot_email'      => 'E-mail',
                    'slot_diet'       => 'Allergie/notitie',
                    'slot_notes'      => 'Overige notitie',
                    'slot_amount'     => 'Bedrag',
                    'slot_newsletter' => 'Nieuwsbrief',
                ];
                for ($i = 0; $i < AVBK_Sheet_Import::MAX_SLOTS; $i++) :
                    $slot = $config['slots'][$i] ?? ['name' => '', 'email' => '', 'diet' => '', 'notes' => '', 'amount' => '', 'newsletter' => ''];
                    $slot_label = $i === 0 ? 'Persoon 1 (hoofdaanmelder)' : 'Persoon ' . ($i + 1) . ' (optioneel)';
                    $slot_inputs = [
                        'slot_name'       => $slot['name'] ?? '',
                        'slot_email'      => $slot['email'] ?? '',
                        'slot_diet'       => $slot['diet'] ?? '',
                        'slot_notes'      => $slot['notes'] ?? '',
                        'slot_amount'     => $slot['amount'] ?? '',
                        'slot_newsletter' => $slot['newsletter'] ?? '',
                    ];
                    ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($slot_label); ?></th>
                        <?php foreach ($slot_inputs as $input_name => $value) :
                            $aria_label = ($slot_field_labels[$input_name] ?? $input_name) . ' ' . $slot_label;
                        ?>
                            <td>
                                <?php avbk_render_activity_column_field($sheet_headers, $input_name, $aria_label, $value); ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endfor; ?>
                </tbody>
            </table>
<?php
}

/** One column choice: a dropdown of the sheet's columns, or a text field when they are unknown. */
function avbk_render_activity_column_field($sheet_headers, $input_name, $aria_label, $value): void {
    if ($sheet_headers) : ?>
                                    <select name="<?php echo esc_attr($input_name); ?>[]" data-avbk-column-select aria-label="<?php echo esc_attr($aria_label); ?>" style="max-width:20em">
                                        <option value="">&mdash; niet gebruikt &mdash;</option>
                                        <?php foreach ($sheet_headers as $letter => $header_text) : ?>
                                            <option value="<?php echo esc_attr($letter); ?>" <?php selected($value, $letter); ?>>
                                                <?php // Google Forms repeats the same question text per attendee slot (e.g. "Naam" for slot 2, 3, 4...), so the letter must be shown too or every slot's dropdown looks identical. ?>
                                                <?php echo esc_html($letter . ' — ' . ($header_text !== '' ? $header_text : '(lege kolomkop)')); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else : ?>
                                    <input type="text" name="<?php echo esc_attr($input_name); ?>[]" value="<?php echo esc_attr($value); ?>" aria-label="<?php echo esc_attr($aria_label); ?>" style="width:5em" placeholder="bijv. B">
                                <?php endif; ?>
<?php
}

/** Possible header rows found in the sheet preview. */
function avbk_render_activity_header_candidates($preview_header_candidates): void {
    if ($preview_header_candidates) : ?>
            <script>
            (() => {
                const headerRow = document.getElementById('header_row');
                const matchActivity = document.getElementById('match_activity_id');
                const candidates = <?php echo wp_json_encode($preview_header_candidates); ?>;
                if (matchActivity) {
                    matchActivity.addEventListener('change', () => {
                        const sourceMatchActivity = document.getElementById('avbk_source_match_activity_id');
                        if (sourceMatchActivity) sourceMatchActivity.value = matchActivity.value;
                    });
                }
                if (!headerRow) return;
                headerRow.addEventListener('change', () => {
                    const headers = candidates[headerRow.value];
                    if (!headers) return;
                    const configHeaderRow = document.getElementById('avbk_config_header_row');
                    if (configHeaderRow) configHeaderRow.value = headerRow.value;
                    document.querySelectorAll('[data-avbk-column-select]').forEach((select) => {
                        const selected = select.value;
                        select.replaceChildren(new Option('— niet gebruikt —', ''));
                        Object.entries(headers).forEach(([letter, heading]) => {
                            select.add(new Option(`${letter} — ${heading || '(lege kolomkop)'}`, letter));
                        });
                        select.value = Object.prototype.hasOwnProperty.call(headers, selected) ? selected : '';
                    });
                });
            })();
            </script>
        <?php endif; ?>
<?php
}

/** Errors or the result counts of the last sheet import. */
function avbk_render_activity_import_status($import_result): void {
    if ($import_result['errors']) : ?>
                <div class="notice notice-error"><p><?php echo esc_html(implode(' ', $import_result['errors'])); ?></p></div>
            <?php else : ?>
                <div class="notice notice-success">
                    <p><?php echo esc_html(count($import_result['matched'])); ?> persoon/personen verwerkt<?php echo $import_result['unmatched'] ? ', ' . esc_html(count($import_result['unmatched'])) . ' niet herkend (zie hieronder)' : ''; ?>.</p>
                    <?php if (!empty($import_result['camp'])) : ?>
                        <p>Kampperiode: <?php echo esc_html($import_result['camp']['start_date']); ?> t/m <?php echo esc_html($import_result['camp']['end_date']); ?>.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
<?php
}

/** Warnings about registration dates in the sheet. */
function avbk_render_activity_date_warnings($import_result): void {
    if (!empty($import_result['date_warnings'])) : ?>
                <div class="notice notice-warning">
                    <p><strong>Controleer deze inschrijfdatums</strong> — mogelijk staat het datumformaat (hierboven, "Datumformaat inschrijfdatum") verkeerd:</p>
                    <ul style="list-style:disc; margin-left:1.5em">
                        <?php foreach ($import_result['date_warnings'] as $warning) : ?>
                            <li><?php echo esc_html($warning); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
<?php
}

/** Sheet rows that matched no member, with link, ignore and add-e-mail forms. */
function avbk_render_activity_unmatched_rows($import_result, $activity_id): void {
    if ($import_result['unmatched']) : ?>
                <h3 id="avbk-unmatched">Niet herkend &mdash; handmatig koppelen</h3>
                <p class="description">Deze namen/e-mailadressen konden niet eenduidig aan een bestaand lid worden gekoppeld. Maak eerst zo nodig een nieuw lid aan bij AV-PvH Leden, kies 'm dan hieronder.</p>
                <?php foreach ($import_result['unmatched'] as $person) : ?>
                    <?php avbk_render_activity_unmatched_person($person, $activity_id); ?>
                <?php endforeach; ?>
            <?php endif; ?>
<?php
}

/** One unmatched sheet row: link to a member, or ignore it. */
function avbk_render_activity_unmatched_person($person, $activity_id): void {
?><div class="avbk-review-row">
                        <p><strong><?php echo esc_html($person['name'] ?: $person['email']); ?></strong> &mdash; <?php echo esc_html($person['email'] ?: 'geen e-mail'); ?><?php echo $person['allergies'] ? ' — allergieën: ' . esc_html($person['allergies']) : ''; ?><?php echo !empty($person['amount']) ? ' — € ' . esc_html(number_format((float) $person['amount'], 2, ',', '.')) : ''; ?></p>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <?php wp_nonce_field('avbk_sheet_import_link_attendee'); ?>
                            <input type="hidden" name="action" value="avbk_sheet_import_link_attendee">
                            <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                            <input type="hidden" name="source_name" value="<?php echo esc_attr($person['name']); ?>">
                            <input type="hidden" name="source_email" value="<?php echo esc_attr($person['email']); ?>">
                            <input type="hidden" name="allergies" value="<?php echo esc_attr($person['allergies']); ?>">
                            <input type="hidden" name="notes" value="<?php echo esc_attr($person['notes']); ?>">
                            <input type="hidden" name="amount" value="<?php echo esc_attr($person['amount'] ?? 0); ?>">
                            <input type="hidden" name="registered_at" value="<?php echo esc_attr($person['registered_at'] ?? ''); ?>">
                            <input type="hidden" name="source_timestamp" value="<?php echo esc_attr($person['source_timestamp'] ?? ''); ?>">
                            <?php avbk_render_activity_person_extra_fields($person); ?>
                            <label style="display:block;margin:.4rem 0"><span class="screen-reader-text">Zoek lid</span><input type="search" class="avbk-unmatched-member-search" placeholder="Zoek lid, bijv. paul" aria-label="Zoek lid" style="width:20em"></label>
                            <label style="display:block;margin:.4rem 0"><input type="checkbox" class="avbk-show-inactive-members"> Toon inactieve leden</label>
                            <?php avbk_render_activity_member_select($person); ?>
                            <?php if (is_email($person['email'])) : ?>
                                <label style="display:block;margin:0.5rem 0">
                                    <input type="checkbox" name="add_source_email" value="1">
                                    Voeg <strong><?php echo esc_html($person['email']); ?></strong> ook toe aan de ledenadministratie van het gekozen lid
                                </label>
                            <?php endif; ?>
                            <?php submit_button('Koppel en verwerk', 'secondary', 'submit', false); ?>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-top:0.5rem">
                            <?php wp_nonce_field('avbk_sheet_import_ignore_attendee'); ?>
                            <input type="hidden" name="action" value="avbk_sheet_import_ignore_attendee">
                            <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                            <input type="hidden" name="source_name" value="<?php echo esc_attr($person['name']); ?>">
                            <input type="hidden" name="source_email" value="<?php echo esc_attr($person['email']); ?>">
                            <input type="hidden" name="source_timestamp" value="<?php echo esc_attr($person['source_timestamp'] ?? ''); ?>">
                            <button type="submit" class="button">Negeer deze bronregel</button>
                        </form>
                    </div>
<?php
}

/** Newsletter choice and camp days of an unmatched row, as hidden fields. */
function avbk_render_activity_person_extra_fields($person): void {
    if (!empty($person['newsletter'])) : ?>
                                <input type="hidden" name="newsletter" value="1">
                            <?php endif; ?>
                            <?php if (isset($person['camp_days'])) : ?>
                                <input type="hidden" name="camp_days" value="<?php echo esc_attr(wp_json_encode($person['camp_days'])); ?>">
                                <input type="hidden" name="camp_nawacht" value="<?php echo !empty($person['camp_nawacht']) ? '1' : ''; ?>">
                            <?php endif; ?>
<?php
}

/** Member dropdown with the likely matches first. */
function avbk_render_activity_member_select($person): void {
?><select name="member_id" class="avbk-unmatched-member-select" aria-label="Kies lid" required>
                                <option value="">&mdash; kies lid (ook oud-leden/bezoekers) &mdash;</option>
                                <?php if (!empty($person['suggestions'])) : ?>
                                    <optgroup label="Waarschijnlijke actieve leden">
                                        <?php foreach ($person['suggestions'] as $suggestion) :
                                            $suggested_member = $suggestion['member']; ?>
                                            <option value="<?php echo esc_attr($suggested_member->id); ?>">
                                                <?php echo esc_html(avpvh_format_name($suggested_member, 'list') . ' — overeenkomst ' . $suggestion['score'] . '%' . (!empty($suggestion['registered']) ? ', al ingeschreven' : '')); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <optgroup label="Alle leden">
                                <?php endif; ?>
                                <?php foreach (AVPVH_DB::get_members() as $m) : ?>
                                    <option value="<?php echo esc_attr($m->id); ?>" data-member-status="<?php echo esc_attr($m->status); ?>"><?php echo esc_html(avpvh_format_name($m, 'list') . ' (' . $m->status . ')'); ?></option>
                                <?php endforeach; ?>
                                <?php if (!empty($person['suggestions'])) : ?></optgroup><?php endif; ?>
                            </select>
<?php
}

/** Summary of sheet rows that matched no member. */
function avbk_render_activity_unmatched_summary($import_result): void {
    if ($import_result && $import_result['unmatched']) : ?>
            <script>
            document.querySelectorAll('.avbk-review-row').forEach(function (row) {
                var search = row.querySelector('.avbk-unmatched-member-search');
                var inactive = row.querySelector('.avbk-show-inactive-members');
                var select = row.querySelector('.avbk-unmatched-member-select');
                if (!search || !inactive || !select) return;
                function filterMembers() {
                    var needle = search.value.trim().toLowerCase();
                    Array.prototype.forEach.call(select.options, function (option) {
                        if (!option.value) return;
                        var isInactive = option.dataset.memberStatus === 'inactive';
                        option.hidden = (!inactive.checked && isInactive) || (needle && option.textContent.toLowerCase().indexOf(needle) === -1);
                    });
                }
                search.addEventListener('input', filterMembers);
                inactive.addEventListener('change', filterMembers);
                filterMembers();
            });
            </script>
        <?php endif; ?>
<?php
}

/** Rows whose sheet data conflicts with the member record. */
function avbk_render_activity_import_conflicts($import_result): void {
    if (!empty($import_result['conflicts'])) : ?>
            <h3 id="avbk-conflicts">Handmatige wijzigingen afwijkend van bronbestand</h3>
            <p class="description">
                Deze velden zijn sinds de vorige import handmatig aangepast en wijken nu af van wat het bronbestand zegt &mdash; de handmatige waarde is behouden. Kies hieronder zelf of het bronbestand alsnog moet overnemen.
            </p>
            <?php foreach ($import_result['conflicts'] as $conflict) : ?>
                <div class="avbk-review-row">
                    <p>
                        <strong><?php echo esc_html($conflict['member_name']); ?></strong>
                        &mdash; <?php echo esc_html($conflict['field_label']); ?>:
                        huidig <em>&ldquo;<?php echo esc_html($conflict['current_value'] ?: '(leeg)'); ?>&rdquo;</em>,
                        bronbestand zegt <em>&ldquo;<?php echo esc_html($conflict['sheet_value'] ?: '(leeg)'); ?>&rdquo;</em>
                    </p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                        <?php wp_nonce_field('avbk_sheet_import_apply_sheet_value'); ?>
                        <input type="hidden" name="action" value="avbk_sheet_import_apply_sheet_value">
                        <input type="hidden" name="activity_id" value="<?php echo esc_attr($conflict['activity_id']); ?>">
                        <input type="hidden" name="member_id" value="<?php echo esc_attr($conflict['member_id']); ?>">
                        <input type="hidden" name="field" value="<?php echo esc_attr($conflict['field']); ?>">
                        <input type="hidden" name="value" value="<?php echo esc_attr($conflict['sheet_value']); ?>">
                        <button type="submit" class="button">Neem bronbestand-waarde over</button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
<?php
}

/** Result notices of a payment request. */
function avbk_render_activity_payment_request_notices(): void {
    if (isset($_GET['payment_requested'])) : ?>
            <div class="notice notice-success is-dismissible"><p>Betaalverzoek verstuurd.</p></div>
        <?php elseif (isset($_GET['payment_request_failed'])) : ?>
            <div class="notice notice-error is-dismissible"><p>Betaalverzoek kon niet worden verstuurd (geen openstaand bedrag, geen e-mailadres bekend, of het versturen is mislukt).</p></div>
        <?php endif; ?>
<?php
}

/** Summary tiles and the participants table with paid, refunded, due and open totals. */
function avbk_render_activity_participants_table($activity_id, $participants, $config): void {
    $rows = [];
    foreach ($participants as $p) {
        $rows[] = ['participant' => $p, 'values' => avbk_activity_participant_values($p, $activity_id, $config)];
    }
    $summary = avbk_activity_participants_summary($rows);
    avbk_render_activity_participants_summary($summary);
?><p class="description">Zoek of filter in de velden onder de kolomkoppen. Klik op een kolomkop om te sorteren.</p>
            <p class="description">Iedereen met een openstaand bedrag tegelijk om betaling vragen? Dat doe je via <a href="<?php echo esc_url(admin_url('admin.php?page=avbk-reminders')); ?>">Herinneringen</a>; filter daar in de kolom Posten op deze activiteit.</p>
            <div data-avpvh-sortable>
            <div class="avpvh-table-tools">
                <button type="button" class="button button-small avpvh-col-toggle-btn">Kolommen</button>
                <span class="avpvh-col-toggle-panel" hidden></span>
            </div>
            <div class="avpvh-table-wrap">
            <table data-storage-key="avbk_activity_payments_hidden_cols_<?php echo esc_attr($activity_id); ?>" class="widefat striped avpvh-sortable-table">
                <thead><tr>
                    <th scope="col" data-col="naam">Naam</th>
                    <th scope="col" data-col="bank" class="avpvh-col-optional">Bank(en)</th>
                    <th scope="col" data-col="bank_naam" data-filter="select" class="avpvh-col-optional">Bank</th>
                    <th scope="col" data-col="land" data-filter="select" class="avpvh-col-optional">Land</th>
                    <th scope="col" data-col="ingeschreven" data-filter="select">Ingeschreven op</th>
                    <th scope="col" data-col="allergieen" class="avpvh-col-optional">Allergieën</th>
                    <th scope="col" data-col="notities" class="avpvh-col-optional">Notities</th>
                    <th scope="col" data-col="betaald" data-type="number">Betaald</th>
                    <th scope="col" data-col="terugbetaald" data-type="number">Terugbetaald</th>
                    <th scope="col" data-col="totaal" data-type="number" data-filter="select">Berekend totaal</th>
                    <th scope="col" data-col="open" data-type="number">Nog te betalen</th>
                    <th scope="col" data-col="status" data-filter="select">Status</th>
                    <th scope="col" data-col="betaalverzoek" data-filter="select">Betaalverzoek</th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $row) : ?>
                    <?php avbk_render_activity_participant_row($row['participant'], $row['values'], $activity_id); ?>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr>
                    <th scope="row">Totaal</th><td></td><td></td><td></td><td></td><td></td><td></td>
                    <td data-total-col="betaald" data-sort-value="<?php echo esc_attr(number_format($summary['net_paid_total'], 2, '.', '')); ?>">&euro; <?php echo esc_html(number_format($summary['net_paid_total'], 2, ',', '.')); ?></td>
                    <td data-total-col="terugbetaald" data-sort-value="<?php echo esc_attr(number_format($summary['refunded_total'], 2, '.', '')); ?>">&euro; <?php echo esc_html(number_format($summary['refunded_total'], 2, ',', '.')); ?></td>
                    <td data-total-col="totaal" data-sort-value="<?php echo esc_attr(number_format($summary['due_total'], 2, '.', '')); ?>">&euro; <?php echo esc_html(number_format($summary['due_total'], 2, ',', '.')); ?></td>
                    <td data-total-col="open" data-sort-value="<?php echo esc_attr(number_format($summary['open_total'], 2, '.', '')); ?>">&euro; <?php echo esc_html(number_format($summary['open_total'], 2, ',', '.')); ?></td>
                    <td></td><td></td>
                </tr></tfoot>
            </table>
            </div>
            </div>
<?php
}

/**
 * Counts and euro totals across all participants of an activity.
 *
 * @param array<int, array{participant: object, values: array<string, mixed>}> $rows
 * @return array{total_count: int, paying_count: int, refunded_count: int, open_count: int, net_paid_total: float, refunded_total: float, due_total: float, open_total: float}
 */
function avbk_activity_participants_summary(array $rows): array {
    $summary = [
        'total_count'    => count($rows),
        'paying_count'   => 0,
        'refunded_count' => 0,
        'open_count'     => 0,
        'net_paid_total' => 0.0,
        'refunded_total' => 0.0,
        'due_total'      => 0.0,
        'open_total'     => 0.0,
    ];
    foreach ($rows as $row) {
        $values = $row['values'];
        // Net of refunds, the same value the Betaald cell sorts and filters on.
        $summary['net_paid_total'] += $values['net_paid'];
        $summary['refunded_total'] += $values['refunded'];
        $summary['due_total'] += $values['due'];
        $summary['open_total'] += $values['open'];
        if ($values['net_paid'] > 0.005) {
            $summary['paying_count']++;
        }
        if ($values['refunded'] > 0.005) {
            $summary['refunded_count']++;
        }
        if ($values['open'] > 0.005) {
            $summary['open_count']++;
        }
    }
    return $summary;
}

/** Dutch singular/plural participant count label. */
function avbk_activity_participant_count_label(int $count): string {
    return $count . ' ' . ($count === 1 ? 'deelnemer' : 'deelnemers');
}

/** Summary tiles above the participants table: paying count, net received, refunded and open. */
function avbk_render_activity_participants_summary(array $summary): void {
    $refunded_label = 'Terugbetaald';
    if ($summary['refunded_count'] > 0) {
        $refunded_label .= ' (' . avbk_activity_participant_count_label($summary['refunded_count']) . ')';
    }
    $open_label = 'Nog te betalen';
    if ($summary['open_count'] > 0) {
        $open_label .= ' (' . avbk_activity_participant_count_label($summary['open_count']) . ')';
    }
?><div class="avbk-stat-grid">
                <div class="avbk-stat-tile">
                    <span class="avbk-stat-value"><?php echo esc_html((string) $summary['paying_count']); ?></span>
                    <span class="avbk-stat-label">Betalende deelnemers (van <?php echo esc_html((string) $summary['total_count']); ?>)</span>
                </div>
                <div class="avbk-stat-tile">
                    <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($summary['net_paid_total'], 2, ',', '.')); ?></span>
                    <span class="avbk-stat-label">Netto ontvangen</span>
                </div>
                <div class="avbk-stat-tile">
                    <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($summary['refunded_total'], 2, ',', '.')); ?></span>
                    <span class="avbk-stat-label"><?php echo esc_html($refunded_label); ?></span>
                </div>
                <div class="avbk-stat-tile">
                    <span class="avbk-stat-value">&euro; <?php echo esc_html(number_format($summary['open_total'], 2, ',', '.')); ?></span>
                    <span class="avbk-stat-label"><?php echo esc_html($open_label); ?></span>
                </div>
            </div>
<?php
}

/** Script for the activity picker and the column mapping. */
function avbk_render_activity_payments_script(): void {
?><script>
    document.addEventListener('DOMContentLoaded', function () {
        var headings = Array.prototype.slice.call(document.querySelectorAll('.wrap > h2, .wrap > h3'));
        var wanted = ['Aanmeldingen', 'Eerste drie regels bronbestand', 'Kolomindeling', 'Niet herkend'];
        headings.forEach(function (heading) {
            var title = heading.textContent.trim();
            var label = wanted.find(function (item) { return title.indexOf(item) === 0; });
            if (!label || heading.parentElement.classList.contains('avbk-collapsible-block')) return;
            var details = document.createElement('details');
            details.className = 'avbk-collapsible-block';
            var summary = document.createElement('summary');
            summary.textContent = title;
            var content = document.createElement('div');
            content.className = 'avbk-collapsible-content';
            heading.parentNode.insertBefore(details, heading);
            details.appendChild(summary);
            details.appendChild(content);
            content.appendChild(heading);
            var node = details.nextElementSibling;
            while (node && !(/^H[23]$/.test(node.tagName))) {
                var next = node.nextElementSibling;
                content.appendChild(node);
                node = next;
            }
        });
    });
    </script>
<?php
}

/**
 * One participant: member, bank accounts, registration, diet, notes,
 * paid, due and the payment request controls.
 *
 * @param array<string, mixed> $values From avbk_activity_participant_values().
 */
function avbk_render_activity_participant_row(object $p, array $values, int $activity_id): void {
    ['paid' => $paid, 'refunded' => $refunded, 'net_paid' => $net_paid, 'due' => $due, 'waived' => $waived, 'open' => $open, 'status' => $status, 'remaining' => $remaining, 'registration_meta' => $registration_meta, 'payments' => $payments, 'payment_request' => $payment_request, 'registration_sort' => $registration_sort, 'known_ibans' => $known_ibans, 'bank_names' => $bank_names, 'countries' => $countries] = $values;
    ?>
                    <tr>
                        <td><a href="<?php echo esc_url(add_query_arg(['page' => 'avpvh-member-detail', 'id' => $p->member_id], admin_url('admin.php'))); ?>" target="_blank"><?php echo esc_html(avpvh_format_name($p, 'list')); ?></a></td>
                        <td data-filter-value="<?php echo esc_attr(implode(', ', wp_list_pluck($known_ibans, 'iban'))); ?>">
                            <?php avbk_render_activity_participant_ibans($known_ibans); ?>
                        </td>
                        <td data-filter-value="<?php echo esc_attr(implode(', ', $bank_names)); ?>"><?php echo esc_html($bank_names ? implode(', ', $bank_names) : '—'); ?></td>
                        <td data-filter-value="<?php echo esc_attr(implode(', ', $countries)); ?>"><?php echo esc_html($countries ? implode(', ', $countries) : '—'); ?></td>
                        <td style="white-space:nowrap" data-sort-value="<?php echo esc_attr($registration_sort); ?>" data-filter-value="<?php echo esc_attr($registration_meta && ($registration_meta->registered_at || $registration_meta->source_timestamp) ? 'Datum bekend' : 'Geen datum'); ?>">
                            <?php avbk_render_activity_registration_date($registration_meta); ?>
                        </td>
                        <td><?php echo esc_html($p->diet ?: '—'); ?></td>
                        <td><?php echo esc_html($p->notes ?: '—'); ?></td>
                        <td data-sort-value="<?php echo esc_attr(number_format($net_paid, 2, '.', '')); ?>">
                            <?php avbk_render_activity_participant_payments($paid, $payments, $refunded, (int) $p->member_id); ?>
                        </td>
                        <td data-sort-value="<?php echo esc_attr(number_format($refunded, 2, '.', '')); ?>">
                            <?php avbk_render_activity_participant_refunded($refunded, (int) $p->member_id); ?>
                        </td>
                        <td data-sort-value="<?php echo esc_attr(number_format($due, 2, '.', '')); ?>">
                            <?php echo esc_html($waived ? 'Kwijtgescholden' : '€ ' . number_format($due, 2, ',', '.')); ?>
                        </td>
                        <td data-sort-value="<?php echo esc_attr(number_format($open, 2, '.', '')); ?>">
                            <?php echo esc_html('€ ' . number_format($open, 2, ',', '.')); ?>
                        </td>
                        <td><?php echo esc_html($status); ?></td>
                        <td data-filter-value="<?php echo esc_attr($payment_request ? 'Gevraagd' : 'Niet gevraagd'); ?>">
                            <?php avbk_render_activity_payment_request($remaining, $activity_id, $p, $payment_request); ?>
                        </td>
                    </tr>
<?php
}

/**
 * What the participants table shows for one participant: paid, due,
 * remaining and status from their fee item (the activity price when there
 * is none yet; nothing when it is waived), payments, last payment request,
 * registration and bank accounts.
 *
 * Almost every participant has at most one account, so the joined bank
 * names are also each one's clean, single filter value in the common case;
 * someone with two different banks just gets their own combined option in
 * the filter list rather than silently hiding one.
 *
 * @return array<string, mixed>
 */
function avbk_activity_participant_values(object $p, int $activity_id, array $config): array {
    $fee_item = AVBK_DB::get_fee_item_for_member_activity((int) $p->member_id, $activity_id);
    $paid = $fee_item ? AVBK_DB::get_fee_item_paid((int) $fee_item->id) : 0.0;
    $refunded = $fee_item && $paid > 0.005 ? AVBK_DB::get_refunded_for_fee_item((int) $fee_item->id) : 0.0;
    // A waived item (an honorary member's contribution, say) is owed by no one.
    $waived = $fee_item && $fee_item->status === 'waived';
    $due = $fee_item ? (float) $fee_item->amount_due : (float) $config['price_per_person'];
    if ($waived) {
        $due = 0.0;
    }
    $registration_meta = AVBK_DB::get_sheet_participation_meta($activity_id, (int) $p->member_id);
    $known_ibans = AVBK_DB::get_own_known_ibans((int) $p->member_id);
    $remaining = $fee_item && !$waived ? round($due - $paid, 2) : 0.0;
    return [
        'paid' => $paid,
        'refunded' => $refunded,
        'net_paid' => round($paid - $refunded, 2),
        'due' => $due,
        'waived' => $waived,
        'remaining' => $remaining,
        // What is still to come in; an overpayment leaves nothing open, not a negative amount.
        'open' => max(0.0, $remaining),
        'status' => avbk_activity_participant_status($fee_item, $waived, $paid, $remaining, $refunded),
        'registration_meta' => $registration_meta,
        'payments' => $fee_item ? AVBK_DB::get_payments_for_fee_item((int) $fee_item->id) : [],
        'payment_request' => $fee_item ? AVBK_DB::get_last_payment_request((int) $fee_item->id) : null,
        'registration_sort' => $registration_meta && $registration_meta->registered_at
            ? $registration_meta->registered_at
            : ($registration_meta->source_timestamp ?? ''),
        'known_ibans' => $known_ibans,
        'bank_names' => array_values(array_unique(array_map(fn($k) => AVBK_DB::iban_bank_name($k->iban), $known_ibans))),
        'countries' => array_values(array_unique(array_map(fn($k) => AVBK_DB::iban_country($k->iban), $known_ibans))),
    ];
}

/** Betaald, Deels betaald, Open, Terugbetaald, Deels terugbetaald, Kwijtgescholden, or Geen post. */
function avbk_activity_participant_status(?object $fee_item, bool $waived, float $paid, float $remaining, float $refunded = 0.0): string {
    return match (true) {
        !$fee_item                                      => 'Geen post',
        $waived                                         => 'Kwijtgescholden',
        $refunded > 0.005 && $paid - $refunded <= 0.005 => 'Terugbetaald',
        $refunded > 0.005                               => 'Deels terugbetaald',
        $remaining <= 0.005                             => 'Betaald',
        $paid > 0.005                                   => 'Deels betaald',
        default                                         => 'Open',
    };
}

/** Amount refunded for a participant, linking to their member page when non-zero. */
function avbk_render_activity_participant_refunded(float $refunded, int $member_id): void {
    if ($refunded > 0.005) : ?>
                                <a href="<?php echo esc_url(add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id], admin_url('admin.php'))); ?>" style="color:#8a2424">&euro; <?php echo esc_html(number_format($refunded, 2, ',', '.')); ?></a>
                            <?php else : ?>&mdash;<?php endif; ?>
<?php
}

/** The participant's known bank accounts. */
function avbk_render_activity_participant_ibans($known_ibans): void {
    if (!$known_ibans) : ?>&mdash;<?php else : foreach ($known_ibans as $known) : ?>
                                <div><?php echo esc_html($known->iban); ?><?php echo $known->account_name ? ' (' . esc_html($known->account_name) . ')' : ''; ?></div>
                            <?php endforeach; endif; ?>
<?php
}

/** When the participant registered, from the form or the sheet. */
function avbk_render_activity_registration_date($registration_meta): void {
    if ($registration_meta && $registration_meta->registered_at) : ?>
                                <?php echo esc_html(wp_date('d-m-Y H:i', strtotime($registration_meta->registered_at))); ?>
                            <?php elseif ($registration_meta && $registration_meta->source_timestamp) : ?>
                                <?php echo esc_html($registration_meta->source_timestamp); ?>
                            <?php else : ?>&mdash;<?php endif; ?>
<?php
}

/** The amount paid by a participant, with its transactions and what was refunded. */
function avbk_render_activity_participant_payments($paid, $payments, float $refunded = 0.0, int $member_id = 0): void {
    echo esc_html('€ ' . number_format($paid, 2, ',', '.')); ?>
                            <?php foreach ($payments as $payment) :
                                $transaction_url = add_query_arg(
                                    ['page' => 'avbk-transactions', 'show_all_years' => '1'],
                                    admin_url('admin.php')
                                ) . '#tx-' . (int) $payment->transaction_id;
                                ?>
                                <br><a href="<?php echo esc_url($transaction_url); ?>">
                                    <?php echo esc_html(wp_date('d-m-Y', strtotime($payment->transaction_date))); ?>
                                    &mdash; transactie #<?php echo esc_html($payment->transaction_id); ?>
                                </a>
                            <?php endforeach; ?>
                            <?php if ($refunded > 0.005) : ?>
                                <br><a href="<?php echo esc_url(add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id], admin_url('admin.php'))); ?>" style="color:#8a2424">terugbetaald &minus;&euro; <?php echo esc_html(number_format($refunded, 2, ',', '.')); ?></a>
                            <?php endif; ?>
<?php
}

/** Request-payment form, mail preview and QR links, and when it was last requested. */
function avbk_render_activity_payment_request($remaining, $activity_id, $p, $payment_request): void {
    if ($remaining > 0.005) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                                    <?php wp_nonce_field('avbk_request_payment'); ?>
                                    <input type="hidden" name="action" value="avbk_request_payment">
                                    <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                                    <input type="hidden" name="member_id" value="<?php echo esc_attr($p->member_id); ?>">
                                    <?php submit_button($payment_request ? 'Opnieuw vragen' : 'Vraag om betaling', 'secondary small', 'submit', false); ?>
                                </form>
                                <?php
                                $preview_email_url = wp_nonce_url(
                                    add_query_arg(
                                        ['action' => 'avbk_preview_request_payment_email', 'activity_id' => $activity_id, 'member_id' => $p->member_id],
                                        admin_url('admin-post.php')
                                    ),
                                    'avbk_preview_request_payment_email'
                                );
                                ?>
                                <a href="<?php echo esc_url($preview_email_url); ?>" target="_blank" rel="noopener" class="button button-secondary button-small" style="margin-left:.3em">Vraag om betaling en voeg nog iets toe</a>
                                <?php
                                $preview_url = wp_nonce_url(
                                    add_query_arg(
                                        ['action' => 'avbk_preview_payment_request', 'activity_id' => $activity_id, 'member_id' => $p->member_id],
                                        admin_url('admin-post.php')
                                    ),
                                    'avbk_preview_payment_request'
                                );
                                ?>
                                <a href="<?php echo esc_url($preview_url); ?>" target="_blank" rel="noopener" class="button button-secondary button-small" style="margin-left:.3em">Toon QR</a>
                            <?php endif; ?>
                            <?php if ($payment_request) : ?>
                                <div class="description" style="white-space:nowrap">Gevraagd op <?php echo esc_html(mysql2date('d-m-Y H:i', $payment_request->requested_at)); ?></div>
                            <?php elseif ($remaining <= 0.005) : ?>&mdash;<?php endif; ?>
<?php
}
