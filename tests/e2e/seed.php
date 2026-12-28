<?php
/**
 * Test data for the browser tests: a made-up family on the wp-env site.
 * Run by `npm run e2e:seed` (wp eval-file). Wipes what an earlier run
 * made, so it can run again. Refuses any site that is not on localhost.
 *
 * - Anna Jansen, the wp-env admin's member: contribution open, weekend paid.
 * - Bram Jansen, same address (household): contribution paid.
 * - Cas Jansen, Anna's adult child elsewhere (pays along only): contribution
 *   paid, nothing open.
 * - Voorbeeld BV, a company with the account e2e-directeur (no site admin,
 *   like a director on a company site) as director, and the page /bedrijf/
 *   with its bookkeeping. company-annual.spec.cjs logs in as that account.
 */

if (!preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?/?$#', home_url())) {
    WP_CLI::error('Only for the local wp-env site, not ' . home_url());
}
if (!class_exists('AVPVH_DB') || !class_exists('AVBK_DB')) {
    WP_CLI::error('avpvh-members and avpvh-bookkeeping must be active.');
}

global $wpdb;
$year = (int) current_time('Y');

foreach (['avb_transaction_allocations', 'avb_transactions', 'avb_fee_items', 'avm_relationships', 'avm_addresses', 'avm_member_identities', 'avm_members', 'avm_directory_users'] as $table) {
    $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names
}

$member = static function (string $first, string $birth_date, ?int $wp_user_id = null): int {
    global $wpdb;
    $uid = 'e2e-' . strtolower($first);
    // Members reads names and e-mail through the directory cache (LLDAP on a real site).
    AVPVH_Directory_Cache::upsert(['uid' => $uid, 'mail' => $uid . '@example.test', 'display_name' => "{$first} Jansen"]);
    $id = AVPVH_DB::create_member($uid, $first, '', 'Jansen', $birth_date, 'active');
    if ($wp_user_id) {
        $wpdb->update("{$wpdb->prefix}avm_members", ['wp_user_id' => $wp_user_id], ['id' => $id]);
    }
    return $id;
};
$anna = $member('Anna', '1970-03-01', 1);
$bram = $member('Bram', '1968-07-12');
$cas  = $member('Cas', '1998-11-20');

$home = ['street' => 'Dorpsstraat', 'house_number' => '1', 'postal_code' => '1234 AB', 'city' => 'Voorbeeld', 'country' => 'NL'];
AVPVH_DB::add_member_address($anna, $home);
AVPVH_DB::add_member_address($bram, $home);
AVPVH_DB::add_member_address($cas, ['street' => 'Stationsweg', 'house_number' => '9', 'postal_code' => '5678 CD', 'city' => 'Elders', 'country' => 'NL']);

$labels = $wpdb->get_results("SELECT id, code FROM {$wpdb->prefix}avm_relationship_labels", OBJECT_K);
$label = static function (string $code) use ($labels): int {
    foreach ($labels as $row) {
        if ($row->code === $code) {
            return (int) $row->id;
        }
    }
    WP_CLI::error("Relationship label {$code} is missing.");
};
// "ouder" describes the related member: Cas's parent is Anna.
AVPVH_DB::add_relationship($cas, $anna, $label('ouder'));
AVPVH_DB::add_relationship($anna, $bram, $label('partner'));

$fee = static function (int $member_id, string $type, string $description, float $amount) use ($year): int {
    global $wpdb;
    $wpdb->insert("{$wpdb->prefix}avb_fee_items", [
        'member_id' => $member_id, 'type' => $type, 'year' => $year,
        'description' => $description, 'amount_due' => $amount, 'status' => 'open',
    ]);
    return (int) $wpdb->insert_id;
};
$pay = static function (int $fee_item_id, int $member_id, float $amount, string $date): void {
    global $wpdb;
    $wpdb->insert("{$wpdb->prefix}avb_transactions", [
        'transaction_date' => $date, 'amount' => $amount, 'direction' => 'in',
        'counterparty_name' => 'Jansen', 'dedupe_hash' => hash('sha256', "e2e-{$fee_item_id}"), 'status' => 'matched',
    ]);
    $wpdb->insert("{$wpdb->prefix}avb_transaction_allocations", [
        'transaction_id' => (int) $wpdb->insert_id, 'fee_item_id' => $fee_item_id,
        'member_id' => $member_id, 'amount' => $amount,
    ]);
};

$fee($anna, 'contribution', "Contributie {$year}", 50.0);
$pay($fee($anna, 'event', 'Weekend', 100.0), $anna, 100.0, "{$year}-02-21");
$pay($fee($bram, 'contribution', "Contributie {$year}", 50.0), $bram, 50.0, "{$year}-03-14");
$pay($fee($cas, 'contribution', "Contributie {$year}", 50.0), $cas, 50.0, "{$year}-04-01");

$page = get_page_by_path('bijdrage');
if (!$page) {
    wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'bijdrage', 'post_title' => 'Bijdrage', 'post_content' => '[avpvh_bk_balance]']);
}

// The company portal: wipe what an earlier run stored, then one company.
foreach (['avb_company_journal_lines', 'avb_company_journal_entries', 'avb_company_accounts', 'avb_company_card_transactions', 'avb_company_documents', 'avb_company_transactions', 'avb_company_users', 'avb_companies'] as $table) {
    $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names
}
// NL91ABNA0417164300 is the IBAN of the textbook example, no real account.
$wpdb->insert("{$wpdb->prefix}avb_companies", ['name' => 'Voorbeeld BV', 'iban' => 'NL91ABNA0417164300', 'sheet_prefix' => 'Voorbeeld', 'created_by' => 1]);
$company = (int) $wpdb->insert_id;
// A test password for this local site only; company-annual.spec.cjs uses the same.
$director = get_user_by('login', 'e2e-directeur');
$director_id = $director ? $director->ID : wp_insert_user(['user_login' => 'e2e-directeur', 'user_email' => 'e2e-directeur@example.test', 'display_name' => 'Piet Jansen', 'role' => 'subscriber', 'user_pass' => 'e2e-directeur-test-only']);
if (is_wp_error($director_id)) {
    WP_CLI::error($director_id->get_error_message());
}
wp_set_password('e2e-directeur-test-only', $director_id);
$wpdb->insert("{$wpdb->prefix}avb_company_users", ['company_id' => $company, 'user_id' => $director_id, 'role' => 'ceo']);
if (!get_page_by_path('bedrijf')) {
    wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'bedrijf', 'post_title' => 'Bedrijf', 'post_content' => '[avbk_company_bookkeeping]']);
}

WP_CLI::success("Seeded members {$anna} (Anna), {$bram} (Bram), {$cas} (Cas), company {$company} and the pages /bijdrage/ and /bedrijf/.");
