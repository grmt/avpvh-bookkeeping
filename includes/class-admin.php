<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/functions-mail.php';
require_once __DIR__ . '/class-mail-recipient.php';

class AVBK_Admin implements AVBK_Component {

    public const DEFAULT_PAYMENT_EMAIL_LOGIN_TEXT = "Inloggen: gebruik als gebruikersnaam je e-mailadres. Als je nog niet eerder bent ingelogd of je je wachtwoord niet weet, klik dan [wachtwoord-link].\n\nAls je met je browser al bent ingelogd bij Google (Gmail) of Microsoft (Outlook/Hotmail), kun je ook de knop Inloggen met Google respectievelijk Inloggen met Microsoft proberen. Dan heb je geen (nieuw) wachtwoord nodig. Het e-mailadres moet wel overeenkomen met het adres dat bij de vereniging bekend is.";
    private const NO_SETTLEMENT = ['applied' => 0.0, 'sources' => [], 'left' => 0.0];
    public const DEFAULT_QR_CAPTION_TEXT = 'Scan deze QR-code met je bankieren-app:';
    public const DEFAULT_GENERIC_PAYMENT_LINK_TEXT = 'Je kan betalen via deze betaallink: [link]';

    public function register(): void {
        add_action('admin_menu', [$this, 'register_menus'], 5);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_post_avbk_upload_import',        [$this, 'handle_upload_import']);
        add_action('admin_post_avbk_save_bank_import_layout', [$this, 'handle_save_bank_import_layout']);
        add_action('admin_post_avbk_confirm_transaction',  [$this, 'handle_confirm_transaction']);
        add_action('admin_post_avbk_save_transaction_draft',  [$this, 'handle_save_transaction_draft']);
        add_action('admin_post_avbk_clear_transaction_draft', [$this, 'handle_clear_transaction_draft']);
        add_action('admin_post_avbk_ignore_transaction',   [$this, 'handle_ignore_transaction']);
        add_action('admin_post_avbk_mark_transaction_duplicate', [$this, 'handle_mark_transaction_duplicate']);
        add_action('admin_post_avbk_unmark_transaction_duplicate', [$this, 'handle_unmark_transaction_duplicate']);
        add_action('admin_post_avbk_restore_ignored_transaction', [$this, 'handle_restore_ignored_transaction']);
        add_action('admin_post_avbk_set_transaction_activity', [$this, 'handle_set_transaction_activity']);
        add_action('admin_post_avbk_save_activity_rate',   [$this, 'handle_save_activity_rate']);
        add_action('admin_post_avbk_delete_activity_rate', [$this, 'handle_delete_activity_rate']);
        add_action('admin_post_avbk_copy_activity_rates',  [$this, 'handle_copy_activity_rates']);
        add_action('admin_post_avbk_waive_fee_item',       [$this, 'handle_waive_fee_item']);
        add_action('admin_post_avbk_donate_credit',        [$this, 'handle_donate_credit']);
        add_action('admin_post_avbk_update_fee_item_amount', [$this, 'handle_update_fee_item_amount']);
        add_action('admin_post_avbk_add_refund', [$this, 'handle_add_refund']);
        add_action('admin_post_avbk_remove_refund', [$this, 'handle_remove_refund']);
        add_action('admin_post_avbk_add_credit_refund', [$this, 'handle_add_credit_refund']);
        add_action('admin_post_avbk_save_student_year',    [$this, 'handle_save_student_year']);
        add_action('admin_post_avbk_delete_student_year',  [$this, 'handle_delete_student_year']);
        add_action('admin_post_avbk_save_settings',        [$this, 'handle_save_settings']);
        add_action('admin_post_avbk_save_iban_country_format', [$this, 'handle_save_iban_country_format']);
        add_action('admin_post_avbk_delete_iban_country_format', [$this, 'handle_delete_iban_country_format']);
        add_action('admin_post_avbk_save_iban_bank_code',   [$this, 'handle_save_iban_bank_code']);
        add_action('admin_post_avbk_delete_iban_bank_code', [$this, 'handle_delete_iban_bank_code']);
        add_action('admin_post_avbk_generate_contribution_fees_now', [$this, 'handle_generate_contribution_fees_now']);
        add_action('admin_post_avbk_generate_camp_fees_now',         [$this, 'handle_generate_camp_fees_now']);
        add_action('admin_post_avbk_save_sheet_url',                 [$this, 'handle_save_sheet_url']);
        add_action('admin_post_avbk_save_sheet_import_config',       [$this, 'handle_save_sheet_import_config']);
        add_action('admin_post_avbk_sheet_import',                   [$this, 'handle_sheet_import']);
        add_action('admin_post_avbk_sheet_import_upload',            [$this, 'handle_sheet_import_upload']);
        add_action('admin_post_avbk_camp_sheet_import_from_url',     [$this, 'handle_camp_sheet_import_from_url']);
        add_action('admin_post_avbk_sheet_import_link_attendee',     [$this, 'handle_sheet_import_link_attendee']);
        add_action('admin_post_avbk_sheet_import_ignore_attendee',   [$this, 'handle_sheet_import_ignore_attendee']);
        add_action('admin_post_avbk_sheet_import_apply_sheet_value', [$this, 'handle_sheet_import_apply_sheet_value']);
        add_action('admin_post_avbk_request_payment',                [$this, 'handle_request_payment']);
        add_action('admin_post_avbk_preview_request_payment_email',  [$this, 'handle_preview_request_payment_email']);
        add_action('admin_post_avbk_preview_payment_request',        [$this, 'handle_preview_payment_request']);
        add_action('admin_post_avbk_balance_selection',               [$this, 'handle_balance_selection']);
        add_action('admin_post_avbk_recompute_suggestions',          [$this, 'handle_recompute_suggestions']);
        add_action('admin_post_avbk_save_review_order',              [$this, 'handle_save_review_order']);
        add_action('admin_post_avbk_resolve_dispute',                [$this, 'handle_resolve_dispute']);
        add_action('admin_post_avbk_update_dispute',                 [$this, 'handle_update_dispute']);
        add_action('admin_post_avbk_second_approve_transaction',     [$this, 'handle_second_approve_transaction']);
        add_action('admin_post_avbk_revert_transaction_to_review',   [$this, 'handle_revert_transaction_to_review']);
        add_action('admin_post_avbk_revert_year_payments_to_review', [$this, 'handle_revert_year_payments_to_review']);
        add_action('admin_post_avbk_set_closed_through_year',        [$this, 'handle_set_closed_through_year']);
        add_action('admin_post_avbk_save_activity_payment_url',      [$this, 'handle_save_activity_payment_url']);
        add_action('admin_post_avbk_save_activity_payment_qr',       [$this, 'handle_save_activity_payment_qr']);
        add_action('admin_post_avbk_delete_activity_payment_url',    [$this, 'handle_delete_activity_payment_url']);
        add_action('admin_post_avbk_delete_activity_payment_qr',     [$this, 'handle_delete_activity_payment_qr']);
        add_action('admin_post_avbk_update_order_distribution',      [$this, 'handle_update_order_distribution']);
        add_action('admin_post_avbk_update_book_distribution',       [$this, 'handle_update_order_distribution']);
        add_action('admin_post_avbk_process_order_email',            [$this, 'handle_process_order_email']);
        add_action('admin_post_avbk_delete_order',                   [$this, 'handle_delete_order']);
        add_action('admin_post_avbk_send_composed_mail',             [$this, 'handle_send_composed_mail']);
        add_action('admin_post_avbk_export_book_orders',             [$this, 'handle_export_book_orders']);
        add_action('admin_post_avbk_export_tshirt_orders',           [$this, 'handle_export_tshirt_orders']);
        add_action('admin_post_avbk_export_tshirt_matrix',           [$this, 'handle_export_tshirt_matrix']);
        add_action('admin_post_avbk_save_order_settings',            [$this, 'handle_save_order_settings']);
        add_action('admin_post_avbk_generate_flyer',                 [$this, 'handle_generate_flyer']);
        add_action('wp_ajax_avbk_member_fee_detail', [$this, 'ajax_member_fee_detail']);
        add_action('wp_ajax_avbk_household_candidates', [$this, 'ajax_household_candidates']);
        add_action('wp_ajax_avbk_activity_participants', [$this, 'ajax_activity_participants']);
    }

    /**
     * "Op die pagina kun je ook betalingen voor Anna, Bram en Cas aanpassen."
     * for the payment request mail: the first names of the people whose open
     * items the balance page offers to add ("Betaal ook voor",
     * AVPVH_DB::get_extended_household()). Parents pay for their partner,
     * their children and their children's partners, not the other way round,
     * so only those are named (partner first, then each child followed by
     * their partner); without a partner or child there is no sentence.
     */
    public static function household_payment_hint(int $member_id): string {
        $first_names = self::household_first_names($member_id);
        [$partners, $children] = self::household_partners_and_children($member_id, $first_names);
        if (!$partners && !$children) {
            return '';
        }
        $named = $partners;
        foreach ($children as $child_id => $child_name) {
            $named[$child_id] = $child_name;
            $named += self::named_partners($child_id, $first_names);
        }
        return "\n\nOp die pagina kun je ook betalingen voor " . self::dutch_list(array_values($named)) . ' aanpassen.';
    }

    /** First names of the member's extended household, without the member. */
    private static function household_first_names(int $member_id): array {
        $first_names = [];
        foreach (AVPVH_DB::get_extended_household($member_id) as $m) {
            if ((int) $m->id !== $member_id) {
                $first_names[(int) $m->id] = (string) $m->first_name;
            }
        }
        return $first_names;
    }

    /**
     * The member's partners and children among the household, by id.
     *
     * A relationship label describes the other member towards this one:
     * "kind van" / "pupil van" means the other is this member's child
     * (checked against birth dates on 2026-11-09: for every "ouder van"
     * the member is the younger one).
     *
     * @param array<int, string> $first_names
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private static function household_partners_and_children(int $member_id, array $first_names): array {
        $partners = [];
        $children = [];
        if (!$first_names) {
            return [$partners, $children];
        }
        foreach (AVPVH_DB::get_relationships($member_id) as $rel) {
            $other_id = (int) $rel->other_id;
            if (!isset($first_names[$other_id])) {
                continue;
            }
            if ($rel->category === 'partner') {
                $partners[$other_id] = $first_names[$other_id];
            } elseif (in_array($rel->label, ['kind van', 'pupil van'], true)) {
                $children[$other_id] = $first_names[$other_id];
            }
        }
        return [$partners, $children];
    }

    /**
     * The partners of a member who are in the household, by id.
     *
     * @param array<int, string> $first_names
     * @return array<int, string>
     */
    private static function named_partners(int $member_id, array $first_names): array {
        $named = [];
        foreach (AVPVH_DB::get_relationships($member_id) as $rel) {
            $partner_id = (int) $rel->other_id;
            if ($rel->category === 'partner' && isset($first_names[$partner_id])) {
                $named[$partner_id] = $first_names[$partner_id];
            }
        }
        return $named;
    }

    /** "Anna", "Anna en Bram", "Anna, Bram en Cas". */
    private static function dutch_list(array $names): string {
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ' en ' . $last : (string) $last;
    }

    /** Real WP admins, or whoever currently holds/is delegated penningmeester (AVPVH_Roles folds officer roles into bestuur, but this screen is specifically financial — keep it to penningmeester, not all of bestuur). */
    private function can_manage(): bool {
        return current_user_can('manage_options') || AVPVH_Roles::current_user_has_role('penningmeester');
    }

    private function is_camp_activity(int $activity_id): bool {
        $activity = $activity_id > 0 ? AVPVH_DB::get_activity($activity_id) : null;
        return $activity && ($activity->type_name ?? '') === 'Kamp';
    }

    public function register_menus(): void {
        if (!$this->can_manage()) {
            return; // not registered at all for anyone else — 'read' (used below) is every logged-in user's capability
        }

        add_menu_page(
            'AV-PvH Boekhouding', 'AV-PvH Boekhouding', 'read',
            'avbk-overview', [$this, 'render_overview'],
            'dashicons-money-alt', 31
        );
        add_submenu_page('avbk-overview', 'Overzicht', 'Overzicht', 'read', 'avbk-overview', [$this, 'render_overview']);
        add_submenu_page('avbk-overview', 'Bankexport uploaden', 'Bankexport uploaden', 'read', 'avbk-import', [$this, 'render_import']);

        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        $min_year = $closed_through_year > 0 ? $closed_through_year + 1 : 0;

        $pending_review = AVBK_DB::count_review_queue($min_year);
        $review_label = 'Te controleren' . ($pending_review ? " <span class=\"awaiting-mod count-{$pending_review}\"><span class=\"pending-count\">{$pending_review}</span></span>" : '');
        add_submenu_page('avbk-overview', 'Te controleren', $review_label, 'read', 'avbk-review', [$this, 'render_review']);

        $pending_second_approval = AVBK_DB::count_pending_second_approval($min_year);
        $second_approval_label = 'Tweede controle' . ($pending_second_approval ? " <span class=\"awaiting-mod count-{$pending_second_approval}\"><span class=\"pending-count\">{$pending_second_approval}</span></span>" : '');
        add_submenu_page('avbk-overview', 'Tweede controle', $second_approval_label, 'read', 'avbk-second-approval', [$this, 'render_second_approval']);
        $unexplained_expenses = AVBK_DB::count_unexplained_outgoing($min_year);
        $expenses_label = 'Uitgaven' . ($unexplained_expenses ? " <span class=\"awaiting-mod count-{$unexplained_expenses}\"><span class=\"pending-count\">{$unexplained_expenses}</span></span>" : '');
        add_submenu_page('avbk-overview', 'Uitgaven', $expenses_label, 'read', 'avbk-expenses', [$this, 'render_expenses']);
        add_submenu_page('avbk-overview', 'Alle transacties', 'Alle transacties', 'read', 'avbk-transactions', [$this, 'render_transactions']);
        add_submenu_page('avbk-overview', 'Ledenoverzicht', 'Ledenoverzicht', 'read', 'avbk-members', [$this, 'render_members']);
        add_submenu_page('avbk-overview', 'Tarieven', 'Tarieven', 'read', 'avbk-rates', [$this, 'render_rates']);
        add_submenu_page('avbk-overview', 'IBAN-bankcodes', 'IBAN-bankcodes', 'read', 'avbk-iban-bank-codes', [$this, 'render_iban_bank_codes']);

        $open_disputes = AVBK_DB::count_open_disputes();
        $disputes_label = 'Berichten' . ($open_disputes ? " <span class=\"awaiting-mod count-{$open_disputes}\"><span class=\"pending-count\">{$open_disputes}</span></span>" : '');
        add_submenu_page('avbk-overview', 'Berichten', $disputes_label, 'read', 'avbk-disputes', [$this, 'render_disputes']);

        $pending_reimbursements = AVBK_DB::count_pending_reimbursements();
        $reimbursements_label = 'Declaraties' . ($pending_reimbursements ? " <span class=\"awaiting-mod count-{$pending_reimbursements}\"><span class=\"pending-count\">{$pending_reimbursements}</span></span>" : '');
        add_submenu_page('avbk-overview', 'Declaraties', $reimbursements_label, 'read', 'avbk-reimbursements', [$this, 'render_reimbursements']);

        add_submenu_page('avbk-overview', 'Deelname en betalingen', 'Deelname en betalingen', 'read', 'avbk-activity-payments', [$this, 'render_activity_payments']);

        $pending_orders = AVBK_DB::count_pending_distribution_orders();
        $orders_label = 'Bestellingen' . ($pending_orders ? " <span class=\"awaiting-mod count-{$pending_orders}\"><span class=\"pending-count\">{$pending_orders}</span></span>" : '');
        add_submenu_page('avbk-overview', 'Bestellingen', $orders_label, 'read', 'avbk-orders', [$this, 'render_orders']);
        add_submenu_page('avbk-overview', 'QR-flyers', 'QR-flyers', 'read', 'avbk-flyers', [$this, 'render_flyers']);
        add_submenu_page('avbk-overview', 'Herinneringen', 'Herinneringen', 'read', 'avbk-reminders', [$this, 'render_reminders']);
        add_submenu_page('avbk-overview', 'Verzonden mails', 'Verzonden mails', 'read', 'avbk-mail-log', [$this, 'render_mail_log']);
        add_submenu_page('avbk-overview', 'Logboek', 'Logboek', 'read', 'avbk-audit-log', [$this, 'render_audit_log']);
    }

    public function enqueue_assets(string $hook): void {
        if (
            sanitize_key(wp_unslash($_GET['page'] ?? '')) === 'avpvh-activity-participation-detail'
            && !empty($_GET['member_id'])
        ) {
            // A validation hotlink can open a not-yet-existing camp
            // participation. The members form itself has no member_id URL
            // prefill, so select the requested member once its form exists.
            wp_enqueue_script(
                'avbk-participation-prefill',
                AVBK_PLUGIN_URL . 'assets/participation-prefill.js',
                [],
                avbk_asset_version('assets/participation-prefill.js'),
                true
            );
        }
        if (!str_contains($hook, 'avbk-')) {
            return;
        }
        wp_enqueue_style('avbk-admin', AVBK_PLUGIN_URL . 'assets/admin.css', [], avbk_asset_version('assets/admin.css'));
        if (str_contains($hook, 'avbk-members') || str_contains($hook, 'avbk-transactions') || str_contains($hook, 'avbk-activity-payments') || str_contains($hook, 'avbk-orders') || str_contains($hook, 'avbk-expenses')) {
            // Sorting/filtering/column show-hide is avpvh-members' shared
            // sortable-table.js/.css (its own admin_enqueue_scripts hook
            // registers the handle at priority 5, ahead of this default-
            // priority callback) — balance.css/.js only add the bits
            // specific to this plugin (base cell styling, footer totals,
            // payment-selection buttons).
            wp_enqueue_style('avbk-balance-admin', AVBK_PLUGIN_URL . 'assets/balance.css', ['avpvh-sortable-table'], avbk_asset_version('assets/balance.css'));
            wp_enqueue_script('avbk-balance-admin', AVBK_PLUGIN_URL . 'assets/balance.js', ['avpvh-sortable-table'], avbk_asset_version('assets/balance.js'), true);
        }
        if (str_contains($hook, 'avbk-orders')) {
            wp_enqueue_script('avbk-order-stats', AVBK_PLUGIN_URL . 'assets/order-stats.js', ['avpvh-sortable-table'], avbk_asset_version('assets/order-stats.js'), true);
        }
        if (str_contains($hook, 'avbk-reminders')) {
            // The selection table is avpvh-members' shared sortable table.
            wp_enqueue_style('avpvh-sortable-table');
            wp_enqueue_script('avbk-reminders', AVBK_PLUGIN_URL . 'assets/reminders.js', ['avpvh-sortable-table'], avbk_asset_version('assets/reminders.js'), true);
            wp_localize_script('avbk-reminders', 'avbkReminders', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('avbk_reminders_batch'),
            ]);
        }
        if (str_contains($hook, 'avbk-expenses')) {
            wp_enqueue_script('avbk-expenses', AVBK_PLUGIN_URL . 'assets/expenses.js', [], avbk_asset_version('assets/expenses.js'), true);
        }
        if (str_contains($hook, 'avbk-review')) {
            wp_enqueue_script('avbk-review-queue', AVBK_PLUGIN_URL . 'assets/review-queue.js', [], avbk_asset_version('assets/review-queue.js'), true);
        }
        if (str_contains($hook, 'avbk-reimbursements')) {
            wp_enqueue_script('avbk-reimbursement-admin', AVBK_PLUGIN_URL . 'assets/reimbursement-admin.js', [], avbk_asset_version('assets/reimbursement-admin.js'), true);
        }
        if (str_contains($hook, 'avbk-import') || str_contains($hook, 'avbk-activity-payments')) {
            wp_enqueue_script('avbk-import', AVBK_PLUGIN_URL . 'assets/import.js', [], avbk_asset_version('assets/import.js'), true);
        }
        if (str_contains($hook, 'avbk-activity-payments')) {
            wp_enqueue_style('avbk-activity-picker', AVBK_PLUGIN_URL . 'assets/activity-picker.css', [], avbk_asset_version('assets/activity-picker.css'));
            wp_enqueue_script('avbk-activity-picker', AVBK_PLUGIN_URL . 'assets/activity-picker.js', [], avbk_asset_version('assets/activity-picker.js'), true);
        }
    }

    public function render_overview(): void { require_once AVBK_PLUGIN_DIR . 'admin/overview.php'; avbk_render_overview(); }
    public function render_disputes(): void { require_once AVBK_PLUGIN_DIR . 'admin/disputes.php'; avbk_render_disputes(); }
    public function render_reimbursements(): void { require_once AVBK_PLUGIN_DIR . 'admin/reimbursements.php'; avbk_render_reimbursements(); }
    public function render_activity_payments(): void { require_once AVBK_PLUGIN_DIR . 'admin/activity-payments.php'; avbk_render_activity_payments(); }
    public function render_import(): void { require_once AVBK_PLUGIN_DIR . 'admin/import.php'; avbk_render_import(); }
    public function render_review(): void { require_once AVBK_PLUGIN_DIR . 'admin/review-queue.php'; avbk_render_review_queue(); }
    public function render_second_approval(): void { require_once AVBK_PLUGIN_DIR . 'admin/second-approval.php'; avbk_render_second_approval(); }
    public function render_transactions(): void { require_once AVBK_PLUGIN_DIR . 'admin/transactions.php'; avbk_render_transactions(); }
    public function render_reminders(): void { require_once AVBK_PLUGIN_DIR . 'admin/reminders.php'; avbk_render_reminders(); }
    public function render_mail_log(): void { require_once AVBK_PLUGIN_DIR . 'admin/mail-log.php'; avbk_render_mail_log(); }
    public function render_expenses(): void { require_once AVBK_PLUGIN_DIR . 'admin/expenses.php'; avbk_render_expenses(); }
    public function render_members(): void { require_once AVBK_PLUGIN_DIR . 'admin/members-balance.php'; avbk_render_members_balance(); }
    public function render_rates(): void { require_once AVBK_PLUGIN_DIR . 'admin/rates.php'; avbk_render_rates(); }
    public function render_iban_bank_codes(): void { require_once AVBK_PLUGIN_DIR . 'admin/iban-bank-codes.php'; avbk_render_iban_bank_codes(); }
    public function render_orders(): void { require_once AVBK_PLUGIN_DIR . 'admin/orders.php'; avbk_render_orders(); }
    public function render_flyers(): void { require_once AVBK_PLUGIN_DIR . 'admin/flyers.php'; avbk_render_flyers(); }
    public function render_audit_log(): void { require_once AVBK_PLUGIN_DIR . 'admin/audit-log.php'; avbk_render_audit_log(); }

    public function handle_upload_import(): void {
        check_admin_referer('avbk_upload_import');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $upload = $_FILES['bank_export'] ?? []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- name is sanitized and tmp_name checked by avbk_uploaded_file_path() below.
        $tmp_name = is_array($upload) ? (string) ($upload['tmp_name'] ?? '') : '';
        if ($tmp_name === '' || !is_uploaded_file($tmp_name)) {
            wp_safe_redirect(add_query_arg(['page' => 'avbk-import', 'import_error' => '1'], admin_url('admin.php')));
            exit;
        }

        try {
            $filename = sanitize_file_name(wp_unslash((string) ($upload['name'] ?? '')));
            // Deliberately never moved into wp-content/uploads — a bank
            // export contains IBANs and personal transaction data, and
            // AVBK_Import::process_file() only needs to read it once from
            // PHP's own private upload tmp path.
            $result = AVBK_Import::process_file(avbk_uploaded_file_path($tmp_name), $filename, get_current_user_id());
        } catch (\Throwable $e) {
            wp_safe_redirect(add_query_arg([
                'page' => 'avbk-import', 'import_error' => '1', 'import_error_message' => rawurlencode($e->getMessage()),
            ], admin_url('admin.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-review', 'imported' => '1',
            'row_count' => $result['row_count'], 'matched_count' => $result['matched_count'],
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_save_bank_import_layout(): void {
        check_admin_referer('avbk_save_bank_import_layout');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        AVBK_Bank_Import_Layout::save_config(AVBK_Bank_Import_Layout::sanitize($_POST));
        wp_safe_redirect(add_query_arg(['page' => 'avbk-import', 'layout_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    /**
     * The confirm form's unified rows — parallel arrays name[]/activity[]/
     * description[]/amount[], one entry per row, in whatever order they
     * were posted. No filtering here: handle_save_transaction_draft() wants
     * the raw, possibly-incomplete state (that's the point of a draft),
     * while handle_confirm_transaction() filters separately since only it
     * needs every row to be actually usable.
     */
    private function parse_raw_transaction_rows(): array {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- only called from handlers that ran check_admin_referer() first.
        $member_ids = array_map('intval', (array) ($_POST['member_id'] ?? []));
        $activities = array_map('sanitize_text_field', wp_unslash((array) ($_POST['activity'] ?? [])));
        $descriptions = array_map('sanitize_text_field', wp_unslash((array) ($_POST['description'] ?? [])));
        $amounts_raw = array_map('sanitize_text_field', wp_unslash((array) ($_POST['amount'] ?? [])));
        $donation_emails = array_map('absint', wp_unslash((array) ($_POST['donation_email'] ?? [])));
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $rows = [];
        foreach ($member_ids as $i => $member_id) {
            $rows[] = [
                'member_id'      => $member_id,
                'activity'       => $activities[$i] ?? '',
                'description'    => $descriptions[$i] ?? '',
                'amount'         => (float) str_replace(',', '.', (string) ($amounts_raw[$i] ?? '')),
                // "Markeer rest als schenking" (review-queue.js) checks a
                // box next to the row it auto-fills — set when the
                // treasurer wants the overpayer notified by e-mail once
                // this row is actually confirmed (see
                // maybe_send_donation_emails()).
                'donation_email' => !empty($donation_emails[$i]),
            ];
        }
        return $rows;
    }

    /**
     * Fires only for rows the treasurer explicitly opted into via
     * "Markeer rest als schenking"'s own checkbox — a courtesy heads-up
     * that an overpayment is being kept as a donation, never sent
     * silently just because a row happens to be named "Schenking".
     * $context_label is every other confirmed row's activiteit on this
     * same transaction (what the member actually overpaid for);
     * "jouw betaling" is the fallback when that's empty/ambiguous.
     */
    private function maybe_send_donation_emails(array $rows, string $transaction_date, string $context_label): void {
        $context_label = $context_label !== '' ? $context_label : 'jouw betaling';
        $penningmeester_name = get_option('avbk_penningmeester_name', 'de penningmeester');
        $penningmeester_email = avbk_role_email('penningmeester');

        foreach ($rows as $row) {
            if (empty($row['donation_email']) || (int) $row['member_id'] <= 0 || (float) $row['amount'] <= 0) {
                continue;
            }
            $member = AVBK_Mail_Recipient::addressed_member(AVPVH_DB::get_member((int) $row['member_id']));
            if (!$member) {
                continue; // nobody to mail this to
            }
            $body = sprintf(
                "Beste %s,\n\nJe hebt op %s € %s teveel betaald voor %s. Ik heb dit bedrag nu als schenking aan de vereniging beschouwd.\n\nMail gerust terug als je dit liever anders zou zien.\n\nMet vriendelijke groet,\n%s",
                $member->first_name,
                wp_date('d-m-Y', strtotime($transaction_date)),
                number_format((float) $row['amount'], 2, ',', '.'),
                $context_label,
                $penningmeester_name
            );
            $sent = avbk_mail(
                'donation',
                (int) $member->id,
                $member->email,
                'Overbetaling als schenking verwerkt',
                AVBK_Mail_Recipient::with_forward_note($member, $body),
                ['Reply-To: ' . $penningmeester_name . ' <' . $penningmeester_email . '>']
            );
            if ($sent) {
                $fee_item = AVBK_DB::find_recent_donation_fee_item((int) $row['member_id']);
                if ($fee_item) {
                    AVBK_DB::mark_donation_email_sent((int) $fee_item->id);
                }
            }
        }
    }

    public function handle_confirm_transaction(): void {
        check_admin_referer('avbk_transaction_row');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $rows = array_values(array_filter(
            $this->parse_raw_transaction_rows(),
            fn($r) => $r['member_id'] > 0 && $r['amount'] > 0 && $r['activity'] !== ''
        ));

        if ($transaction_id && !$rows) {
            AVBK_DB::save_transaction_draft($transaction_id, $this->parse_raw_transaction_rows());
            set_transient('avbk_confirm_errors_' . get_current_user_id(), [
                'Er is niets verwerkt: kies minimaal één lid en activiteit met een bedrag groter dan € 0,00.',
            ], 60);
            wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'confirm_failed' => '1', 'confirm_failed_tx' => $transaction_id], admin_url('admin.php')) . '#tx-' . $transaction_id);
            exit;
        }

        $result = ['underpaid' => 0.0, 'requested_total' => 0.0, 'remaining_open' => 0.0, 'unassigned' => 0.0];
        if ($transaction_id && $rows) {
            $result = AVBK_Import::confirm_transaction($transaction_id, $rows);
            if (!$result['ok']) {
                // Keep the treasurer's edits as a draft (nothing was
                // written) and send them back to this same row instead of
                // losing the input or, worse, silently confirming with
                // money unaccounted for.
                AVBK_DB::save_transaction_draft($transaction_id, $rows);
                set_transient('avbk_confirm_errors_' . get_current_user_id(), $result['errors'], 60);
                wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'confirm_failed' => '1', 'confirm_failed_tx' => $transaction_id], admin_url('admin.php')) . '#tx-' . $transaction_id);
                exit;
            }

            $context_labels = [];
            foreach ($rows as $row) {
                if (!empty($row['donation_email'])) {
                    continue; // the schenking row itself isn't "what was overpaid for"
                }
                if (preg_match('/^a(\d+)$/', (string) $row['activity'], $m)) {
                    $activity = AVPVH_DB::get_activity((int) $m[1]);
                    if ($activity) {
                        $context_labels[] = $activity->name;
                    }
                } elseif ($row['activity'] !== '') {
                    $context_labels[] = $row['activity'];
                }
            }
            $tx = AVBK_DB::get_transaction($transaction_id);
            $this->maybe_send_donation_emails(
                $rows,
                $tx ? $tx->transaction_date : current_time('mysql'),
                implode(' en ', array_unique($context_labels))
            );
        }

        $redirect_args = ['page' => 'avbk-review', 'confirmed' => '1'];
        if (!empty($result['underpaid'])) {
            $redirect_args['underpaid'] = $result['underpaid'];
            $redirect_args['requested_total'] = $result['requested_total'];
        } else {
            if (!empty($result['remaining_open'])) {
                $redirect_args['remaining_open'] = $result['remaining_open'];
            }
            if (!empty($result['unassigned'])) {
                $redirect_args['unassigned'] = $result['unassigned'];
            }
        }
        wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php')));
        exit;
    }

    /** Saves the treasurer's in-progress row edits without applying them — see AVBK_DB::save_transaction_draft(). */
    public function handle_save_transaction_draft(): void {
        check_admin_referer('avbk_transaction_row');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        if ($transaction_id) {
            AVBK_DB::save_transaction_draft($transaction_id, $this->parse_raw_transaction_rows());
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'draft_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    /** Discards a saved draft — back to the automatic suggestion on next render. */
    public function handle_clear_transaction_draft(): void {
        check_admin_referer('avbk_transaction_row');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        if ($transaction_id) {
            AVBK_DB::clear_transaction_draft($transaction_id);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'draft_cleared' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_ignore_transaction(): void {
        check_admin_referer('avbk_ignore_transaction');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        if ($transaction_id) {
            AVBK_DB::ignore_transaction($transaction_id, 'manual_review');
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'ignored' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_mark_transaction_duplicate(): void {
        check_admin_referer('avbk_mark_transaction_duplicate');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $duplicate_of = (int) ($_POST['duplicate_of'] ?? 0);
        $marked = AVBK_DB::mark_transaction_duplicate($transaction_id, $duplicate_of);
        if (!$marked) {
            avbk_log_failure('mark duplicate', 'rejected', ['transaction' => $transaction_id, 'duplicate_of' => $duplicate_of]);
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-review',
            'duplicate_marked' => $marked ? '1' : '0',
        ], admin_url('admin.php')) . ($marked ? '' : '#tx-' . $transaction_id));
        exit;
    }

    /** Undoes a "dubbele betaling" mark; the payment goes back to Te controleren. */
    public function handle_unmark_transaction_duplicate(): void {
        check_admin_referer('avbk_unmark_transaction_duplicate');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $rejection = AVBK_DB::unmark_transaction_duplicate($transaction_id);
        if ($rejection !== null) {
            avbk_log_failure('unmark duplicate', $rejection, ['transaction' => $transaction_id]);
            wp_safe_redirect(add_query_arg(['page' => 'avbk-transactions', 'duplicate_unmarked' => '0', 'show_all_years' => '1'], admin_url('admin.php')) . '#tx-' . $transaction_id);
            exit;
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'duplicate_unmarked' => '1'], admin_url('admin.php')) . '#tx-' . $transaction_id);
        exit;
    }

    /** Reopens an explicitly ignored incoming bank row for a fresh review. */
    public function handle_restore_ignored_transaction(): void {
        check_admin_referer('avbk_restore_ignored_transaction');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $tx = $transaction_id ? AVBK_DB::get_transaction($transaction_id) : null;
        // A payment sent back stays ignored; remove its explanation under Uitgaven first.
        if ($tx && $tx->direction === 'in' && $tx->status === 'ignored' && empty($tx->duplicate_of) && $tx->ignore_reason !== 'returned') {
            AVBK_DB::revert_transaction_to_review($transaction_id);
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-review',
            'restored' => '1',
        ], admin_url('admin.php')) . ($transaction_id ? '#tx-' . $transaction_id : ''));
        exit;
    }

    public function handle_set_transaction_activity(): void {
        check_admin_referer('avbk_set_transaction_activity');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if ($activity_id && !AVPVH_DB::get_activity($activity_id)) {
            $activity_id = 0;
        }
        $saved = $transaction_id && AVBK_DB::set_transaction_activity($transaction_id, $activity_id);
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-transactions',
            'activity_tagged' => $saved ? '1' : '0',
            'show_all_years' => !empty($_POST['show_all_years']) ? '1' : null,
        ], admin_url('admin.php')) . ($transaction_id ? '#tx-' . $transaction_id : ''));
        exit;
    }

    /** The second, independent sign-off on an already-matched transaction — see AVBK_DB::second_approve_transaction() for the four-eyes guard against self-approval. */
    public function handle_second_approve_transaction(): void {
        check_admin_referer('avbk_second_approve_transaction');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $ok = $transaction_id && AVBK_DB::second_approve_transaction($transaction_id, get_current_user_id());
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-second-approval',
            $ok ? 'approved' : 'approve_error' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    /** A second reviewer spotting a wrong allocation — undoes it and sends the transaction back to the review queue instead of just blindly approving or having no way to fix it. */
    public function handle_revert_transaction_to_review(): void {
        check_admin_referer('avbk_revert_transaction_to_review');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $show_all_years = !empty($_POST['show_all_years']);
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        $min_year = $show_all_years || !$closed_through_year ? 0 : $closed_through_year + 1;

        // Correcting several bad matches in a row is common (e.g. after
        // finding a systemic mismatch) — jump straight to whichever
        // transaction takes this one's place once it drops off the
        // "wachten op tweede akkoord" list (the next one, or the new last
        // one if this was the last) instead of snapping back to the top.
        $redirect_anchor = '';
        if ($transaction_id) {
            $pending_ids = array_map('intval', wp_list_pluck(AVBK_DB::get_transactions_pending_second_approval($min_year), 'id'));
            $pos = array_search($transaction_id, $pending_ids, true);

            AVBK_DB::revert_transaction_to_review($transaction_id);

            if ($pos !== false) {
                $remaining = array_values(array_diff($pending_ids, [$transaction_id]));
                if ($remaining) {
                    $redirect_anchor = '#tx-' . $remaining[min($pos, count($remaining) - 1)];
                }
            }
        }
        $args = ['page' => 'avbk-second-approval', 'reverted' => '1'];
        if ($show_all_years) {
            $args['show_all_years'] = '1';
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . $redirect_anchor);
        exit;
    }

    /** Bulk variant of the single-payment correction action, guarded by an exact typed year confirmation. */
    public function handle_revert_year_payments_to_review(): void {
        check_admin_referer('avbk_revert_year_payments_to_review');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $year = (int) ($_POST['payment_year'] ?? 0);
        $confirmed_year = (int) ($_POST['confirm_payment_year'] ?? 0);
        if ($year < 2000 || $year > 2100 || $confirmed_year !== $year) {
            wp_safe_redirect(add_query_arg([
                'page'        => 'avbk-overview',
                'reset_error' => '1',
            ], admin_url('admin.php')));
            exit;
        }

        $count = AVBK_DB::revert_assigned_payments_for_year($year);
        wp_safe_redirect(add_query_arg([
            'page'        => 'avbk-review',
            'reset_year'  => $year,
            'reset_count' => $count,
        ], admin_url('admin.php')));
        exit;
    }

    /** Only hides prior years from the default view (see the min_year filter in AVBK_DB::get_transactions() and the balance shortcode) — never locks or deletes anything. */
    public function handle_set_closed_through_year(): void {
        check_admin_referer('avbk_set_closed_through_year');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        update_option('avbk_closed_through_year', (int) ($_POST['closed_through_year'] ?? 0));
        wp_safe_redirect(add_query_arg(['page' => 'avbk-overview', 'year_closed' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_save_activity_rate(): void {
        check_admin_referer('avbk_save_activity_rate');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $id = (int) ($_POST['id'] ?? 0);
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        // A missing or empty field means no age limit (null), not 0.
        $min_age = ($_POST['min_age'] ?? '') !== '' ? (int) $_POST['min_age'] : null;
        $max_age = ($_POST['max_age'] ?? '') !== '' ? (int) $_POST['max_age'] : null;
        $for_students = !empty($_POST['for_students']);
        $flag_id = (int) ($_POST['flag_id'] ?? 0) ?: null;
        $label = sanitize_text_field(wp_unslash($_POST['label'] ?? ''));
        // 0 is a legitimate rate (e.g. kids 0-3 free), so only activity_id gates this — not rate > 0.
        $rate = (float) str_replace(',', '.', (string) ($_POST['rate'] ?? ''));

        if ($activity_id) {
            AVBK_DB::save_activity_rate($id, $activity_id, $min_age, $max_age, $label, $rate, $for_students, $flag_id);
        }

        wp_safe_redirect(add_query_arg(['page' => 'avbk-rates', 'activity_id' => $activity_id, 'rate_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_activity_rate(): void {
        check_admin_referer('avbk_delete_activity_rate');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $id = (int) ($_POST['id'] ?? 0);
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if ($id) {
            AVBK_DB::delete_activity_rate($id);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-rates', 'activity_id' => $activity_id, 'rate_deleted' => '1'], admin_url('admin.php')));
        exit;
    }

    /**
     * Copies every rate of the source activity to an activity that has
     * none yet.
     *
     * @return string the outcome for the notice: invalid, target_has_rates, source_empty or copied
     */
    private static function copy_activity_rates(int $activity_id, int $source_activity_id): string {
        if (!$activity_id || !$source_activity_id || $activity_id === $source_activity_id
            || !AVPVH_DB::get_activity($activity_id) || !AVPVH_DB::get_activity($source_activity_id)) {
            return 'invalid';
        }
        $existing = AVBK_DB::get_activity_rates($activity_id);
        $source_rates = AVBK_DB::get_activity_rates($source_activity_id);
        if ($existing || !$source_rates) {
            return $existing ? 'target_has_rates' : 'source_empty';
        }
        $optional_int = static fn($value) => $value === null ? null : (int) $value;
        foreach ($source_rates as $source_rate) {
            AVBK_DB::save_activity_rate(
                0,
                $activity_id,
                $optional_int($source_rate->min_age),
                $optional_int($source_rate->max_age),
                (string) $source_rate->label,
                (float) $source_rate->rate,
                !empty($source_rate->for_students),
                $optional_int($source_rate->flag_id)
            );
        }
        return 'copied';
    }

    public function handle_copy_activity_rates(): void {
        check_admin_referer('avbk_copy_activity_rates');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $source_activity_id = (int) ($_POST['source_activity_id'] ?? 0);
        $result = self::copy_activity_rates($activity_id, $source_activity_id);
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-rates',
            'activity_id' => $activity_id,
            'rates_copy' => $result,
        ], admin_url('admin.php')));
        exit;
    }

    /**
     * Manual trigger for the daily cron job — lets the treasurer apply a
     * just-entered rate table immediately instead of waiting for the next
     * 03:00 run.
     */
    public function handle_generate_contribution_fees_now(): void {
        check_admin_referer('avbk_generate_contribution_fees_now');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $year = (int) ($_POST['year'] ?? current_time('Y'));
        AVBK_Fee_Generation::generate_contribution_fees($year);
        wp_safe_redirect(add_query_arg(['page' => 'avbk-rates', 'year' => $year, 'contribution_fees_generated' => '1'], admin_url('admin.php')));
        exit;
    }

    /**
     * Backfills camp fee items for every existing participation record of
     * this activity — needed because the live save hook only fires on a
     * *new* save, so participation entered before a rate existed never
     * generated one on its own.
     */
    public function handle_generate_camp_fees_now(): void {
        check_admin_referer('avbk_generate_camp_fees_now');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $count = $activity_id ? AVBK_Fee_Generation::generate_camp_fees($activity_id) : 0;
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-rates', 'activity_id' => $activity_id, 'camp_fees_generated' => $count,
        ], admin_url('admin.php')));
        exit;
    }

    /** Saves the penningmeester's/form designer's agreed column layout for one activity's Google Form sheet — see AVBK_Sheet_Import's own docblock for the config shape. */
    /** Saved separately from price/slots below so the link field, "Ververs" button and Excel-upload can all sit together at the top of the page as one "bron" group. */
    public function handle_save_sheet_url(): void {
        check_admin_referer('avbk_save_sheet_url');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if ($this->is_camp_activity($activity_id)) {
            wp_die('Voor een kamp wordt de speciale kampimport gebruikt; een generieke sheet-link is niet van toepassing.', 400);
        }
        if ($activity_id) {
            $config = AVBK_Sheet_Import::get_config($activity_id);
            $old_header_row = max(1, (int) $config['header_row']);
            $config['sheet_url'] = esc_url_raw(wp_unslash($_POST['sheet_url'] ?? ''));
            $config['header_row'] = max(1, (int) ($_POST['header_row'] ?? 1));
            $config['last_data_row'] = max(0, (int) ($_POST['last_data_row'] ?? ($config['last_data_row'] ?? 0)));
            $posted_match_activity_id = (int) ($_POST['match_activity_id'] ?? ($config['match_activity_id'] ?? 0));
            $config['match_activity_id'] = $posted_match_activity_id > 0 && AVPVH_DB::get_activity($posted_match_activity_id)
                ? $posted_match_activity_id
                : 0;
            if ($config['header_row'] !== $old_header_row) {
                $config['header_cache'] = [];
            }
            $posted_candidates = json_decode(wp_unslash($_POST['preview_header_candidates'] ?? ''), true);
            $preview_headers = [];
            if (is_array($posted_candidates) && isset($posted_candidates[$config['header_row']]) && is_array($posted_candidates[$config['header_row']])) {
                foreach ($posted_candidates[$config['header_row']] as $letter => $heading) {
                    $letter = strtoupper(sanitize_text_field((string) $letter));
                    if (preg_match('/^[A-Z]+$/', $letter)) {
                        $preview_headers[$letter] = sanitize_text_field((string) $heading);
                    }
                }
            }
            if ($config['sheet_url'] !== '') {
                $headers_result = AVBK_Sheet_Import::fetch_headers($config['sheet_url'], $config['header_row']);
                if (!$headers_result['error']) {
                    $config['header_cache'] = $headers_result['headers'];
                    if (empty($config['timestamp_column'])) {
                        foreach ($headers_result['headers'] as $letter => $heading) {
                            if (in_array(strtolower(remove_accents(trim($heading))), ['timestamp', 'tijdstempel'], true)) {
                                $config['timestamp_column'] = $letter;
                                break;
                            }
                        }
                    }
                }
            } elseif ($preview_headers) {
                // A one-off Excel upload no longer exists after the request.
                // Rebuild its headings from the three preview rows posted by
                // the protected admin form instead of retaining the old row.
                $config['header_cache'] = $preview_headers;
                if (empty($config['timestamp_column'])) {
                    foreach ($preview_headers as $letter => $heading) {
                        if (in_array(strtolower(remove_accents(trim($heading))), ['timestamp', 'tijdstempel'], true)) {
                            $config['timestamp_column'] = $letter;
                            break;
                        }
                    }
                }
            }
            AVBK_Sheet_Import::save_config($activity_id, $config);
            if (!empty($_POST['refresh_after_save'])) {
                $result = AVBK_Sheet_Import::import($activity_id);
                set_transient(AVBK_Sheet_Import::result_transient_key($activity_id), $result, 12 * HOUR_IN_SECONDS);
                wp_safe_redirect(add_query_arg([
                    'page' => 'avbk-activity-payments',
                    'activity_id' => $activity_id,
                    'config_saved' => '1',
                    'imported' => '1',
                ], admin_url('admin.php')));
                exit;
            }
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, 'config_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_save_sheet_import_config(): void {
        check_admin_referer('avbk_save_sheet_import_config');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if (!$activity_id) {
            wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments'], admin_url('admin.php')));
            exit;
        }
        if ($this->is_camp_activity($activity_id)) {
            wp_die('Voor een kamp is geen generieke kolomindeling nodig.', 400);
        }
        $config = AVBK_Sheet_Import::get_config($activity_id);
        $config['timestamp_format'] = ($_POST['timestamp_format'] ?? '') === 'dmy' ? 'dmy' : 'mdy';
        $posted_header_row = max(1, (int) ($_POST['header_row'] ?? $config['header_row']));
        $config['last_data_row'] = max(0, (int) ($_POST['last_data_row'] ?? ($config['last_data_row'] ?? 0)));
        $posted_candidates = json_decode(wp_unslash($_POST['preview_header_candidates'] ?? ''), true);
        if ($posted_header_row !== (int) $config['header_row']) {
            $config['header_row'] = $posted_header_row;
            if (is_array($posted_candidates) && isset($posted_candidates[$posted_header_row]) && is_array($posted_candidates[$posted_header_row])) {
                $config['header_cache'] = [];
                foreach ($posted_candidates[$posted_header_row] as $letter => $heading) {
                    $letter = strtoupper(sanitize_text_field((string) $letter));
                    if (preg_match('/^[A-Z]+$/', $letter)) {
                        $config['header_cache'][$letter] = sanitize_text_field((string) $heading);
                    }
                }
            }
        }
        $slots = [];
        for ($i = 0; $i < AVBK_Sheet_Import::MAX_SLOTS; $i++) {
            $slots[] = [
                'name'       => sanitize_text_field(wp_unslash($_POST['slot_name'][$i] ?? '')),
                'email'      => sanitize_text_field(wp_unslash($_POST['slot_email'][$i] ?? '')),
                'diet'       => sanitize_text_field(wp_unslash($_POST['slot_diet'][$i] ?? '')),
                'notes'      => sanitize_text_field(wp_unslash($_POST['slot_notes'][$i] ?? '')),
                'amount'     => sanitize_text_field(wp_unslash($_POST['slot_amount'][$i] ?? '')),
                'newsletter' => sanitize_text_field(wp_unslash($_POST['slot_newsletter'][$i] ?? '')),
            ];
        }
        // Loaded (not overwritten from scratch) so sheet_url/header_cache — saved/updated elsewhere — survive a price/slots save.
        $config['price_per_person'] = (float) str_replace(',', '.', (string) ($_POST['price_per_person'] ?? '0'));
        $config['timestamp_column'] = sanitize_text_field(wp_unslash($_POST['timestamp_column'] ?? ''));
        $config['attendance_column'] = sanitize_text_field(wp_unslash($_POST['attendance_column'] ?? ''));
        $match_activity_id = (int) ($_POST['match_activity_id'] ?? 0);
        $config['match_activity_id'] = $match_activity_id > 0 && AVPVH_DB::get_activity($match_activity_id)
            ? $match_activity_id
            : 0;
        $config['slots'] = $slots;
        AVBK_Sheet_Import::save_config($activity_id, $config);
        $redirect_args = ['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, 'config_saved' => '1'];
        if (trim((string) $config['sheet_url']) !== '') {
            $result = AVBK_Sheet_Import::import($activity_id);
            set_transient(AVBK_Sheet_Import::result_transient_key($activity_id), $result, 12 * HOUR_IN_SECONDS);
            $redirect_args['imported'] = '1';
        }
        wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php')) . (isset($redirect_args['imported']) ? '#avbk-unmatched' : ''));
        exit;
    }

    /** Re-fetches the configured Google Form response sheet for one activity and turns every recognizable attendee into a participation + event fee item — see AVBK_Sheet_Import for why unmatched people are never auto-created. */
    public function handle_sheet_import(): void {
        check_admin_referer('avbk_sheet_import');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if (!$activity_id) {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Geen activiteit gekozen.']];
        } elseif ($this->is_camp_activity($activity_id)) {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Upload voor een kamp het speciale .xlsx-kampbestand.']];
        } else {
            $result = AVBK_Sheet_Import::import($activity_id);
        }
        set_transient(AVBK_Sheet_Import::result_transient_key($activity_id), $result, 12 * HOUR_IN_SECONDS);
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, 'imported' => '1'], admin_url('admin.php')));
        exit;
    }

    /** Upload route: fixed camp parser for Kamp, configurable parser for every other activity type. */
    public function handle_sheet_import_upload(): void {
        check_admin_referer('avbk_sheet_import_upload');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $file = $_FILES['sheet_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated as a PHP upload; cell values are sanitized by the selected importer
        if (!is_array($file) || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Geen bestand geüpload.']];
        } elseif (strtolower(pathinfo(sanitize_file_name((string) ($file['name'] ?? '')), PATHINFO_EXTENSION)) !== 'xlsx') {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Gebruik een .xlsx-bestand. Sla een oud .xls-bestand eerst op als .xlsx.']];
        } elseif ((int) ($file['size'] ?? 0) <= 0 || (int) ($file['size'] ?? 0) > 20 * MB_IN_BYTES) {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Het xlsx-bestand is leeg of groter dan 20 MB.']];
        } else {
            // Never moved into wp-content/uploads — read once from PHP's own
            // private upload tmp path, same as the bank-export upload.
            if (!$activity_id) {
                $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Geen activiteit gekozen.']];
            } else {
                $result = $this->import_activity_sheet($activity_id, (string) $file['tmp_name']);
            }
        }
        set_transient(AVBK_Sheet_Import::result_transient_key($activity_id), $result, 12 * HOUR_IN_SECONDS);
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, 'imported' => '1'], admin_url('admin.php')));
        exit;
    }

    /** Reads the uploaded sheet with the camp or the general importer; a rejected upload path becomes an import error. */
    private function import_activity_sheet(int $activity_id, string $tmp_name): array {
        try {
            $path = avbk_uploaded_file_path($tmp_name);
        } catch (AVBK_Upload_Exception $e) {
            return ['matched' => [], 'unmatched' => [], 'errors' => [$e->getMessage()]];
        }
        return $this->is_camp_activity($activity_id)
            ? AVBK_Camp_Sheet_Import::import($activity_id, $path)
            : AVBK_Sheet_Import::import($activity_id, $path);
    }

    /** Camp-sheet counterpart of handle_sheet_import_upload() for a Google Sheets link instead of an uploaded file — see AVBK_Camp_Sheet_Import::import_from_url(). */
    public function handle_camp_sheet_import_from_url(): void {
        check_admin_referer('avbk_camp_sheet_import_from_url');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $sheet_url = esc_url_raw(wp_unslash($_POST['camp_sheet_url'] ?? ''));
        if (!$activity_id) {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Geen activiteit gekozen.']];
        } elseif ($sheet_url === '') {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Geen link ingevuld.']];
        } elseif (!$this->is_camp_activity($activity_id)) {
            $result = ['matched' => [], 'unmatched' => [], 'errors' => ['Deze link-import is alleen beschikbaar voor een activiteit van het type Kamp.']];
        } else {
            $result = AVBK_Camp_Sheet_Import::import_from_url($activity_id, $sheet_url);
        }
        set_transient(AVBK_Sheet_Import::result_transient_key($activity_id), $result, 12 * HOUR_IN_SECONDS);
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, 'imported' => '1'], admin_url('admin.php')));
        exit;
    }

    /** The penningmeester manually linking one sheet attendee that didn't auto-match to an existing (incl. inactive/oud-lid) member, after creating that member via AV-PvH Leden first if needed. */
    public function handle_sheet_import_link_attendee(): void {
        check_admin_referer('avbk_sheet_import_link_attendee');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $email_added = null;
        $linked = false;
        if ($member_id && $activity_id && AVPVH_DB::get_member($member_id)) {
            $is_camp = $this->is_camp_activity($activity_id);
            $source_name = sanitize_text_field(wp_unslash($_POST['source_name'] ?? ''));
            $source_email = sanitize_text_field(wp_unslash($_POST['source_email'] ?? ''));
            AVBK_Sheet_Import::remember_match($activity_id, $source_name, $source_email, $member_id);
            if (!empty($_POST['add_source_email'])) {
                $email = sanitize_email($source_email);
                $email_added = $email !== '' && AVPVH_DB::ensure_identity($member_id, 'email', $email);
            }
            $camp_days = [];
            if ($is_camp) {
                $posted_days = json_decode(wp_unslash($_POST['camp_days'] ?? ''), true);
                foreach (is_array($posted_days) ? $posted_days : [] as $date => $status) {
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
                        $camp_days[(string) $date] = substr(sanitize_text_field((string) $status), 0, 10);
                    }
                }
            }
            $participation_id = AVPVH_DB::save_participation($member_id, $activity_id, [
                'nights'  => $is_camp ? count(array_filter($camp_days, fn($status) => strtolower($status) === 'n')) : null,
                'nawacht' => $is_camp && !empty($_POST['camp_nawacht']),
                'diet'    => sanitize_textarea_field(wp_unslash($_POST['allergies'] ?? '')),
                'notes'   => sanitize_textarea_field(wp_unslash($_POST['notes'] ?? '')),
            ]);
            if ($is_camp) {
                AVPVH_DB::save_participation_days($participation_id, $camp_days);
            } else {
                AVBK_DB::save_sheet_participation_meta(
                    $activity_id,
                    $member_id,
                    sanitize_text_field(wp_unslash($_POST['registered_at'] ?? '')) ?: null,
                    sanitize_text_field(wp_unslash($_POST['source_timestamp'] ?? ''))
                );
                $config = AVBK_Sheet_Import::get_config($activity_id);
                $row_amount = (float) ($_POST['amount'] ?? 0);
                $amount = $row_amount > 0
                    ? $row_amount
                    : AVBK_Fee_Generation::event_price_for_member($member_id, $activity_id, (float) $config['price_per_person']);
                if ($amount > 0) {
                    AVBK_DB::upsert_event_fee_item($member_id, AVPVH_DB::get_activity($activity_id)->name ?? 'Activiteit', $amount, $activity_id);
                }
            }
            // A sign-up's newsletter answer only switches the flag on; switching it off is the member's own choice.
            if (($_POST['newsletter'] ?? '') === '1') {
                AVPVH_DB::set_member_flag_by_slug($member_id, 'nieuwsbrief', true);
            }
            $linked = true;
            $this->remove_sheet_review_entry($activity_id, $source_name, $source_email, sanitize_text_field(wp_unslash($_POST['source_timestamp'] ?? '')));
        }
        $redirect_args = ['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, 'linked' => '1'];
        if ($email_added !== null) {
            $redirect_args[$email_added ? 'email_added' : 'email_add_failed'] = '1';
        }
        $redirect_url = add_query_arg($redirect_args, admin_url('admin.php'));
        wp_safe_redirect($redirect_url . ($linked ? '#avbk-unmatched' : ''));
        exit;
    }

    /** Marks a source value such as "Totaal" as not being a participant. */
    public function handle_sheet_import_ignore_attendee(): void {
        check_admin_referer('avbk_sheet_import_ignore_attendee');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $source_name = sanitize_text_field(wp_unslash($_POST['source_name'] ?? ''));
        $source_email = sanitize_text_field(wp_unslash($_POST['source_email'] ?? ''));
        $source_timestamp = sanitize_text_field(wp_unslash($_POST['source_timestamp'] ?? ''));
        if ($activity_id > 0 && ($source_name !== '' || $source_email !== '')) {
            AVBK_Sheet_Import::ignore_source_identity($activity_id, $source_name, $source_email);
            $this->remove_sheet_review_entry($activity_id, $source_name, $source_email, $source_timestamp);
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-activity-payments',
            'activity_id' => $activity_id,
            'source_ignored' => '1',
        ], admin_url('admin.php')) . '#avbk-unmatched');
        exit;
    }

    /**
     * Explicit override for a diet/notes conflict AVBK_Sheet_Import::import()
     * held back (see resolve_participation_fields()) — applies the sheet's
     * value the treasurer chose to accept and advances the snapshot for
     * just that one field, so it stops being flagged on later imports.
     */
    public function handle_sheet_import_apply_sheet_value(): void {
        check_admin_referer('avbk_sheet_import_apply_sheet_value');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $field = sanitize_key(wp_unslash($_POST['field'] ?? ''));
        $value = sanitize_textarea_field(wp_unslash($_POST['value'] ?? ''));
        if ($activity_id > 0 && $member_id > 0 && in_array($field, ['diet', 'notes'], true)) {
            $current = AVPVH_DB::get_participation($member_id, $activity_id);
            if ($current) {
                AVPVH_DB::save_participation($member_id, $activity_id, [
                    'nights'  => $current->nights,
                    'nawacht' => $current->nawacht,
                    'diet'    => $field === 'diet' ? $value : $current->diet,
                    'notes'   => $field === 'notes' ? $value : $current->notes,
                ]);
                AVBK_DB::update_sheet_participation_snapshot(
                    $activity_id,
                    $member_id,
                    $field === 'diet' ? $value : null,
                    $field === 'notes' ? $value : null
                );
                $this->remove_sheet_import_conflict($activity_id, $member_id, $field);
            }
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-activity-payments',
            'activity_id' => $activity_id,
        ], admin_url('admin.php')) . '#avbk-conflicts');
        exit;
    }

    /** Removes exactly one resolved conflict entry from the stored import result, retaining the rest. */
    private function remove_sheet_import_conflict(int $activity_id, int $member_id, string $field): void {
        $result_key = AVBK_Sheet_Import::result_transient_key($activity_id);
        $result = get_transient($result_key);
        if (!is_array($result) || empty($result['conflicts']) || !is_array($result['conflicts'])) {
            return;
        }
        foreach ($result['conflicts'] as $index => $conflict) {
            if ((int) ($conflict['member_id'] ?? 0) === $member_id && ($conflict['field'] ?? '') === $field) {
                unset($result['conflicts'][$index]);
            }
        }
        $result['conflicts'] = array_values($result['conflicts']);
        set_transient($result_key, $result, 12 * HOUR_IN_SECONDS);
    }

    /** Removes exactly one reviewed source person while retaining the rest. */
    private function remove_sheet_review_entry(int $activity_id, string $source_name, string $source_email, string $source_timestamp): void {
        $result_key = AVBK_Sheet_Import::result_transient_key($activity_id);
        $result = get_transient($result_key);
        if (!is_array($result) || empty($result['unmatched']) || !is_array($result['unmatched'])) {
            return;
        }
        foreach ($result['unmatched'] as $index => $unmatched) {
            if (
                (string) ($unmatched['name'] ?? '') === $source_name
                && (string) ($unmatched['email'] ?? '') === $source_email
                && (string) ($unmatched['source_timestamp'] ?? '') === $source_timestamp
            ) {
                unset($result['unmatched'][$index]);
                break;
            }
        }
        $result['unmatched'] = array_values($result['unmatched']);
        if ($result['unmatched']) {
            set_transient($result_key, $result, 12 * HOUR_IN_SECONDS);
        } else {
            delete_transient($result_key);
        }
    }

    /**
     * "Vraag om betaling" — one participant, one activity: e-mails that
     * member a short personal request (namens de penningmeester) naming the
     * specific amount + activity, with the exact fee-item QR embedded in the
     * HTML mail and a fallback link to the live balance page.
     */
    /** Marks where handle_request_payment()/handle_preview_request_payment_email() splice in the optional free-text note. */
    private const EXTRA_MESSAGE_PLACEHOLDER = '{{AVBK_EXTRA_MESSAGE}}';
    /** Marks where the betaalgegevens (IBAN/naam/omschrijving) block goes — replaceable so the penningmeester can swap in different text. */
    private const DETAILS_PLACEHOLDER = '{{AVBK_DETAILS_BLOCK}}';
    /** Marks where the QR caption+image goes as one unit — replaceable so a QR copied from elsewhere (e.g. an ING Betaalverzoek, or a generic scan-your-own-amount QR) can be pasted in instead. */
    private const QR_PLACEHOLDER = '{{AVBK_QR_BLOCK}}';

    /**
     * Subject + body template shared by the real send (handle_request_
     * payment()) and its preview (handle_preview_request_payment_email(),
     * which live-updates this in JS as the treasurer types/edits) — one
     * source of truth so what gets previewed can't drift from what
     * actually gets sent. The extra-message, betaalgegevens and QR blocks
     * are all left as placeholder tokens rather than filled in here: the
     * preview needs to keep swapping them live without a server round
     * trip, and the two default blocks are returned separately so both
     * callers can fall back to them when nothing was overridden.
     * $qr_image_html is passed in rather than built here because the two
     * callers embed the QR differently (send: PNG via cid:, preview:
     * inline SVG — nothing to download in a browser tab), null meaning
     * generation failed.
     */
    private function payment_request_email_template(object $member, object $activity, object $fee_item, float $remaining, ?string $qr_image_html): array {
        $penningmeester_name = get_option('avbk_penningmeester_name', 'de penningmeester');
        $balance_url = home_url('/leden/beheer/member-profile/');
        $login_url = wp_login_url($balance_url);
        $login_help = '';
        if (get_option('avbk_payment_email_login_help', 1)) {
            $login_text = (string) get_option('avbk_payment_email_login_text', '') ?: self::DEFAULT_PAYMENT_EMAIL_LOGIN_TEXT;
            $login_help = wpautop(str_replace(
                '[wachtwoord-link]',
                '<a href="' . esc_url($login_url) . '">hier</a>',
                esc_html($login_text)
            ));
        }
        $subject = sprintf('Openstaande betaling — %s', $activity->name);
        $qr_caption = (string) get_option('avbk_qr_caption_text', '') ?: self::DEFAULT_QR_CAPTION_TEXT;
        // Same remittance text embedded in the QR itself — see
        // AVBK_QR::remittance_for_fee_item() — so a scanned QR and a
        // manually-typed omschrijving read identically; it's not a
        // separate "kenmerk" field banks have, just the ordinary vrije
        // omschrijving.
        $reference_code = AVBK_QR::remittance_for_fee_item((int) $member->id, $fee_item);
        $club_iban = trim((string) get_option('avbk_club_iban', ''));
        $club_iban_display = $club_iban ? trim(chunk_split($club_iban, 4, ' ')) : '';
        $club_name = trim((string) get_option('avbk_club_name', 'Archeologische Vereniging Philips van Horne'));
        $default_details_html = '<p>Doe je de betaling zelf? Gebruik dan de volgende gegevens:<br>'
            . ($club_iban ? 'IBAN: <code style="font-size:1.3em">' . esc_html($club_iban_display) . '</code><br>' : '')
            . 'Ten name van: ' . esc_html($club_name) . '<br>'
            . 'Omschrijving: <code style="font-size:1.3em">' . esc_html($reference_code) . '</code>'
            . '</p>';
        $default_qr_html = $qr_image_html !== null
            ? '<p>' . nl2br(esc_html($qr_caption)) . '</p>' . $qr_image_html . '<p><small>' . esc_html(AVBK_QR::UNSUPPORTED_BANKS_NOTE) . '</small></p>'
            : '<p>De QR-code kon niet worden gegenereerd; gebruik de link hieronder.</p>';
        $body_template = sprintf(
            '<!doctype html><html><body><p>Dag %s,</p><p>Zou je de volgende rekening willen betalen?</p><p><strong>%s: € %s</strong></p>%s%s%s%s<p>Groet,<br>%s</p></body></html>',
            esc_html($member->first_name),
            esc_html($activity->name),
            esc_html(number_format($remaining, 2, ',', '.')),
            self::EXTRA_MESSAGE_PLACEHOLDER,
            self::DETAILS_PLACEHOLDER,
            self::QR_PLACEHOLDER,
            $login_help,
            esc_html($penningmeester_name)
        );
        return [$subject, $body_template, $default_details_html, $default_qr_html];
    }

    /**
     * HTML, not plain text: mail programs hard-wrap plain text at about 70
     * characters. The omschrijving is only the short reference code
     * (AVBK_QR::short_reference_code()), which is all
     * AVBK_Matcher::match_fee_item_reference() needs.
     */
    /**
     * @param string $intro Replaces "Zou je dit willen betalen?" when not empty (a reminder's own text); plain text.
     */
    private static function balance_request_mail_html(object $member, array $items, array $settlement, string $balance_url, string $intro = ''): string {
        $member_id = (int) $member->id;
        $open_items = array_filter($items, static fn($item) => $item->open_after > 0.005);
        $total = round(array_sum(wp_list_pluck($open_items, 'open_after')), 2);
        $club_iban = trim((string) get_option('avbk_club_iban', ''));
        $details = [
            'IBAN'         => $club_iban !== '' ? esc_html(trim(chunk_split($club_iban, 4, ' '))) : '',
            'Ten name van' => esc_html(trim((string) get_option('avbk_club_name', 'Archeologische Vereniging Philips van Horne'))),
            'Bedrag'       => self::mail_amount_html($total),
            'Omschrijving' => '<strong>' . esc_html(AVBK_QR::short_reference_code($member_id, array_map('intval', wp_list_pluck($open_items, 'id')))) . '</strong>',
        ];
        $detail_rows = '';
        foreach (array_filter($details) as $label => $value) {
            $detail_rows .= '<tr><td style="padding:2px 16px 2px 0">' . esc_html($label) . '</td><td style="padding:2px 0">' . $value . '</td></tr>';
        }
        $household_hint = trim(self::household_payment_hint($member_id));
        return '<!doctype html><html><body style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">'
            . '<p>Dag ' . esc_html((string) $member->first_name) . ',</p>'
            . self::mail_via_note_html($member)
            . ($intro !== '' ? wpautop(esc_html($intro)) : '<p>Zou je dit willen betalen?</p>')
            . self::balance_items_table_html($items, $settlement['applied'], $member_id)
            . self::credit_explanation_html($settlement, $member_id)
            . '<p style="margin-bottom:0">Overmaken kan naar:</p>'
            . '<table style="border-collapse:collapse;margin:0 0 1em">' . $detail_rows . '</table>'
            . '<p>Met dat kenmerk herkennen we je betaling automatisch.</p>'
            . '<p>Of betaal met de QR-code op je ledenpagina: <a href="' . esc_url($balance_url) . '">Bekijk je betaling</a><br>'
            . esc_html(AVBK_QR::UNSUPPORTED_BANKS_NOTE) . '</p>'
            . ($household_hint !== '' ? '<p>' . esc_html($household_hint) . '</p>' : '')
            . self::balance_request_login_help_html($balance_url)
            . '<p>Groet,<br>' . esc_html((string) get_option('avbk_penningmeester_name', 'de penningmeester')) . '</p>'
            . '</body></html>';
    }

    /** For a reminder sent to a partner or parent: whom it is about. */
    private static function mail_via_note_html(object $member): string {
        $note = empty($member->mail_via) ? (string) ($member->mail_forward_note ?? '') : AVBK_Reminder_Rules::via_note($member);
        return $note !== '' ? '<p><em>' . esc_html($note) . '</em></p>' : '';
    }

    private static function mail_amount_html(float $value): string {
        return '€&nbsp;' . esc_html(number_format($value, 2, ',', '.'));
    }

    /** Label/amount rows as a small mail table; a row label is escaped here, an amount is already HTML. */
    private static function mail_table_html(array $rows): string {
        $html = '';
        foreach ($rows as [$label, $value, $bold]) {
            $label = esc_html($label);
            if ($bold) {
                $label = '<strong>' . $label . '</strong>';
                $value = '<strong>' . $value . '</strong>';
            }
            $html .= '<tr><td style="padding:2px 16px 2px 0">' . $label . '</td><td style="padding:2px 0;text-align:right;white-space:nowrap">' . $value . '</td></tr>';
        }
        return '<table style="border-collapse:collapse;margin:0 0 1em">' . $html . '</table>';
    }

    /** The selected items, then the settled credit and what is still to pay, or a total for several items. */
    private static function balance_items_table_html(array $items, float $credit_applied, int $member_id): string {
        $rows = [];
        foreach ($items as $item) {
            $rows[] = [self::balance_request_item_label($item, $member_id), self::mail_amount_html((float) $item->remaining), false];
        }
        $total = round(array_sum(array_map(static fn($item) => max(0.0, (float) $item->open_after), $items)), 2);
        if ($credit_applied > 0.005) {
            $rows[] = ['Verrekend met je tegoed', '−&nbsp;' . self::mail_amount_html($credit_applied), false];
            $rows[] = ['Nog te betalen', self::mail_amount_html($total), true];
        } elseif (count($items) > 1) {
            $rows[] = ['Totaal', self::mail_amount_html($total), true];
        }
        return self::mail_table_html($rows);
    }

    /**
     * Where the settled credit came from, straight from the books: per bank
     * transfer its date and amount, what it had already paid, what was left
     * of it, and how much credit remains after this settlement.
     */
    private static function credit_explanation_html(array $settlement, int $member_id): string {
        if ($settlement['applied'] <= 0.005) {
            return '';
        }
        $html = '<p style="margin-bottom:0"><strong>Waar komt je tegoed vandaan?</strong></p>';
        foreach ($settlement['sources'] as $source) {
            $intro = 'De overboeking van ' . self::mail_amount_html((float) $source->amount) . ' op ' . esc_html(wp_date('j F Y', strtotime((string) $source->transaction_date)));
            $rows = [];
            foreach ($source->paid_before as $allocation) {
                $fee_item = AVBK_DB::get_fee_item((int) $allocation->fee_item_id);
                $rows[] = [$fee_item ? self::balance_request_item_label($fee_item, $member_id) : 'Bijdrage', self::mail_amount_html((float) $allocation->amount), false];
            }
            $rows[] = ['Er bleef over', self::mail_amount_html((float) $source->credit), true];
            $html .= '<p style="margin-bottom:0">' . $intro . ($rows !== [] && count($rows) > 1 ? ' betaalde:' : ' is nog niet voor een bijdrage gebruikt.') . '</p>'
                . self::mail_table_html($rows);
        }
        $left = $settlement['left'] > 0.005
            ? 'Je houdt ' . self::mail_amount_html($settlement['left']) . ' tegoed over.'
            : 'Je tegoed is daarmee op.';
        return $html . '<p>Daarvan is nu ' . self::mail_amount_html($settlement['applied']) . ' verrekend. ' . $left . '</p>';
    }

    /** "Doorgraven!, 1 exemplaar" or "Contributie 2026 voor Anna": what the item is, without brackets. */
    private static function balance_request_item_label(object $item, int $member_id): string {
        $label = AVBK_DB::split_fee_description((string) $item->description)['base'];
        $quantity = AVBK_DB::fee_item_quantity_label($item);
        if ($quantity !== '') {
            $label .= ', ' . $quantity;
        }
        if ((int) $item->member_id !== $member_id) {
            $label .= ' voor ' . avpvh_format_name(AVPVH_DB::get_member((int) $item->member_id));
        }
        return $label;
    }

    private static function balance_request_login_help_html(string $balance_url): string {
        if (!get_option('avbk_payment_email_login_help', 1)) {
            return '';
        }
        $login_text = (string) get_option('avbk_payment_email_login_text', '') ?: self::DEFAULT_PAYMENT_EMAIL_LOGIN_TEXT;
        return wpautop(str_replace('[wachtwoord-link]', '<a href="' . esc_url(wp_login_url($balance_url)) . '">hier</a>', esc_html($login_text)));
    }

    public function handle_request_payment(): void {
        check_admin_referer('avbk_request_payment');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $extra_message = trim(sanitize_textarea_field(wp_unslash($_POST['extra_message'] ?? '')));
        // Override from the "Vraag om betaling en voeg nog iets toe"
        // preview page: the penningmeester can clear the QR block there and
        // type/paste a replacement (e.g. an ING Betaalverzoek QR) — see
        // handle_preview_request_payment_email().
        $custom_qr_active = !empty($_POST['custom_qr_active']);
        $custom_qr_html = $custom_qr_active ? wp_kses_post(wp_unslash($_POST['custom_qr_html'] ?? '')) : '';
        $custom_qr_image_data = $custom_qr_active ? (string) ($_POST['custom_qr_image_data'] ?? '') : '';
        $custom_qr_image_mime = $custom_qr_active ? (string) ($_POST['custom_qr_image_mime'] ?? '') : '';
        $redirect = fn(string $flag) => wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id, $flag => '1'], admin_url('admin.php')));

        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        $activity = $activity_id ? AVPVH_DB::get_activity($activity_id) : null;
        $fee_item = ($member && $activity) ? AVBK_DB::get_fee_item_for_member_activity($member_id, $activity_id) : null;
        $fail = static function (string $reason) use ($redirect, $member_id, $activity_id): void {
            avbk_log_failure('payment request (Deelname en betalingen)', $reason, ['member' => $member_id, 'activity' => $activity_id]);
            $redirect('payment_request_failed');
            exit;
        };
        if (!$member) {
            $fail('no_member');
        }
        if (!$activity) {
            $fail('no_activity');
        }
        if (!$fee_item) {
            $fail('no_fee_item');
        }
        $remaining = AVBK_DB::get_fee_item_remaining($fee_item);
        if ($remaining <= 0.005) {
            $fail('not_open');
        }
        $member = AVBK_Mail_Recipient::addressed_member($member);
        if (!$member || !is_email($member->email)) {
            $fail('invalid_email');
        }

        // Skip generating the default QR entirely when a pasted one will
        // replace it anyway — payment_request_email_template() still needs
        // a value for its (unused, in that case) default QR block.
        $qr_png = $custom_qr_active ? null : AVBK_QR::png_for_fee_item($member_id, $fee_item);
        $qr_cid = 'avbk-payment-qr-' . $fee_item->id . '-' . wp_generate_password(8, false, false) . '@avpvh.nl';
        // Alt text (what shows if the embedded image doesn't render) names
        // the specific activity, not a generic "QR-code voor betaling" —
        // the reader should know what payment this is for even then.
        $qr_alt = sprintf('QR-code voor betaling %s', $activity->name);
        $qr_image_html = $qr_png
            ? '<div style="background:#fff;padding:12px;display:inline-block"><img src="cid:' . esc_attr($qr_cid) . '" width="360" height="360" alt="' . esc_attr($qr_alt) . '"></div>'
            : null;
        [$subject, $body_template, $default_details_html, $default_qr_html] = $this->payment_request_email_template($member, $activity, $fee_item, $remaining, $qr_image_html);

        // A pasted replacement QR (e.g. an ING Betaalverzoek, or a generic
        // scan-your-own-amount QR) gets embedded as its own cid: image,
        // same mechanism as the generated one — a data: URI would just get
        // stripped by most mail clients' HTML sanitizers.
        $custom_qr_cid = null;
        $decoded_qr_image = null;
        if ($custom_qr_active && $custom_qr_image_data !== '' && in_array($custom_qr_image_mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
            $decoded_qr_image = base64_decode($custom_qr_image_data, true);
            if ($decoded_qr_image !== false && strlen($decoded_qr_image) > 0 && strlen($decoded_qr_image) < 3 * 1024 * 1024) {
                $custom_qr_cid = 'avbk-custom-qr-' . wp_generate_password(8, false, false) . '@avpvh.nl';
            } else {
                $decoded_qr_image = null;
            }
        }
        $custom_qr_image_tag = $custom_qr_cid
            ? '<div style="background:#fff;padding:12px;display:inline-block"><img src="cid:' . esc_attr($custom_qr_cid) . '" style="max-width:360px;width:100%;height:auto" alt="QR-code"></div>'
            : '';

        // Free-text note from the "... en voeg nog iets toe" form, placed
        // right after the amount and before the payment details/QR — the
        // treasurer's own words belong with the personal part of the mail,
        // not buried below the boilerplate.
        $extra_message_block = $extra_message !== '' ? '<p>' . nl2br(esc_html($extra_message)) . '</p>' : '';
        $qr_block = $custom_qr_active ? ($custom_qr_image_tag . $custom_qr_html) : $default_qr_html;
        $body = AVBK_Mail_Recipient::with_forward_note($member, strtr($body_template, [
            self::EXTRA_MESSAGE_PLACEHOLDER => $extra_message_block,
            self::DETAILS_PLACEHOLDER => $default_details_html,
            self::QR_PLACEHOLDER => $qr_block,
        ]));
        $from_email = avbk_role_email('penningmeester');
        $embed_qr = static function ($phpmailer) use ($qr_png, $qr_cid, $decoded_qr_image, $custom_qr_cid, $custom_qr_image_mime): void {
            if ($qr_png && is_object($phpmailer) && method_exists($phpmailer, 'addStringEmbeddedImage')) {
                $phpmailer->addStringEmbeddedImage($qr_png, $qr_cid, 'betaling-qr.png', 'base64', 'image/png');
            }
            if ($decoded_qr_image && $custom_qr_cid && is_object($phpmailer) && method_exists($phpmailer, 'addStringEmbeddedImage')) {
                $phpmailer->addStringEmbeddedImage($decoded_qr_image, $custom_qr_cid, 'qr', 'base64', $custom_qr_image_mime);
            }
        };
        // Some SMTP plugins replace the From header during phpmailer_init.
        // Run last so the visible sender remains the configured treasurer,
        // while the envelope can still be handled by the site's SMTP relay.
        $force_sender = static function ($phpmailer) use ($from_email): void {
            if (!is_object($phpmailer) || !method_exists($phpmailer, 'setFrom')) {
                return;
            }
            try {
                $phpmailer->setFrom($from_email, 'AV-PvH Penningmeester', false);
            } catch (\Throwable $e) {
                // Keep the mail send alive if a relay rejects the address.
            }
        };
        if ($qr_png || $decoded_qr_image) {
            add_action('phpmailer_init', $embed_qr);
        }
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: AV-PvH Penningmeester <' . $from_email . '>',
            'Reply-To: ' . $from_email,
        ];
        $force_from = static fn($current) => $from_email;
        $force_from_name = static fn($current) => 'AV-PvH Penningmeester';
        add_filter('wp_mail_from', $force_from, PHP_INT_MAX);
        add_filter('wp_mail_from_name', $force_from_name, PHP_INT_MAX);
        add_action('phpmailer_init', $force_sender, PHP_INT_MAX);
        $mail_error = '';
        $capture_error = static function ($wp_error) use (&$mail_error): void {
            $mail_error = $wp_error->get_error_message();
        };
        add_action('wp_mail_failed', $capture_error);
        $sent = avbk_mail('payment_request', (int) $member->id, $member->email, $subject, $body, $headers);
        remove_action('wp_mail_failed', $capture_error);
        remove_action('phpmailer_init', $force_sender, PHP_INT_MAX);
        remove_filter('wp_mail_from', $force_from, PHP_INT_MAX);
        remove_filter('wp_mail_from_name', $force_from_name, PHP_INT_MAX);
        if ($qr_png || $decoded_qr_image) {
            remove_action('phpmailer_init', $embed_qr);
        }

        if ($sent) {
            AVBK_DB::log_payment_request((int) $fee_item->id, $member_id, $activity_id, $member->email);
        }

        if (!$sent) {
            avbk_log_failure('payment request (Deelname en betalingen)', 'mail_failed', ['member' => $member_id, 'activity' => $activity_id, 'error' => $mail_error]);
        }
        $redirect($sent ? 'payment_requested' : 'payment_request_failed');
        exit;
    }

    /**
     * Standalone preview of the "Vraag om betaling" e-mail — full subject +
     * body in an iframe, with a textarea that live-updates it in the
     * browser (no server round trip) as the treasurer adds a note, and a
     * "Verstuur" button at the bottom that posts straight to
     * handle_request_payment() with that same text.
     */
    public function handle_preview_request_payment_email(): void {
        check_admin_referer('avbk_preview_request_payment_email');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_GET['member_id'] ?? 0);
        $activity_id = (int) ($_GET['activity_id'] ?? 0);
        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        $activity = $activity_id ? AVPVH_DB::get_activity($activity_id) : null;
        $fee_item = ($member && $activity) ? AVBK_DB::get_fee_item_for_member_activity($member_id, $activity_id) : null;
        if (!$member || !$activity || !$fee_item) {
            wp_die('Niet gevonden.', 404);
        }
        $remaining = AVBK_DB::get_fee_item_remaining($fee_item);
        if ($remaining <= 0.005) {
            wp_die('Deze rekening is al betaald.', 200);
        }

        // The activity's own generic betaalverzoek (link/QR, see
        // AVBK_DB::get_activity_payment_link()) — set up once, shared by
        // everyone attending, and only pulled into a specific mail here on
        // request, never automatically.
        $payment_link = AVBK_DB::get_activity_payment_link($activity_id);
        $generic_payment_url = $payment_link->payment_url ?? '';
        $generic_qr_data_url = !empty($payment_link->qr_image)
            ? 'data:' . $payment_link->qr_image_mime . ';base64,' . base64_encode($payment_link->qr_image)
            : '';

        $qr_svg = AVBK_QR::for_fee_item($member_id, $fee_item);
        // The <style> here is not redundant with the outer page's own
        // stylesheet: this markup ends up inside the iframe's srcdoc, a
        // separate HTML document with no <style> of its own, so without
        // this the raw <svg> renders at whatever tiny/default intrinsic
        // size it carries instead of filling its wrapper.
        $qr_image_html = $qr_svg
            ? '<div style="background:#fff;padding:12px;display:inline-block;max-width:360px"><style>svg{width:100%;height:auto;display:block}</style>' . $qr_svg . '</div>'
            : null;
        [$subject, $body_template, $default_details_html, $default_qr_html] = $this->payment_request_email_template($member, $activity, $fee_item, $remaining, $qr_image_html);
        // Filled once on load: {{...}} tokens become fixed <div id="..."> wrappers
        // holding the default content, so every later edit (typing the extra
        // note, "verwijderen" + paste for the QR) mutates that already-
        // loaded iframe document directly instead of reassigning srcdoc —
        // reassigning would reload the iframe from scratch and wipe out
        // whatever the treasurer had just pasted. The betaalgegevens block
        // has no editable wrapper — it's not editable here, just shown.
        $initial_html = strtr($body_template, [
            self::EXTRA_MESSAGE_PLACEHOLDER => '<div id="avbk-mail-extra"></div>',
            self::DETAILS_PLACEHOLDER => $default_details_html,
            self::QR_PLACEHOLDER => '<div id="avbk-mail-qr">' . $default_qr_html . '</div>',
        ]);

        header('Content-Type: text/html; charset=UTF-8');
        ?>
        <!doctype html>
        <html lang="nl">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Voorbeeld &mdash; Betaalverzoek <?php echo esc_html($activity->name); ?></title>
        <style>
            body { font-family: -apple-system, sans-serif; max-width: 720px; margin: 1.5rem auto; padding: 0 1rem 2rem; }
            .avbk-preview-subject { color: #555; margin-bottom: .5rem; }
            #avbk-preview-frame { width: 100%; height: 560px; border: 1px solid #ccc; background: #fff; }
            textarea { width: 100%; box-sizing: border-box; font-family: inherit; }
            .avbk-preview-edit-buttons { margin: .5rem 0 1.25rem; }
        </style>
        </head>
        <body>
            <p class="avbk-preview-subject">Onderwerp: <strong><?php echo esc_html($subject); ?></strong></p>
            <iframe sandbox="allow-same-origin" id="avbk-preview-frame" title="Voorbeeld e-mail"></iframe>
            <p class="avbk-preview-edit-buttons">
                <button type="button" id="avbk-clear-qr" class="button button-small">QR-code verwijderen</button>
                <?php if ($generic_qr_data_url !== '') : ?>
                    <button type="button" id="avbk-use-generic-qr" class="button button-small">Generieke QR-code gebruiken</button>
                <?php endif; ?>
                <?php if ($generic_payment_url !== '') : ?>
                    <button type="button" id="avbk-add-generic-link" class="button button-small">Betaalverzoeklink toevoegen</button>
                <?php endif; ?>
            </p>
            <p class="description">Na "verwijderen" kun je in de mail zelf klikken en typen, of een QR-code/afbeelding van elders plakken (Ctrl+V) om die te vervangen — bijvoorbeeld een ING Betaalverzoek of een generieke QR-code waarmee de betaler zelf het bedrag kiest.<?php if ($generic_qr_data_url !== '' || $generic_payment_url !== '') : ?> "Generieke QR-code gebruiken"/"Betaalverzoeklink toevoegen" halen wat bij deze activiteit is opgeslagen (zie de activiteit-betalingenpagina) direct in deze mail.<?php endif; ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="avbk-send-form">
                <?php wp_nonce_field('avbk_request_payment'); ?>
                <input type="hidden" name="action" value="avbk_request_payment">
                <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                <input type="hidden" name="custom_qr_active" id="avbk-custom-qr-active" value="">
                <input type="hidden" name="custom_qr_html" id="avbk-custom-qr-html" value="">
                <input type="hidden" name="custom_qr_image_data" id="avbk-custom-qr-image-data" value="">
                <input type="hidden" name="custom_qr_image_mime" id="avbk-custom-qr-image-mime" value="">
                <p>
                    <label for="avbk-extra-message">Extra tekst (optioneel, verschijnt boven de betaalgegevens):</label><br>
                    <textarea name="extra_message" id="avbk-extra-message" rows="4"></textarea>
                </p>
                <?php submit_button('Verstuur', 'primary', 'submit', false); ?>
            </form>
            <script>
            (function () {
                var initialHtml = <?php echo wp_json_encode($initial_html); ?>;
                var defaultQrHtml = <?php echo wp_json_encode($default_qr_html); ?>;
                var genericQrDataUrl = <?php echo wp_json_encode($generic_qr_data_url); ?>;
                var genericPaymentUrl = <?php echo wp_json_encode($generic_payment_url); ?>;
                var genericPaymentLinkText = <?php echo wp_json_encode((string) get_option('avbk_generic_payment_link_text', '') ?: self::DEFAULT_GENERIC_PAYMENT_LINK_TEXT); ?>;
                var textarea = document.getElementById('avbk-extra-message');
                var frame = document.getElementById('avbk-preview-frame');
                var qrActive = false;
                var qrPlaceholder = 'Plak hier een QR-code (Ctrl+V), bijv. een ING Betaalverzoek';
                // Whatever was typed/pasted survives toggling back to the
                // default and into edit mode again — "terugzetten" only
                // swaps what's shown, it doesn't throw the draft away.
                var qrDraft = null;
                function escapeHtml(s) {
                    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                }
                function frameDoc() {
                    return frame.contentDocument;
                }
                function updateExtra() {
                    var value = textarea.value.trim();
                    var block = value ? '<p>' + escapeHtml(value).replace(/\n/g, '<br>') + '</p>' : '';
                    var el = frameDoc().getElementById('avbk-mail-extra');
                    if (el) {
                        el.innerHTML = block;
                    }
                }
                function applyEditableStyle(el) {
                    el.setAttribute('contenteditable', 'true');
                    el.style.minHeight = '3em';
                    el.style.border = '1px dashed #999';
                    el.style.padding = '.5em';
                }
                function makeEditable(el, placeholderText) {
                    el.innerHTML = '';
                    el.textContent = placeholderText;
                    applyEditableStyle(el);
                    el.style.color = '#888';
                    el.addEventListener('focus', function once() {
                        if (el.textContent === placeholderText) {
                            el.textContent = '';
                            el.style.color = '';
                        }
                        el.removeEventListener('focus', once);
                    });
                    el.focus();
                }
                // Re-enters edit mode with a previously typed/pasted draft
                // instead of a blank placeholder — used when toggling back
                // after "terugzetten" so nothing already entered is lost.
                function restoreDraft(el, draftHtml) {
                    el.innerHTML = draftHtml;
                    applyEditableStyle(el);
                    el.style.color = '';
                    el.focus();
                }
                // Back to plain, non-editable, with the original generated
                // content — same look as before "verwijderen" was ever
                // clicked. Whatever was in `el` is the caller's job to save
                // as a draft first if it should survive this.
                function restoreDefault(el, defaultHtml) {
                    el.innerHTML = defaultHtml;
                    el.removeAttribute('contenteditable');
                    el.style.minHeight = '';
                    el.style.border = '';
                    el.style.padding = '';
                    el.style.color = '';
                    el.style.display = '';
                    el.style.alignItems = '';
                    el.style.justifyContent = '';
                    el.style.textAlign = '';
                }
                // Returns el's current innerHTML as a draft to remember, or
                // null if there's nothing meaningful there yet (still the
                // untouched placeholder, or truly empty) — callers keep
                // whatever draft they already had in that case rather than
                // erasing it. Checked via children too, not just text,
                // since a pasted QR image has no textContent of its own.
                function captureDraft(el, placeholderText) {
                    var text = el.textContent.trim();
                    if (el.children.length === 0 && (text === '' || text === placeholderText)) {
                        return null;
                    }
                    return el.innerHTML;
                }
                frame.addEventListener('load', function () {
                    updateExtra();
                    var qrBtn = document.getElementById('avbk-clear-qr');
                    var qrEl = frameDoc().getElementById('avbk-mail-qr');
                    // Attached once, up front, rather than re-added on every
                    // "verwijderen" click — it no-ops via the qrActive check
                    // whenever the QR block isn't the paste target.
                    qrEl.addEventListener('paste', function (e) {
                        if (!qrActive) {
                            return;
                        }
                        var items = (e.clipboardData || window.clipboardData).items || [];
                        for (var i = 0; i < items.length; i++) {
                            if (items[i].type.indexOf('image') === -1) {
                                continue;
                            }
                            var file = items[i].getAsFile();
                            var reader = new FileReader();
                            reader.onload = function (ev) {
                                if (qrEl.textContent === qrPlaceholder) {
                                    qrEl.textContent = '';
                                    qrEl.style.color = '';
                                }
                                var img = document.createElement('img');
                                img.src = ev.target.result;
                                img.style.maxWidth = '100%';
                                qrEl.appendChild(img);
                            };
                            reader.readAsDataURL(file);
                            e.preventDefault();
                            return;
                        }
                    });
                    qrBtn.addEventListener('click', function () {
                        qrActive = !qrActive;
                        if (qrActive) {
                            if (qrDraft !== null) {
                                restoreDraft(qrEl, qrDraft);
                            } else {
                                makeEditable(qrEl, qrPlaceholder);
                            }
                            qrEl.style.display = 'flex';
                            qrEl.style.alignItems = 'center';
                            qrEl.style.justifyContent = 'center';
                            qrEl.style.textAlign = 'center';
                            qrBtn.textContent = 'QR-code terugzetten';
                        } else {
                            var captured = captureDraft(qrEl, qrPlaceholder);
                            if (captured !== null) {
                                qrDraft = captured;
                            }
                            restoreDefault(qrEl, defaultQrHtml);
                            qrBtn.textContent = 'QR-code verwijderen';
                        }
                    });
                    var genericQrBtn = document.getElementById('avbk-use-generic-qr');
                    if (genericQrBtn) {
                        genericQrBtn.addEventListener('click', function () {
                            qrActive = true;
                            qrEl.innerHTML = '';
                            applyEditableStyle(qrEl);
                            qrEl.style.color = '';
                            qrEl.style.display = 'flex';
                            qrEl.style.alignItems = 'center';
                            qrEl.style.justifyContent = 'center';
                            qrEl.style.textAlign = 'center';
                            var img = document.createElement('img');
                            img.src = genericQrDataUrl;
                            img.style.maxWidth = '100%';
                            qrEl.appendChild(img);
                            qrBtn.textContent = 'QR-code terugzetten';
                        });
                    }
                    var genericLinkBtn = document.getElementById('avbk-add-generic-link');
                    if (genericLinkBtn) {
                        genericLinkBtn.addEventListener('click', function () {
                            var addition = genericPaymentLinkText.replace('[link]', genericPaymentUrl);
                            textarea.value = textarea.value.trim() ? textarea.value.trim() + '\n\n' + addition : addition;
                            updateExtra();
                        });
                    }
                });
                textarea.addEventListener('input', updateExtra);
                frame.srcdoc = initialHtml;

                document.getElementById('avbk-send-form').addEventListener('submit', function () {
                    document.getElementById('avbk-custom-qr-active').value = qrActive ? '1' : '';
                    if (qrActive) {
                        var qrEl = frameDoc().getElementById('avbk-mail-qr');
                        var img = qrEl.querySelector('img');
                        if (img && img.src.indexOf('data:') === 0) {
                            var match = img.src.match(/^data:([^;]+);base64,(.*)$/);
                            img.remove();
                            if (match) {
                                document.getElementById('avbk-custom-qr-image-mime').value = match[1];
                                document.getElementById('avbk-custom-qr-image-data').value = match[2];
                            }
                        }
                        var qrHtml = qrEl.textContent.trim() === qrPlaceholder ? '' : qrEl.innerHTML;
                        document.getElementById('avbk-custom-qr-html').value = qrHtml;
                    }
                });
            })();
            </script>
        </body>
        </html>
        <?php
        exit;
    }

    /**
     * On-screen version of the "Vraag om betaling" e-mail: same QR and
     * reference, but as a standalone page instead of a mail, so the
     * penningmeester can hold up a phone/laptop screen and let the payer
     * scan it directly (e.g. at a desk or during an activity) instead of
     * needing to send and wait for an e-mail. No admin chrome, large QR —
     * meant to be shown, not read as a document.
     */
    public function handle_preview_payment_request(): void {
        check_admin_referer('avbk_preview_payment_request');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_GET['member_id'] ?? 0);
        $activity_id = (int) ($_GET['activity_id'] ?? 0);
        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        $activity = $activity_id ? AVPVH_DB::get_activity($activity_id) : null;
        $fee_item = ($member && $activity) ? AVBK_DB::get_fee_item_for_member_activity($member_id, $activity_id) : null;
        if (!$member || !$activity || !$fee_item) {
            wp_die('Niet gevonden.', 404);
        }
        $remaining = AVBK_DB::get_fee_item_remaining($fee_item);
        if ($remaining <= 0.005) {
            wp_die('Deze rekening is al betaald.', 200);
        }

        // The penningmeester can override both the amount and the
        // betaalverzoektekst (the QR's SEPA remittance/omschrijving) right
        // here — e.g. a payer who wants to pay a rounder amount, or add a
        // note — and the QR is regenerated to match instead of always
        // encoding the fee item's own remaining amount/reference verbatim.
        // Purely a display override: nothing here touches the fee item or
        // the ledger, matching/reconciliation still happens later from the
        // actual bank transaction, same as any other QR payment.
        $default_text = AVBK_QR::remittance_for_fee_item($member_id, $fee_item);
        $edit_amount = $remaining;
        if (isset($_GET['betaal_bedrag'])) {
            $posted_amount = (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_GET['betaal_bedrag'])));
            if ($posted_amount > 0) {
                $edit_amount = $posted_amount;
            }
        }
        $edit_text = isset($_GET['betaal_tekst'])
            ? mb_substr(trim(sanitize_text_field(wp_unslash($_GET['betaal_tekst']))), 0, 140)
            : $default_text;
        if ($edit_text === '') {
            $edit_text = $default_text;
        }
        $qr_payload = AVBK_QR::epc_payload($edit_amount, $edit_text);
        $qr_svg = $qr_payload ? AVBK_QR::svg($qr_payload) : null;
        $reference_code = $edit_text;
        $club_iban = trim((string) get_option('avbk_club_iban', ''));
        $beneficiary_iban_display = $club_iban ? trim(chunk_split($club_iban, 4, ' ')) : '';
        $beneficiary_name = trim((string) get_option('avbk_club_name', 'Archeologische Vereniging Philips van Horne'));
        $remaining = $edit_amount;

        header('Content-Type: text/html; charset=UTF-8');
        ?>
        <!doctype html>
        <html lang="nl">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Betaalverzoek &mdash; <?php echo esc_html($activity->name); ?></title>
        <style>
            body { font-family: -apple-system, sans-serif; margin: 0; padding: 1.5rem 1rem 3rem; }
            /* Side by side on anything roomier than a phone, so the whole
               thing fits on one screen without scrolling when it's held up
               for someone else to read + scan at the same time; wraps to
               the original stacked layout on narrow viewports. */
            .avbk-preview-wrap { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 1.5rem; max-width: 720px; margin: 0 auto; }
            .avbk-preview-info { flex: 1 1 260px; min-width: 220px; text-align: center; }
            h1 { font-size: 1.1rem; font-weight: normal; margin-bottom: .25rem; }
            .avbk-preview-amount { font-size: 1.6rem; font-weight: 600; margin: 0 0 1.25rem; }
            .avbk-preview-qr { flex: 0 0 auto; display: inline-block; background: #fff; padding: 16px; max-width: 320px; width: 60vw; }
            .avbk-preview-qr svg { width: 100%; height: auto; }
            .avbk-preview-details { margin-top: 1.25rem; font-size: .95rem; color: #333; text-align: left; }
            .avbk-preview-details code { font-size: 1.15em; }
            .avbk-preview-edit { max-width: 720px; margin: 2rem auto 0; padding-top: 1.25rem; border-top: 1px solid #ddd; font-size: .9rem; }
            .avbk-preview-edit label { display: block; margin-bottom: .75rem; }
            .avbk-preview-edit input[type="text"],
            .avbk-preview-edit input[type="number"] { width: 100%; box-sizing: border-box; margin-top: .25rem; padding: .4rem .5rem; font-size: 1rem; }
        </style>
        </head>
        <body>
            <div class="avbk-preview-wrap">
                <div class="avbk-preview-info">
                    <h1><?php echo esc_html(avpvh_format_name($member)); ?> &mdash; <?php echo esc_html($activity->name); ?></h1>
                    <p class="avbk-preview-amount">&euro; <?php echo esc_html(number_format($remaining, 2, ',', '.')); ?></p>
                    <p class="avbk-preview-details" id="avbk-details">
                        <?php if ($beneficiary_iban_display) : ?>IBAN: <code><?php echo esc_html($beneficiary_iban_display); ?></code><br><?php endif; ?>
                        Ten name van: <?php echo esc_html($beneficiary_name); ?><br>
                        Omschrijving: <code><?php echo esc_html($reference_code); ?></code>
                    </p>
                    <button type="button" id="avbk-clear-text" class="button button-small">Tekst verwijderen</button>
                </div>
                <div id="avbk-qr-wrap">
                    <?php if ($qr_svg) : ?>
                        <div class="avbk-preview-qr" id="avbk-qr"><?php echo $qr_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- server-rendered SVG from chillerlan/php-qrcode (AVBK_QR::svg), not user input; esc_html() would break the markup. ?></div>
                    <?php else : ?>
                        <p id="avbk-qr">De QR-code kon niet worden gegenereerd.</p>
                    <?php endif; ?>
                    <button type="button" id="avbk-clear-request-qr" class="button button-small">QR-code verwijderen</button>
                </div>
            </div>
            <form class="avbk-preview-edit" method="get" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('avbk_preview_payment_request'); ?>
                <input type="hidden" name="action" value="avbk_preview_payment_request">
                <input type="hidden" name="activity_id" value="<?php echo esc_attr($activity_id); ?>">
                <input type="hidden" name="member_id" value="<?php echo esc_attr($member_id); ?>">
                <label>Bedrag
                    <input type="number" step="0.01" min="0.01" name="betaal_bedrag" value="<?php echo esc_attr(number_format($edit_amount, 2, '.', '')); ?>">
                </label>
                <label>Betaalverzoektekst (omschrijving in de QR-code)
                    <input type="text" name="betaal_tekst" maxlength="140" value="<?php echo esc_attr($edit_text); ?>">
                </label>
                <?php submit_button('QR-code bijwerken', 'secondary', 'submit', false); ?>
            </form>
            <script>
            (function () {
                // "Tekst verwijderen": clears the IBAN/naam/omschrijving
                // block and turns it into a plain editable area, so the
                // penningmeester can paste in different text (e.g. from
                // another system) instead of the generated details.
                document.getElementById('avbk-clear-text').addEventListener('click', function () {
                    var el = document.getElementById('avbk-details');
                    el.textContent = '';
                    el.setAttribute('contenteditable', 'true');
                    el.style.minHeight = '3em';
                    el.style.border = '1px dashed #999';
                    el.style.padding = '.5em';
                    el.focus();
                });
                // "QR-code verwijderen": same idea, but for an image —
                // becomes a paste target so a QR copied from elsewhere
                // (another payment system, an e-mail, ...) can replace the
                // generated one. Ctrl+V/long-press paste of an image lands
                // here via the browser's clipboard API; the generated QR
                // is simply discarded, nothing server-side to undo.
                document.getElementById('avbk-clear-request-qr').addEventListener('click', function () {
                    var el = document.getElementById('avbk-qr');
                    el.textContent = 'Plak hier een QR-code (Ctrl+V)';
                    el.setAttribute('contenteditable', 'true');
                    el.style.minHeight = '200px';
                    el.style.display = 'flex';
                    el.style.alignItems = 'center';
                    el.style.justifyContent = 'center';
                    el.style.textAlign = 'center';
                    el.style.color = '#888';
                    el.style.border = '2px dashed #999';
                    el.addEventListener('paste', function (e) {
                        var items = (e.clipboardData || window.clipboardData).items || [];
                        for (var i = 0; i < items.length; i++) {
                            if (items[i].type.indexOf('image') === -1) {
                                continue;
                            }
                            var file = items[i].getAsFile();
                            var reader = new FileReader();
                            reader.onload = function (ev) {
                                el.textContent = '';
                                el.style.color = '';
                                var img = document.createElement('img');
                                img.src = ev.target.result;
                                img.style.maxWidth = '100%';
                                el.appendChild(img);
                            };
                            reader.readAsDataURL(file);
                            e.preventDefault();
                            return;
                        }
                    });
                    el.focus();
                });
            })();
            </script>
        </body>
        </html>
        <?php
        exit;
    }

    /**
     * Saves the activity's generic betaalverzoeklink (e.g. an ING
     * Betaalverzoek/Tikkie link the penningmeester sets up once and shares
     * with everyone attending) — see AVBK_DB::save_activity_payment_url()
     * for why this is per-activity, not per-member, and never auto-used in
     * the "Vraag om betaling" e-mail.
     */
    public function handle_save_activity_payment_url(): void {
        check_admin_referer('avbk_save_activity_payment_url');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if ($activity_id) {
            try {
                AVBK_DB::save_activity_payment_url($activity_id, sanitize_text_field(wp_unslash($_POST['payment_url'] ?? '')));
            } catch (\InvalidArgumentException $e) {
                wp_die(esc_html($e->getMessage()), '', ['response' => 400]);
            }
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id], admin_url('admin.php')));
        exit;
    }

    /** Saves the activity's generic betaalverzoek-QR (dragged-and-dropped image, see admin/activity-payments.php) — same table/row as the link, see AVBK_DB::save_activity_payment_qr(). */
    public function handle_save_activity_payment_qr(): void {
        check_admin_referer('avbk_save_activity_payment_qr');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $mime = (string) ($_POST['qr_image_mime'] ?? '');
        $data = (string) ($_POST['qr_image_data'] ?? '');
        if ($activity_id && $data !== '' && in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
            $decoded = base64_decode($data, true);
            if ($decoded !== false && strlen($decoded) > 0 && strlen($decoded) < 3 * 1024 * 1024) {
                AVBK_DB::save_activity_payment_qr($activity_id, $decoded, $mime);
            }
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_activity_payment_url(): void {
        check_admin_referer('avbk_delete_activity_payment_url');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if ($activity_id) {
            AVBK_DB::delete_activity_payment_url($activity_id);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_activity_payment_qr(): void {
        check_admin_referer('avbk_delete_activity_payment_qr');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if ($activity_id) {
            AVBK_DB::delete_activity_payment_qr($activity_id);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-activity-payments', 'activity_id' => $activity_id], admin_url('admin.php')));
        exit;
    }

    /**
     * One shared "Kies" selection on the member-detail rekening table feeds
     * three different intents, dispatched on which button was pressed
     * rather than each needing its own form/nonce: opening or mailing the
     * existing member balance/QR page for the checked fee items (this
     * deliberately reuses the shortcode and AVBK_QR reference format
     * instead of a second payment flow in wp-admin), or — when "Verrekenen
     * met tegoed" is pressed instead — settling those same items against
     * the member's own credit via settle_credit_selection().
     */
    public function handle_balance_selection(): void {
        check_admin_referer('avbk_balance_selection');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $member_id = (int) ($_POST['member_id'] ?? 0);
        $requested_ids = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) wp_unslash($_POST['fee_item_ids'] ?? [])
        ))));
        $return_url = add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id], admin_url('admin.php'));

        if (isset($_POST['do_settle_credit'])) {
            $this->settle_credit_selection($member_id, $requested_ids, !empty($_POST['apply_credit']), $return_url);
            return;
        }

        $mode = sanitize_key(wp_unslash($_POST['request_mode'] ?? 'show'));
        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;

        // Items may belong to the viewed member or any household/family
        // member shown alongside them via "Rekening combineren met" on the
        // rekeningtabel — re-derive the allowed set server-side (same
        // AVPVH_DB::get_extended_household() the shortcode's own "Betaal
        // ook voor" uses) rather than trusting which ids the client sent.
        $allowed_member_ids = $member_id ? self::balance_allowed_member_ids($member_id) : [];
        $items = self::balance_selection_items($requested_ids, $allowed_member_ids);

        $fail = static function (string $reason) use ($return_url, $member_id, $requested_ids, $items, $mode): void {
            avbk_log_failure('payment request (Ledenoverzicht)', $reason, [
                'member' => $member_id,
                'mode' => $mode,
                'requested' => count($requested_ids),
                'items' => count($items),
            ]);
            wp_safe_redirect(add_query_arg('payment_request_failed', $reason, $return_url));
            exit;
        };
        if (!$member) {
            $fail('no_member');
        }
        if (!$requested_ids) {
            $fail('no_selection');
        }
        if (!$items) {
            $fail('not_open');
        }
        if ($mode !== 'show' && $mode !== 'mail') {
            $fail('unknown_mode');
        }
        $addressed = $mode === 'mail' ? AVBK_Mail_Recipient::addressed_member($member) : null;
        if ($mode === 'mail' && (!$addressed || !is_email($addressed->email))) {
            $fail('invalid_email');
        }

        if ($mode === 'mail') {
            $this->compose_balance_request($addressed, $requested_ids, $items, !empty($_POST['apply_credit']), $return_url);
            return;
        }

        // The tegoed checkbox: settle the credit against the selection
        // first, so the member page and its QR code ask only for what is
        // still open, and tell the member in the "Tegoed verrekend" mail.
        $settlement = !empty($_POST['apply_credit']) ? self::settle_credit($member_id, $items) : self::NO_SETTLEMENT;
        $open_items = self::balance_open_items($items);
        if (!$open_items || $settlement['applied'] > 0.005) {
            self::mail_credit_applied($member, $items, $settlement);
        }
        if (!$open_items) {
            wp_safe_redirect(add_query_arg('credit_applied', '1', $return_url));
            exit;
        }

        wp_safe_redirect(self::balance_request_url($member_id, $open_items));
        exit;
    }

    /**
     * The member-page link of a payment request: the open items, with any
     * household member in the selection passed along too, or the frontend
     * page (whose own "Betaal ook voor" independently derives its items
     * from ?also[]) won't recognize their fee item ids and will silently
     * drop them from the combined QR/overzicht.
     */
    public static function balance_request_url(int $member_id, array $open_items): string {
        $also_member_ids = array_values(array_diff(array_unique(array_map(static fn($item) => (int) $item->member_id, $open_items)), [$member_id]));
        return add_query_arg(
            array_filter([
                'member_id' => $member_id,
                'pay'       => wp_list_pluck($open_items, 'id'),
                'also'      => $also_member_ids ?: null,
            ]),
            home_url('/leden/beheer/member-profile/')
        ) . '#bijdrage';
    }

    /** The items still open after a settlement. @return object[] */
    private static function balance_open_items(array $items): array {
        return array_values(array_filter($items, static fn($item) => $item->open_after > 0.005));
    }

    /**
     * "Mail betaalverzoek voor selectie": the mail goes to Mail controleren
     * first. With the tegoed checkbox the settlement is done for the
     * preview only, inside a database transaction that is rolled back; it
     * happens for real on "Verstuur". When the credit pays everything,
     * there is no payment request to check: that settles right away, with
     * the "Tegoed verrekend" mail, as before.
     */
    private function compose_balance_request(object $member, array $requested_ids, array $items, bool $use_credit, string $return_url): void {
        global $wpdb;
        $member_id = (int) $member->id;
        $settlement = self::NO_SETTLEMENT;
        if ($use_credit) {
            $wpdb->query('START TRANSACTION');
            $settlement = self::settle_credit($member_id, $items, true);
            $wpdb->query('ROLLBACK');
        }
        $open_items = self::balance_open_items($items);
        if (!$open_items) {
            $items = self::balance_selection_items($requested_ids, self::balance_allowed_member_ids($member_id));
            $settlement = self::settle_credit($member_id, $items);
            self::mail_credit_applied($member, $items, $settlement);
            wp_safe_redirect(add_query_arg('credit_applied', '1', $return_url));
            exit;
        }
        $key = AVBK_Mail_Compose::save_draft([
            'kind'            => 'payment_request',
            'to'              => (string) $member->email,
            'subject'         => count($open_items) === 1 ? 'Openstaande betaling' : 'Openstaande betalingen',
            'html'            => self::balance_request_mail_html($member, $items, $settlement, self::balance_request_url($member_id, $open_items)),
            'return_url'      => $return_url,
            'send_label'      => 'Verstuur betaalverzoek',
            'intro'           => $settlement['applied'] > 0.005
                ? 'Het tegoed van € ' . number_format($settlement['applied'], 2, ',', '.') . ' wordt pas verrekend als je de mail verstuurt.'
                : '',
            'member_id'       => $member_id,
            'fee_item_ids'    => $requested_ids,
            'apply_credit'    => $use_credit,
            'expected_credit' => (float) $settlement['applied'],
            'expected_open'   => round(array_sum(wp_list_pluck($open_items, 'open_after')), 2),
        ]);
        wp_safe_redirect(AVBK_Mail_Compose::url($key));
        exit;
    }

    /**
     * "Verstuur" on Mail controleren: does what the draft is for, with the
     * subject and body as edited there. Until the mail is sent, a refusal
     * goes back to the page with nothing changed.
     */
    public function handle_send_composed_mail(): void {
        check_admin_referer('avbk_send_composed_mail');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $key = sanitize_key(wp_unslash($_POST['draft'] ?? ''));
        $draft = AVBK_Mail_Compose::load_draft($key);
        if (!$draft) {
            avbk_log_failure('send composed mail', 'draft_missing', []);
            wp_safe_redirect(AVBK_Mail_Compose::url($key));
            exit;
        }
        $back = static function (string $reason) use ($key, $draft): void {
            avbk_log_failure('send composed mail', $reason, [
                'kind'   => $draft['kind'],
                'member' => $draft['member_id'] ?? '',
                'order'  => $draft['order_id'] ?? '',
            ]);
            wp_safe_redirect(add_query_arg('send_failed', $reason, AVBK_Mail_Compose::url($key)));
            exit;
        };
        $mail = AVBK_Mail_Compose::posted_mail($draft, $_POST);
        if (!$mail) {
            $back('empty_body');
        }
        if ($draft['kind'] === 'order_cancel') {
            $this->send_order_cancellation($key, $draft, $mail, $back);
        }
        if ($draft['kind'] === 'order_confirm') {
            $this->send_order_confirmation($key, $draft, $mail, $back);
        }
        $this->send_composed_balance_request($key, $draft, $mail, $back);
    }

    /** Cancels the draft's order and sends the edited cancellation mail. */
    private function send_order_cancellation(string $key, array $draft, array $mail, callable $back): void {
        $order_id = (int) $draft['order_id'];
        $result = AVBK_DB::delete_order($order_id, true, $mail);
        if (empty($result['success'])) {
            $back('no_order');
        }
        AVBK_Mail_Compose::delete_draft($key);
        if ($result['mail_sent'] !== true) {
            avbk_log_failure('order cancellation mail', 'mail_failed', ['order' => $order_id]);
        }
        wp_safe_redirect(add_query_arg([
            'order_deleted' => $order_id,
            'email_sent'    => $result['mail_sent'] === true ? '1' : 'failed',
        ], $draft['return_url']));
        exit;
    }

    /**
     * Sends the checked order mail to the address it was checked for. When
     * the order's address changed since, nothing is sent.
     */
    private function send_order_confirmation(string $key, array $draft, array $mail, callable $back): void {
        $order_id = (int) $draft['order_id'];
        $order = AVBK_DB::get_order($order_id);
        if (!$order) {
            $back('no_order');
        }
        if (strcasecmp((string) $order->email, (string) $draft['to']) !== 0) {
            $back('order_changed');
        }
        $result = AVBK_DB::resend_order_email($order_id, $mail);
        AVBK_Mail_Compose::delete_draft($key);
        $args = ['order_email_processed' => $order_id, 'mail_sent' => !empty($result['success']) ? '1' : '0'];
        if (empty($result['success'])) {
            avbk_log_failure('order mail', 'mail_failed', ['order' => $order_id]);
            $args['process_error'] = urlencode('E-mailadres bijgewerkt, maar verzenden mislukte: ' . ($result['error'] ?: 'onbekende fout'));
        }
        wp_safe_redirect(add_query_arg($args, $draft['return_url']));
        exit;
    }

    /**
     * Settles the credit for real, when the preview did, and sends the
     * edited payment request. When the open items or the credit changed
     * since the preview, nothing happens: the mail would be wrong.
     */
    private function send_composed_balance_request(string $key, array $draft, array $mail, callable $back): void {
        global $wpdb;
        $member_id = (int) $draft['member_id'];
        $member = AVBK_Mail_Recipient::addressed_member(AVPVH_DB::get_member($member_id));
        if (!$member || !is_email($member->email)) {
            $back('invalid_email');
        }
        if (strcasecmp((string) $member->email, (string) $draft['to']) !== 0) {
            // The address changed since the preview: the checked mail would go elsewhere.
            $back('address_changed');
        }
        $items = self::balance_selection_items(array_map('intval', $draft['fee_item_ids']), self::balance_allowed_member_ids($member_id));
        $wpdb->query('START TRANSACTION');
        $settlement = $draft['apply_credit'] ? self::settle_credit($member_id, $items, true) : self::NO_SETTLEMENT;
        $open = round(array_sum(wp_list_pluck(self::balance_open_items($items), 'open_after')), 2);
        if (!$items || abs($settlement['applied'] - (float) $draft['expected_credit']) > 0.005 || abs($open - (float) $draft['expected_open']) > 0.005) {
            $wpdb->query('ROLLBACK');
            $back('changed');
        }
        $wpdb->query('COMMIT');
        AVBK_Mail_Compose::delete_draft($key);
        $mail_error = self::send_penningmeester_mail($member, $mail[0], $mail[1]);
        if ($mail_error !== null) {
            // The mailer's own error is only shown to the penningmeester who
            // pressed the button, for a few minutes.
            set_transient('avbk_payment_mail_error_' . get_current_user_id(), $mail_error, 5 * MINUTE_IN_SECONDS);
            avbk_log_failure('payment request (Ledenoverzicht)', 'mailer_error', ['member' => $member_id, 'error' => $mail_error]);
            wp_safe_redirect(add_query_arg('payment_request_failed', 'mail_failed', $draft['return_url']));
            exit;
        }
        wp_safe_redirect(add_query_arg('payment_requested', '1', $draft['return_url']));
        exit;
    }

    /** Sends a mail from the penningmeester to a member, logged as $kind. @return string|null The mailer's error, null when sent. */
    private static function send_penningmeester_mail(object $member, string $subject, string $body, string $kind = 'payment_request'): ?string {
        $from_email = avbk_role_email('penningmeester');
        $force_sender = static function ($phpmailer) use ($from_email): void {
            if (is_object($phpmailer) && method_exists($phpmailer, 'setFrom')) {
                try {
                    $phpmailer->setFrom($from_email, 'AV-PvH Penningmeester', false);
                } catch (\Throwable $e) {
                    // Keep the mail send alive if a relay rejects the address.
                }
            }
        };
        $force_from = static fn($current) => $from_email;
        $force_from_name = static fn($current) => 'AV-PvH Penningmeester';
        add_filter('wp_mail_from', $force_from, PHP_INT_MAX);
        add_filter('wp_mail_from_name', $force_from_name, PHP_INT_MAX);
        add_action('phpmailer_init', $force_sender, PHP_INT_MAX);
        $mail_error = '';
        $capture_error = static function ($wp_error) use (&$mail_error): void {
            $mail_error = $wp_error->get_error_message();
        };
        add_action('wp_mail_failed', $capture_error);
        try {
            $sent = avbk_mail($kind, (int) $member->id, $member->email, $subject, $body, [
                'From: AV-PvH Penningmeester <' . $from_email . '>',
                'Reply-To: ' . $from_email,
                'Content-Type: text/html; charset=UTF-8',
            ]);
        } finally {
            remove_action('wp_mail_failed', $capture_error);
            remove_action('phpmailer_init', $force_sender, PHP_INT_MAX);
            remove_filter('wp_mail_from', $force_from, PHP_INT_MAX);
            remove_filter('wp_mail_from_name', $force_from_name, PHP_INT_MAX);
        }
        return $sent ? null : $mail_error;
    }

    /**
     * "Verrekenen met tegoed" on the member-detail rekening table: settle
     * every checked open item, the member's own or a housemate's, against
     * the member's credit in one go (oldest credit-transaction first, see
     * apply_credit_fifo()), instead of picking one item and an amount by hand.
     */
    private function settle_credit_selection(int $member_id, array $fee_item_ids, bool $use_credit, string $return_url): void {
        $member = $member_id ? AVPVH_DB::get_member($member_id) : null;
        $items = $member && $use_credit ? self::balance_selection_items($fee_item_ids, self::balance_allowed_member_ids($member_id)) : [];
        $settlement = $items ? self::settle_credit($member_id, $items) : self::NO_SETTLEMENT;
        if ($settlement['applied'] <= 0.005) {
            wp_safe_redirect(add_query_arg('credit_apply_failed', '1', $return_url));
            exit;
        }
        self::mail_credit_applied($member, $items, $settlement);
        wp_safe_redirect(add_query_arg('credit_applied', '1', $return_url));
        exit;
    }

    /**
     * Mails the payment request of the member page (or a reminder, with
     * $kind 'reminder' and the round's own $intro) from the penningmeester's
     * address.
     *
     * @return array{sent: bool, error: string}
     */
    public static function send_balance_request(object $member, array $items, array $settlement, string $balance_url, string $subject, string $kind = 'payment_request', string $intro = ''): array {
        $error = self::send_penningmeester_mail($member, $subject, self::balance_request_mail_html($member, $items, $settlement, $balance_url, $intro), $kind);
        return ['sent' => $error === null, 'error' => (string) $error];
    }

    /** The payment request mail as HTML, for a preview. */
    public static function balance_request_preview(object $member, array $items, string $balance_url, string $intro = ''): string {
        return self::balance_request_mail_html($member, $items, self::NO_SETTLEMENT, $balance_url, $intro);
    }

    /**
     * The open items of a reminder (no credit): the member's own, and those
     * of $also_member_ids, the members whose mail goes to the same address.
     */
    public static function open_items_for_reminder(int $member_id, array $fee_item_ids, array $also_member_ids = []): array {
        return self::balance_selection_items($fee_item_ids, array_values(array_unique(array_map('intval', array_merge([$member_id], $also_member_ids)))));
    }

    /**
     * The member and their extended household: the items a selection may
     * hold. Re-derived server-side (same AVPVH_DB::get_extended_household()
     * the shortcode's own "Betaal ook voor" uses) rather than trusting
     * which ids the client sent.
     */
    private static function balance_allowed_member_ids(int $member_id): array {
        return array_map('intval', array_merge([$member_id], wp_list_pluck(AVPVH_DB::get_extended_household($member_id), 'id')));
    }

    /** The selected fee items that are still open, each with ->remaining and ->open_after (the same, until credit is applied). */
    private static function balance_selection_items(array $fee_item_ids, array $allowed_member_ids): array {
        $items = [];
        foreach ($fee_item_ids as $fee_item_id) {
            $item = AVBK_DB::get_fee_item((int) $fee_item_id);
            if (!$item || !in_array((int) $item->member_id, $allowed_member_ids, true) || $item->status === 'waived') {
                continue;
            }
            $remaining = AVBK_DB::get_fee_item_remaining($item);
            if ($remaining > 0.005) {
                $item->remaining = $remaining;
                $item->open_after = $remaining;
                $item->credit_applied = 0.0;
                $items[] = $item;
            }
        }
        return $items;
    }

    /** Settles the member's credit against the items in order; sets ->credit_applied and ->open_after on each. @return float the total applied. */
    private static function apply_credit_to_items(int $member_id, array $items, bool $in_transaction = false): float {
        $total = 0.0;
        foreach ($items as $item) {
            $applied = AVBK_DB::apply_credit_fifo($member_id, (int) $item->id, (float) $item->open_after, $in_transaction);
            $item->credit_applied = $applied;
            $item->open_after = round($item->open_after - $applied, 2);
            $total = round($total + $applied, 2);
        }
        return $total;
    }

    /**
     * Applies the member's credit to the items and records, from the books,
     * which transfers it came from: each credit transaction's unused rest
     * before and after, and what that transfer had already paid.
     *
     * @return array{applied: float, sources: object[], left: float}
     */
    private static function settle_credit(int $member_id, array $items, bool $in_transaction = false): array {
        $before = AVBK_DB::get_credit_transactions_for_member($member_id);
        foreach ($before as $source) {
            $source->paid_before = AVBK_DB::get_allocations_for_transaction((int) $source->id);
        }
        $applied = self::apply_credit_to_items($member_id, $items, $in_transaction);
        $after = [];
        foreach (AVBK_DB::get_credit_transactions_for_member($member_id) as $row) {
            $after[(int) $row->id] = (float) $row->credit;
        }
        $sources = array_values(array_filter($before, static fn($source) => (float) $source->credit - ($after[(int) $source->id] ?? 0.0) > 0.005));
        return ['applied' => $applied, 'sources' => $sources, 'left' => round(array_sum($after), 2)];
    }

    /** "Tegoed verrekend": what the credit paid, where it came from, and what is left. */
    private static function mail_credit_applied(object $member, array $items, array $settlement): void {
        $member = $settlement['applied'] > 0.005 ? AVBK_Mail_Recipient::addressed_member($member) : null;
        if (!$member || !is_email($member->email)) {
            return;
        }
        $member_id = (int) $member->id;
        $body = '<!doctype html><html><body style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">'
            . '<p>Dag ' . esc_html((string) $member->first_name) . ',</p>'
            . self::mail_via_note_html($member)
            . '<p>We hebben je tegoed verrekend:</p>'
            . self::balance_items_table_html($items, $settlement['applied'], $member_id)
            . self::credit_explanation_html($settlement, $member_id)
            . '<p>Je overzicht staat op je ledenpagina: <a href="' . esc_url(home_url('/leden/beheer/#bijdrage')) . '">Bekijk je overzicht</a></p>'
            . '<p>Groet,<br>' . esc_html((string) get_option('avbk_penningmeester_name', 'de penningmeester')) . '</p>'
            . '</body></html>';
        avbk_mail('credit', (int) $member->id, $member->email, '[AV-PvH] Tegoed verrekend', $body, ['Content-Type: text/html; charset=UTF-8']);
    }

    /**
     * "Schenking" on the tegoed-regel: the member gives up (all of) their
     * own credit instead of verrekening it — booked via
     * AVBK_DB::donate_credit() as an ordinary paid "Schenking" bijdrage so
     * it stays visible instead of silently disappearing.
     */
    public function handle_donate_credit(): void {
        check_admin_referer('avbk_donate_credit');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $amount = (float) str_replace(',', '.', (string) ($_POST['amount'] ?? '0'));
        $return_url = add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id], admin_url('admin.php'));
        $donated = $member_id && $amount > 0 ? AVBK_DB::donate_credit($member_id, $amount) : 0.0;
        if ($donated <= 0.005) {
            wp_safe_redirect($return_url);
            exit;
        }
        $member = AVBK_Mail_Recipient::addressed_member(AVPVH_DB::get_member($member_id));
        if ($member && is_email($member->email)) {
            $subject = '[AV-PvH] Tegoed geschonken';
            $body = sprintf(
                "De penningmeester heeft € %s van je tegoed geboekt als schenking aan AV Philips van Horne.\n\nJe overzicht: %s",
                number_format($donated, 2, ',', '.'),
                home_url('/leden/beheer/#bijdrage')
            );
            avbk_mail('credit', (int) $member->id, $member->email, $subject, AVBK_Mail_Recipient::with_forward_note($member, $body));
        }
        wp_safe_redirect(add_query_arg('credit_donated', '1', $return_url));
        exit;
    }

    /**
     * Backs the review queue's live refresh: when the treasurer changes the
     * selected member or activity on an already-rendered row (correcting a
     * wrong suggestion, or filling a blank slot), the amount/age/nights
     * detail needs to reflect the newly picked person/activity instead of
     * staying frozen on whoever/whatever was originally suggested.
     */
    public function ajax_member_fee_detail(): void {
        check_ajax_referer('avbk_review_queue', 'nonce');
        if (!$this->can_manage()) {
            avbk_send_json_error('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        $fee_item_id = (int) ($_POST['fee_item_id'] ?? 0);
        if (!$member_id) {
            avbk_send_json_error('Ontbrekende gegevens.', 400);
        }

        $open_items_data = array_map(function($it) {
            $rem = max(0.0, AVBK_DB::get_fee_item_remaining($it));
            $is_order = in_array($it->category ?? '', ['tshirt', 'book'], true);
            $prefix = $is_order ? 'Bestelling #' : 'Post #';
            return [
                'id'        => (int) $it->id,
                'val'       => 'f' . $it->id,
                'label'     => $prefix . $it->id . ' — ' . $it->description . ' (open: € ' . number_format($rem, 2, ',', '.') . ')',
                'remaining' => $rem,
                'is_order'  => $is_order,
            ];
        }, AVBK_DB::get_payable_fee_items_for_member($member_id));

        if ($fee_item_id) {
            $item = AVBK_DB::get_fee_item($fee_item_id);
            $closed_year = (int) get_option('avbk_closed_through_year', 0);
            $payable = $item && (int) $item->member_id === $member_id && $item->status === 'open'
                && (!$closed_year || AVBK_DB::fee_item_book_year($item) > $closed_year);
            $share = $payable ? max(0.0, AVBK_DB::get_fee_item_remaining($item)) : 0.0;
            $is_order = $item && in_array($item->category ?? '', ['tshirt', 'book'], true);
            $prefix = $is_order ? 'bestelling #' : 'bestaande post #';
            $not_found = $is_order ? 'Bestelling bestaat niet meer.' : 'Post bestaat niet meer.';
            wp_send_json_success([
                'share'             => $share,
                'is_estimated'      => false,
                'estimate_reason'   => '',
                'found'             => $payable,
                'fragments_html'    => esc_html($item ? 'Boekjaar ' . AVBK_DB::fee_item_book_year($item) . ' — ' . $prefix . $item->id : $not_found),
                'estimated_text'    => '',
                'estimated_warning' => false,
                'open_fee_items'    => $open_items_data,
            ]);
        }

        // activity_id 0 means the treasurer picked a one-off category
        // (Weekend, Drank, Overig, ...) with no tarief to look up — still
        // worth telling them the member is a scholier/student, see
        // AVBK_DB::get_member_status_detail().
        $data = $activity_id
            ? AVBK_DB::get_member_fee_detail_for_activity($member_id, $activity_id)
            : AVBK_DB::get_member_status_detail($member_id);
        $data['open_fee_items'] = $open_items_data;
        wp_send_json_success($data);
    }

    /**
     * Backs the review queue's "fill the other blank rows" convenience: once
     * the treasurer picks the first payer on a row, their household/family
     * members are the overwhelmingly likely candidates for the rest of that
     * payment (parents paying for kids, partners paying for each other —
     * see the class docblock on AVBK_Matcher for the real examples this is
     * modeled on) — far more useful to suggest than scrolling the full
     * ~200-member list. Reuses AVPVH_DB::get_manageable_members(), the same
     * self-or-household rule the profile form and balance shortcode already
     * use elsewhere in this codebase. The payer themselves is included too —
     * a single person paying for two different activities in one transfer
     * (e.g. weekend-inschrijving + drank) needs their own name available
     * when adding a second row for the same payment, not just relatives.
     */
    public function ajax_household_candidates(): void {
        check_ajax_referer('avbk_review_queue', 'nonce');
        if (!$this->can_manage()) {
            avbk_send_json_error('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        if (!$member_id) {
            avbk_send_json_error('Ontbrekend lid.', 400);
        }
        $candidates = AVBK_DB::get_payment_household_candidates($member_id);
        // Adults/account holders first, then children; keep the existing
        // household/name order within each group.
        usort($candidates, fn($a, $b) =>
            (int) AVBK_Matcher::member_is_minor($a) <=> (int) AVBK_Matcher::member_is_minor($b)
        );
        wp_send_json_success(array_map(fn($m) => [
            'id'    => (int) $m->id,
            'label' => avpvh_format_name($m, 'list'),
        ], $candidates));
    }

    /**
     * Everyone already registered as a participant of one specific
     * activiteit (e.g. "Congres/Reünie 50 jaar AVPvH") — surfaced as a
     * suggestions optgroup in the review-queue's lid-dropdown, same idea as
     * ajax_household_candidates() but scoped to the row's own matched
     * activiteit instead of the payer's household. Much faster to pick the
     * right person from ~100 known attendees than from every payable lid
     * (which, unlike this list, also excludes ex-leden by default — see
     * AVBK_DB::get_payable_members() — exactly who tends to show up for a
     * jubileum/reünie).
     */
    public function ajax_activity_participants(): void {
        check_ajax_referer('avbk_review_queue', 'nonce');
        if (!$this->can_manage()) {
            avbk_send_json_error('Geen toegang.', 403);
        }
        $activity_id = (int) ($_POST['activity_id'] ?? 0);
        if (!$activity_id) {
            avbk_send_json_error('Ontbrekende activiteit.', 400);
        }
        $rows = AVPVH_DB::get_participation_for_activity($activity_id);
        wp_send_json_success(array_map(function ($p) use ($activity_id) {
            $detail = AVBK_DB::get_member_fee_detail_for_activity((int) $p->member_id, $activity_id);
            return [
                'id'    => (int) $p->member_id,
                'label' => avpvh_format_name($p, 'list'),
                'paid'  => $detail['found'] && $detail['share'] <= 0.005,
            ];
        }, $rows));
    }

    public function handle_recompute_suggestions(): void {
        check_admin_referer('avbk_recompute_suggestions');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $count = AVBK_Import::recompute_suggestions();
        wp_safe_redirect(add_query_arg(['page' => 'avbk-review', 'recomputed' => $count], admin_url('admin.php')));
        exit;
    }

    /** Saves the treasurer's preferred review direction; oldest-first is the safe default because earlier payments must consume earlier open charges before later payments are assessed. */
    public function handle_save_review_order(): void {
        check_admin_referer('avbk_save_review_order');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $order = sanitize_key(wp_unslash($_POST['review_order'] ?? 'asc'));
        update_user_meta(get_current_user_id(), 'avbk_review_order', $order === 'desc' ? 'desc' : 'asc');
        wp_safe_redirect(add_query_arg(['page' => 'avbk-review'], admin_url('admin.php')));
        exit;
    }

    public function handle_resolve_dispute(): void {
        check_admin_referer('avbk_resolve_dispute');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $id = (int) ($_POST['id'] ?? 0);
        $saved = $id && AVBK_DB::resolve_dispute($id, get_current_user_id());
        wp_safe_redirect(add_query_arg(['page' => 'avbk-disputes', 'dispute_result' => $saved ? 'resolved' : 'save_failed'], admin_url('admin.php')));
        exit;
    }

    public function handle_update_dispute(): void {
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 'Fout', ['response' => 403]);
        }
        $id = absint(wp_unslash($_POST['id'] ?? 0));
        check_admin_referer('avbk_update_dispute_' . $id);
        $action = sanitize_key(wp_unslash($_POST['dispute_action'] ?? ''));
        $message = sanitize_textarea_field(wp_unslash($_POST['message'] ?? ''));
        $request_key = sanitize_text_field(wp_unslash($_POST['request_key'] ?? ''));
        $result = AVBK_Disputes::act($id, $action, $message, $request_key);
        $draft_key = 'avbk_dispute_draft_' . get_current_user_id() . '_' . $id;
        if (is_wp_error($result)) {
            if ($message !== '' && in_array($action, ['reply', 'note', 'resolve', 'reopen'], true)) {
                set_transient($draft_key, ['action' => $action, 'message' => $message], 30 * MINUTE_IN_SECONDS);
            }
            $notice = $result->get_error_code();
        } else {
            delete_transient($draft_key);
            $notice = $result;
        }
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-disputes', 'dispute_id' => $id, 'dispute_result' => $notice,
        ], admin_url('admin.php')) . '#avbk-dispute-' . $id);
        exit;
    }

    public function handle_waive_fee_item(): void {
        check_admin_referer('avbk_waive_fee_item');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $id = (int) ($_POST['id'] ?? 0);
        $member_id = (int) ($_POST['member_id'] ?? 0);
        if ($id) {
            AVBK_DB::waive_fee_item($id);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id, 'waived' => '1'], admin_url('admin.php')));
        exit;
    }

    /** Links an outgoing transaction as refund of (part of) a paid fee item. */
    public function handle_add_refund(): void {
        check_admin_referer('avbk_add_refund');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $fee_item_id = (int) ($_POST['fee_item_id'] ?? 0);
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $amount = (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['amount'] ?? '')));
        $result = AVBK_Refunds::add($transaction_id, $fee_item_id, $amount);
        $notice = ['refund_added' => '1'];
        if (is_string($result)) {
            avbk_log_failure('refund link', $result, ['transaction' => $transaction_id, 'fee_item' => $fee_item_id, 'member' => $member_id]);
            $notice = ['refund_failed' => $result];
        }
        wp_safe_redirect(add_query_arg(
            ['page' => 'avbk-members', 'member_id' => $member_id] + $notice,
            admin_url('admin.php')
        ) . '#fee-item-' . $fee_item_id);
        exit;
    }

    /** "Terugbetalen" on the Tegoed row: links an outgoing transaction as paying back the member's credit. */
    public function handle_add_credit_refund(): void {
        check_admin_referer('avbk_add_credit_refund');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $transaction_id = (int) ($_POST['transaction_id'] ?? 0);
        $amount = (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['amount'] ?? '')));
        $result = AVBK_Refunds::add_credit($transaction_id, $member_id, $amount);
        $notice = ['refund_added' => '1'];
        if (is_string($result)) {
            avbk_log_failure('credit refund link', $result, ['transaction' => $transaction_id, 'member' => $member_id]);
            $notice = ['refund_failed' => $result];
        }
        wp_safe_redirect(add_query_arg(
            ['page' => 'avbk-members', 'member_id' => $member_id] + $notice,
            admin_url('admin.php')
        ) . '#credit-refunds');
        exit;
    }

    /** Unlinks a refund; the outgoing transaction goes back to ignored when nothing else is linked to it. */
    public function handle_remove_refund(): void {
        check_admin_referer('avbk_remove_refund');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $refund_id = (int) ($_POST['refund_id'] ?? 0);
        $notice = ['refund_removed' => '1'];
        if (!$refund_id || !AVBK_Refunds::remove($refund_id)) {
            avbk_log_failure('refund unlink', 'not_found', ['refund' => $refund_id, 'member' => $member_id]);
            $notice = ['refund_failed' => 'not_found'];
        }
        wp_safe_redirect(add_query_arg(
            ['page' => 'avbk-members', 'member_id' => $member_id] + $notice,
            admin_url('admin.php')
        ));
        exit;
    }

    public function handle_update_fee_item_amount(): void {
        check_admin_referer('avbk_update_fee_item_amount');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $id = (int) ($_POST['id'] ?? 0);
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $amount = (float) str_replace(',', '.', (string) ($_POST['amount_due'] ?? ''));
        if ($id) {
            AVBK_DB::update_fee_item_amount($id, $amount);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id, 'amount_updated' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_save_student_year(): void {
        check_admin_referer('avbk_save_student_year');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $year = (int) ($_POST['year'] ?? 0);
        if ($member_id && $year >= 1900 && $year <= 2200) {
            AVBK_DB::set_member_student_year($member_id, $year, !empty($_POST['is_student']));
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id, 'student_year_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_student_year(): void {
        check_admin_referer('avbk_delete_student_year');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $member_id = (int) ($_POST['member_id'] ?? 0);
        $year = (int) ($_POST['year'] ?? 0);
        if ($member_id && $year) {
            AVBK_DB::delete_member_student_year($member_id, $year);
        }
        wp_safe_redirect(add_query_arg(['page' => 'avbk-members', 'member_id' => $member_id, 'student_year_deleted' => '1'], admin_url('admin.php')));
        exit;
    }

    /** The book texts and price on the settings form; only fields the form sent are saved. */
    private static function save_book_settings(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- only called from handle_save_settings() after check_admin_referer().
        // Field => [sanitizer, AVBK_Book_Order default constant]; the default is only read when the field was sent.
        $texts = [
            'book_title'               => ['sanitize_text_field', 'DEFAULT_TITLE'],
            'book_price_note'          => ['sanitize_text_field', 'DEFAULT_PRICE_NOTE'],
            'book_flaptekst'           => ['wp_kses_post', 'DEFAULT_FLAPTEKST'],
            'book_distribution_notice' => ['sanitize_textarea_field', 'DEFAULT_DISTRIBUTION_NOTICE'],
            'book_presentation_notice' => ['sanitize_textarea_field', 'DEFAULT_PRESENTATION_NOTICE'],
        ];
        foreach ($texts as $field => [$sanitize, $default]) {
            if (isset($_POST[$field])) {
                update_option('avbk_' . $field, $sanitize(wp_unslash($_POST[$field])) ?: constant('AVBK_Book_Order::' . $default)); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the callable from the table above.
            }
        }
        if (isset($_POST['book_price'])) {
            update_option('avbk_book_price', (float) ($_POST['book_price'] ?? AVBK_Book_Order::DEFAULT_PRICE));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    public function handle_save_settings(): void {
        check_admin_referer('avbk_save_settings');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        update_option('avbk_club_iban', strtoupper(str_replace(' ', '', sanitize_text_field(wp_unslash($_POST['club_iban'] ?? '')))));
        update_option('avbk_club_name', sanitize_text_field(wp_unslash($_POST['club_name'] ?? '')));
        update_option('avbk_reference_prefix', sanitize_text_field(wp_unslash($_POST['reference_prefix'] ?? 'PVH')));
        update_option('avbk_penningmeester_email', sanitize_email(wp_unslash($_POST['penningmeester_email'] ?? '')));
        update_option('avbk_penningmeester_name', sanitize_text_field(wp_unslash($_POST['penningmeester_name'] ?? '')) ?: 'de penningmeester');
        update_option('avbk_receipt_inbox_email', sanitize_email(wp_unslash($_POST['receipt_inbox_email'] ?? '')));
        update_option('avbk_payment_email_login_help', !empty($_POST['payment_email_login_help']) ? 1 : 0);
        update_option(AVBK_Fee_Popup::ENABLED_OPTION, !empty($_POST['login_payment_popup_enabled']) ? 1 : 0);
        update_option('avbk_payment_email_login_text', sanitize_textarea_field(wp_unslash($_POST['payment_email_login_text'] ?? '')) ?: self::DEFAULT_PAYMENT_EMAIL_LOGIN_TEXT);
        update_option('avbk_qr_caption_text', sanitize_textarea_field(wp_unslash($_POST['qr_caption_text'] ?? '')) ?: self::DEFAULT_QR_CAPTION_TEXT);
        update_option('avbk_generic_payment_link_text', sanitize_textarea_field(wp_unslash($_POST['generic_payment_link_text'] ?? '')) ?: self::DEFAULT_GENERIC_PAYMENT_LINK_TEXT);
        self::save_book_settings();
        wp_safe_redirect(add_query_arg(['page' => 'avbk-rates', 'settings_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public function handle_save_iban_country_format(): void {
        check_admin_referer('avbk_save_iban_country_format');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $country_code = strtoupper(sanitize_text_field(wp_unslash($_POST['country_code'] ?? '')));
        $saved = AVBK_DB::save_iban_country_format(
            $country_code,
            sanitize_text_field(wp_unslash($_POST['country_name'] ?? '')),
            (int) ($_POST['bank_code_position'] ?? 0),
            (int) ($_POST['bank_code_length'] ?? 0)
        );
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-iban-bank-codes',
            $saved ? 'country_saved' : 'iban_error' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_iban_country_format(): void {
        check_admin_referer('avbk_delete_iban_country_format');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        AVBK_DB::delete_iban_country_format(sanitize_text_field(wp_unslash($_POST['country_code'] ?? '')));
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-iban-bank-codes',
            'country_deleted' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_save_iban_bank_code(): void {
        check_admin_referer('avbk_save_iban_bank_code');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $country_code = strtoupper(sanitize_text_field(wp_unslash($_POST['country_code'] ?? '')));
        $saved = AVBK_DB::save_iban_bank_code(
            (int) ($_POST['id'] ?? 0),
            $country_code,
            sanitize_text_field(wp_unslash($_POST['code_start'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['code_end'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['bank_name'] ?? ''))
        );
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-iban-bank-codes',
            'country' => $country_code,
            $saved ? 'bank_saved' : 'iban_error' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_delete_iban_bank_code(): void {
        check_admin_referer('avbk_delete_iban_bank_code');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $country_code = strtoupper(sanitize_text_field(wp_unslash($_POST['country_code'] ?? '')));
        AVBK_DB::delete_iban_bank_code((int) ($_POST['id'] ?? 0));
        wp_safe_redirect(add_query_arg([
            'page' => 'avbk-iban-bank-codes',
            'country' => $country_code,
            'bank_deleted' => '1',
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_update_order_distribution(): void {
        if (!empty($_POST['action']) && $_POST['action'] === 'avbk_update_book_distribution') {
            check_admin_referer('avbk_update_book_distribution');
        } else {
            check_admin_referer('avbk_update_order_distribution');
        }
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $order_id = (int) ($_POST['order_id'] ?? 0);
        $status = sanitize_key(wp_unslash($_POST['distribution_status'] ?? 'pending'));
        $redirect = esc_url_raw(wp_unslash($_POST['redirect_url'] ?? '')) ?: admin_url('admin.php?page=avbk-orders');

        if ($order_id) {
            AVBK_DB::update_order_distribution($order_id, $status);
        }
        wp_safe_redirect(add_query_arg('distribution_updated', '1', $redirect));
        exit;
    }

    public function handle_update_book_distribution(): void {
        $this->handle_update_order_distribution();
    }

    /**
     * "Verwijderen" with the cancellation mail: the order stays until the
     * mail is checked on Mail controleren and sent from there.
     */
    private function compose_order_cancellation(int $order_id, string $redirect): void {
        $order = AVBK_DB::get_order($order_id);
        if (!$order || !is_email((string) $order->email)) {
            $reason = $order ? 'invalid_email' : 'no_order';
            avbk_log_failure('order cancellation mail', $reason, ['order' => $order_id]);
            wp_safe_redirect(add_query_arg('delete_error', urlencode($order ? 'Deze besteller heeft geen geldig e-mailadres; verwijder de bestelling zonder mail.' : 'Bestelling niet gevonden.'), $redirect));
            exit;
        }
        [$subject, $html] = AVBK_DB::order_cancellation_mail($order);
        $key = AVBK_Mail_Compose::save_draft([
            'kind'       => 'order_cancel',
            'to'         => (string) $order->email,
            'subject'    => $subject,
            'html'       => $html,
            'return_url' => $redirect,
            'send_label' => 'Annuleer bestelling en verstuur mail',
            'intro'      => 'Bestelling #' . $order_id . ' wordt pas geannuleerd als je de mail verstuurt.',
            'note'       => trim((string) ($order->notes ?? '')),
            'order_id'   => $order_id,
        ]);
        wp_safe_redirect(AVBK_Mail_Compose::url($key));
        exit;
    }

    public function handle_delete_order(): void {
        check_admin_referer('avbk_delete_order');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $order_id   = (int) ($_POST['order_id'] ?? 0);
        $send_email = !empty($_POST['send_email']);
        $redirect   = esc_url_raw(wp_unslash($_POST['redirect_url'] ?? '')) ?: admin_url('admin.php?page=avbk-orders');

        if ($send_email) {
            $this->compose_order_cancellation($order_id, $redirect);
        }
        $result = AVBK_DB::delete_order($order_id);
        if (!empty($result['success'])) {
            $redirect = add_query_arg([
                'order_deleted' => $order_id,
                'email_sent'    => $send_email ? '1' : '0',
            ], $redirect);
        } else {
            $redirect = add_query_arg([
                'delete_error' => urlencode($result['error'] ?? 'Fout bij verwijderen.'),
            ], $redirect);
        }
        wp_safe_redirect($redirect);
        exit;
    }

    public function handle_process_order_email(): void {
        check_admin_referer('avbk_process_order_email');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $order_id      = (int) ($_POST['order_id'] ?? 0);
        $new_email     = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $member_id     = !empty($_POST['member_id']) ? (int) $_POST['member_id'] : null;
        $confirm_order = !empty($_POST['confirm_order']);
        $resend_email  = !empty($_POST['resend_email']);
        $redirect      = esc_url_raw(wp_unslash($_POST['redirect_url'] ?? '')) ?: admin_url('admin.php?page=avbk-orders');

        if (!is_email($new_email)) {
            wp_safe_redirect(add_query_arg(['process_error' => urlencode('Ongeldig e-mailadres opgegeven.')], $redirect));
            exit;
        }

        $update_res = AVBK_DB::update_order_email($order_id, $new_email, $member_id, $confirm_order);
        if (empty($update_res['success'])) {
            wp_safe_redirect(add_query_arg(['process_error' => urlencode($update_res['error'] ?? 'Fout bij bijwerken e-mailadres.')], $redirect));
            exit;
        }

        $redirect = $resend_email
            ? $this->compose_order_confirmation($order_id, $redirect)
            : add_query_arg(['order_email_processed' => $order_id, 'mail_sent' => '0'], $redirect);

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * "Bevestigingsmail (opnieuw) versturen": the address and member link are
     * saved, the mail itself is checked on Mail controleren and only sent
     * from there. Returns where to go: that page, or back with an error.
     */
    private function compose_order_confirmation(int $order_id, string $redirect): string {
        $order = AVBK_DB::get_order($order_id);
        $mail = $order ? AVBK_DB::order_mail($order) : null;
        if (!$mail) {
            avbk_log_failure('order mail', $order ? 'no_mail' : 'no_order', ['order' => $order_id]);
            return add_query_arg(['process_error' => urlencode('E-mailadres bijgewerkt, maar voor deze bestelling is geen mail beschikbaar.')], $redirect);
        }
        $key = AVBK_Mail_Compose::save_draft([
            'kind'       => 'order_confirm',
            'to'         => (string) $order->email,
            'subject'    => $mail[0],
            'html'       => $mail[1],
            'return_url' => $redirect,
            'send_label' => 'Verstuur mail',
            'intro'      => 'Het e-mailadres en de koppeling van bestelling #' . $order_id . ' zijn opgeslagen. De mail gaat pas weg als je hem verstuurt.',
            'order_id'   => $order_id,
        ]);
        return AVBK_Mail_Compose::url($key);
    }

    /**
     * Sanitizes a cell value to prevent CSV formula injection (CWE-1236).
     * Any string cell starting with =, +, -, @, \t, or \r is prefixed with a single quote.
     */
    public static function sanitize_csv_cell(mixed $cell): mixed {
        if (!is_string($cell)) {
            return $cell;
        }
        if ($cell !== '' && preg_match('/^[\=\+\-\@\t\r]/', $cell)) {
            return "'" . $cell;
        }
        return $cell;
    }

    /**
     * Sanitizes an entire row array for CSV output.
     *
     * @param array<int|string, mixed> $row
     * @return array<int|string, mixed>
     */
    public static function sanitize_csv_row(array $row): array {
        return array_map([self::class, 'sanitize_csv_cell'], $row);
    }

    public function handle_export_book_orders(): void {
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        check_admin_referer('avbk_export_book_orders');
        $filters = self::order_export_filters('book');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export filter; the export checks can_manage().
        $presentation = sanitize_key(wp_unslash($_GET['presentation'] ?? 'all'));
        if ($presentation !== '' && $presentation !== 'all') {
            $filters['presentation'] = $presentation;
        }
        self::send_csv('boekbestellingen', self::book_orders_csv(AVBK_DB::get_orders($filters)));
    }

    public function handle_export_tshirt_orders(): void {
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        check_admin_referer('avbk_export_tshirt_orders');
        self::send_csv('tshirt-bestellingen', self::tshirt_orders_csv(AVBK_DB::get_orders(self::order_export_filters('tshirt'))));
    }

    public function handle_export_tshirt_matrix(): void {
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        check_admin_referer('avbk_export_tshirt_matrix');
        $unit_price = (float) (get_option('avbk_tshirt_price', AVBK_Tshirt_Order::DEFAULT_PRICE) ?: AVBK_Tshirt_Order::DEFAULT_PRICE);
        self::send_csv('tshirt-inkoopmatrix', self::tshirt_matrix_csv(AVBK_DB::get_order_matrix('tshirt'), $unit_price));
    }

    /** The columns both order exports start with. */
    private const ORDER_CSV_CONTACT_HEADERS = [
        'Bestelnummer', 'Datum', 'Status bestelling', 'Lidnummer', 'Voornaam', 'Tussenvoegsel', 'Achternaam',
        'E-mailadres', 'Telefoonnummer', 'Straat', 'Huisnummer', 'Postcode', 'Woonplaats', 'Land',
    ];

    /**
     * The book order export: a header row, then one row per order.
     *
     * @param object[] $orders
     * @return list<array<int, mixed>>
     */
    public static function book_orders_csv(array $orders): array {
        $rows = [array_merge(self::ORDER_CSV_CONTACT_HEADERS, [
            'Aantal exemplaren', 'Stukprijs', 'Totaalbedrag', 'Betaald bedrag', 'Betaalstatus', 'Uitreiking',
            'Aanwezig bij presentatie', 'Op de hoogte houden', 'Opmerkingen',
        ])];
        foreach ($orders as $order) {
            $rows[] = self::sanitize_csv_row(array_merge(self::order_csv_contact_cells($order), [
                $order->quantity,
                self::csv_amount($order->unit_price),
                self::csv_amount($order->total_amount),
                self::csv_amount($order->fee_paid),
                self::order_payment_label($order),
                self::order_distribution_label($order),
                !empty($order->attend_presentation) ? 'Ja' : 'Nee',
                !empty($order->keep_updated) ? 'Ja' : 'Nee',
                $order->notes ?: '',
            ]));
        }
        return $rows;
    }

    /**
     * The T-shirt order export: a header row, then one row per order.
     *
     * @param object[] $orders
     * @return list<array<int, mixed>>
     */
    public static function tshirt_orders_csv(array $orders): array {
        $rows = [array_merge(self::ORDER_CSV_CONTACT_HEADERS, [
            'Bestelde shirts (overzicht)', 'Totaal aantal shirts', 'Totaalbedrag', 'Betaald bedrag', 'Betaalstatus',
            'Uitreiking', 'Opmerkingen',
        ])];
        foreach ($orders as $order) {
            $items_summary = array_map(static fn($it) => "{$it->quantity}x {$it->title} ({$it->variant})", (array) ($order->items ?? []));
            $rows[] = self::sanitize_csv_row(array_merge(self::order_csv_contact_cells($order), [
                implode(', ', $items_summary),
                $order->quantity,
                self::csv_amount($order->total_amount),
                self::csv_amount($order->fee_paid),
                self::order_payment_label($order),
                self::order_distribution_label($order),
                $order->notes ?: '',
            ]));
        }
        return $rows;
    }

    /**
     * The T-shirt purchase matrix: designs by size, with row and column totals.
     *
     * @param array<string, mixed> $matrix AVBK_DB::get_order_matrix()
     * @return list<array<int, mixed>>
     */
    public static function tshirt_matrix_csv(array $matrix, float $unit_price): array {
        $rows = [self::sanitize_csv_row(array_merge(['Design / Model'], $matrix['variants'], ['Totaal aantal shirts', 'Omzet (EUR)']))];
        foreach ($matrix['designs'] as $design) {
            $row_qty = $matrix['totals_by_design'][$design] ?? 0;
            $row = [$design];
            foreach ($matrix['variants'] as $var) {
                $row[] = $matrix['cells'][$design][$var] ?? 0;
            }
            $row[] = $row_qty;
            $row[] = self::csv_amount(round($row_qty * $unit_price, 2));
            $rows[] = self::sanitize_csv_row($row);
        }
        $summary = ['TOTAAL PER MAAT'];
        foreach ($matrix['variants'] as $var) {
            $summary[] = $matrix['totals_by_variant'][$var] ?? 0;
        }
        $summary[] = $matrix['grand_total'];
        $summary[] = self::csv_amount($matrix['total_revenue']);
        $rows[] = self::sanitize_csv_row($summary);
        return $rows;
    }

    /** @return array<int, mixed> the ORDER_CSV_CONTACT_HEADERS cells of one order */
    private static function order_csv_contact_cells(object $order): array {
        return [
            $order->id,
            $order->created_at,
            $order->status === 'confirmed' ? 'Bevestigd' : 'In afwachting van bevestiging',
            $order->member_id ?: '',
            $order->first_name,
            $order->suffix,
            $order->last_name,
            $order->email,
            $order->phone,
            $order->street,
            $order->house_number,
            $order->postal_code,
            $order->city,
            $order->country,
        ];
    }

    private static function order_distribution_label(object $order): string {
        return match ($order->distribution_status) {
            'collected'   => 'Opgehaald',
            'distributed' => 'Uitgereikt',
            default       => 'In afwachting',
        };
    }

    /** 12,50: a comma decimal and no thousands separator, as Dutch Excel reads it. */
    private static function csv_amount(mixed $amount): string {
        return number_format((float) $amount, 2, ',', '');
    }

    /**
     * Sends the rows as a CSV download named <name>-<timestamp>.csv. Nothing
     * follows it: admin-post.php ends the request after the handler.
     */
    private static function send_csv(string $name, array $rows): void {
        self::download_headers('text/csv', $name . '-' . gmdate('Ymd-His') . '.csv');
        $out = fopen('php://output', 'w');
        self::write_csv($out, $rows);
        fclose($out);
    }

    private static function download_headers(string $content_type, string $filename): void {
        header("Content-Type: {$content_type}; charset=utf-8");
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');
    }

    /**
     * Semicolon-separated with a UTF-8 BOM, so Dutch Excel opens it as is.
     * The escape character is passed explicitly: its default is deprecated
     * since PHP 8.4 and changes later.
     *
     * @param resource $handle
     * @param list<array<int, mixed>> $rows
     */
    public static function write_csv($handle, array $rows): void {
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '\\');
        }
    }

    /** The order list filters from the export link; empty and "all" mean no filter. */
    private static function order_export_filters(string $order_type): array {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only export filters; the export checks can_manage().
        $filters = [
            'status'              => sanitize_key(wp_unslash($_GET['status'] ?? '')),
            'distribution_status' => sanitize_key(wp_unslash($_GET['distribution_status'] ?? 'all')),
            'payment_status'      => sanitize_key(wp_unslash($_GET['payment_status'] ?? 'all')),
            'search'              => sanitize_text_field(wp_unslash($_GET['s'] ?? '')),
        ];
        if (isset($_GET['fee_item_ids'])) {
            $filters['fee_item_ids'] = wp_parse_id_list(wp_unslash($_GET['fee_item_ids']));
            $filters['payment_status'] = 'open';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return ['order_type' => $order_type] + array_filter($filters, static fn($value) => $value !== '' && $value !== 'all');
    }

    /** Kwijtgescholden, Betaald or Open, for the order exports. */
    private static function order_payment_label(object $order): string {
        if ($order->fee_status === 'waived') {
            return 'Kwijtgescholden';
        }
        return (float) $order->fee_paid >= (float) $order->total_amount - 0.005 ? 'Betaald' : 'Open';
    }

    public function handle_save_order_settings(): void {
        check_admin_referer('avbk_save_order_settings');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }
        $redirect = esc_url_raw(wp_unslash($_POST['redirect_url'] ?? '')) ?: admin_url('admin.php?page=avbk-orders&tab=settings');

        // T-shirt options
        if (isset($_POST['tshirt_title'])) {
            update_option('avbk_tshirt_title', sanitize_text_field(wp_unslash($_POST['tshirt_title'] ?? '')) ?: AVBK_Tshirt_Order::DEFAULT_TITLE);
        }
        if (isset($_POST['tshirt_price'])) {
            update_option('avbk_tshirt_price', (float) ($_POST['tshirt_price'] ?? AVBK_Tshirt_Order::DEFAULT_PRICE));
        }
        if (isset($_POST['tshirt_price_note'])) {
            update_option('avbk_tshirt_price_note', sanitize_text_field(wp_unslash($_POST['tshirt_price_note'] ?? '')) ?: AVBK_Tshirt_Order::DEFAULT_PRICE_NOTE);
        }
        if (isset($_POST['tshirt_intro'])) {
            update_option('avbk_tshirt_intro', sanitize_textarea_field(wp_unslash($_POST['tshirt_intro'] ?? '')) ?: AVBK_Tshirt_Order::DEFAULT_INTRO);
        }
        if (isset($_POST['tshirt_distribution_notice'])) {
            update_option('avbk_tshirt_distribution_notice', sanitize_textarea_field(wp_unslash($_POST['tshirt_distribution_notice'] ?? '')) ?: AVBK_Tshirt_Order::DEFAULT_DISTRIBUTION_NOTICE);
        }
        if (isset($_POST['tshirt_sizes'])) {
            update_option('avbk_tshirt_sizes', sanitize_text_field(wp_unslash($_POST['tshirt_sizes'] ?? '')));
        }
        if (isset($_POST['tshirt_colors'])) {
            update_option('avbk_tshirt_colors', sanitize_text_field(wp_unslash($_POST['tshirt_colors'] ?? '')));
        }
        if (isset($_POST['tshirt_types']) && is_array($_POST['tshirt_types'])) {
            $sanitized_types = [];
            foreach ($_POST['tshirt_types'] as $t) {
                $id = sanitize_key($t['id'] ?? '');
                $name = sanitize_text_field(wp_unslash($t['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $p = isset($t['price']) && $t['price'] !== '' ? (float) $t['price'] : AVBK_Tshirt_Order::DEFAULT_PRICE;
                $sanitized_types[] = [
                    'id'    => $id ?: sanitize_key($name),
                    'name'  => $name,
                    'price' => $p,
                ];
            }
            if (!empty($sanitized_types)) {
                update_option('avbk_tshirt_types', $sanitized_types);
            }
        }
        if (isset($_POST['tshirt_designs']) && is_array($_POST['tshirt_designs'])) {
            $sanitized_designs = [];
            foreach ($_POST['tshirt_designs'] as $d) {
                $id = sanitize_key($d['id'] ?? '');
                $name = sanitize_text_field(wp_unslash($d['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $p = isset($d['price']) && $d['price'] !== '' ? (float) $d['price'] : null;
                $img_input = trim(sanitize_text_field(wp_unslash($d['image'] ?? '')));
                $img_clean = preg_match('#^https?://#i', $img_input) ? esc_url_raw($img_input) : ltrim($img_input, '/');
                $sanitized_designs[] = [
                    'id'          => $id ?: sanitize_key($name),
                    'name'        => $name,
                    'description' => sanitize_text_field(wp_unslash($d['description'] ?? '')),
                    'image'       => $img_clean,
                    'price'       => $p,
                    'active'      => !empty($d['active']) ? 1 : 0,
                ];
            }
            if (!empty($sanitized_designs)) {
                update_option('avbk_tshirt_designs', $sanitized_designs);
            }
        }

        // Book options
        self::save_book_settings();

        wp_safe_redirect(add_query_arg('settings_saved', '1', $redirect));
        exit;
    }

    public function handle_generate_flyer(): void {
        check_admin_referer('avbk_generate_flyer');
        if (!$this->can_manage()) {
            wp_die('Geen toegang.', 403);
        }

        $format = strtolower(sanitize_key(wp_unslash($_POST['format'] ?? 'html')));
        if (!in_array($format, ['html', 'svg'], true)) {
            $format = 'html';
        }

        $preset_key = sanitize_key(wp_unslash($_POST['preset'] ?? ''));
        $item = null;

        if ($preset_key !== '') {
            $item = AVBK_Flyer::get_preset($preset_key);
        } else {
            $raw_url = trim((string) wp_unslash($_POST['url'] ?? ''));
            $url = esc_url_raw($raw_url, ['http', 'https']);
            if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
                $item = AVBK_Flyer::build_custom_item(
                    $url,
                    sanitize_text_field(wp_unslash($_POST['title'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['subtitle'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['display_url'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['instructions'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['badge'] ?? ''))
                );
            }
        }

        if ($item === null) {
            wp_safe_redirect(add_query_arg([
                'page'        => 'avbk-flyers',
                'flyer_error' => '1',
            ], admin_url('admin.php')));
            exit;
        }

        if ($format === 'svg') {
            $svg = AVBK_Flyer::generate_qr_svg($item['url']);
            $filename = sanitize_file_name($item['name'] . '-qr.svg');
            self::download_headers('image/svg+xml', $filename);
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- this is the full downloaded SVG file body, not HTML page output; escaping would corrupt the markup.
            echo $svg;
            exit;
        }

        $html = AVBK_Flyer::render_flyer_html($item);
        $filename = sanitize_file_name($item['name'] . '-flyer.html');
        self::download_headers('text/html', $filename);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- this is the full downloaded HTML file body, not output into an existing page; escaping would corrupt the markup.
        echo $html;
        exit;
    }
}
