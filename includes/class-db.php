<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/functions-mail.php';
require_once __DIR__ . '/class-exceptions.php';

class AVBK_DB {

    private static $iban_country_format_cache = null;
    private static $iban_bank_code_cache = null;

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // for_students is independent of the age brackets — "scholier/
        // student" is a status (AVPVH_DB member.is_student), not derivable
        // from age alone (a 22-year-old can be either). A for_students=1
        // row wins over age when the member is flagged, regardless of
        // min_age/max_age on that row.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_contribution_rates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            year SMALLINT UNSIGNED NOT NULL,
            min_age TINYINT UNSIGNED NULL,
            max_age TINYINT UNSIGNED NULL,
            for_students TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            label VARCHAR(50) NOT NULL DEFAULT '',
            amount DECIMAL(8,2) NOT NULL,
            PRIMARY KEY (id),
            KEY year (year)
        ) $charset;");

        // Camp fees are age-bracketed per camp, same shape as
        // avb_contribution_rates (e.g. a real informatiefje: 0-3 free,
        // 4-12 €10/night, 13+ €20/night) — several rows per camp_id, not
        // one flat rate. camp_id is read via AVPVH_DB, not a real FK — see
        // class-db.php's cross-plugin note in the plan.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_camp_rates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            camp_id INT UNSIGNED NOT NULL,
            min_age TINYINT UNSIGNED NULL,
            max_age TINYINT UNSIGNED NULL,
            label VARCHAR(50) NOT NULL DEFAULT '',
            day_rate DECIMAL(8,2) NOT NULL,
            PRIMARY KEY (id),
            KEY camp_id (camp_id)
        ) $charset;");

        // Replaces avb_contribution_rates + avb_camp_rates (both left in
        // place, unused, after the 1.8 migration copies their rows here) —
        // "everything you can be asked to contribute for is an activity",
        // so one shared, age-bracketed rate table for all of them.
        // activity_id is an avm_camps.id (a camp, "Contributie" (year in its own column),
        // "Congres" (year in its own column), ...), read via AVPVH_DB, not a real FK.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_activity_rates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            activity_id INT UNSIGNED NOT NULL,
            min_age TINYINT UNSIGNED NULL,
            max_age TINYINT UNSIGNED NULL,
            for_students TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            label VARCHAR(50) NOT NULL DEFAULT '',
            rate DECIMAL(8,2) NOT NULL,
            PRIMARY KEY (id),
            KEY activity_id (activity_id)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_member_student_years (
            member_id INT UNSIGNED NOT NULL,
            year SMALLINT UNSIGNED NOT NULL,
            is_student TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (member_id, year),
            KEY year (year)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_fee_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NOT NULL,
            type ENUM('contribution','camp','event','other') NOT NULL,
            year SMALLINT UNSIGNED NULL,
            activity_id INT UNSIGNED NULL,
            category VARCHAR(50) NOT NULL DEFAULT '',
            description VARCHAR(255) NOT NULL DEFAULT '',
            amount_due DECIMAL(8,2) NOT NULL,
            status ENUM('open','waived') NOT NULL DEFAULT 'open',
            is_estimated TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            estimate_reason VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY member_id (member_id),
            KEY member_type_year (member_id, type, year),
            KEY member_type_activity (member_id, type, activity_id)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_import_batches (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            filename VARCHAR(255) NOT NULL DEFAULT '',
            uploaded_by BIGINT UNSIGNED NULL,
            uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            row_count INT UNSIGNED NOT NULL DEFAULT 0,
            matched_count INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_transactions (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            import_batch_id INT UNSIGNED NULL,
            transaction_date DATE NOT NULL,
            amount DECIMAL(8,2) NOT NULL,
            direction ENUM('in','out') NOT NULL,
            counterparty_name VARCHAR(255) NOT NULL DEFAULT '',
            counterparty_iban VARCHAR(34) NOT NULL DEFAULT '',
            description TEXT NULL,
            dedupe_hash CHAR(64) NOT NULL,
            duplicate_of INT UNSIGNED NULL,
            activity_id INT UNSIGNED NULL,
            status ENUM('unmatched','suggested','matched','ignored','duplicate') NOT NULL DEFAULT 'unmatched',
            ignore_reason VARCHAR(30) NOT NULL DEFAULT '',
            suggested_member_ids VARCHAR(100) NOT NULL DEFAULT '',
            suggested_type VARCHAR(20) NOT NULL DEFAULT '',
            draft_data TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY dedupe_hash (dedupe_hash),
            KEY duplicate_of (duplicate_of),
            KEY activity_id (activity_id),
            KEY status_direction (status, direction),
            KEY counterparty_iban (counterparty_iban)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_transaction_allocations (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            transaction_id INT UNSIGNED NOT NULL,
            fee_item_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            amount DECIMAL(8,2) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY transaction_id (transaction_id),
            KEY fee_item_id (fee_item_id),
            KEY member_id (member_id)
        ) $charset;");

        // An IBAN is not 1:1 with a member — bank accounts are held in a
        // name, and one member can have several accounts, but a joint
        // account (e.g. "H. Jansen e/o M.C. Bakker") also genuinely
        // belongs to more than one member at once. So this is a
        // plain many-to-many table: unique per (iban, member_id) pair, not
        // per iban.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_known_ibans (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NOT NULL,
            iban VARCHAR(34) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY iban_member (iban, member_id),
            KEY iban (iban),
            KEY member_id (member_id)
        ) $charset;");

        // IBAN bank identifiers are country-specific. Keeping the extraction
        // format and labels in tables lets the treasurer add another country
        // without a plugin release.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_iban_country_formats (
            country_code CHAR(2) NOT NULL,
            country_name VARCHAR(100) NOT NULL DEFAULT '',
            bank_code_position TINYINT UNSIGNED NOT NULL,
            bank_code_length TINYINT UNSIGNED NOT NULL,
            PRIMARY KEY (country_code)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_iban_bank_codes (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            country_code CHAR(2) NOT NULL,
            code_start VARCHAR(16) NOT NULL,
            code_end VARCHAR(16) NOT NULL,
            bank_name VARCHAR(100) NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY country_range (country_code, code_start, code_end),
            KEY country_code (country_code)
        ) $charset;");

        self::seed_iban_bank_tables();

        // Source metadata for a participation imported from an external
        // registration sheet. The participation itself remains owned by
        // avpvh-members; this table only preserves facts from the source
        // form that its generic participation schema does not contain.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_sheet_participation_meta (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            activity_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            registered_at DATETIME NULL,
            source_timestamp VARCHAR(100) NOT NULL DEFAULT '',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY activity_member (activity_id, member_id),
            KEY registered_at (registered_at)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}avb_payment_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            fee_item_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            activity_id INT UNSIGNED NOT NULL,
            sent_to VARCHAR(255) NOT NULL DEFAULT '',
            sent_by BIGINT UNSIGNED NULL,
            requested_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY fee_item_id (fee_item_id),
            KEY activity_member (activity_id, member_id),
            KEY requested_at (requested_at)
        ) $charset;");

        // A member's "I don't understand/agree with this" message about
        // their own balance — sent by e-mail to the penningmeester
        // immediately, but also kept here as a standing todo list (see
        // admin/disputes.php) so a question doesn't just disappear into an
        // inbox and get forgotten.
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_disputes (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NOT NULL,
            submitted_by_member_id INT UNSIGNED NULL,
            message TEXT NOT NULL,
            status ENUM('open','resolved') NOT NULL DEFAULT 'open',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resolved_at TIMESTAMP NULL,
            resolved_by BIGINT UNSIGNED NULL,
            PRIMARY KEY (id),
            KEY member_id (member_id),
            KEY status (status)
        ) $charset;");
        self::install_dispute_history_schema();
        self::install_payment_reference_schema();
        AVBK_Audit::install();

        // One row per public congress/reunion sign-up (see AVBK_Congress).
        // member_id starts NULL until find_or_create_member_for_registration()
        // resolves it (immediately, in practice — kept nullable defensively
        // for a future case where that resolution might legitimately fail).
        // confirm_token is the bearer credential for the public "view my
        // registration + QR" link mailed to the registrant — unguessable,
        // not tied to a login, by design (most registrants are not existing
        // WP users).
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_congress_registrations (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NULL,
            fee_item_id INT UNSIGNED NULL,
            first_name VARCHAR(100) NOT NULL DEFAULT '',
            suffix VARCHAR(50) NOT NULL DEFAULT '',
            last_name VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '',
            phone VARCHAR(50) NOT NULL DEFAULT '',
            match_type VARCHAR(20) NOT NULL DEFAULT '',
            needs_review TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            review_note VARCHAR(255) NOT NULL DEFAULT '',
            confirm_token CHAR(43) NOT NULL,
            status ENUM('pending_confirmation','confirmed') NOT NULL DEFAULT 'pending_confirmation',
            email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            email_error VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at TIMESTAMP NULL,
            PRIMARY KEY (id),
            UNIQUE KEY confirm_token (confirm_token),
            KEY member_id (member_id)
        ) $charset;");

        // Public book orders (legacy table, see AVBK_Book_Order).
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_book_orders (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NULL,
            fee_item_id INT UNSIGNED NULL,
            first_name VARCHAR(100) NOT NULL DEFAULT '',
            suffix VARCHAR(50) NOT NULL DEFAULT '',
            last_name VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '',
            phone VARCHAR(50) NOT NULL DEFAULT '',
            street VARCHAR(255) NOT NULL DEFAULT '',
            house_number VARCHAR(50) NOT NULL DEFAULT '',
            postal_code VARCHAR(20) NOT NULL DEFAULT '',
            city VARCHAR(100) NOT NULL DEFAULT '',
            country VARCHAR(100) NOT NULL DEFAULT 'Nederland',
            quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            unit_price DECIMAL(8,2) NOT NULL DEFAULT 35.00,
            total_amount DECIMAL(8,2) NOT NULL DEFAULT 35.00,
            attend_presentation TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            keep_updated TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            notes TEXT NULL,
            confirm_token CHAR(43) NOT NULL,
            status ENUM('pending_confirmation','confirmed','cancelled') NOT NULL DEFAULT 'pending_confirmation',
            email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            email_error VARCHAR(255) NOT NULL DEFAULT '',
            distribution_status ENUM('pending','collected','distributed') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY confirm_token (confirm_token),
            KEY member_id (member_id),
            KEY fee_item_id (fee_item_id),
            KEY status (status)
        ) $charset;");

        // Unified orders (book, tshirt, etc.)
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_orders (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_type VARCHAR(50) NOT NULL DEFAULT 'book',
            member_id INT UNSIGNED NULL,
            fee_item_id INT UNSIGNED NULL,
            first_name VARCHAR(100) NOT NULL DEFAULT '',
            suffix VARCHAR(50) NOT NULL DEFAULT '',
            last_name VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '',
            phone VARCHAR(50) NOT NULL DEFAULT '',
            street VARCHAR(255) NOT NULL DEFAULT '',
            house_number VARCHAR(50) NOT NULL DEFAULT '',
            postal_code VARCHAR(20) NOT NULL DEFAULT '',
            city VARCHAR(100) NOT NULL DEFAULT '',
            country VARCHAR(100) NOT NULL DEFAULT 'Nederland',
            quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            unit_price DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            total_amount DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            attend_presentation TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            keep_updated TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            notes TEXT NULL,
            confirm_token CHAR(43) NOT NULL,
            status ENUM('pending_confirmation','confirmed','cancelled') NOT NULL DEFAULT 'pending_confirmation',
            email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            email_error VARCHAR(255) NOT NULL DEFAULT '',
            distribution_status ENUM('pending','collected','distributed') NOT NULL DEFAULT 'pending',
            metadata LONGTEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY confirm_token (confirm_token),
            KEY order_type (order_type),
            KEY member_id (member_id),
            KEY fee_item_id (fee_item_id),
            KEY status (status)
        ) $charset;");

        // Line items for orders
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_order_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id INT UNSIGNED NOT NULL,
            item_key VARCHAR(100) NOT NULL DEFAULT '',
            title VARCHAR(255) NOT NULL DEFAULT '',
            variant VARCHAR(100) NOT NULL DEFAULT '',
            quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            unit_price DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            total_price DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            metadata LONGTEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY order_id (order_id),
            KEY item_key (item_key),
            KEY variant (variant)
        ) $charset;");

        // Photo shares for 50-year anniversary
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_photo_shares (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NULL,
            wp_user_id INT UNSIGNED NULL,
            first_name VARCHAR(100) NOT NULL DEFAULT '',
            suffix VARCHAR(50) NOT NULL DEFAULT '',
            last_name VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '',
            confirm_token CHAR(43) NOT NULL,
            status ENUM('pending_confirmation','confirmed','expired') NOT NULL DEFAULT 'pending_confirmation',
            drive_folder_id VARCHAR(255) NOT NULL DEFAULT '',
            drive_folder_url VARCHAR(500) NOT NULL DEFAULT '',
            drive_folder_name VARCHAR(255) NOT NULL DEFAULT '',
            email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            email_error VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at TIMESTAMP NULL,
            expires_at TIMESTAMP NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY confirm_token (confirm_token),
            KEY email (email),
            KEY member_id (member_id),
            KEY wp_user_id (wp_user_id),
            KEY status (status)
        ) $charset;");

        update_option('avbk_db_version', '1.0');
    }

    public static function maybe_upgrade(): void {
        global $wpdb;
        $version = get_option('avbk_db_version', '0');
        if (version_compare($version, '1.0', '<')) {
            self::install();
        }
        if (version_compare($version, '1.1', '<')) {
            // avb_camp_rates went from one flat rate per camp to an
            // age-bracketed table (several rows per camp) — see install().
            $has_min_age = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_camp_rates LIKE 'min_age'");
            if (!$has_min_age) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_camp_rates DROP INDEX camp_id");
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_camp_rates
                    ADD COLUMN min_age TINYINT UNSIGNED NULL AFTER camp_id,
                    ADD COLUMN max_age TINYINT UNSIGNED NULL AFTER min_age,
                    ADD COLUMN label VARCHAR(50) NOT NULL DEFAULT '' AFTER max_age,
                    ADD KEY camp_id (camp_id)");
            }
            update_option('avbk_db_version', '1.1');
        }
        if (version_compare($version, '1.2', '<')) {
            // Fee items generated from an assumed-adult rate (no birth date
            // on file) get flagged so the treasurer can spot/verify them —
            // see AVBK_Fee_Generation.
            $has_is_estimated = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_fee_items LIKE 'is_estimated'");
            if (!$has_is_estimated) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items
                    ADD COLUMN is_estimated TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 AFTER status,
                    ADD COLUMN estimate_reason VARCHAR(255) NOT NULL DEFAULT '' AFTER is_estimated");
            }
            update_option('avbk_db_version', '1.2');
        }
        if (version_compare($version, '1.3', '<')) {
            // A student rate is a status flag, not another age bracket —
            // see the note on the table definition in install().
            $has_for_students = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_contribution_rates LIKE 'for_students'");
            if (!$has_for_students) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_contribution_rates
                    ADD COLUMN for_students TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 AFTER max_age");
            }
            update_option('avbk_db_version', '1.3');
        }
        if (version_compare($version, '1.4', '<')) {
            // avb_known_ibans was 1:1 (unique per iban) — a joint account
            // genuinely belongs to more than one member, so it needs to be
            // many-to-many (unique per iban+member pair instead). Existing
            // rows are already unique per iban, so they satisfy the new
            // constraint unchanged.
            $indexes = $wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}avb_known_ibans WHERE Key_name = 'iban'");
            $has_old_unique_iban = false;
            foreach ($indexes as $idx) {
                if ((int) $idx->Non_unique === 0) {
                    $has_old_unique_iban = true;
                }
            }
            if ($has_old_unique_iban) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_known_ibans DROP INDEX iban");
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_known_ibans
                    ADD UNIQUE KEY iban_member (iban, member_id),
                    ADD KEY iban (iban)");
            }
            update_option('avbk_db_version', '1.4');
        }
        if (version_compare($version, '1.5', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_disputes (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                member_id INT UNSIGNED NOT NULL,
                message TEXT NOT NULL,
                status ENUM('open','resolved') NOT NULL DEFAULT 'open',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                resolved_at TIMESTAMP NULL,
                resolved_by BIGINT UNSIGNED NULL,
                PRIMARY KEY (id),
                KEY member_id (member_id),
                KEY status (status)
            ) {$wpdb->get_charset_collate()};");
            update_option('avbk_db_version', '1.5');
        }
        if (version_compare($version, '1.6', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items MODIFY COLUMN type ENUM('contribution','camp','event') NOT NULL");
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_congress_registrations (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                member_id INT UNSIGNED NULL,
                fee_item_id INT UNSIGNED NULL,
                first_name VARCHAR(100) NOT NULL DEFAULT '',
                suffix VARCHAR(50) NOT NULL DEFAULT '',
                last_name VARCHAR(100) NOT NULL DEFAULT '',
                email VARCHAR(255) NOT NULL DEFAULT '',
                phone VARCHAR(50) NOT NULL DEFAULT '',
                match_type VARCHAR(20) NOT NULL DEFAULT '',
                needs_review TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                review_note VARCHAR(255) NOT NULL DEFAULT '',
                confirm_token CHAR(43) NOT NULL,
                status ENUM('pending_confirmation','confirmed') NOT NULL DEFAULT 'pending_confirmation',
                email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                email_error VARCHAR(255) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                confirmed_at TIMESTAMP NULL,
                PRIMARY KEY (id),
                UNIQUE KEY confirm_token (confirm_token),
                KEY member_id (member_id)
            ) {$wpdb->get_charset_collate()};");
            update_option('avbk_db_version', '1.6');
        }
        if (version_compare($version, '1.7', '<')) {
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items MODIFY COLUMN type ENUM('contribution','camp','event','other') NOT NULL");
            $has_category = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_fee_items LIKE 'category'");
            if (!$has_category) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items ADD COLUMN category VARCHAR(50) NOT NULL DEFAULT '' AFTER camp_id");
            }
            update_option('avbk_db_version', '1.7');
        }
        if (version_compare($version, '1.8', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_activity_rates (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                activity_id INT UNSIGNED NOT NULL,
                min_age TINYINT UNSIGNED NULL,
                max_age TINYINT UNSIGNED NULL,
                for_students TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                label VARCHAR(50) NOT NULL DEFAULT '',
                rate DECIMAL(8,2) NOT NULL,
                PRIMARY KEY (id),
                KEY activity_id (activity_id)
            ) {$wpdb->get_charset_collate()};");

            // Only copy once — re-running this migration block (e.g. after
            // a version_compare edge case) must not duplicate rows.
            $already_migrated = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}avb_activity_rates");
            if ($already_migrated === 0) {
                foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}avb_camp_rates") as $r) {
                    $wpdb->insert("{$wpdb->prefix}avb_activity_rates", [
                        'activity_id' => $r->camp_id, 'min_age' => $r->min_age, 'max_age' => $r->max_age,
                        'for_students' => 0, 'label' => $r->label, 'rate' => $r->day_rate,
                    ]);
                }

                $contributie_type_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}avm_activity_types WHERE name = %s", 'Contributie'
                ));
                if (!$contributie_type_id) {
                    $max_sort = (int) $wpdb->get_var("SELECT COALESCE(MAX(sort_order), 0) FROM {$wpdb->prefix}avm_activity_types");
                    $wpdb->insert("{$wpdb->prefix}avm_activity_types", ['name' => 'Contributie', 'sort_order' => $max_sort + 1]);
                    $contributie_type_id = (int) $wpdb->insert_id;
                }

                $years = $wpdb->get_col("SELECT DISTINCT year FROM {$wpdb->prefix}avb_contribution_rates");
                foreach ($years as $year) {
                    $year = (int) $year;
                    // Bare "Contributie", not "Contributie" (year in its own column) — year
                    // lives in its own column, same convention as a camp
                    // ("Zonneveld" + year=2026, not "Zonneveld 2026").
                    $activity_name = 'Contributie';
                    $activity_id = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT id FROM {$wpdb->prefix}avm_camps WHERE name = %s AND year = %d", $activity_name, $year
                    ));
                    if (!$activity_id) {
                        $wpdb->insert("{$wpdb->prefix}avm_camps", [
                            'name' => $activity_name, 'year' => $year, 'type_id' => $contributie_type_id,
                        ]);
                        $activity_id = (int) $wpdb->insert_id;
                    }
                    foreach ($wpdb->get_results($wpdb->prepare(
                        "SELECT * FROM {$wpdb->prefix}avb_contribution_rates WHERE year = %d", $year
                    )) as $r) {
                        $wpdb->insert("{$wpdb->prefix}avb_activity_rates", [
                            'activity_id' => $activity_id, 'min_age' => $r->min_age, 'max_age' => $r->max_age,
                            'for_students' => $r->for_students, 'label' => $r->label, 'rate' => $r->amount,
                        ]);
                    }
                }
            }
            // avb_camp_rates / avb_contribution_rates stay in place, unused
            // (same non-destructive convention as the earlier avm_fees
            // migration) — nothing in the codebase reads them after this.
            update_option('avbk_db_version', '1.8');
        }
        if (version_compare($version, '1.9', '<')) {
            // avb_fee_items.camp_id really means "which avm_activities row"
            // (a camp, "Contributie" (year in its own column), "Congres" (year in its own column), an event, ...
            // — see upsert_event_fee_item()), matching avpvh-members' own
            // avm_camps -> avm_activities rename. Rename only — the fee
            // type value itself ('camp' in the type ENUM) is unrelated and
            // stays, since it's a real, distinct fee-category label, not a
            // naming artifact.
            $column_exists = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_fee_items LIKE 'camp_id'");
            if ($column_exists) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items
                    CHANGE COLUMN camp_id activity_id INT UNSIGNED NULL");
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items
                    RENAME INDEX member_type_camp TO member_type_activity");
            }
            update_option('avbk_db_version', '1.9');
        }
        if (version_compare($version, '1.10', '<')) {
            // A treasurer can save an in-progress split without confirming
            // it yet — the raw posted rows (member/activity/amount), not
            // processed into fee items/allocations until Bevestigen. One
            // draft per transaction, so a plain nullable column rather than
            // a separate table.
            $column_exists = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'draft_data'");
            if (!$column_exists) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN draft_data TEXT NULL AFTER suggested_type");
            }
            update_option('avbk_db_version', '1.10');
        }
        if (version_compare($version, '1.11', '<')) {
            // Receipt reimbursements — the club owes the member here, so
            // the QR at pay-time targets the member's own IBAN, not the
            // club's (see AVBK_QR::for_reimbursement()). receipt_path is a
            // random filename under a non-public directory (see
            // AVBK_Reimbursements), never a public uploads:// URL.
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_reimbursements (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                member_id INT UNSIGNED NOT NULL,
                activity_id INT UNSIGNED NULL,
                description VARCHAR(255) NOT NULL DEFAULT '',
                amount DECIMAL(8,2) NOT NULL,
                ocr_amount DECIMAL(8,2) NULL,
                receipt_path VARCHAR(255) NOT NULL DEFAULT '',
                iban VARCHAR(34) NOT NULL DEFAULT '',
                status ENUM('pending','paid','rejected') NOT NULL DEFAULT 'pending',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                paid_at TIMESTAMP NULL,
                paid_by BIGINT UNSIGNED NULL,
                PRIMARY KEY (id),
                KEY member_id (member_id),
                KEY status (status)
            ) {$wpdb->get_charset_collate()};");
            update_option('avbk_db_version', '1.11');
        }
        if (version_compare($version, '1.12', '<')) {
            // The bank's "tenaamstelling" for an IBAN (or, for a member-
            // submitted reimbursement IBAN, the member's own name) —
            // without it, two known IBANs for the same member are
            // indistinguishable in the UI (e.g. a household's shared
            // account vs. someone's personal one).
            $column_exists = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_known_ibans LIKE 'account_name'");
            if (!$column_exists) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_known_ibans ADD COLUMN account_name VARCHAR(255) NOT NULL DEFAULT ''");
            }
            update_option('avbk_db_version', '1.12');
        }
        if (version_compare($version, '1.13', '<')) {
            // Duplicate-receipt detection (see find_duplicate_receipt()):
            // receipt_hash catches the exact same photo re-uploaded,
            // ocr_date/ocr_store catch a re-photographed copy of the same
            // paper receipt (different bytes, same purchase).
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursements LIKE 'receipt_hash'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursements ADD COLUMN receipt_hash CHAR(64) NOT NULL DEFAULT ''");
            }
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursements LIKE 'ocr_date'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursements ADD COLUMN ocr_date DATE NULL");
            }
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursements LIKE 'ocr_store'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursements ADD COLUMN ocr_store VARCHAR(255) NOT NULL DEFAULT ''");
            }
            if (!$wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}avb_reimbursements WHERE Key_name = 'receipt_hash'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursements ADD KEY receipt_hash (receipt_hash)");
            }
            update_option('avbk_db_version', '1.13');
        }
        if (version_compare($version, '1.14', '<')) {
            // A declarant withdrawing their own accidental/duplicate
            // submission is a different fact than the penningmeester
            // rejecting it — keep it out of 'rejected' so the history
            // still shows who actually made that call.
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursements
                MODIFY COLUMN status ENUM('pending','paid','rejected','withdrawn') NOT NULL DEFAULT 'pending'");
            update_option('avbk_db_version', '1.14');
        }
        if (version_compare($version, '1.15', '<')) {
            // Multiple receipt photos per declaration (e.g. one trip, three
            // shops) — a child table rather than widening avb_reimbursements
            // further. Old single-receipt declarations keep their photo on
            // the parent row's own receipt_path/receipt_hash/ocr_* columns
            // (left as-is, never backfilled into this table) — see
            // AVBK_DB::get_reimbursement_receipts()'s fallback for why that
            // needs no migration of its own.
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_reimbursement_receipts (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                reimbursement_id INT UNSIGNED NOT NULL,
                receipt_path VARCHAR(255) NOT NULL DEFAULT '',
                receipt_hash CHAR(64) NOT NULL DEFAULT '',
                description VARCHAR(255) NOT NULL DEFAULT '',
                date DATE NULL,
                store VARCHAR(255) NOT NULL DEFAULT '',
                amount DECIMAL(8,2) NULL,
                ocr_amount DECIMAL(8,2) NULL,
                ocr_date DATE NULL,
                ocr_store VARCHAR(255) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY reimbursement_id (reimbursement_id),
                KEY receipt_hash (receipt_hash)
            ) {$wpdb->get_charset_collate()};");
            update_option('avbk_db_version', '1.15');
        }
        if (version_compare($version, '1.16', '<')) {
            // A declaration is one activity but can bundle several
            // purchases — each needs its own free-text description (member-
            // editable, pre-filled with OCR's store+date guess), so this
            // lives per receipt rather than once on the parent row. The
            // parent's own description column stays as a joined summary for
            // list views (see AVBK_Reimbursements::handle_submit()).
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursement_receipts LIKE 'description'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursement_receipts ADD COLUMN description VARCHAR(255) NOT NULL DEFAULT '' AFTER receipt_hash");
            }
            update_option('avbk_db_version', '1.16');
        }
        if (version_compare($version, '1.17', '<')) {
            // Four-eyes control: who first confirmed/matched a payment
            // (confirmed_by), and whether a second, different person has
            // since signed off on it (second_approved_by/_at). Applies
            // retroactively to every already-'matched' transaction too —
            // they simply start out with second_approved_by NULL, same as
            // any new one, so they land in the review queue automatically.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'confirmed_by'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN confirmed_by BIGINT UNSIGNED NULL");
            }
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'second_approved_by'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN second_approved_by BIGINT UNSIGNED NULL");
            }
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'second_approved_at'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN second_approved_at TIMESTAMP NULL");
            }
            update_option('avbk_db_version', '1.17');
        }
        if (version_compare($version, '1.18', '<')) {
            // The original xlsx row number (see AVBK_Xlsx_Reader::read())
            // for cross-checking an imported transaction against the
            // source spreadsheet — NULL for anything imported before this
            // column existed.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'source_row'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN source_row INT UNSIGNED NULL");
            }
            update_option('avbk_db_version', '1.18');
        }
        if (version_compare($version, '1.19', '<')) {
            // Contribution fee items predate their activity_id link. The
            // review queue selects a concrete "Contributie (year)"
            // activity, so backfill every historic item—not only active
            // members touched by the normal yearly generator—by its year.
            $years = array_map('intval', $wpdb->get_col(
                "SELECT DISTINCT year FROM {$wpdb->prefix}avb_fee_items
                 WHERE type = 'contribution' AND year IS NOT NULL AND activity_id IS NULL"
            ));
            foreach ($years as $year) {
                $activity = AVPVH_DB::get_activity_by_name_year('Contributie', $year);
                if ($activity) {
                    $wpdb->update(
                        "{$wpdb->prefix}avb_fee_items",
                        ['activity_id' => (int) $activity->id],
                        ['type' => 'contribution', 'year' => $year, 'activity_id' => null]
                    );
                }
            }
            update_option('avbk_db_version', '1.19');
        }
        if (version_compare($version, '1.20', '<')) {
            // ING exports the same transaction with translated field labels
            // and different date separators when the account language
            // changes. The old raw-description hash treated those as two
            // payments. Record which safe, unconfirmed copies duplicate the
            // already-linked survivor so the queue and history can explain
            // what happened without deleting any bank data.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'duplicate_of'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN duplicate_of INT UNSIGNED NULL AFTER dedupe_hash, ADD KEY duplicate_of (duplicate_of)");
            }
            self::mark_semantic_transaction_duplicates();
            update_option('avbk_db_version', '1.20');
        }
        if (version_compare($version, '1.21', '<')) {
            // An allocation is final bookkeeping and may only belong to a
            // matched transaction. Earlier reset/recompute paths could
            // leave allocations behind after putting the bank row back in
            // suggested/unmatched state; those ghost payments then reduced
            // a contribution even though the source transaction was still
            // visibly waiting in the review queue. Undo only that invalid
            // state, preserving every bank row for correct reassignment.
            $inconsistent_ids = array_map('intval', $wpdb->get_col(
                "SELECT DISTINCT t.id
                 FROM {$wpdb->prefix}avb_transactions t
                 JOIN {$wpdb->prefix}avb_transaction_allocations a ON a.transaction_id = t.id
                 WHERE t.status != 'matched'"
            ));
            foreach ($inconsistent_ids as $transaction_id) {
                self::revert_transaction_to_review($transaction_id);
            }
            update_option('avbk_db_version', '1.21');
        }
        if (version_compare($version, '1.22', '<')) {
            // The treasurer explicitly requested that every incoming 2026
            // payment be assigned again. Some rows were subsequently
            // auto-marked matched from a known IBAN even when that attempt
            // allocated €0 (or only part of the bank amount). Version 1.22
            // both accompanies the all-or-nothing auto-match fix and runs
            // the existing safe year reset once: bank rows stay intact,
            // while allocations/approvals are removed and all non-duplicate
            // 2026 receipts return to the normal review queue.
            self::revert_assigned_payments_for_year(2026);
            update_option('avbk_db_version', '1.22');
        }
        if (version_compare($version, '1.23', '<')) {
            // A transaction register should contain each real bank mutation
            // once. Version 1.20 conservatively kept legacy translated-
            // export copies and merely linked them with duplicate_of. Now
            // that semantic duplicate detection runs before insert, remove
            // only those proven, allocation-free copies whose survivor is
            // still present. Never touch an original or an allocated row.
            $wpdb->query(
                "DELETE duplicate_row
                 FROM {$wpdb->prefix}avb_transactions duplicate_row
                 JOIN {$wpdb->prefix}avb_transactions survivor
                   ON survivor.id = duplicate_row.duplicate_of
                 LEFT JOIN {$wpdb->prefix}avb_transaction_allocations allocation
                   ON allocation.transaction_id = duplicate_row.id
                 WHERE duplicate_row.duplicate_of IS NOT NULL
                   AND allocation.id IS NULL"
            );
            update_option('avbk_db_version', '1.23');
        }
        if (version_compare($version, '1.24', '<')) {
            // "Ignored" used to conflate an outgoing row automatically
            // excluded during import with an incoming payment deliberately
            // dismissed by the treasurer. Preserve that provenance.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'ignore_reason'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN ignore_reason VARCHAR(30) NOT NULL DEFAULT '' AFTER status");
            }
            $wpdb->query("UPDATE {$wpdb->prefix}avb_transactions SET ignore_reason = 'import_outgoing' WHERE status = 'ignored' AND direction = 'out' AND ignore_reason = ''");
            $wpdb->query("UPDATE {$wpdb->prefix}avb_transactions SET ignore_reason = 'manual_review' WHERE status = 'ignored' AND direction = 'in' AND ignore_reason = ''");
            update_option('avbk_db_version', '1.24');
        }
        if (version_compare($version, '1.25', '<')) {
            // Version 1.23 deleted only rows that version 1.20 had already
            // marked. The Dutch/English description canonicalization was
            // improved afterwards, so translated copies missed by that
            // first pass remained unmarked and therefore survived 1.23.
            // Re-run the current comparison before deleting only proven,
            // allocation-free copies. Originals and allocated rows remain.
            self::mark_semantic_transaction_duplicates();
            $wpdb->query(
                "DELETE duplicate_row
                 FROM {$wpdb->prefix}avb_transactions duplicate_row
                 JOIN {$wpdb->prefix}avb_transactions survivor
                   ON survivor.id = duplicate_row.duplicate_of
                 LEFT JOIN {$wpdb->prefix}avb_transaction_allocations allocation
                   ON allocation.transaction_id = duplicate_row.id
                 WHERE duplicate_row.duplicate_of IS NOT NULL
                   AND allocation.id IS NULL"
            );
            update_option('avbk_db_version', '1.25');
        }
        if (version_compare($version, '1.26', '<')) {
            // One ING service-charge row has no Omschrijving/Description
            // field, so it uses normalize_dedupe_description()'s fallback.
            // Re-run after canonicalizing translated labels in that path.
            self::mark_semantic_transaction_duplicates();
            $wpdb->query(
                "DELETE duplicate_row
                 FROM {$wpdb->prefix}avb_transactions duplicate_row
                 JOIN {$wpdb->prefix}avb_transactions survivor
                   ON survivor.id = duplicate_row.duplicate_of
                 LEFT JOIN {$wpdb->prefix}avb_transaction_allocations allocation
                   ON allocation.transaction_id = duplicate_row.id
                 WHERE duplicate_row.duplicate_of IS NOT NULL
                   AND allocation.id IS NULL"
            );
            update_option('avbk_db_version', '1.26');
        }
        if (version_compare($version, '1.27', '<')) {
            $charset = $wpdb->get_charset_collate();
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_sheet_participation_meta (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                activity_id INT UNSIGNED NOT NULL,
                member_id INT UNSIGNED NOT NULL,
                registered_at DATETIME NULL,
                source_timestamp VARCHAR(100) NOT NULL DEFAULT '',
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY activity_member (activity_id, member_id),
                KEY registered_at (registered_at)
            ) $charset;");
            update_option('avbk_db_version', '1.27');
        }
        if (version_compare($version, '1.28', '<')) {
            $charset = $wpdb->get_charset_collate();
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_payment_requests (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                fee_item_id INT UNSIGNED NOT NULL,
                member_id INT UNSIGNED NOT NULL,
                activity_id INT UNSIGNED NOT NULL,
                sent_to VARCHAR(255) NOT NULL DEFAULT '',
                sent_by BIGINT UNSIGNED NULL,
                requested_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY fee_item_id (fee_item_id),
                KEY activity_member (activity_id, member_id),
                KEY requested_at (requested_at)
            ) $charset;");
            update_option('avbk_db_version', '1.28');
        }
        if (version_compare($version, '1.29', '<')) {
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions MODIFY status ENUM('unmatched','suggested','matched','ignored','duplicate') NOT NULL DEFAULT 'unmatched'");
            $wpdb->query("UPDATE {$wpdb->prefix}avb_transactions SET status = 'duplicate' WHERE duplicate_of IS NOT NULL");
            update_option('avbk_db_version', '1.29');
        }
        if (version_compare($version, '1.30', '<')) {
            $charset = $wpdb->get_charset_collate();
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_member_student_years (
                member_id INT UNSIGNED NOT NULL,
                year SMALLINT UNSIGNED NOT NULL,
                is_student TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
                PRIMARY KEY (member_id, year),
                KEY year (year)
            ) $charset;");
            update_option('avbk_db_version', '1.30');
        }
        if (version_compare($version, '1.31', '<')) {
            $has_activity_id = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_transactions LIKE 'activity_id'");
            if (!$has_activity_id) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions ADD COLUMN activity_id INT UNSIGNED NULL AFTER duplicate_of, ADD KEY activity_id (activity_id)");
            }
            update_option('avbk_db_version', '1.31');
        }
        if (version_compare($version, '1.32', '<')) {
            // Same reasoning as description (1.16): the aankoopdatum is
            // member-confirmable per receipt, pre-filled with the OCR
            // guess — kept separate from ocr_date, which stays the raw
            // OCR read used for duplicate-receipt matching regardless of
            // what the member edits it to.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursement_receipts LIKE 'date'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursement_receipts ADD COLUMN date DATE NULL AFTER description");
            }
            update_option('avbk_db_version', '1.32');
        }
        if (version_compare($version, '1.33', '<')) {
            // store/amount, same pattern as date (1.32): member-confirmed,
            // pre-filled from the OCR guess where one exists — but now
            // also the only source of truth for a receipt-less manual
            // line (cash expense, lost receipt), which has no ocr_store/
            // ocr_amount to fall back on at all.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursement_receipts LIKE 'store'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursement_receipts ADD COLUMN store VARCHAR(255) NOT NULL DEFAULT '' AFTER date");
            }
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_reimbursement_receipts LIKE 'amount'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_reimbursement_receipts ADD COLUMN amount DECIMAL(8,2) NULL AFTER store");
            }
            update_option('avbk_db_version', '1.33');
        }
        if (version_compare($version, '1.34', '<')) {
            // One generic betaalverzoek (link + QR) per activity — e.g. an
            // ING Betaalverzoek/Tikkie link the penningmeester sets up once
            // and shares with everyone attending, instead of each
            // participant's own per-member EPC QR. Deliberately never
            // auto-inserted into the "Vraag om betaling" e-mail (see
            // AVBK_Admin::payment_request_email_template()) — shown only
            // on the activity-payments admin page for the penningmeester
            // to copy/share themselves. One row per activity_id (no
            // separate id), so saving just replaces it.
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_activity_payment_links (
                activity_id INT UNSIGNED NOT NULL,
                payment_url VARCHAR(500) NOT NULL DEFAULT '',
                qr_image LONGBLOB NULL,
                qr_image_mime VARCHAR(50) NOT NULL DEFAULT '',
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (activity_id)
            ) {$wpdb->get_charset_collate()};");
            update_option('avbk_db_version', '1.34');
        }
        if (version_compare($version, '1.35', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $charset = $wpdb->get_charset_collate();
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_iban_country_formats (
                country_code CHAR(2) NOT NULL,
                country_name VARCHAR(100) NOT NULL DEFAULT '',
                bank_code_position TINYINT UNSIGNED NOT NULL,
                bank_code_length TINYINT UNSIGNED NOT NULL,
                PRIMARY KEY (country_code)
            ) $charset;");
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_iban_bank_codes (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                country_code CHAR(2) NOT NULL,
                code_start VARCHAR(16) NOT NULL,
                code_end VARCHAR(16) NOT NULL,
                bank_name VARCHAR(100) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY country_range (country_code, code_start, code_end),
                KEY country_code (country_code)
            ) $charset;");
            self::seed_iban_bank_tables();
            update_option('avbk_db_version', '1.35');
        }
        if (version_compare($version, '1.36', '<')) {
            // A rate row can now apply by member kenmerk (e.g. "Oud-docent
            // PvH" -> €25) instead of age/student-status — one shared
            // mechanism for both the age-bracketed activities (Kamp/
            // Contributie) and flat-price ones (Congres), which previously
            // had no per-member override at all beyond a one-off manual
            // amount typed in per row.
            $column_exists = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_activity_rates LIKE 'flag_id'");
            if (!$column_exists) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_activity_rates ADD COLUMN flag_id INT UNSIGNED NULL AFTER for_students");
            }
            update_option('avbk_db_version', '1.36');
        }
        if (version_compare($version, '1.37', '<')) {
            // "Markeer rest als schenking" (review-queue.js) can send the
            // overpayer a courtesy e-mail — recorded here so the
            // ledenoverzicht can show "mail verzonden" instead of a
            // treasurer wondering later whether that actually went out.
            $column_exists = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_fee_items LIKE 'donation_email_sent_at'");
            if (!$column_exists) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_fee_items ADD COLUMN donation_email_sent_at DATETIME NULL AFTER description");
            }
            update_option('avbk_db_version', '1.37');
        }
        if (version_compare($version, '1.38', '<')) {
            // suggested_type is a comma-joined list of every matched
            // activity-type name (classify_types() can legitimately match
            // several at once, e.g. "Contributie,Congres,Feest") —
            // varchar(20) silently rejected the whole insert whenever
            // that got long enough, with no error anywhere except a
            // caught-and-redirected exception the treasurer saw once on
            // screen and nowhere else (incident 2026-10-07: a QR-paid
            // congresbijdrage import failed this way with zero log trace).
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions MODIFY COLUMN suggested_type VARCHAR(190) NOT NULL DEFAULT ''");
            update_option('avbk_db_version', '1.38');
        }
        if (version_compare($version, '1.39', '<')) {
            // Snapshot of the diet/notes value this importer itself last
            // wrote for this attendee — lets a re-import tell "the sheet
            // changed" apart from "someone edited this by hand since the
            // last import" (AVBK_Sheet_Import::import() compares the
            // current avm_activity_participation row against this
            // snapshot; a mismatch means a manual edit happened, and the
            // sheet's new value is held back for review instead of
            // silently overwriting it).
            $column_exists = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_sheet_participation_meta LIKE 'last_diet'");
            if (!$column_exists) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_sheet_participation_meta ADD COLUMN last_diet TEXT NULL AFTER source_timestamp");
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_sheet_participation_meta ADD COLUMN last_notes TEXT NULL AFTER last_diet");
            }
            update_option('avbk_db_version', '1.39');
        }
        if (version_compare($version, '1.40', '<')) {
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_disputes LIKE 'submitted_by_member_id'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_disputes ADD COLUMN submitted_by_member_id INT UNSIGNED NULL AFTER member_id");
            }
            if (self::install_dispute_history_schema()
                && $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_disputes LIKE 'submitted_by_member_id'")) {
                // Preserve the known historical closure before a later reopen
                // clears resolved_at/resolved_by on the parent record.
                $backfilled = $wpdb->query("INSERT INTO {$wpdb->prefix}avb_dispute_events
                    (dispute_id, event_type, message, actor_id, request_key, created_at)
                    SELECT d.id, 'resolved', '', COALESCE(d.resolved_by, 0), UUID(), d.resolved_at
                    FROM {$wpdb->prefix}avb_disputes d
                    WHERE d.status = 'resolved' AND d.resolved_at IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_dispute_events e
                        WHERE e.dispute_id = d.id AND e.event_type = 'resolved')");
                if ($backfilled !== false) {
                    update_option('avbk_db_version', '1.40');
                }
            }
        }
        if (version_compare($version, '1.41', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_book_orders (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                member_id INT UNSIGNED NULL,
                fee_item_id INT UNSIGNED NULL,
                first_name VARCHAR(100) NOT NULL DEFAULT '',
                suffix VARCHAR(50) NOT NULL DEFAULT '',
                last_name VARCHAR(100) NOT NULL DEFAULT '',
                email VARCHAR(255) NOT NULL DEFAULT '',
                phone VARCHAR(50) NOT NULL DEFAULT '',
                street VARCHAR(255) NOT NULL DEFAULT '',
                house_number VARCHAR(50) NOT NULL DEFAULT '',
                postal_code VARCHAR(20) NOT NULL DEFAULT '',
                city VARCHAR(100) NOT NULL DEFAULT '',
                country VARCHAR(100) NOT NULL DEFAULT 'Nederland',
                quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                unit_price DECIMAL(8,2) NOT NULL DEFAULT 35.00,
                total_amount DECIMAL(8,2) NOT NULL DEFAULT 35.00,
                attend_presentation TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                keep_updated TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                notes TEXT NULL,
                confirm_token CHAR(43) NOT NULL,
                status ENUM('pending_confirmation','confirmed','cancelled') NOT NULL DEFAULT 'pending_confirmation',
                email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                email_error VARCHAR(255) NOT NULL DEFAULT '',
                distribution_status ENUM('pending','collected','distributed') NOT NULL DEFAULT 'pending',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                confirmed_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY confirm_token (confirm_token),
                KEY member_id (member_id),
                KEY fee_item_id (fee_item_id),
                KEY status (status)
            ) {$wpdb->get_charset_collate()};");
            update_option('avbk_db_version', '1.41');
        }
        if (version_compare($version, '1.42', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $charset = $wpdb->get_charset_collate();
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_orders (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                order_type VARCHAR(50) NOT NULL DEFAULT 'book',
                member_id INT UNSIGNED NULL,
                fee_item_id INT UNSIGNED NULL,
                first_name VARCHAR(100) NOT NULL DEFAULT '',
                suffix VARCHAR(50) NOT NULL DEFAULT '',
                last_name VARCHAR(100) NOT NULL DEFAULT '',
                email VARCHAR(255) NOT NULL DEFAULT '',
                phone VARCHAR(50) NOT NULL DEFAULT '',
                street VARCHAR(255) NOT NULL DEFAULT '',
                house_number VARCHAR(50) NOT NULL DEFAULT '',
                postal_code VARCHAR(20) NOT NULL DEFAULT '',
                city VARCHAR(100) NOT NULL DEFAULT '',
                country VARCHAR(100) NOT NULL DEFAULT 'Nederland',
                quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                unit_price DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                total_amount DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                attend_presentation TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                keep_updated TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                notes TEXT NULL,
                confirm_token CHAR(43) NOT NULL,
                status ENUM('pending_confirmation','confirmed','cancelled') NOT NULL DEFAULT 'pending_confirmation',
                email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                email_error VARCHAR(255) NOT NULL DEFAULT '',
                distribution_status ENUM('pending','collected','distributed') NOT NULL DEFAULT 'pending',
                metadata LONGTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                confirmed_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY confirm_token (confirm_token),
                KEY order_type (order_type),
                KEY member_id (member_id),
                KEY fee_item_id (fee_item_id),
                KEY status (status)
            ) $charset;");

            dbDelta("CREATE TABLE {$wpdb->prefix}avb_order_items (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                order_id INT UNSIGNED NOT NULL,
                item_key VARCHAR(100) NOT NULL DEFAULT '',
                title VARCHAR(255) NOT NULL DEFAULT '',
                variant VARCHAR(100) NOT NULL DEFAULT '',
                quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                unit_price DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                total_price DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                metadata LONGTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY order_id (order_id),
                KEY item_key (item_key),
                KEY variant (variant)
            ) $charset;");

            // Migrate existing book orders if avb_book_orders exists
            $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}avb_book_orders'");
            if ($table_exists === "{$wpdb->prefix}avb_book_orders") {
                $wpdb->query("INSERT IGNORE INTO {$wpdb->prefix}avb_orders
                    (id, order_type, member_id, fee_item_id, first_name, suffix, last_name, email, phone, street, house_number, postal_code, city, country, quantity, unit_price, total_amount, attend_presentation, keep_updated, notes, confirm_token, status, email_sent, email_error, distribution_status, created_at, confirmed_at)
                    SELECT
                    id, 'book', member_id, fee_item_id, first_name, suffix, last_name, email, phone, street, house_number, postal_code, city, country, quantity, unit_price, total_amount, attend_presentation, keep_updated, notes, confirm_token, status, email_sent, email_error, distribution_status, created_at, confirmed_at
                    FROM {$wpdb->prefix}avb_book_orders");

                $wpdb->query("INSERT IGNORE INTO {$wpdb->prefix}avb_order_items
                    (order_id, item_key, title, variant, quantity, unit_price, total_price, created_at)
                    SELECT
                    o.id, 'book', COALESCE((SELECT description FROM {$wpdb->prefix}avb_fee_items f WHERE f.id = o.fee_item_id), 'Jubileumboek Doorgraven!'), '', o.quantity, o.unit_price, o.total_amount, o.created_at
                    FROM {$wpdb->prefix}avb_book_orders o
                    WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_order_items i WHERE i.order_id = o.id)");
            }

            update_option('avbk_db_version', '1.42');
        }
        if (version_compare($version, '1.43', '<')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $charset = $wpdb->get_charset_collate();
            dbDelta("CREATE TABLE {$wpdb->prefix}avb_photo_shares (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                member_id INT UNSIGNED NULL,
                wp_user_id INT UNSIGNED NULL,
                first_name VARCHAR(100) NOT NULL DEFAULT '',
                suffix VARCHAR(50) NOT NULL DEFAULT '',
                last_name VARCHAR(100) NOT NULL DEFAULT '',
                email VARCHAR(255) NOT NULL DEFAULT '',
                confirm_token CHAR(43) NOT NULL,
                status ENUM('pending_confirmation','confirmed','expired') NOT NULL DEFAULT 'pending_confirmation',
                drive_folder_id VARCHAR(255) NOT NULL DEFAULT '',
                drive_folder_url VARCHAR(500) NOT NULL DEFAULT '',
                drive_folder_name VARCHAR(255) NOT NULL DEFAULT '',
                email_sent TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                email_error VARCHAR(255) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                confirmed_at TIMESTAMP NULL,
                expires_at TIMESTAMP NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY confirm_token (confirm_token),
                KEY email (email),
                KEY member_id (member_id),
                KEY wp_user_id (wp_user_id),
                KEY status (status)
            ) $charset;");
            update_option('avbk_db_version', '1.43');
        }
        if (version_compare($version, '1.44', '<')) {
            // get_credit_transactions_for_member() must only recognize a
            // genuine account owner, never a housemate who merely had one
            // item paid off by someone else's transfer (see that method's
            // own docblock) — but remember_iban() is also called for every
            // member in a split payment, purely so future imports from a
            // shared account auto-suggest correctly (see class-import.php).
            // Those two purposes were conflated: a split-payment sighting
            // silently qualified someone for the other co-owners' leftover
            // credit too (incident 2026-10-18 — a member whose Kamp-
            // bijdrage happened to be settled from a family transfer could
            // then also see, and in principle claim, that family's
            // unrelated left-over balance on the same transaction).
            // confirmed distinguishes a real single-payer/self-registered
            // sighting from a split-payment-only one; existing rows default
            // to 1 so nobody's already-working credit view changes today.
            if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_known_ibans LIKE 'confirmed'")) {
                $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_known_ibans ADD COLUMN confirmed TINYINT(1) UNSIGNED NOT NULL DEFAULT 1");
            }
            update_option('avbk_db_version', '1.44');
        }
        if (version_compare($version, '1.45', '<')) {
            // "Markeer rest als schenking" (review-queue.js) used to file
            // its fee item under the generic "Anders"-categorie instead of
            // "Schenking" (fixed alongside this migration), so
            // get_total_donations() and the "Schenking"-filter on Alle
            // transacties silently missed every donation booked that way
            // (incident 2026-10-19). One-time correction for the rows
            // already created through that path; description is distinctive
            // enough ("Anders (Schenking)") that this can't match anything
            // else.
            $wpdb->query(
                "UPDATE {$wpdb->prefix}avb_fee_items SET category = 'Schenking', description = 'Schenking' WHERE category = 'Anders' AND description = 'Anders (Schenking)'"
            );
            update_option('avbk_db_version', '1.45');
        }
        if (version_compare($version, '1.46', '<')) {
            // dedupe_hash moved from sha1 (40 chars) to sha256 (64). Stored
            // sha1 values stay: find_semantic_duplicate() recomputes every
            // candidate's hash from its own columns, so re-importing an
            // export that overlaps older rows is still recognised.
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_transactions MODIFY dedupe_hash CHAR(64) NOT NULL");
            update_option('avbk_db_version', '1.46');
        }
        if (version_compare($version, '1.47', '<') && self::install_payment_reference_schema()) {
            update_option('avbk_db_version', '1.47');
        }
        if (version_compare($version, '1.48', '<') && AVBK_Audit::install()) {
            update_option('avbk_db_version', '1.48');
        }
        if (version_compare($version, '1.49', '<') && self::install_refund_schema()) {
            update_option('avbk_db_version', '1.49');
        }
        if (version_compare($version, '1.50', '<') && self::install_expense_schema()) {
            update_option('avbk_db_version', '1.50');
        }
        if (version_compare($version, '1.51', '<') && self::install_mail_log_schema()) {
            update_option('avbk_db_version', '1.51');
        }
        if (version_compare($version, '1.52', '<') && self::install_reminder_schema()) {
            update_option('avbk_db_version', '1.52');
        }
        if (version_compare($version, '1.53', '<') && self::install_credit_refund_schema()) {
            update_option('avbk_db_version', '1.53');
        }
        if (version_compare($version, '1.54', '<') && self::import_mail_history()) {
            update_option('avbk_db_version', '1.54');
        }
        if (version_compare($version, '1.55', '<') && self::install_message_schema()) {
            update_option('avbk_db_version', '1.55');
        }
        if (version_compare($version, '1.56', '<') && self::install_document_request_schema()) {
            update_option('avbk_db_version', '1.56');
        }
        if (version_compare($version, '1.57', '<') && self::install_reimbursement_note_schema()) {
            update_option('avbk_db_version', '1.57');
        }
        if (version_compare($version, '1.58', '<') && self::install_reimbursement_draft_schema()) {
            update_option('avbk_db_version', '1.58');
        }
        if (version_compare($version, '1.59', '<') && self::install_expense_dispute_schema()) {
            update_option('avbk_db_version', '1.59');
        }
    }

    /** Uitgaven: allow linking an explained outgoing payment to a member conversation/complaint (avb_disputes). */
    private static function install_expense_dispute_schema(): bool {
        global $wpdb;
        $table = "{$wpdb->prefix}avb_expenses";
        if (!$wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'dispute_id'")) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
            $wpdb->query("ALTER TABLE $table ADD COLUMN dispute_id INT UNSIGNED NULL AFTER reimbursement_id, ADD KEY dispute_id (dispute_id)"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed DDL.
        }
        return (bool) $wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'dispute_id'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
    }

    /** Declaraties: allow saving an in-progress declaration as a 'draft' before submitting. */
    private static function install_reimbursement_draft_schema(): bool {
        global $wpdb;
        $table = "{$wpdb->prefix}avb_reimbursements";
        $wpdb->query("ALTER TABLE $table MODIFY COLUMN status ENUM('draft','pending','paid','rejected','withdrawn') NOT NULL DEFAULT 'pending'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed DDL.
        $col = $wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'status'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
        return $col && str_contains((string) ($col->Type ?? ''), "'draft'");
    }

    /**
     * Declaraties: the member's own toelichting, the reason of a rejection,
     * when it was decided (paid or rejected) and when the member last saw
     * the decisions, for the notice on the member page.
     */
    private static function install_reimbursement_note_schema(): bool {
        global $wpdb;
        $table = "{$wpdb->prefix}avb_reimbursements";
        $columns = [
            'member_note'      => 'ADD COLUMN member_note TEXT NULL AFTER description',
            'rejection_reason' => 'ADD COLUMN rejection_reason TEXT NULL',
            'decided_at'       => 'ADD COLUMN decided_at DATETIME NULL',
            'member_seen_at'   => 'ADD COLUMN member_seen_at DATETIME NULL',
        ];
        foreach ($columns as $column => $alter) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM $table LIKE %s", $column))) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
                $wpdb->query("ALTER TABLE $table $alter"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed DDL.
            }
        }
        // Earlier decisions count as seen: no notices about old declaraties after the upgrade.
        $wpdb->query("UPDATE $table SET decided_at = paid_at, member_seen_at = paid_at WHERE status = 'paid' AND decided_at IS NULL"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
        return (bool) $wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'member_seen_at'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
    }

    /** The penningmeester asks a member for the receipt of a payment to them; see AVBK_Document_Requests. */
    private static function install_document_request_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_document_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            transaction_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            requested_by BIGINT UNSIGNED NULL,
            requested_at DATETIME NOT NULL,
            document_path VARCHAR(255) NOT NULL DEFAULT '',
            document_name VARCHAR(255) NOT NULL DEFAULT '',
            uploaded_by_member_id INT UNSIGNED NULL,
            uploaded_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY transaction_id (transaction_id),
            KEY member_id (member_id)
        ) {$wpdb->get_charset_collate()};");
        return self::table_exists('avb_document_requests');
    }

    /**
     * Berichten: a bezwaar becomes a conversation. A thread gets a subject,
     * an optional fee item, who started it (member or penningmeester), whose
     * turn it is (awaiting) and when the last message came; a member's own
     * message is an event of type 'member_message'.
     */
    private static function install_message_schema(): bool {
        global $wpdb;
        $threads = "{$wpdb->prefix}avb_disputes";
        $columns = [
            'subject'         => "ADD COLUMN subject VARCHAR(190) NOT NULL DEFAULT '' AFTER submitted_by_member_id",
            'fee_item_id'     => 'ADD COLUMN fee_item_id INT UNSIGNED NULL AFTER subject',
            'started_by'      => "ADD COLUMN started_by VARCHAR(20) NOT NULL DEFAULT 'member' AFTER fee_item_id",
            'awaiting'        => "ADD COLUMN awaiting VARCHAR(20) NOT NULL DEFAULT 'treasurer' AFTER status",
            'last_message_at' => 'ADD COLUMN last_message_at DATETIME NULL AFTER awaiting',
            'request_key'     => 'ADD COLUMN request_key CHAR(36) NULL, ADD UNIQUE KEY request_key (request_key)',
        ];
        foreach ($columns as $column => $alter) {
            if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM $threads LIKE %s", $column))) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
                $wpdb->query("ALTER TABLE $threads $alter"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed DDL.
            }
        }
        if (!$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_dispute_events LIKE 'author_member_id'")) {
            $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_dispute_events ADD COLUMN author_member_id INT UNSIGNED NULL AFTER actor_id");
        }
        $wpdb->query("UPDATE $threads d SET
            last_message_at = COALESCE((SELECT MAX(e.created_at) FROM {$wpdb->prefix}avb_dispute_events e WHERE e.dispute_id = d.id AND e.event_type IN ('reply', 'member_message')), d.created_at),
            awaiting = IF(d.status = 'resolved', '', IF(EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_dispute_events e WHERE e.dispute_id = d.id AND e.event_type = 'reply'), 'member', 'treasurer'))
            WHERE d.last_message_at IS NULL"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
        return (bool) $wpdb->get_var("SHOW COLUMNS FROM $threads LIKE 'request_key'") // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
            && (bool) $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_dispute_events LIKE 'author_member_id'");
    }

    /**
     * Verzonden mails gets a source column, and the plugin's mails from
     * before it existed are taken over from FluentSMTP's log once.
     */
    private static function import_mail_history(): bool {
        global $wpdb;
        if (!self::install_mail_log_schema() || !$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_mail_log LIKE 'source'")) {
            return false;
        }
        require_once __DIR__ . '/class-mail-history-import.php';
        $imported = AVBK_Mail_History_Import::run();
        self::audit('mail_log.imported', 'mail_log', 0, ['source' => AVBK_Mail_History_Import::SOURCE, 'imported' => $imported]);
        return true;
    }

    /**
     * A refund can also pay back credit: fee_item_id empty and
     * credit_transaction_id the incoming payment whose leftover went back.
     * dbDelta adds the column but doesn't relax NOT NULL, hence the ALTER.
     */
    private static function install_credit_refund_schema(): bool {
        global $wpdb;
        if (!self::install_refund_schema()) {
            return false;
        }
        $wpdb->query("ALTER TABLE {$wpdb->prefix}avb_refunds MODIFY fee_item_id INT UNSIGNED NULL");
        return (bool) $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}avb_refunds LIKE 'credit_transaction_id'");
    }

    /** Whether a plugin table (name without the WordPress prefix) exists, to confirm a schema step before recording its version. */
    private static function table_exists(string $table): bool {
        global $wpdb;
        $name = $wpdb->prefix . $table;
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name;
    }

    /** Reminder rounds and the reminder per member in each, see AVBK_Reminders. */
    private static function install_reminder_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_reminder_rounds (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_key CHAR(36) NOT NULL,
            intro TEXT NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY request_key (request_key)
        ) $charset;");
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_reminders (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            round_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            fee_item_ids VARCHAR(1000) NOT NULL DEFAULT '',
            amount DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(10) NOT NULL DEFAULT 'pending',
            error VARCHAR(255) NOT NULL DEFAULT '',
            sent_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY round_member (round_id, member_id),
            KEY member_status (member_id, status),
            KEY round_status (round_id, status)
        ) $charset;");
        return self::table_exists('avb_reminder_rounds') && self::table_exists('avb_reminders');
    }

    /** The plugin's sent mails, see avbk_mail(). */
    private static function install_mail_log_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_mail_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            sent_at DATETIME NOT NULL,
            kind VARCHAR(30) NOT NULL,
            member_id INT UNSIGNED NULL,
            recipient VARCHAR(255) NOT NULL DEFAULT '',
            subject VARCHAR(255) NOT NULL DEFAULT '',
            body MEDIUMTEXT NULL,
            is_html TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(10) NOT NULL DEFAULT 'sent',
            error VARCHAR(255) NOT NULL DEFAULT '',
            sent_by BIGINT UNSIGNED NULL,
            source VARCHAR(20) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY sent_at (sent_at),
            KEY member_sent (member_id, sent_at),
            KEY kind (kind)
        ) {$wpdb->get_charset_collate()};");
        return self::table_exists('avb_mail_log');
    }

    /** Explanations of outgoing transactions, see AVBK_Expenses. */
    private static function install_expense_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_expenses (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            transaction_id INT UNSIGNED NOT NULL,
            kind VARCHAR(20) NOT NULL,
            category VARCHAR(60) NOT NULL DEFAULT '',
            supplier VARCHAR(190) NOT NULL DEFAULT '',
            activity_id INT UNSIGNED NULL,
            related_transaction_id INT UNSIGNED NULL,
            related_previous VARCHAR(60) NOT NULL DEFAULT '',
            reimbursement_id INT UNSIGNED NULL,
            dispute_id INT UNSIGNED NULL,
            reimbursement_marked_paid TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            note VARCHAR(500) NOT NULL DEFAULT '',
            document_path VARCHAR(255) NOT NULL DEFAULT '',
            document_name VARCHAR(255) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY transaction_id (transaction_id),
            KEY kind (kind),
            KEY activity_id (activity_id),
            KEY related_transaction_id (related_transaction_id),
            KEY reimbursement_id (reimbursement_id),
            KEY dispute_id (dispute_id)
        ) {$wpdb->get_charset_collate()};");
        return self::table_exists('avb_expenses');
    }

    /** Refunds: money paid towards a fee item and paid back, see AVBK_Refunds. */
    private static function install_refund_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_refunds (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            transaction_id INT UNSIGNED NOT NULL,
            fee_item_id INT UNSIGNED NULL,
            credit_transaction_id INT UNSIGNED NULL,
            member_id INT UNSIGNED NOT NULL,
            amount DECIMAL(8,2) NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY transaction_id (transaction_id),
            KEY fee_item_id (fee_item_id),
            KEY credit_transaction_id (credit_transaction_id),
            KEY member_id (member_id)
        ) {$wpdb->get_charset_collate()};");
        return self::table_exists('avb_refunds');
    }

    /**
     * Short payment references (PVH-<member>-B<id>): one row per distinct
     * selection of fee items, so a member typing the omschrijving by hand
     * needs a few characters instead of every fee item id.
     */
    private static function install_payment_reference_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_payment_references (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            member_id INT UNSIGNED NOT NULL,
            fee_item_ids VARCHAR(1000) NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY member_items (member_id, fee_item_ids(191))
        ) {$wpdb->get_charset_collate()};");
        return self::table_exists('avb_payment_references');
    }

    /** The id of the short reference for this member and exact selection, created on first use; 0 if it can't be stored. */
    public static function payment_reference_id(int $member_id, array $fee_item_ids): int {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $fee_item_ids))));
        sort($ids);
        $key = implode('.', $ids);
        if (!$member_id || $key === '' || strlen($key) > 1000) {
            return 0;
        }
        $table = "{$wpdb->prefix}avb_payment_references";
        $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE member_id = %d AND fee_item_ids = %s ORDER BY id LIMIT 1", $member_id, $key));
        if ($existing) {
            return $existing;
        }
        $inserted = $wpdb->insert($table, ['member_id' => $member_id, 'fee_item_ids' => $key, 'created_at' => current_time('mysql', true)]);
        return $inserted ? (int) $wpdb->insert_id : 0;
    }

    /**
     * The fee item ids behind short reference B<id>; [] when it doesn't exist
     * or belongs to another member. A member number that no longer exists
     * was merged away: the reference row followed the merge, so it counts.
     */
    public static function payment_reference_fee_item_ids(int $reference_id, int $member_id): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT member_id, fee_item_ids FROM {$wpdb->prefix}avb_payment_references WHERE id = %d", $reference_id
        ));
        if (!$row || ((int) $row->member_id !== $member_id && AVPVH_DB::get_member($member_id))) {
            return [];
        }
        return array_values(array_filter(array_map('intval', explode('.', (string) $row->fee_item_ids))));
    }

    private static function install_dispute_history_schema(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}avb_dispute_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            dispute_id INT UNSIGNED NOT NULL,
            event_type VARCHAR(24) NOT NULL,
            message TEXT NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            recipient_email VARCHAR(255) NOT NULL DEFAULT '',
            delivery_status VARCHAR(24) NOT NULL DEFAULT '',
            request_key CHAR(36) NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY request_key (request_key),
            KEY dispute_history (dispute_id, id)
        ) {$wpdb->get_charset_collate()};");
        return self::table_exists('avb_dispute_events');
    }

    // -------------------------------------------------------------------
    // Contribution rates
    // -------------------------------------------------------------------

    public static function get_member_student_years(int $member_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT year, is_student FROM {$wpdb->prefix}avb_member_student_years WHERE member_id = %d ORDER BY year DESC",
            $member_id
        )) ?: [];
    }

    public static function set_member_student_year(int $member_id, int $year, bool $is_student): void {
        global $wpdb;
        $wpdb->replace("{$wpdb->prefix}avb_member_student_years", [
            'member_id' => $member_id,
            'year' => $year,
            'is_student' => $is_student ? 1 : 0,
        ], ['%d', '%d', '%d']);
    }

    public static function delete_member_student_year(int $member_id, int $year): void {
        global $wpdb;
        $wpdb->delete("{$wpdb->prefix}avb_member_student_years", ['member_id' => $member_id, 'year' => $year], ['%d', '%d']);
    }

    /** A year-specific status wins; otherwise retain the member's current flag. */
    public static function is_member_student_for_year(object $member, int $year): bool {
        global $wpdb;
        $override = $wpdb->get_var($wpdb->prepare(
            "SELECT is_student FROM {$wpdb->prefix}avb_member_student_years WHERE member_id = %d AND year = %d",
            (int) $member->id,
            $year
        ));
        return $override === null ? !empty($member->is_student) : (bool) $override;
    }

    /** All age-bracket rate rows for one activity, e.g. kids 0-3 free / 4-12 €10 / 13+ €20 — a camp (per night), contribution (per year), or any other activity. */
    public static function get_activity_rates(int $activity_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_activity_rates WHERE activity_id = %d ORDER BY min_age ASC",
            $activity_id
        )) ?: [];
    }

    /** The student rate for this activity, if one is configured — checked before age, since student is a status flag, not an age bracket. */
    public static function get_student_activity_rate(int $activity_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_activity_rates WHERE activity_id = %d AND for_students = 1 AND flag_id IS NULL LIMIT 1",
            $activity_id
        )) ?: null;
    }

    /**
     * The rate row covering $age for this activity, or null if none
     * configured. Excludes for_students rows — those only ever apply via
     * the is_student flag (get_student_activity_rate), never by
     * coincidentally matching someone's age. Also excludes flag-only rows
     * (null min/max age would otherwise look like an open "everyone"
     * bracket here) — those only ever apply via get_rate_for_flags().
     */
    public static function get_rate_for_age(int $activity_id, int $age): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_activity_rates
             WHERE activity_id = %d AND for_students = 0 AND flag_id IS NULL
               AND (min_age IS NULL OR min_age <= %d)
               AND (max_age IS NULL OR max_age >= %d)
             ORDER BY (min_age IS NOT NULL) DESC, (max_age IS NOT NULL) DESC
             LIMIT 1",
            $activity_id, $age, $age
        )) ?: null;
    }

    /**
     * The best rate row tied to any of this member's kenmerken, for this
     * activity — checked before student/age (see compute_activity_rate()),
     * so e.g. "Oud-docent PvH" wins over whatever the age bracket would
     * otherwise say. With more than one matching flag, the lowest rate
     * wins (most generous discount) — a treasurer assigning two discount
     * kenmerken to one member is an edge case, not a configuration to
     * silently pick an arbitrary one of equal footing for.
     */
    public static function get_rate_for_flags(int $activity_id, array $flag_ids): ?object {
        global $wpdb;
        $flag_ids = array_values(array_unique(array_filter(array_map('intval', $flag_ids))));
        if (!$flag_ids) {
            return null;
        }
        $placeholders = implode(',', array_fill(0, count($flag_ids), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a generated run of %d, one per id, filled in by prepare() below.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_activity_rates
             WHERE activity_id = %d AND flag_id IN ($placeholders)
             ORDER BY rate ASC LIMIT 1",
            array_merge([$activity_id], $flag_ids)
        )) ?: null;
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * The "adult" bracket for this activity — used when a member's birth
     * date is unknown so a fee item still generates (assumed adult,
     * flagged as estimated) rather than being silently skipped. Only ever
     * a genuinely open-ended bracket (max_age IS NULL) — the real
     * "everyone else" catch-all. Deliberately does NOT fall back to
     * "whichever bracket has the highest min_age" when no open-ended one
     * exists: with only a capped child bracket configured so far (e.g.
     * "Kinderen 4-15"), that would pick the child rate and mislabel it as
     * an assumed-adult amount — worse than just not generating a fee item
     * yet. Excludes for_students rows, same reason as get_rate_for_age().
     */
    public static function get_adult_activity_rate(int $activity_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_activity_rates
             WHERE activity_id = %d AND for_students = 0 AND flag_id IS NULL AND max_age IS NULL
             ORDER BY min_age DESC
             LIMIT 1",
            $activity_id
        )) ?: null;
    }

    public static function save_activity_rate(int $id, int $activity_id, ?int $min_age, ?int $max_age, string $label, float $rate, bool $for_students = false, ?int $flag_id = null): int {
        global $wpdb;
        // A kenmerk-gebonden rij heeft geen leeftijdsgrens/studentstatus —
        // die dimensies zijn onderling uitsluitend, zie get_rate_for_flags()
        // vs. get_rate_for_age()/get_student_activity_rate().
        if ($flag_id) {
            $min_age = null;
            $max_age = null;
            $for_students = false;
        }
        $data = [
            'activity_id'  => $activity_id,
            'min_age'      => $min_age,
            'max_age'      => $max_age,
            'for_students' => (int) $for_students,
            'flag_id'      => $flag_id ?: null,
            'label'        => $label,
            'rate'         => $rate,
        ];
        if ($id > 0) {
            $wpdb->update("{$wpdb->prefix}avb_activity_rates", $data, ['id' => $id]);
            return $id;
        }
        $wpdb->insert("{$wpdb->prefix}avb_activity_rates", $data);
        return (int) $wpdb->insert_id;
    }

    public static function delete_activity_rate(int $id): void {
        global $wpdb;
        $wpdb->delete("{$wpdb->prefix}avb_activity_rates", ['id' => $id]);
    }

    /** Camps (from avpvh-members, type "Kamp" only — contribution/other activities auto-generate differently and aren't flagged here) with no rate brackets configured yet — camp fee items can't generate for these. */
    /** $min_year: skip camps from already-closed boekjaren (0 = no cutoff) — a closed year's kampbijdragen are settled history, not something still needing a tarief set up. */
    public static function get_camps_without_rate(int $min_year = 0): array {
        global $wpdb;
        $rated_activity_ids = array_unique(array_map('intval', $wpdb->get_col("SELECT DISTINCT activity_id FROM {$wpdb->prefix}avb_activity_rates")));
        return array_values(array_filter(
            AVPVH_DB::get_activities(),
            fn($camp) => ($camp->type_name ?? '') === 'Kamp'
                && !in_array((int) $camp->id, $rated_activity_ids, true)
                && (!$min_year || (int) $camp->year >= $min_year)
        ));
    }

    // -------------------------------------------------------------------
    // Fee items
    // -------------------------------------------------------------------

    public static function get_contribution_fee_item(int $member_id, int $year): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND type = 'contribution' AND year = %d",
            $member_id, $year
        )) ?: null;
    }

    public static function get_camp_fee_item(int $member_id, int $activity_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND type = 'camp' AND activity_id = %d",
            $member_id, $activity_id
        )) ?: null;
    }

    /** The camp fee item of a participation, or for a flat-price event its event fee item. */
    public static function get_activity_fee_item(int $member_id, int $activity_id): ?object {
        global $wpdb;
        return self::get_camp_fee_item($member_id, $activity_id) ?: ($wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND type = 'event' AND activity_id = %d ORDER BY id LIMIT 1",
            $member_id, $activity_id
        )) ?: null);
    }

    /**
     * Removes the activity fee item of a participation that no longer
     * counts (deleted, or nights back to 0) when nothing was paid on it.
     * A paid item stays: its money has to be refunded or settled first.
     *
     * @return string 'removed', 'paid' (left in place) or '' without a fee item.
     */
    public static function remove_unpaid_activity_fee_item(int $member_id, int $activity_id, string $reason): string {
        global $wpdb;
        $item = self::get_activity_fee_item($member_id, $activity_id);
        if (!$item) {
            return '';
        }
        if (self::get_fee_item_paid((int) $item->id) > 0.005) {
            return 'paid';
        }
        $wpdb->delete("{$wpdb->prefix}avb_fee_items", ['id' => (int) $item->id]);
        self::audit('fee_item.deleted', 'fee_item', (int) $item->id, [
            'description' => (string) $item->description,
            'amount_due'  => (float) $item->amount_due,
            'activity_id' => $activity_id,
            'reason'      => $reason,
        ], $member_id);
        return 'removed';
    }

    /**
     * The concrete avm_activities row currently active for a given activity
     * *type* name (Kamp/Congres/Contributie/...) — "current" meaning most
     * recent by year. Used only to default the review queue's initial
     * suggestion to a specific activity when the bank description merely
     * names a type ("KAMP EN CONTRIBUTIE"); the treasurer's own row picks
     * the exact activity directly (see get_member_fee_detail_for_activity()),
     * so this heuristic never runs once a human has made a choice.
     *
     * A type that's barely ever used (e.g. "Feest", last seen in 2008)
     * still has a "most recent" row by year, but surfacing a decades-old
     * activity as a live suggestion is wrong — it previously caused a
     * phantom €0 row for every "...Feest..." bank description (e.g. a
     * jubileum congres description mentioning "Feest" in passing), because
     * that stale activity isn't even in the review queue's recent-
     * activities dropdown. A type is only "current" when it had an
     * activity within the last 5 years.
     */
    public static function get_current_activity_for_type_name(string $type_name): ?object {
        $type = current(array_filter(
            AVPVH_DB::get_activity_types(),
            fn($t) => $t->name === $type_name
        ));
        if (!$type) {
            return null;
        }
        $activity = AVPVH_DB::get_current_activity((int) $type->id);
        if ($activity && (int) $activity->year < (int) current_time('Y') - 5) {
            return null;
        }
        return $activity;
    }

    /**
     * Everything the review queue's per-row line shows for one member
     * against one specific, treasurer-chosen activity: amount still open,
     * the rate category or nights/dates fragment, earlier-payment links
     * when nothing remains, and an estimated-amount warning. Shared between
     * the initial page render and the AJAX endpoint that refreshes this
     * when the treasurer swaps the selected member or activity on an
     * already-rendered row — one source of truth for both so they can
     * never drift out of sync. A direct member+activity match (rather than
     * the old member+type "current item" guess) is unambiguous even when a
     * member has two open items of the same type across different years.
     */
    public static function get_member_fee_detail_for_activity(int $member_id, int $activity_id): array {
        global $wpdb;
        $member = AVPVH_DB::get_member($member_id);
        $detail = [
            'share' => 0.0,
            'fragments_html' => '',
            'estimated_text' => '',
            'estimated_warning' => false,
            'found' => false,
        ];
        if (!$member || !$activity_id) {
            return $detail;
        }
        $item = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND activity_id = %d AND status = 'open' LIMIT 1",
            $member_id, $activity_id
        ));
        if (!$item) {
            // A registered one-off activity (Weekend/Feest/...) can have no
            // fee item yet because its participant list is being built from
            // confirmed payments. That must not hide member status or the
            // activity's configured payment schedule. If a rate applies,
            // expose it as a known suggested amount; confirmation will then
            // create the participation and paid fee item for this activity.
            $activity = AVPVH_DB::get_activity($activity_id);
            $fragments = [];
            if (!empty($member->is_student)) {
                $fragments[] = 'scholier/student';
            }
            $requires_generated_fee = $activity
                && isset(self::activity_fee_type_map()[$activity->type_name]);
            if ($activity && !$requires_generated_fee) {
                $reference_date = $activity->start_date
                    ?: ((int) ($activity->year ?? current_time('Y'))) . '-01-01';
                $computed = AVBK_Fee_Generation::compute_activity_rate($member, $activity, 1, $reference_date);
                if ($computed) {
                    $detail['found'] = true;
                    $detail['share'] = (float) $computed['amount'];
                    if ($computed['rate']->label !== '') {
                        $fragments[] = 'tariefcategorie: ' . esc_html($computed['rate']->label);
                    }
                    if ($computed['is_estimated']) {
                        $reason = $computed['reason'] ?: 'Geschat bedrag.';
                        $detail['estimated_warning'] = !str_starts_with($reason, 'Alleen geboortejaar ');
                        $detail['estimated_text'] = ($detail['estimated_warning'] ? "\u{26A0} " : '') . $reason;
                    }
                }
            }
            $detail['fragments_html'] = implode(' &middot; ', $fragments);
            return $detail;
        }
        $detail['found'] = true;
        $paid = isset($item->paid) ? (float) $item->paid : self::get_fee_item_paid((int) $item->id);
        $detail['share'] = self::get_fee_item_remaining($item);
        if (!empty($item->is_estimated)) {
            $reason = $item->estimate_reason ?: 'Geschat bedrag.';
            $detail['estimated_warning'] = !str_starts_with($reason, 'Alleen geboortejaar ');
            $detail['estimated_text'] = ($detail['estimated_warning'] ? "\u{26A0} " : '') . $reason;
        }

        $fragments = [];
        if ($item->type === 'contribution') {
            // Show the category that actually selected the amount, not the
            // member's derived age. Labels belong to the activity's payment
            // schedule and may be anything the treasurer configured.
            $activity = AVPVH_DB::get_activity($activity_id);
            $year = (int) ($item->year ?: ($activity->year ?? current_time('Y')));
            $computed = $activity
                ? AVBK_Fee_Generation::compute_activity_rate($member, $activity, 1, "$year-01-01")
                : null;
            if ($computed && $computed['rate']->label !== '') {
                $fragments[] = 'tariefcategorie: ' . esc_html($computed['rate']->label);
            }
        } elseif ($item->type === 'camp') {
            $participation = AVPVH_DB::get_participation($member_id, $activity_id);
            if ($participation && $participation->nights) {
                $activity = AVPVH_DB::get_activity($activity_id);
                $computed = $activity
                    ? AVBK_Fee_Generation::compute_activity_rate(
                        $member,
                        $activity,
                        (int) $participation->nights,
                        $activity->start_date ?: current_time('Y-m-d')
                    )
                    : null;
                if ($computed && $computed['rate']->label !== '') {
                    $fragments[] = 'tariefcategorie: ' . esc_html($computed['rate']->label);
                }
                $nights_parts = [(int) $participation->nights . ' nacht' . ((int) $participation->nights === 1 ? '' : 'en')];
                // Actual dates present (not just the night count) — same
                // "non-empty status = present" rule the Kampdeelname list
                // itself uses for "Dagen aanwezig".
                $days = AVPVH_DB::get_participation_days((int) $participation->id);
                $present_dates = array_keys(array_filter($days, fn($status) => $status !== ''));
                sort($present_dates);
                if ($present_dates) {
                    $nights_parts[] = esc_html(wp_date('D d M', strtotime(reset($present_dates))))
                        . '&ndash;' . esc_html(wp_date('D d M', strtotime(end($present_dates))));
                }
                $nights_edit_url = add_query_arg([
                    'page' => 'avpvh-activity-participation-detail',
                    'activity_id' => $activity_id,
                    'id' => (int) $participation->id,
                ], admin_url('admin.php'));
                // The nights/dates themselves are the click target — no
                // separate "wijzig overnachtingen" link cluttering every
                // row (there's a one-time hint above the queue instead).
                $fragments[] = '<a href="' . esc_url($nights_edit_url) . '" target="_blank">inschrijving: ' . implode(', ', $nights_parts) . '</a>';
            }
        }
        if ($detail['share'] > 0.005 && $paid <= 0.005) {
            $fragments[] = 'openstaand v&oacute;&oacute;r deze betaling: &euro; '
                . esc_html(number_format($detail['share'], 2, ',', '.'));
        }
        if ($paid > 0.005) {
            $payment_links = [];
            foreach (self::get_payments_for_fee_item((int) $item->id) as $payment) {
                $transaction_url = add_query_arg(
                    ['page' => 'avbk-transactions', 'show_all_years' => '1'],
                    admin_url('admin.php')
                ) . '#tx-' . (int) $payment->transaction_id;
                $import_source = !empty($payment->import_batch_id)
                    ? ' · import #' . (int) $payment->import_batch_id
                        . (!empty($payment->import_filename) ? ': ' . esc_html($payment->import_filename) : '')
                    : '';
                $payment_links[] = '<a href="' . esc_url($transaction_url) . '">transactie #'
                    . (int) $payment->transaction_id . ' van '
                    . esc_html(wp_date('d-m-Y', strtotime($payment->transaction_date)))
                    . ' (&euro; ' . esc_html(number_format((float) $payment->allocated_amount, 2, ',', '.'))
                    . $import_source . ')</a>';
            }
            if ($payment_links) {
                if ($detail['share'] <= 0.005) {
                    $fragments[] = '<strong>al betaald</strong> via ' . implode(', ', $payment_links);
                } else {
                    $fragments[] = '<strong>eerder &euro; '
                        . esc_html(number_format($paid, 2, ',', '.'))
                        . ' betaald</strong> via ' . implode(', ', $payment_links)
                        . '; nog open &euro; ' . esc_html(number_format($detail['share'], 2, ',', '.'));
                }
            }
        }
        // Each fragment is already safe (plain text, escaped dynamic text,
        // or hand-built links with escaped URLs/labels) — esc_html-ing the
        // joined result here would double-encode/strip it.
        $detail['fragments_html'] = implode(' &middot; ', $fragments);
        return $detail;
    }

    /**
     * Same shape as get_member_fee_detail_for_activity(), for a review-queue
     * row picking a category with no tarieventabel at all (Weekend, Drank,
     * Overig, ...) — there's no fee_item/rate to compute a bedrag from, but
     * the treasurer typing one in by hand can still benefit from knowing
     * the member is a scholier/student, same as they'd see for Contributie.
     * 'share'/'found' stay at their empty defaults; only 'fragments_html'
     * is ever populated here.
     */
    public static function get_member_status_detail(int $member_id): array {
        $detail = ['share' => 0.0, 'fragments_html' => '', 'estimated_text' => '', 'estimated_warning' => false, 'found' => false];
        $member = AVPVH_DB::get_member($member_id);
        if ($member && !empty($member->is_student)) {
            $detail['fragments_html'] = 'scholier/student';
        }
        return $detail;
    }

    /**
     * Insert or update the member's contribution fee item for $year. Returns
     * the fee_item id. An $estimate_reason marks the amount as estimated.
     * A new item, or a changed amount, goes into the logboek with $context
     * (what the amount was based on) and the estimate.
     */
    public static function upsert_contribution_fee_item(int $member_id, int $year, float $amount, string $description, string $estimate_reason = '', int $activity_id = 0, array $context = []): int {
        global $wpdb;
        $is_estimated = $estimate_reason !== '';
        $context += $is_estimated ? ['estimate' => $estimate_reason] : [];
        $existing = self::get_contribution_fee_item($member_id, $year);
        $data = [
            'amount_due'      => $amount,
            'description'     => $description,
            'is_estimated'    => (int) $is_estimated,
            'estimate_reason' => $estimate_reason,
        ];
        if ($activity_id > 0) {
            // Review-queue activity choices use the concrete activity id;
            // without this link their AJAX amount lookup cannot find an
            // otherwise perfectly valid contribution fee item.
            $data['activity_id'] = $activity_id;
        }
        if ($existing) {
            if ($existing->status === 'open') {
                $wpdb->update(
                    "{$wpdb->prefix}avb_fee_items",
                    $data,
                    ['id' => $existing->id]
                );
                self::audit_recalculated_amount($existing, $amount, $description, $context);
            }
            return (int) $existing->id;
        }
        $wpdb->insert("{$wpdb->prefix}avb_fee_items", [
            'member_id'       => $member_id,
            'type'            => 'contribution',
            'year'            => $year,
        ] + $data);
        $fee_item_id = (int) $wpdb->insert_id;
        self::audit_generated_fee_item($fee_item_id, $member_id, $amount, $description, $context);
        return $fee_item_id;
    }

    /**
     * Insert or update the member's camp fee item, kept current as
     * attendance/nights change. Returns the fee_item id. An $estimate_reason
     * marks the amount as estimated. A new item, or a changed amount, goes
     * into the logboek with $context (e.g. nights) and the estimate.
     */
    public static function upsert_camp_fee_item(int $member_id, int $activity_id, float $amount, string $description, string $estimate_reason = '', array $context = []): int {
        global $wpdb;
        $is_estimated = $estimate_reason !== '';
        $context += $is_estimated ? ['estimate' => $estimate_reason] : [];
        $existing = self::get_camp_fee_item($member_id, $activity_id);
        if ($existing) {
            if ($existing->status === 'open') {
                $wpdb->update(
                    "{$wpdb->prefix}avb_fee_items",
                    ['amount_due' => $amount, 'description' => $description, 'is_estimated' => (int) $is_estimated, 'estimate_reason' => $estimate_reason],
                    ['id' => $existing->id]
                );
                self::audit_recalculated_amount($existing, $amount, $description, $context);
            }
            return (int) $existing->id;
        }
        $wpdb->insert("{$wpdb->prefix}avb_fee_items", [
            'member_id'       => $member_id,
            'type'            => 'camp',
            'activity_id'     => $activity_id,
            'description'     => $description,
            'amount_due'      => $amount,
            'is_estimated'    => (int) $is_estimated,
            'estimate_reason' => $estimate_reason,
        ]);
        $fee_item_id = (int) $wpdb->insert_id;
        self::audit_generated_fee_item($fee_item_id, $member_id, $amount, $description, $context + ['activity_id' => $activity_id]);
        return $fee_item_id;
    }

    /**
     * Logboek entry for an automatically recalculated fee whose amount
     * changed: old and new amount, what it is now based on, and which
     * hook recalculated it. Nothing when the amount stayed the same.
     */
    private static function audit_recalculated_amount(object $before, float $amount, string $description, array $context): void {
        $old = (float) $before->amount_due;
        if (abs($old - $amount) <= 0.005) {
            return;
        }
        $details = ['amount_due' => [$old, round($amount, 2)], 'description' => $description];
        if ((string) $before->description !== $description) {
            $details['was'] = (string) $before->description;
        }
        self::audit('fee_item.amount', 'fee_item', (int) $before->id, $details + $context + self::recalculation_trigger(), (int) $before->member_id);
    }

    /** Logboek entry for a fee the plugin generated itself. */
    private static function audit_generated_fee_item(int $fee_item_id, int $member_id, float $amount, string $description, array $context): void {
        if ($fee_item_id > 0) {
            self::audit('fee_item.created', 'fee_item', $fee_item_id, ['amount_due' => round($amount, 2), 'description' => $description] + $context + self::recalculation_trigger(), $member_id);
        }
    }

    /** What started a recalculation, in words, e.g. a saved participation or the daily contribution run. */
    private static function recalculation_trigger(): array {
        $hook = function_exists('current_filter') ? (string) current_filter() : '';
        $known = [
            'avpvh_activity_participation_saved'       => 'deelname opgeslagen',
            'avpvh_mbrs_member_changed'                => 'ledengegevens gewijzigd',
            'avbk_generate_contribution_fees'          => 'dagelijkse contributieronde',
            'admin_post_avbk_generate_contribution_fees_now' => 'contributie genereren/bijwerken',
            'admin_post_avbk_generate_camp_fees_now'   => 'kampbijdragen genereren/bijwerken',
        ];
        if ($hook === '') {
            return [];
        }
        return ['via' => $known[$hook] ?? $hook];
    }

    /**
     * A one-off charge outside the recurring contribution/camp system —
     * drank, eten, boek, t-shirt, or anything else the treasurer notices on
     * a bank transaction. Unlike upsert_contribution_fee_item()/
     * upsert_camp_fee_item(), this always inserts a new row rather than
     * updating an existing one: two "Drank" charges for the same member
     * are two real, separate charges, never a correction of each other.
     */
    /**
     * An existing open "other" fee item for this exact charge, if one is
     * already on file — checked by confirm_transaction() before creating
     * a new one (see create_other_fee_item()). Without this, confirming
     * a payment against a Drank/Eten/Weekend/...-type activity (never
     * auto-generated, so always arrives here) that the member already
     * had an open regel for silently created a second, duplicate regel
     * instead of settling the existing one (incident 2026-10-08: a
     * Drankrekening Kamp paid this way, leaving the real original regel
     * still open while a brand-new €0-paid duplicate took the payment).
     * Scoped by activity_id when one is given (a specific dated
     * activity — e.g. "Drankrekening Kamp 2026"); otherwise by category
     * (a bare type name with no dated activity attached at all).
     */
    public static function get_open_other_fee_item(int $member_id, string $category, int $activity_id = 0): ?object {
        global $wpdb;
        if ($activity_id) {
            // Any type, not just 'other': an activity like "Drankrekening
            // Kamp" can already have an open regel created a different
            // way entirely (e.g. upsert_event_fee_item(), type='event')
            // before anyone ever confirms a payment against it here —
            // that's still the one real charge to settle, not a reason
            // to create a second one alongside it.
            return $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND activity_id = %d AND status = 'open' ORDER BY id ASC LIMIT 1",
                $member_id, $activity_id
            )) ?: null;
        }

        $category_aliases = [
            'T-shirt' => ['tshirt', 'T-shirt'],
            'tshirt'  => ['tshirt', 'T-shirt'],
            'Boek'    => ['book', 'Boek'],
            'book'    => ['book', 'Boek'],
        ];
        $cats = $category_aliases[$category] ?? [$category];
        $placeholders = implode(',', array_fill(0, count($cats), '%s'));

        // $placeholders is a generated run of %s, one per entry in $cats,
        // filled in by the prepare() call below — phpcs can't count the
        // placeholders in a dynamically built string, hence the false
        // "incorrect number of replacements" and "unfinished prepare" flags.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND activity_id IS NULL AND category IN ({$placeholders}) AND status = 'open' ORDER BY id ASC LIMIT 1",
            $member_id, ...$cats
        )) ?: null;
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function get_open_tshirt_fee_item(int $member_id): ?object {
        return self::get_open_other_fee_item($member_id, 'tshirt');
    }

    /** Logboek entry, see AVBK_Audit; a no-op where the audit class isn't loaded (tests, early boot). */
    private static function audit(string $action, string $object_type, int $object_id, array $details = [], ?int $member_id = null): void {
        if (class_exists('AVBK_Audit')) {
            AVBK_Audit::log($action, $object_type, $object_id, $details, $member_id);
        }
    }

    /** The allocations of a transaction as [fee item, member, amount] lists, for a logboek snapshot. */
    private static function allocation_snapshot(int $transaction_id): array {
        return array_map(
            static fn($a) => ['fee_item_id' => (int) $a->fee_item_id, 'member_id' => (int) $a->member_id, 'amount' => (float) $a->amount],
            self::get_allocations_for_transaction($transaction_id)
        );
    }

    public static function get_open_book_fee_item(int $member_id): ?object {
        return self::get_open_other_fee_item($member_id, 'book');
    }

    public static function create_other_fee_item(int $member_id, string $category, string $description, float $amount, int $activity_id = 0): int {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avb_fee_items", [
            'member_id'   => $member_id,
            'type'        => 'other',
            'category'    => $category,
            'description' => $description !== '' ? "{$category} ({$description})" : $category,
            'amount_due'  => $amount,
            'activity_id' => $activity_id ?: null,
        ]);
        $fee_item_id = (int) $wpdb->insert_id;
        if ($fee_item_id) {
            self::audit('fee_item.created', 'fee_item', $fee_item_id, ['category' => $category, 'amount_due' => round($amount, 2), 'activity_id' => $activity_id ?: null], $member_id);
        }
        return $fee_item_id;
    }

    /**
     * Which activity-type names (from AVPVH_DB::get_activity_types(), the
     * same admin-editable list an activity's own type uses) correspond to
     * an existing, already-generated fee item (avb_fee_items.type) versus
     * a one-off category (Drank/Eten/Overig/...) that gets a brand new fee
     * item created on the spot. The review queue's own rows match a
     * specific activity directly (see get_member_fee_detail_for_activity())
     * and no longer need this map for that; it's still used to (a) resolve
     * an initial suggestion's bare type name ("KAMP EN CONTRIBUTIE") to a
     * concrete current activity, and (b) AVBK_Import::apply_payment()'s
     * fully-automatic bank-import path, which only ever has a guessed type
     * list to prioritize against, never a human-picked activity.
     */
    public static function activity_fee_type_map(): array {
        return ['Contributie' => 'contribution', 'Kamp' => 'camp', 'Congres' => 'event'];
    }

    /** Admin member-detail link used throughout bookkeeping. */
    public static function member_edit_url(int $member_id): string {
        return $member_id ? add_query_arg([
            'page' => 'avpvh-member-detail',
            'id'   => $member_id,
        ], admin_url('admin.php')) : '';
    }

    /**
     * Members who can plausibly appear as a payer on a bank transaction —
     * active members plus visitors (bezoekers), who pay one-off camp/event
     * fees but aren't full members and so are excluded from the yearly
     * contribution generation. Excludes only 'inactive' (former members).
     * AVPVH_DB::get_members()'s status filter is a single exact match, not
     * an IN-list, so this fetches both and merges/re-sorts in PHP.
     */
    public static function get_payable_members(): array {
        // Includes 'inactive' (ex-lid) too — an ex-lid very much needs to be
        // selectable for a reünie/jubileum-achtige activiteit, even though
        // they're not billed for ongoing contributie/kamp. Excluding them
        // here isn't "safe by default", it just makes an ex-lid's payment
        // impossible to assign at all.
        $members = array_merge(
            AVPVH_DB::get_members(['status' => 'active']),
            AVPVH_DB::get_members(['status' => 'inactive']),
            AVPVH_DB::get_members(['status' => 'visitor'])
        );
        usort($members, fn($a, $b) => strcmp($a->last_name, $b->last_name) ?: strcmp($a->first_name, $b->first_name));
        return $members;
    }

    /**
     * Household candidates for assigning a bank payment.
     *
     * The members plugin normally supplies this through explicit family
     * relations and its current-address lookup. Some migrated address
     * histories contain an old dated row without an end date alongside the
     * undated current address, though. In that case its current-address
     * ordering picks the historical row and silently splits a real family.
     * For payment suggestions, prefer the undated address record and merge
     * those actual housemates into the normal extended household.
     */
    public static function get_payment_household_candidates(int $member_id): array {
        global $wpdb;

        $candidates = [];
        foreach (AVPVH_DB::get_extended_household($member_id) as $member) {
            $candidates[(int) $member->id] = $member;
        }

        $address = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_addresses
             WHERE member_id = %d
               AND (valid_from IS NULL OR valid_from <= %s)
               AND (valid_until IS NULL OR valid_until >= %s)
             ORDER BY (valid_from IS NULL) DESC, valid_from DESC, id DESC
             LIMIT 1",
            $member_id,
            current_time('Y-m-d'),
            current_time('Y-m-d')
        ));
        if (!$address || !$address->street) {
            return array_values($candidates);
        }

        // The addition has its own column since avpvh-members db 2.27.
        $has_addition = property_exists($address, 'house_number_addition');
        $addition_clause = $has_addition ? $wpdb->prepare(' AND LOWER(TRIM(a.house_number_addition)) = LOWER(TRIM(%s))', $address->house_number_addition) : '';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $addition_clause is itself produced by $wpdb->prepare() above, not raw user input; the static analysis can't trace that across the two prepare() calls.
        $member_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT m.id
             FROM {$wpdb->prefix}avm_members m
             JOIN {$wpdb->prefix}avm_addresses a ON a.id = (
                 SELECT a2.id FROM {$wpdb->prefix}avm_addresses a2
                 WHERE a2.member_id = m.id
                   AND (a2.valid_from IS NULL OR a2.valid_from <= %s)
                   AND (a2.valid_until IS NULL OR a2.valid_until >= %s)
                 ORDER BY (a2.valid_from IS NULL) DESC, a2.valid_from DESC, a2.id DESC
                 LIMIT 1
             )
             WHERE m.status IN ('active', 'visitor')
               AND LOWER(TRIM(a.street)) = LOWER(TRIM(%s))
               AND LOWER(TRIM(a.house_number)) = LOWER(TRIM(%s))
               AND LOWER(TRIM(a.postal_code)) = LOWER(TRIM(%s))" . $addition_clause,
            current_time('Y-m-d'),
            current_time('Y-m-d'),
            $address->street,
            $address->house_number,
            $address->postal_code
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        foreach ($member_ids as $candidate_id) {
            $candidate = AVPVH_DB::get_member((int) $candidate_id);
            if ($candidate) {
                $candidates[(int) $candidate->id] = $candidate;
            }
        }
        return array_values($candidates);
    }

    /** Every open (non-waived) contribution/camp fee item — AVBK_Fee_Generation::find_stale_fee_items() recomputes each against today's rate table/birth data to catch the "edited after the fee item was generated" class of bug (a birth date fixed, nights corrected — anything other than the one save that already triggers a refresh). */
    public static function get_open_contribution_and_camp_fee_items(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE status = 'open' AND type IN ('contribution', 'camp')"
        ) ?: [];
    }

    public static function get_fee_item(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE id = %d", $id
        )) ?: null;
    }

    /** Calendar/book year for any fee item, including event/other rows whose own year column is null. */
    public static function fee_item_book_year(object $item): int {
        if (!empty($item->year)) {
            return (int) $item->year;
        }
        if (!empty($item->activity_id)) {
            $activity = AVPVH_DB::get_activity((int) $item->activity_id);
            if ($activity && !empty($activity->year)) {
                return (int) $activity->year;
            }
        }
        return !empty($item->created_at) ? (int) wp_date('Y', strtotime($item->created_at)) : 0;
    }

    public static function get_fee_items_for_member(int $member_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d ORDER BY year DESC, created_at DESC",
            $member_id
        )) ?: [];
    }

    /**
     * Contribution fee items of $member_ids (all years, or only $year), each
     * with ->paid (allocated so far) and ->paid_date (date of the latest
     * paying transaction, or null). Ordered newest year first.
     *
     * @param int[] $member_ids
     * @return object[]
     */
    public static function get_contribution_items_with_payments(array $member_ids, ?int $year = null): array {
        global $wpdb;
        $member_ids = array_values(array_filter(array_map('intval', $member_ids)));
        if (!$member_ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($member_ids), '%d'));
        $year_sql = $year === null ? '' : ' AND f.year = %d';
        $params = $year === null ? $member_ids : [...$member_ids, $year];
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in and $year_sql only hold placeholders
        return $wpdb->get_results($wpdb->prepare(
            "SELECT f.id, f.member_id, f.year, f.amount_due, f.status,
                    COALESCE(SUM(a.amount), 0) AS paid, MAX(t.transaction_date) AS paid_date
             FROM {$wpdb->prefix}avb_fee_items f
             LEFT JOIN {$wpdb->prefix}avb_transaction_allocations a ON a.fee_item_id = f.id
             LEFT JOIN {$wpdb->prefix}avb_transactions t ON t.id = a.transaction_id
             WHERE f.type = 'contribution' AND f.member_id IN ($in)$year_sql
             GROUP BY f.id
             ORDER BY f.year DESC, f.id ASC",
            ...$params
        )) ?: [];
        // phpcs:enable
    }

    /** Open fee items for a member, oldest first — the FIFO allocation order. */
    public static function get_open_fee_items_for_member(int $member_id): array {
        global $wpdb;
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items
             WHERE member_id = %d AND status = 'open'
             ORDER BY COALESCE(year, 0) ASC, created_at ASC",
            $member_id
        )) ?: [];
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        return $closed_through_year
            ? array_values(array_filter($items, fn($item) => self::fee_item_book_year($item) > $closed_through_year))
            : $items;
    }

    /**
     * Open fee items that still have something left to pay — for the review
     * queue's pickers. status 'open' only means "not waived": a fully paid
     * item (or one with amount_due 0) stays 'open', since paid-ness is
     * derived from allocations rather than stored.
     */
    public static function get_payable_fee_items_for_member(int $member_id): array {
        return array_values(array_filter(
            self::get_open_fee_items_for_member($member_id),
            fn($item) => self::get_fee_item_remaining($item) > 0.005
        ));
    }

    public static function waive_fee_item(int $id): void {
        global $wpdb;
        $before = self::get_fee_item($id);
        $wpdb->update("{$wpdb->prefix}avb_fee_items", ['status' => 'waived'], ['id' => $id]);
        if ($before && $before->status !== 'waived') {
            self::audit('fee_item.waived', 'fee_item', $id, ['status' => [$before->status, 'waived'], 'amount_due' => (float) $before->amount_due, 'description' => (string) $before->description], (int) $before->member_id);
        }
    }

    /** Records that the "overpaid, now treated as a donation" courtesy e-mail actually went out for this fee item — see AVBK_Admin::maybe_send_donation_emails(). */
    public static function mark_donation_email_sent(int $fee_item_id): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_fee_items", ['donation_email_sent_at' => current_time('mysql')], ['id' => $fee_item_id]);
    }

    /**
     * The fee item "Markeer rest als schenking" (review-queue.js) just
     * created for $member_id in this very confirm — created_other_fee_item()
     * doesn't hand its new id back up through confirm_transaction(), so
     * this looks it up the same way a human would recognize it: the
     * newest "Anders (Schenking)" row for this member, created moments
     * ago. Null if nothing matches (e.g. confirm_transaction() silently
     * dropped the row for some other reason) — caller just skips the mail.
     */
    public static function find_recent_donation_fee_item(int $member_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items
             WHERE member_id = %d AND description = 'Anders (Schenking)' AND created_at >= %s
             ORDER BY id DESC LIMIT 1",
            $member_id, gmdate('Y-m-d H:i:s', time() - 60)
        )) ?: null;
    }

    /**
     * Corrects an open fee item's amount — e.g. a registrant who actually
     * booked a cheaper ticket tier (a discount kenmerk/rate exists for
     * *new* fee items, see get_rate_for_flags(), but doesn't retroactively
     * touch one already created). Only ever a manual, explicit treasurer
     * correction, same spirit as "Kwijtschelden" (waive) but for a
     * different amount rather than zero.
     */
    public static function update_fee_item_amount(int $id, float $amount): void {
        global $wpdb;
        $before = self::get_fee_item($id);
        $new_amount = max(0, round($amount, 2));
        $wpdb->update("{$wpdb->prefix}avb_fee_items", ['amount_due' => $new_amount], ['id' => $id]);
        if ($before && abs((float) $before->amount_due - $new_amount) > 0.005) {
            self::audit('fee_item.amount', 'fee_item', $id, ['amount_due' => [(float) $before->amount_due, $new_amount], 'description' => (string) $before->description], (int) $before->member_id);
        }
    }

    /** Amount already allocated (paid) towards a single fee item. */
    public static function get_fee_item_paid(int $fee_item_id): float {
        global $wpdb;
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}avb_transaction_allocations WHERE fee_item_id = %d",
            $fee_item_id
        ));
    }

    /**
     * A fee item's outstanding balance: 0 for a waived item (regardless of
     * amount_due/paid — see get_member_balance()'s original handling of
     * this, the one caller among the ~10 duplicates of this formula that
     * actually checked waived status), otherwise amount_due minus what's
     * been paid. Pass an object that already carries a numeric ->paid
     * (e.g. from get_member_balance()'s own JOIN) to skip a fresh query;
     * without one, get_fee_item_paid() is called for you.
     */
    public static function get_fee_item_remaining(object $fee_item): float {
        if (($fee_item->status ?? '') === 'waived') {
            return 0.0;
        }
        $paid = isset($fee_item->paid) ? (float) $fee_item->paid : self::get_fee_item_paid((int) $fee_item->id);
        return round((float) $fee_item->amount_due - $paid, 2);
    }

    /** Earlier transactions that already paid a fee item, for the review queue's explanatory hotlinks when the remaining amount is zero. */
    public static function get_payments_for_fee_item(int $fee_item_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.transaction_id, a.amount AS allocated_amount, t.transaction_date,
                    t.import_batch_id, b.filename AS import_filename
             FROM {$wpdb->prefix}avb_transaction_allocations a
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = a.transaction_id
             LEFT JOIN {$wpdb->prefix}avb_import_batches b ON b.id = t.import_batch_id
             WHERE a.fee_item_id = %d
             ORDER BY t.transaction_date ASC, t.id ASC",
            $fee_item_id
        )) ?: [];
    }

    // -------------------------------------------------------------------
    // Credit (teveel betaald, nog te verrekenen)
    // -------------------------------------------------------------------

    /**
     * Incoming transactions this member paid (one of the known co-owners
     * of the paying IBAN — avb_known_ibans) with money left over after the
     * normal allocation — a real overpayment (e.g. one bank transfer that
     * happened to be €70 more than what was open at the time), not
     * otherwise modeled as a reusable balance anywhere in this codebase
     * (see allocate_to_open_items()'s own docblock in class-import.php).
     *
     * Ownership follows the money, not who happened to benefit from it: a
     * transaction paid from one shared household account for several
     * members at once (e.g. "Garmt: Contributie 2026, <huisgenoot>: Kamp
     * ...") is credit for whoever co-owns that account, even one who got
     * nothing allocated from it themselves — never for a housemate who
     * merely had an item paid off but doesn't co-own the paying IBAN. Only
     * a co-owner (or the treasurer, via settle_credit_selection()'s own
     * can_manage() check) can ever apply() this money anywhere — see
     * apply_credit(), which re-derives "available" from this same method.
     * "Co-owns" here means avb_known_ibans.confirmed = 1 — see
     * remember_iban()'s own docblock for why a split-payment sighting
     * alone (every member in that split gets remembered, for future
     * auto-match suggestions) must not by itself qualify as ownership
     * (incident 2026-10-18: a member whose own item was settled out of a
     * family transfer could otherwise also see, and apply(), that
     * family's unrelated left-over balance on the very same transaction).
     *
     * Only a confirmed ('matched') transaction counts — an unreviewed bank
     * row isn't a real credit yet. apply_credit() re-checks the live
     * remaining amount on every call, so whoever applies part of a shared
     * credit first simply shrinks what the other co-owners still see
     * available; nothing here reserves a per-owner share up front.
     *
     * Transactions in a closed year (avbk_closed_through_year) don't count:
     * a closed year is settled, so its leftovers are neither shown nor
     * spent. That's a deliberate choice for now; what happens to such a
     * leftover is decided outside the bookkeeping.
     *
     * Credit paid back to the member (a refund with this transaction as
     * credit_transaction_id, see AVBK_Refunds::add_credit()) is gone too.
     *
     * Each row gets a `credit` property: the still-unallocated remainder.
     */
    public static function get_credit_transactions_for_member(int $member_id): array {
        global $wpdb;
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.transaction_date, t.amount, t.description, t.counterparty_name, t.counterparty_iban,
                    COALESCE(SUM(a.amount), 0) AS allocated_total,
                    (SELECT COALESCE(SUM(r.amount), 0) FROM {$wpdb->prefix}avb_refunds r WHERE r.credit_transaction_id = t.id) AS refunded_total
             FROM {$wpdb->prefix}avb_transactions t
             LEFT JOIN {$wpdb->prefix}avb_transaction_allocations a ON a.transaction_id = t.id
             WHERE t.direction = 'in'
               AND t.status = 'matched'
               AND t.counterparty_iban != ''
               AND YEAR(t.transaction_date) > %d
               AND EXISTS (
                   SELECT 1 FROM {$wpdb->prefix}avb_known_ibans k
                   WHERE k.iban = t.counterparty_iban AND k.member_id = %d AND k.confirmed = 1
               )
             GROUP BY t.id
             HAVING allocated_total + refunded_total < t.amount - 0.005
             ORDER BY t.transaction_date ASC, t.id ASC",
            $closed_through_year,
            $member_id
        )) ?: [];
        foreach ($rows as $row) {
            $row->credit = round((float) $row->amount - (float) $row->allocated_total - (float) $row->refunded_total, 2);
            // A joint ("en/of") account's leftover shows up this same way for
            // every co-owner — allocated_total above sums every allocation on
            // this transaction regardless of whose, so it's already one
            // shared, correctly-shrinking pot rather than separately-tracked
            // per-owner copies; this is only who else currently sees it too,
            // for callers that want to warn before letting someone spend it.
            // Confirmed owners only (same condition this method's own WHERE
            // uses) — an unconfirmed avb_known_ibans row (e.g. a housemate's
            // contribution that CAN be matched from a parent's account) does
            // not make that housemate a co-owner who'd independently see
            // this credit too.
            $row->shared_with_ids = array_values(array_diff(
                self::get_confirmed_member_ids_by_iban((string) $row->counterparty_iban),
                [$member_id]
            ));
        }
        return $rows;
    }

    public static function get_total_credit_for_member(int $member_id): float {
        return round(array_sum(array_map(fn($row) => $row->credit, self::get_credit_transactions_for_member($member_id))), 2);
    }

    /**
     * Applies part (or all) of a member's own leftover credit — see
     * get_credit_transactions_for_member() — to an open fee item of theirs
     * or of someone in their own household (AVPVH_DB::get_extended_household()
     * — the same "Betaal ook voor"/camp-fee household boundary used
     * everywhere else a member can act on a housemate's behalf, e.g. paying
     * a partner's camp fee). Just an ordinary allocate() against the
     * original transaction, dated whenever this is called rather than when
     * that transaction first came in, still attributed to the credit's own
     * owner (not the fee item's) so it's traceable whose leftover payment
     * this was. Re-validates both sides itself (available credit, household
     * membership, remaining due) rather than trusting the caller's numbers,
     * since both self-service (the member) and the treasurer can reach this.
     *
     * @return int The new allocation id, or 0 if the request doesn't check
     *     out (fee item outside the credit owner's household, amount
     *     exceeds what either side actually has).
     */
    public static function apply_credit(int $transaction_id, int $fee_item_id, int $member_id, float $amount, bool $in_transaction = false): int {
        $amount = round($amount, 2);
        if ($amount <= 0.005) {
            return 0;
        }
        global $wpdb;
        $started = $in_transaction ? $wpdb->query('SAVEPOINT avbk_apply_credit') : $wpdb->query('START TRANSACTION');
        if ($started === false) {
            return 0;
        }
        try {
            // Lock shared bank credit, including joint account holders, then the target.
            foreach (['avb_transactions' => $transaction_id, 'avb_fee_items' => $fee_item_id] as $table => $id) {
                if ($wpdb->query($wpdb->prepare("SELECT id FROM {$wpdb->prefix}{$table} WHERE id = %d FOR UPDATE", $id)) === false) {
                    throw new \RuntimeException('Kan het tegoed niet vergrendelen.');
                }
            }
            $allocation_id = self::apply_credit_locked($transaction_id, $fee_item_id, $member_id, $amount);
            $committed = $in_transaction ? $wpdb->query('RELEASE SAVEPOINT avbk_apply_credit') : $wpdb->query('COMMIT');
            if ($committed === false) {
                throw new \RuntimeException('Kan het tegoed niet verrekenen.');
            }
            return $allocation_id;
        } catch (\Throwable $e) {
            if ($in_transaction) {
                $wpdb->query('ROLLBACK TO SAVEPOINT avbk_apply_credit');
            } else {
                $wpdb->query('ROLLBACK');
            }
            throw $e;
        }
    }

    private static function apply_credit_locked(int $transaction_id, int $fee_item_id, int $member_id, float $amount): int {
        global $wpdb;
        // Locking reads see current rows even inside a preview's existing snapshot.
        $source = $wpdb->get_row($wpdb->prepare(
            "SELECT t.* FROM {$wpdb->prefix}avb_transactions t
             WHERE t.id = %d AND t.direction = 'in' AND t.status = 'matched'
               AND t.counterparty_iban != '' AND YEAR(t.transaction_date) > %d
               AND EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_known_ibans k
                           WHERE k.iban = t.counterparty_iban AND k.member_id = %d AND k.confirmed = 1)
             FOR UPDATE",
            $transaction_id, (int) get_option('avbk_closed_through_year', 0), $member_id
        ));
        if (!$source) {
            return 0;
        }
        $available = round((float) $source->amount
            - self::locked_amount_total('avb_transaction_allocations', 'transaction_id', $transaction_id)
            - self::locked_amount_total('avb_refunds', 'credit_transaction_id', $transaction_id), 2);
        if ($amount > $available + 0.005) {
            return 0;
        }
        $item = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE id = %d FOR UPDATE", $fee_item_id));
        if (!$item || $item->status !== 'open') {
            return 0;
        }
        $household_ids = array_merge([$member_id], wp_list_pluck(AVPVH_DB::get_extended_household($member_id), 'id'));
        if (!in_array((int) $item->member_id, array_map('intval', $household_ids), true)) {
            return 0;
        }
        $paid = self::locked_amount_total('avb_transaction_allocations', 'fee_item_id', $fee_item_id);
        if ($amount > round((float) $item->amount_due - $paid, 2) + 0.005) {
            return 0;
        }
        return self::allocate($transaction_id, $fee_item_id, $member_id, $amount);
    }

    /** Current allocation/refund amounts; caller holds the source and target row locks. */
    private static function locked_amount_total(string $table, string $column, int $id): float {
        global $wpdb;
        // Table and column are fixed literals at the call sites above.
        $amounts = $wpdb->get_col($wpdb->prepare("SELECT amount FROM {$wpdb->prefix}{$table} WHERE {$column} = %d FOR UPDATE", $id));
        if (($wpdb->last_error ?? '') !== '') {
            throw new \RuntimeException('Kan het actuele saldo niet lezen.');
        }
        return round(array_sum(array_map('floatval', $amounts)), 2);
    }

    /**
     * Same as apply_credit(), but spread automatically across however many
     * of a member's credit transactions it takes (oldest first) rather
     * than the caller having to pick one — the UI only asks "how much of
     * my credit, onto which open item", never "from which old payment".
     *
     * @return float The amount actually applied (may be less than
     *     $amount if available credit or the fee item's remaining due
     *     runs out first).
     */
    public static function apply_credit_fifo(int $member_id, int $fee_item_id, float $amount, bool $in_transaction = false): float {
        $amount = round($amount, 2);
        $applied = 0.0;
        foreach (self::get_credit_transactions_for_member($member_id) as $row) {
            if ($amount - $applied <= 0.005) {
                break;
            }
            $take = min($row->credit, round($amount - $applied, 2));
            if ($take <= 0.005) {
                continue;
            }
            if (self::apply_credit((int) $row->id, $fee_item_id, $member_id, $take, $in_transaction)) {
                $applied = round($applied + $take, 2);
            }
        }
        return $applied;
    }

    /**
     * A member gives up (part of) their own credit instead of verrekening
     * it against an open item — booked as an ordinary, already-paid
     * "Schenking" fee item (via create_other_fee_item()) rather than just
     * discarded, so it stays visible on the member's rekening and counts
     * in overzichten like any other bijdrage, instead of silently
     * disappearing from get_total_credit_for_member().
     *
     * @return float The amount actually donated (capped to available credit).
     */
    public static function donate_credit(int $member_id, float $amount): float {
        $amount = min(round($amount, 2), self::get_total_credit_for_member($member_id));
        if ($amount <= 0.005) {
            return 0.0;
        }
        $fee_item_id = self::create_other_fee_item($member_id, 'Schenking', '', $amount);
        $donated = self::apply_credit_fifo($member_id, $fee_item_id, $amount);
        self::audit('credit.donated', 'fee_item', $fee_item_id, ['amount' => $donated], $member_id);
        return $donated;
    }

    /** Running total of all credit ever donated via donate_credit(), across all members, all years. */
    public static function get_total_donations(): float {
        global $wpdb;
        return round((float) $wpdb->get_var(
            "SELECT COALESCE(SUM(amount_due), 0) FROM {$wpdb->prefix}avb_fee_items WHERE category = 'Schenking'"
        ), 2);
    }

    /** Preserve the original form timestamp for a sheet-imported attendee. */
    public static function save_sheet_participation_meta(
        int $activity_id,
        int $member_id,
        ?string $registered_at,
        string $source_timestamp = ''
    ): void {
        global $wpdb;
        if ($activity_id <= 0 || $member_id <= 0 || ($registered_at === null && $source_timestamp === '')) {
            return;
        }
        $existing = self::get_sheet_participation_meta($activity_id, $member_id);
        if ($existing && $existing->registered_at && (!$registered_at || $registered_at >= $existing->registered_at)) {
            return; // keep the first/original registration when a later duplicate row appears
        }
        $data = [
            'activity_id'      => $activity_id,
            'member_id'        => $member_id,
            'registered_at'    => $registered_at,
            'source_timestamp' => mb_substr($source_timestamp, 0, 100),
        ];
        if ($existing) {
            $wpdb->update(
                "{$wpdb->prefix}avb_sheet_participation_meta",
                $data,
                ['id' => (int) $existing->id],
                ['%d', '%d', '%s', '%s'],
                ['%d']
            );
            return;
        }
        $wpdb->insert(
            "{$wpdb->prefix}avb_sheet_participation_meta",
            $data,
            ['%d', '%d', '%s', '%s']
        );
    }

    /**
     * Records the diet/notes value the importer itself just wrote, so the
     * next import can tell its own earlier write apart from a manual edit
     * made since (see AVBK_Sheet_Import::import()). Unlike
     * save_sheet_participation_meta()'s registered_at, which deliberately
     * keeps the first value, this snapshot must track the latest accepted
     * write or a real manual edit would look unchanged forever.
     *
     * $diet/$notes is null when that field was held back as a conflict
     * instead of applied — the snapshot then deliberately stays exactly as
     * it was, so the same conflict keeps surfacing on every later import
     * until someone explicitly accepts the sheet's value.
     */
    public static function update_sheet_participation_snapshot(int $activity_id, int $member_id, ?string $diet, ?string $notes): void {
        global $wpdb;
        if ($diet === null && $notes === null) {
            return;
        }
        $existing = self::get_sheet_participation_meta($activity_id, $member_id);
        $data = [];
        $formats = [];
        if ($diet !== null) {
            $data['last_diet'] = $diet;
            $formats[] = '%s';
        }
        if ($notes !== null) {
            $data['last_notes'] = $notes;
            $formats[] = '%s';
        }
        if ($existing) {
            $wpdb->update("{$wpdb->prefix}avb_sheet_participation_meta", $data, ['id' => (int) $existing->id], $formats, ['%d']);
            return;
        }
        $wpdb->insert(
            "{$wpdb->prefix}avb_sheet_participation_meta",
            ['activity_id' => $activity_id, 'member_id' => $member_id] + $data,
            array_merge(['%d', '%d'], $formats)
        );
    }

    public static function get_sheet_participation_meta(int $activity_id, int $member_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_sheet_participation_meta
             WHERE activity_id = %d AND member_id = %d",
            $activity_id,
            $member_id
        )) ?: null;
    }

    /** Audit a successfully sent request; failed mail attempts are not marked as sent. */
    public static function log_payment_request(int $fee_item_id, int $member_id, int $activity_id, string $sent_to): void {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avb_payment_requests", [
            'fee_item_id' => $fee_item_id,
            'member_id' => $member_id,
            'activity_id' => $activity_id,
            'sent_to' => $sent_to,
            'sent_by' => get_current_user_id() ?: null,
            'requested_at' => current_time('mysql'),
        ], ['%d', '%d', '%d', '%s', '%d', '%s']);
    }

    public static function get_last_payment_request(int $fee_item_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_payment_requests
             WHERE fee_item_id = %d ORDER BY requested_at DESC, id DESC LIMIT 1",
            $fee_item_id
        )) ?: null;
    }

    /**
     * Full itemized balance for a member: every fee item with due/paid/
     * remaining and ->paid_date (date of the latest paying transaction, or
     * null), plus totals. Computed on read from fee_items + allocations
     * rather than cached, so it can never drift out of sync.
     */
    public static function get_member_balance(int $member_id): array {
        global $wpdb;
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT f.*, COALESCE(SUM(a.amount), 0) AS paid, MAX(t.transaction_date) AS paid_date
             FROM {$wpdb->prefix}avb_fee_items f
             LEFT JOIN {$wpdb->prefix}avb_transaction_allocations a ON a.fee_item_id = f.id
             LEFT JOIN {$wpdb->prefix}avb_transactions t ON t.id = a.transaction_id
             WHERE f.member_id = %d
             GROUP BY f.id
             ORDER BY f.year DESC, f.created_at DESC",
            $member_id
        )) ?: [];

        $total_due = 0.0;
        $total_paid = 0.0;
        foreach ($items as $item) {
            $item->paid = (float) $item->paid;
            $item->remaining = self::get_fee_item_remaining($item);
            if ($item->status !== 'waived') {
                $total_due += (float) $item->amount_due;
                $total_paid += $item->paid;
            }
        }

        return [
            'items'      => $items,
            'total_due'  => round($total_due, 2),
            'total_paid' => round($total_paid, 2),
            'balance'    => round($total_due - $total_paid, 2),
        ];
    }

    /**
     * get_member_balance() with fee items from closed book years dropped —
     * a closed year is by definition fully settled, so it shouldn't still
     * show up as an open item once closed. Same "toon oudere jaren" escape
     * hatch as the transactions/second-approval admin pages: pass
     * $include_closed to get the unfiltered balance back.
     */
    public static function get_member_balance_excluding_closed(int $member_id, bool $include_closed = false): array {
        $balance = self::get_member_balance($member_id);
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        if ($include_closed || !$closed_through_year) {
            return $balance;
        }

        $items = array_values(array_filter(
            $balance['items'],
            fn($item) => self::fee_item_book_year($item) > $closed_through_year
        ));
        $total_due = 0.0;
        $total_paid = 0.0;
        foreach ($items as $item) {
            if ($item->status !== 'waived') {
                $total_due += (float) $item->amount_due;
                $total_paid += $item->paid;
            }
        }
        return [
            'items'      => $items,
            'total_due'  => round($total_due, 2),
            'total_paid' => round($total_paid, 2),
            'balance'    => round($total_due - $total_paid, 2),
        ];
    }

    /**
     * get_member_balance_excluding_closed() bucketed into the current
     * book year vs everything else it still returned — in practice a
     * not-yet-closed previous year, since a genuinely closed year is by
     * definition fully settled and never contributes a nonzero remaining
     * here (see fee_item_book_year()/avbk_closed_through_year). Backs
     * both the Ledenoverzicht list's optional per-year columns and each
     * member's detail-page breakdown; 'items' is the same filtered list
     * get_member_balance_excluding_closed() would return, so callers can
     * further split it into "this year only" for the default (non-toggled)
     * view without a second query.
     */
    public static function get_member_balance_by_year(int $member_id, bool $include_closed = false): array {
        $balance = self::get_member_balance_excluding_closed($member_id, $include_closed);
        $current_year = (int) current_time('Y');
        $current = 0.0;
        $other = 0.0;
        foreach ($balance['items'] as $item) {
            if ($item->status === 'waived') {
                continue;
            }
            if (self::fee_item_book_year($item) === $current_year) {
                $current += (float) $item->remaining;
            } else {
                $other += (float) $item->remaining;
            }
        }
        return [
            'items'   => $balance['items'],
            'current' => round($current, 2),
            'other'   => round($other, 2),
            'total'   => round($current + $other, 2),
        ];
    }

    /**
     * A fee item's description is generated as "{base} ({rate label})" —
     * see AVBK_Fee_Generation — with no separate column for the label, so
     * this splits it back apart for display (a "Tarief" column, distinct
     * from the plain description). Falls back to treating the whole string
     * as the base with no label when there's no trailing "(...)" — always
     * true for older items generated before rate labels existed.
     */
    public static function split_fee_description(string $description): array {
        if (preg_match('/^(.*)\s\(([^)]+)\)$/', $description, $m)) {
            return ['base' => $m[1], 'label' => $m[2]];
        }
        return ['base' => $description, 'label' => ''];
    }

    /**
     * Human "how many" for one fee item — nights for a camp item (a camp
     * fee is nights × day-rate, but nights itself was never stored on the
     * fee item, only used to compute amount_due at generation time — so
     * this looks it up live from the participation record, same source of
     * truth the review queue already uses). Nothing for a flat per-year
     * contribution, which has no natural quantity.
     */
    public static function fee_item_quantity_label(object $item): string {
        if ($item->type === 'camp' && $item->activity_id) {
            $participation = AVPVH_DB::get_participation((int) $item->member_id, (int) $item->activity_id);
            if ($participation && $participation->nights) {
                $n = (int) $participation->nights;
                return $n . ' nacht' . ($n === 1 ? '' : 'en');
            }
        }
        $category = $item->category ?? '';
        $quantity = in_array($category, ['book', 'tshirt'], true) ? self::ordered_quantity($item, $category === 'book') : 0;
        if (!$quantity) {
            return '';
        }
        $units = $category === 'book' ? ['exemplaar', 'exemplaren'] : ['shirt', 'shirts'];
        return $quantity . ' ' . ($quantity === 1 ? $units[0] : $units[1]);
    }

    /** How many items the order behind a fee item holds; for a book also the older book-order table. */
    private static function ordered_quantity(object $item, bool $is_book): int {
        global $wpdb;
        $quantity = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(i.quantity) FROM {$wpdb->prefix}avb_orders o JOIN {$wpdb->prefix}avb_order_items i ON i.order_id = o.id WHERE o.fee_item_id = %d",
            (int) $item->id
        ));
        if (!$quantity && $is_book) {
            $quantity = $wpdb->get_var($wpdb->prepare(
                "SELECT quantity FROM {$wpdb->prefix}avb_book_orders WHERE fee_item_id = %d LIMIT 1",
                (int) $item->id
            ));
        }
        return (int) $quantity;
    }

    // -------------------------------------------------------------------
    // Import batches
    // -------------------------------------------------------------------

    public static function create_import_batch(string $filename, int $uploaded_by): int {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avb_import_batches", [
            'filename'    => $filename,
            'uploaded_by' => $uploaded_by,
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function update_import_batch_counts(int $batch_id, int $row_count, int $matched_count): void {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}avb_import_batches",
            ['row_count' => $row_count, 'matched_count' => $matched_count],
            ['id' => $batch_id]
        );
    }

    /** Each batch plus the date range of the transactions it actually contained — a treasurer re-uploading an export needs to see "which periods have I already covered", not just when/how big each upload was. */
    /** The most recent incoming transaction date actually imported — "payments are processed up to this date" for the member-facing popup/balance view. Falls back to a fixed placeholder date when nothing has been imported yet at all, rather than showing a blank/confusing "never". */
    public static function get_last_processed_date(): string {
        global $wpdb;
        $date = $wpdb->get_var(
            "SELECT MAX(transaction_date) FROM {$wpdb->prefix}avb_transactions WHERE direction = 'in'"
        );
        return $date ?: '2025-12-31';
    }

    /**
     * Covered bank-export range plus first/last actual transaction per year.
     * ING filenames contain the requested export period (ISO or Dutch date
     * order); that is the authoritative answer to "processed from when?".
     */
    public static function get_transaction_date_ranges_by_year(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT YEAR(transaction_date) AS book_year,
                    MIN(transaction_date) AS first_date,
                    MAX(transaction_date) AS last_date
             FROM {$wpdb->prefix}avb_transactions
             GROUP BY YEAR(transaction_date)"
        ) ?: [];
        $ranges = [];
        foreach ($rows as $row) {
            $ranges[(int) $row->book_year] = $row;
        }
        $filenames = $wpdb->get_col("SELECT filename FROM {$wpdb->prefix}avb_import_batches") ?: [];
        foreach ($filenames as $filename) {
            $period = self::import_filename_period((string) $filename);
            if (!$period) {
                continue;
            }
            [$from, $until] = $period;
            for ($year = (int) substr($from, 0, 4); $year <= (int) substr($until, 0, 4); $year++) {
                if (!isset($ranges[$year])) {
                    $ranges[$year] = (object) ['book_year' => $year, 'first_date' => null, 'last_date' => null];
                }
                $covered_from = max($from, $year . '-01-01');
                $covered_until = min($until, $year . '-12-31');
                if (empty($ranges[$year]->covered_from) || $covered_from < $ranges[$year]->covered_from) {
                    $ranges[$year]->covered_from = $covered_from;
                }
                if (empty($ranges[$year]->covered_until) || $covered_until > $ranges[$year]->covered_until) {
                    $ranges[$year]->covered_until = $covered_until;
                }
            }
        }
        return $ranges;
    }

    /** Two date tokens at the end of an ING export filename define its requested range. */
    private static function import_filename_period(string $filename): ?array {
        preg_match_all('/(?<!\d)(\d{4}-\d{2}-\d{2}|\d{2}-\d{2}-\d{4})(?!\d)/', $filename, $matches);
        if (count($matches[1] ?? []) < 2) {
            return null;
        }
        $tokens = array_slice($matches[1], -2);
        $dates = [];
        foreach ($tokens as $token) {
            $format = preg_match('/^\d{4}-/', $token) ? '!Y-m-d' : '!d-m-Y';
            $date = \DateTimeImmutable::createFromFormat($format, $token, wp_timezone());
            if (!$date) {
                return null;
            }
            $dates[] = $date->format('Y-m-d');
        }
        sort($dates, SORT_STRING);
        return $dates;
    }

    public static function get_import_batches(int $limit = 50): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT b.*,
                    MIN(t.transaction_date) AS first_transaction_date,
                    MAX(t.transaction_date) AS last_transaction_date
             FROM {$wpdb->prefix}avb_import_batches b
             LEFT JOIN {$wpdb->prefix}avb_transactions t ON t.import_batch_id = b.id
             GROUP BY b.id
             ORDER BY b.uploaded_at DESC
             LIMIT %d",
            $limit
        )) ?: [];
    }

    // -------------------------------------------------------------------
    // Disputes — a member's "I don't understand/agree with this" message
    // about their own balance, kept as a standing todo list for the
    // penningmeester (see admin/disputes.php) alongside the e-mail sent
    // when it's submitted (AVBK_Balance_Shortcode::handle_dispute()).
    // -------------------------------------------------------------------

    public static function create_dispute(int $member_id, string $message, ?int $submitted_by_member_id = null): int {
        global $wpdb;
        $result = $wpdb->insert("{$wpdb->prefix}avb_disputes", [
            'member_id' => $member_id,
            'submitted_by_member_id' => $submitted_by_member_id,
            'message'   => $message,
        ]);
        return $result === false ? 0 : (int) $wpdb->insert_id;
    }

    /**
     * Starts a conversation (see AVBK_Messages); 0 when not saved, or when
     * the same form was already sent (request_key).
     *
     * @param array{member_id: int, submitted_by_member_id: ?int, subject: string, fee_item_id: ?int, started_by: string, message: string, request_key: string} $thread
     */
    public static function create_message_thread(array $thread): int {
        global $wpdb;
        $result = $wpdb->insert("{$wpdb->prefix}avb_disputes", [
            'member_id'              => $thread['member_id'],
            'submitted_by_member_id' => $thread['submitted_by_member_id'],
            'subject'                => mb_substr($thread['subject'], 0, 190),
            'fee_item_id'            => $thread['fee_item_id'],
            'started_by'             => $thread['started_by'],
            'message'                => $thread['message'],
            'status'                 => 'open',
            'awaiting'               => $thread['started_by'] === 'treasurer' ? 'member' : 'treasurer',
            'last_message_at'        => current_time('mysql'),
            'request_key'            => $thread['request_key'],
        ]);
        return $result === false ? 0 : (int) $wpdb->insert_id;
    }

    public static function get_thread_by_request(string $request_key): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_disputes WHERE request_key = %s", $request_key)) ?: null;
    }

    /**
     * A member's message in a conversation: it reopens a closed one, and
     * it is the penningmeester's turn again. 0 when not saved or a replay.
     */
    public static function add_member_message(int $thread_id, string $message, int $member_id, string $request_key): int {
        global $wpdb;
        $result = $wpdb->insert("{$wpdb->prefix}avb_dispute_events", [
            'dispute_id'       => $thread_id,
            'event_type'       => 'member_message',
            'message'          => $message,
            'actor_id'         => get_current_user_id(),
            'author_member_id' => $member_id,
            'request_key'      => $request_key,
            'created_at'       => current_time('mysql'),
        ]);
        if ($result === false) {
            return 0;
        }
        $event_id = (int) $wpdb->insert_id;
        $wpdb->update("{$wpdb->prefix}avb_disputes", [
            'status'          => 'open',
            'awaiting'        => 'treasurer',
            'last_message_at' => current_time('mysql'),
            'resolved_at'     => null,
            'resolved_by'     => null,
        ], ['id' => $thread_id]);
        return $event_id;
    }

    /** After the penningmeester wrote: the member's turn. */
    public static function mark_thread_awaiting_member(int $thread_id): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_disputes", ['awaiting' => 'member', 'last_message_at' => current_time('mysql')], ['id' => $thread_id]);
    }

    /**
     * Conversations about or started by these members, latest first.
     *
     * @param int[] $member_ids
     * @return object[]
     */
    public static function get_member_threads(array $member_ids): array {
        global $wpdb;
        $member_ids = array_values(array_filter(array_map('intval', $member_ids)));
        if (!$member_ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($member_ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is placeholders only.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_disputes WHERE member_id IN ($in) OR submitted_by_member_id IN ($in) ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC",
            ...array_merge($member_ids, $member_ids)
        )) ?: [];
    }

    public static function get_dispute(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_disputes WHERE id = %d", $id));
    }

    public static function get_dispute_events(int $id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_dispute_events WHERE dispute_id = %d ORDER BY id ASC", $id
        )) ?: [];
    }

    public static function add_dispute_event(int $id, string $type, string $message, int $actor_id, string $request_key, string $recipient = '', string $delivery = ''): int {
        global $wpdb;
        $result = $wpdb->insert("{$wpdb->prefix}avb_dispute_events", [
            'dispute_id' => $id,
            'event_type' => $type,
            'message' => $message,
            'actor_id' => $actor_id,
            'request_key' => $request_key,
            'recipient_email' => $recipient,
            'delivery_status' => $delivery,
            'created_at' => current_time('mysql'),
        ]);
        return $result === false ? 0 : (int) $wpdb->insert_id;
    }

    public static function has_dispute_request(string $request_key): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}avb_dispute_events WHERE request_key = %s", $request_key
        ));
    }

    public static function set_dispute_delivery(int $event_id, string $status): bool {
        global $wpdb;
        return $wpdb->update("{$wpdb->prefix}avb_dispute_events", ['delivery_status' => $status], ['id' => $event_id]) !== false;
    }

    /** @return object[] All conversations (open and resolved), newest first, for linking to an expense. */
    public static function get_all_disputes(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}avb_disputes ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC LIMIT 200"
        ) ?: [];
    }

    /** @return object[] Explained outgoing transactions linked to a conversation/complaint. */
    public static function get_expenses_for_dispute(int $dispute_id): array {
        global $wpdb;
        if (!$dispute_id) {
            return [];
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT e.id, e.transaction_id, e.related_transaction_id, e.kind, t.transaction_date, t.amount, t.counterparty_name, t.second_approved_by
             FROM {$wpdb->prefix}avb_expenses e
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = e.transaction_id
             WHERE e.dispute_id = %d
             ORDER BY t.transaction_date DESC, e.id DESC",
            $dispute_id
        )) ?: [];
    }

    public static function get_disputes(string $status = 'open'): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_disputes WHERE status = %s ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC",
            $status
        )) ?: [];
    }

    /** Open conversations waiting for the penningmeester (the menu badge). */
    public static function count_open_disputes(): int {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_disputes WHERE status = 'open' AND awaiting != 'member'"
        );
    }

    /** Change the status and append its audit entry atomically. */
    public static function change_dispute_status(int $id, string $status, int $actor_id, string $request_key, string $message = ''): bool {
        global $wpdb;
        if (!in_array($status, ['open', 'resolved'], true) || $wpdb->query('START TRANSACTION') === false) {
            return false;
        }
        $dispute = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_disputes WHERE id = %d FOR UPDATE", $id
        ));
        if (!$dispute || $dispute->status === $status) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        $event_id = self::add_dispute_event($id, $status === 'resolved' ? 'resolved' : 'reopened', $message, $actor_id, $request_key);
        $resolved = $status === 'resolved';
        $fields = [
            'status' => $status,
            'awaiting' => $resolved ? '' : 'treasurer',
            'resolved_at' => $resolved ? current_time('mysql') : null,
            'resolved_by' => $resolved ? $actor_id : null,
        ];
        $updated = $event_id ? $wpdb->update("{$wpdb->prefix}avb_disputes", $fields, ['id' => $id]) : false;
        if ($updated === false || $wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        return true;
    }

    public static function resolve_dispute(int $id, int $resolved_by): bool {
        return self::change_dispute_status($id, 'resolved', $resolved_by, wp_generate_uuid4());
    }

    // -------------------------------------------------------------------
    // Reimbursements — a member submits a receipt photo + amount, asking
    // the penningmeester to pay them back (see AVBK_Reimbursements). The
    // club owes the member here, the reverse of every other flow in this
    // plugin — AVBK_QR::for_reimbursement() targets the member's own IBAN.
    // -------------------------------------------------------------------

    /** Creates the parent row only — the caller adds one or more receipts via add_reimbursement_receipt(). */
    public static function create_reimbursement(array $data): int {
        global $wpdb;
        $status = ($data['status'] ?? 'pending') === 'draft' ? 'draft' : 'pending';
        $wpdb->insert("{$wpdb->prefix}avb_reimbursements", [
            'member_id'   => (int) $data['member_id'],
            'activity_id' => $data['activity_id'] ?: null,
            'description' => (string) $data['description'],
            'member_note' => (string) ($data['member_note'] ?? ''),
            'amount'      => (float) $data['amount'],
            'ocr_amount'  => $data['ocr_amount'] !== null ? (float) $data['ocr_amount'] : null,
            'iban'        => strtoupper(str_replace(' ', '', (string) $data['iban'])),
            'status'      => $status,
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function add_reimbursement_receipt(int $reimbursement_id, array $data): int {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avb_reimbursement_receipts", [
            'reimbursement_id' => $reimbursement_id,
            'receipt_path'     => (string) $data['receipt_path'],
            'receipt_hash'     => (string) ($data['receipt_hash'] ?? ''),
            'description'      => (string) ($data['description'] ?? ''),
            'date'             => $data['date'] ?: null,
            'store'            => (string) ($data['store'] ?? ''),
            'amount'           => isset($data['amount']) && $data['amount'] !== null ? (float) $data['amount'] : null,
            'ocr_amount'       => $data['ocr_amount'] !== null ? (float) $data['ocr_amount'] : null,
            'ocr_date'         => $data['ocr_date'] ?: null,
            'ocr_store'        => (string) ($data['ocr_store'] ?? ''),
        ]);
        return (int) $wpdb->insert_id;
    }

    /**
     * @return object[] One entry per declaration line (an attached receipt
     * photo, or a manually-entered line with no photo at all — a cash
     * expense, a lost receipt), each with ->id, ->receipt_path,
     * ->receipt_hash, ->description, ->date, ->store, ->amount,
     * ->ocr_amount, ->ocr_date, ->ocr_store. ->date/->store/->amount are
     * member-confirmed (pre-filled from the OCR guess where a receipt
     * exists, the only source of truth where it doesn't) — use them over
     * ->ocr_date/->ocr_store/->ocr_amount wherever the actual value
     * matters; the ocr_* columns stay the raw OCR read, kept only for
     * duplicate-receipt matching. Declarations
     * from before multi-receipt support kept their one photo directly on
     * the avb_reimbursements row instead of this child table — synthesized
     * here (id 0, description taken from the parent's own field) so
     * callers never need to special-case old data.
     */
    public static function get_reimbursement_receipts(int $reimbursement_id): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursement_receipts WHERE reimbursement_id = %d ORDER BY id ASC",
            $reimbursement_id
        ));
        if ($rows) {
            return $rows;
        }
        $r = self::get_reimbursement($reimbursement_id);
        if ($r && $r->receipt_path) {
            return [(object) [
                'id'               => 0,
                'reimbursement_id' => $reimbursement_id,
                'receipt_path'     => $r->receipt_path,
                'receipt_hash'     => $r->receipt_hash,
                'description'      => $r->description,
                'date'             => $r->ocr_date,
                'store'            => $r->ocr_store,
                'amount'           => $r->amount,
                'ocr_amount'       => $r->ocr_amount,
                'ocr_date'         => $r->ocr_date,
                'ocr_store'        => $r->ocr_store,
            ]];
        }
        return [];
    }

    public static function delete_reimbursement_receipt(int $id): void {
        global $wpdb;
        $wpdb->delete("{$wpdb->prefix}avb_reimbursement_receipts", ['id' => $id]);
    }

    /**
     * Updates one receipt's own free-text description (the member's/
     * penningmeester's editable note — pre-filled at submit time with
     * OCR's store+date guess, see AVBK_Reimbursements). $receipt_id of 0
     * means a legacy pre-multi-receipt declaration (see
     * get_reimbursement_receipts()'s synthesized entry) — its description
     * lives directly on the parent row, so this also refreshes the
     * parent's own joined-summary description (see
     * refresh_reimbursement_description_summary()) for a child-table row.
     */
    public static function update_reimbursement_receipt_description(int $reimbursement_id, int $receipt_id, string $description): void {
        self::update_reimbursement_receipt($reimbursement_id, $receipt_id, ['description' => $description]);
    }

    /**
     * Admin correction of a receipt's confirmed date/store/description/
     * amount (e.g. OCR misread the store, or the member left a field
     * blank) — any subset of these may be present in $data. A legacy
     * (pre-multi-receipt) declaration has no child row to update
     * ($receipt_id === 0, see get_reimbursement_receipts()'s synthesized
     * fallback), so only its description lives anywhere editable; the
     * others are silently ignored for that case rather than erroring.
     */
    public static function update_reimbursement_receipt(int $reimbursement_id, int $receipt_id, array $data): void {
        global $wpdb;
        if ($receipt_id > 0) {
            $fields = [];
            if (array_key_exists('description', $data)) {
                $fields['description'] = (string) $data['description'];
            }
            if (array_key_exists('date', $data)) {
                $fields['date'] = $data['date'] ?: null;
            }
            if (array_key_exists('store', $data)) {
                $fields['store'] = (string) $data['store'];
            }
            if (array_key_exists('amount', $data)) {
                $fields['amount'] = $data['amount'] !== null ? (float) $data['amount'] : null;
            }
            if ($fields) {
                $wpdb->update("{$wpdb->prefix}avb_reimbursement_receipts", $fields, ['id' => $receipt_id]);
            }
            self::refresh_reimbursement_description_summary($reimbursement_id);
        } elseif (array_key_exists('description', $data)) {
            $wpdb->update("{$wpdb->prefix}avb_reimbursements", ['description' => (string) $data['description']], ['id' => $reimbursement_id]);
        }
    }

    /** Keeps the parent row's own description a joined summary of its receipts' descriptions — purely for list views that show one declaration per line (member's "Eerdere declaraties", admin's "Afgehandeld"), never shown once you're looking at the receipts themselves. */
    public static function refresh_reimbursement_description_summary(int $reimbursement_id): void {
        global $wpdb;
        $descriptions = array_filter(wp_list_pluck(self::get_reimbursement_receipts($reimbursement_id), 'description'));
        $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            ['description' => implode('; ', $descriptions)],
            ['id' => $reimbursement_id]
        );
    }

    /**
     * A duplicate is either the exact same photo re-uploaded (receipt_hash
     * match — robust, not user-editable) or a re-photographed copy of the
     * same paper receipt: identical OCR-guessed date and OCR-guessed store
     * for the same member (dropping the amount from this comparison, since
     * with multiple receipts per declaration a receipt's own amount isn't
     * tracked separately from the declaration's total). Scoped to one
     * member — two housemates each legitimately declaring their own copy
     * of a shared purchase is out of scope here.
     *
     * Excludes 'withdrawn' declarations — the declarant pulling one back
     * themselves (e.g. an accidental duplicate) means it was never really
     * declared, so its receipt shouldn't keep blocking a genuine future
     * declaration of that same purchase. A 'rejected' one stays blocking:
     * the penningmeester actually looked at it and said no, so it can be
     * fixed and resubmitted, but not just re-uploaded unchanged.
     */
    public static function find_duplicate_receipt(int $member_id, string $receipt_hash, ?string $ocr_date, ?string $ocr_store, int $exclude_receipt_id = 0, bool $ignore_drafts = false): ?object {
        $status_clause = $ignore_drafts ? "r.status NOT IN ('withdrawn', 'draft')" : "r.status != 'withdrawn'";
        $legacy_status_clause = $ignore_drafts ? "status NOT IN ('withdrawn', 'draft')" : "status != 'withdrawn'";
        $found = $receipt_hash !== ''
            ? self::find_duplicate_by_hash($member_id, $receipt_hash, $exclude_receipt_id, $status_clause, $legacy_status_clause)
            : null;
        if ($found === null && $ocr_date !== null && $ocr_store !== null && $ocr_store !== '') {
            $found = self::find_duplicate_by_fields($member_id, $ocr_date, $ocr_store, $exclude_receipt_id, $status_clause, $legacy_status_clause);
        }
        return $found;
    }

    private static function find_duplicate_by_hash(int $member_id, string $receipt_hash, int $exclude_receipt_id, string $status_clause, string $legacy_status_clause): ?object {
        global $wpdb;
        $by_hash = $wpdb->get_row($wpdb->prepare(
            "SELECT rr.* FROM {$wpdb->prefix}avb_reimbursement_receipts rr
             JOIN {$wpdb->prefix}avb_reimbursements r ON r.id = rr.reimbursement_id
             WHERE r.member_id = %d AND rr.receipt_hash = %s AND rr.id != %d AND {$status_clause} LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed status filter.
            $member_id, $receipt_hash, $exclude_receipt_id
        ));
        // Legacy single-receipt declarations never got a child-table row (see get_reimbursement_receipts()).
        return $by_hash ?: ($wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements WHERE member_id = %d AND receipt_hash = %s AND {$legacy_status_clause} LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed status filter.
            $member_id, $receipt_hash
        )) ?: null);
    }

    private static function find_duplicate_by_fields(int $member_id, string $ocr_date, string $ocr_store, int $exclude_receipt_id, string $status_clause, string $legacy_status_clause): ?object {
        global $wpdb;
        $by_fields = $wpdb->get_row($wpdb->prepare(
            "SELECT rr.* FROM {$wpdb->prefix}avb_reimbursement_receipts rr
             JOIN {$wpdb->prefix}avb_reimbursements r ON r.id = rr.reimbursement_id
             WHERE r.member_id = %d AND rr.ocr_date = %s AND LOWER(TRIM(rr.ocr_store)) = LOWER(TRIM(%s)) AND rr.id != %d AND {$status_clause}
             LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed status filter.
            $member_id, $ocr_date, $ocr_store, $exclude_receipt_id
        ));
        return $by_fields ?: ($wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements
             WHERE member_id = %d AND ocr_date = %s AND LOWER(TRIM(ocr_store)) = LOWER(TRIM(%s)) AND {$legacy_status_clause}
             LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed status filter.
            $member_id, $ocr_date, $ocr_store
        )) ?: null);
    }

    public static function get_reimbursement(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements WHERE id = %d", $id
        )) ?: null;
    }

    public static function get_reimbursements(string $status = 'pending'): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements WHERE status = %s ORDER BY created_at ASC",
            $status
        )) ?: [];
    }

    public static function get_reimbursements_for_member(int $member_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements WHERE member_id = %d AND status != 'draft' ORDER BY created_at DESC",
            $member_id
        )) ?: [];
    }

    /** The member's currently open draft declaration, if any. */
    public static function get_draft_reimbursement(int $member_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements WHERE member_id = %d AND status = 'draft' ORDER BY id DESC LIMIT 1",
            $member_id
        )) ?: null;
    }

    /** Returns the member's open draft ID, creating an empty draft row when none exists yet. */
    public static function get_or_create_draft_reimbursement(int $member_id, string $default_iban = ''): int {
        $existing = self::get_draft_reimbursement($member_id);
        if ($existing) {
            return (int) $existing->id;
        }
        return self::create_reimbursement([
            'member_id'   => $member_id,
            'activity_id' => null,
            'description' => '',
            'member_note' => '',
            'amount'      => 0.0,
            'ocr_amount'  => null,
            'iban'        => $default_iban,
            'status'      => 'draft',
        ]);
    }

    /** Saves header fields of a member's draft declaration (ownership + draft status guarded). */
    public static function update_draft_reimbursement(int $id, int $member_id, array $data): bool {
        global $wpdb;
        $fields = [];
        if (array_key_exists('activity_id', $data)) {
            $fields['activity_id'] = $data['activity_id'] ?: null;
        }
        if (array_key_exists('member_note', $data)) {
            $fields['member_note'] = (string) $data['member_note'];
        }
        if (array_key_exists('amount', $data)) {
            $fields['amount'] = max(0.0, (float) $data['amount']);
        }
        if (array_key_exists('iban', $data)) {
            $fields['iban'] = strtoupper(str_replace(' ', '', (string) $data['iban']));
        }
        if (!$fields) {
            return false;
        }
        $updated = $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            $fields,
            ['id' => $id, 'member_id' => $member_id, 'status' => 'draft']
        );
        return $updated !== false;
    }

    /** Fetches one receipt row belonging to a member's reimbursement in the given status ('draft' or 'pending'). */
    public static function get_member_receipt(int $reimbursement_id, int $receipt_id, int $member_id, string $status): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT rr.* FROM {$wpdb->prefix}avb_reimbursement_receipts rr
             JOIN {$wpdb->prefix}avb_reimbursements r ON r.id = rr.reimbursement_id
             WHERE r.id = %d AND rr.id = %d AND r.member_id = %d AND r.status = %s
             LIMIT 1",
            $reimbursement_id, $receipt_id, $member_id, $status
        )) ?: null;
    }

    /** Updates fields of one receipt row inside a member's draft or pending reimbursement. */
    public static function update_member_receipt(int $reimbursement_id, int $receipt_id, int $member_id, array $data, string $status = 'pending'): bool {
        global $wpdb;
        if (!self::get_member_receipt($reimbursement_id, $receipt_id, $member_id, $status)) {
            return false;
        }
        $fields = self::build_receipt_update_fields($data);
        if ($fields) {
            $wpdb->update("{$wpdb->prefix}avb_reimbursement_receipts", $fields, ['id' => $receipt_id, 'reimbursement_id' => $reimbursement_id]);
        }
        if (array_key_exists('description', $fields)) {
            self::refresh_reimbursement_description_summary($reimbursement_id);
        }
        return true;
    }

    private static function build_receipt_update_fields(array $data): array {
        $fields = [];
        foreach (['description', 'store', 'ocr_store'] as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = (string) $data[$key];
            }
        }
        foreach (['date', 'ocr_date'] as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $data[$key] ?: null;
            }
        }
        foreach (['amount', 'ocr_amount'] as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $data[$key] !== null ? (float) $data[$key] : null;
            }
        }
        return $fields;
    }

    /** Fetches one receipt row belonging to a member's draft declaration, or null. */
    public static function get_draft_receipt(int $draft_id, int $receipt_id, int $member_id): ?object {
        return self::get_member_receipt($draft_id, $receipt_id, $member_id, 'draft');
    }

    /** Updates fields of one receipt row inside a member's draft declaration. */
    public static function update_draft_receipt(int $draft_id, int $receipt_id, int $member_id, array $data): bool {
        return self::update_member_receipt($draft_id, $receipt_id, $member_id, $data, 'draft');
    }

    /** Attaches a stored receipt file to an existing photo-less row on a member's draft or pending declaration. */
    public static function attach_member_receipt_photo(int $reimbursement_id, int $receipt_id, int $member_id, array $data): bool {
        global $wpdb;
        $receipt = self::get_member_receipt($reimbursement_id, $receipt_id, $member_id, 'draft')
            ?? self::get_member_receipt($reimbursement_id, $receipt_id, $member_id, 'pending');
        if (!$receipt || trim((string) ($receipt->receipt_path ?? '')) !== '') {
            return false;
        }
        $fields = [
            'receipt_path' => (string) $data['receipt_path'],
            'receipt_hash' => (string) ($data['receipt_hash'] ?? ''),
            'ocr_amount'   => $data['ocr_amount'] !== null ? (float) $data['ocr_amount'] : null,
            'ocr_date'     => $data['ocr_date'] ?: null,
            'ocr_store'    => (string) ($data['ocr_store'] ?? ''),
        ];
        if (empty($receipt->date) && !empty($data['ocr_date'])) {
            $fields['date'] = $data['ocr_date'];
        }
        if (trim((string) ($receipt->store ?? '')) === '' && !empty($data['ocr_store'])) {
            $fields['store'] = (string) $data['ocr_store'];
        }
        if ($receipt->amount === null && $data['ocr_amount'] !== null) {
            $fields['amount'] = (float) $data['ocr_amount'];
        }
        $wpdb->update("{$wpdb->prefix}avb_reimbursement_receipts", $fields, ['id' => $receipt_id, 'reimbursement_id' => $reimbursement_id]);
        return true;
    }

    /** Deletes one receipt row from a member's draft declaration; returns the deleted row so the caller can unlink its file. */
    public static function delete_draft_receipt(int $draft_id, int $receipt_id, int $member_id): ?object {
        global $wpdb;
        $receipt = self::get_draft_receipt($draft_id, $receipt_id, $member_id);
        if (!$receipt) {
            return null;
        }
        $wpdb->delete("{$wpdb->prefix}avb_reimbursement_receipts", ['id' => $receipt_id, 'reimbursement_id' => $draft_id]);
        self::refresh_reimbursement_description_summary($draft_id);
        return $receipt;
    }

    /** Deletes a member's draft declaration and all its receipt rows; returns the receipt paths for disk cleanup. */
    public static function delete_draft_reimbursement(int $draft_id, int $member_id): array {
        global $wpdb;
        $draft = self::get_reimbursement($draft_id);
        if (!$draft || (int) $draft->member_id !== $member_id || $draft->status !== 'draft') {
            return [];
        }
        $receipts = self::get_reimbursement_receipts($draft_id);
        $paths = array_values(array_filter(wp_list_pluck($receipts, 'receipt_path')));
        $wpdb->delete("{$wpdb->prefix}avb_reimbursement_receipts", ['reimbursement_id' => $draft_id]);
        $wpdb->delete("{$wpdb->prefix}avb_reimbursements", ['id' => $draft_id, 'member_id' => $member_id, 'status' => 'draft']);
        return $paths;
    }

    /** Promotes a member's draft declaration to 'pending' when submitted. */
    public static function submit_draft_reimbursement(int $draft_id, int $member_id, array $data): bool {
        global $wpdb;
        $updated = $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            [
                'activity_id' => $data['activity_id'] ?: null,
                'member_note' => (string) ($data['member_note'] ?? ''),
                'amount'      => (float) $data['amount'],
                'ocr_amount'  => $data['ocr_amount'] !== null ? (float) $data['ocr_amount'] : null,
                'iban'        => strtoupper(str_replace(' ', '', (string) $data['iban'])),
                'status'      => 'pending',
                'created_at'  => current_time('mysql'),
            ],
            ['id' => $draft_id, 'member_id' => $member_id, 'status' => 'draft']
        );
        return (bool) $updated;
    }

    public static function count_pending_reimbursements(): int {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_reimbursements WHERE status = 'pending'"
        );
    }

    /** Count and total amount of submitted declarations waiting for payment (excludes drafts). */
    public static function get_pending_reimbursements_summary(): array {
        global $wpdb;
        $row = $wpdb->get_row(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total FROM {$wpdb->prefix}avb_reimbursements WHERE status = 'pending'"
        );
        return [
            'count'  => (int) ($row->cnt ?? 0),
            'amount' => round((float) ($row->total ?? 0), 2),
        ];
    }

    public static function mark_reimbursement_paid(int $id, int $paid_by): void {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            ['status' => 'paid', 'paid_at' => current_time('mysql'), 'paid_by' => $paid_by, 'decided_at' => current_time('mysql')],
            ['id' => $id]
        );
    }

    /** Rejects a declaratie that is still pending, with the reason the member sees. */
    public static function reject_reimbursement(int $id, string $reason = ''): bool {
        global $wpdb;
        return (bool) $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            ['status' => 'rejected', 'rejection_reason' => $reason, 'decided_at' => current_time('mysql')],
            ['id' => $id, 'status' => 'pending']
        );
    }

    /**
     * Declaraties of a member paid or rejected since the member last
     * looked, for the notice on the member page; at most two months back.
     *
     * @return object[]
     */
    public static function get_unseen_reimbursement_decisions(int $member_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reimbursements
             WHERE member_id = %d AND status IN ('paid', 'rejected') AND decided_at IS NOT NULL
               AND decided_at >= DATE_SUB(%s, INTERVAL 60 DAY) AND (member_seen_at IS NULL OR member_seen_at < decided_at)
             ORDER BY decided_at DESC",
            $member_id,
            current_time('mysql')
        )) ?: [];
    }

    /** The member saw the decisions on their declaraties. */
    public static function mark_reimbursement_decisions_seen(int $member_id): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}avb_reimbursements SET member_seen_at = %s WHERE member_id = %d AND decided_at IS NOT NULL",
            current_time('mysql'),
            $member_id
        ));
    }

    /** Penningmeester corrections before paying out — e.g. the member picked the wrong known IBAN. Never touches status/paid fields. */
    /** Description isn't set here — it's a per-receipt field, see update_reimbursement_receipt_description(); the parent's own description column is just a joined summary refreshed from those. */
    public static function update_reimbursement(int $id, array $data): void {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            [
                'activity_id' => $data['activity_id'] ?: null,
                'amount'      => $data['amount'],
                'iban'        => $data['iban'],
            ],
            ['id' => $id]
        );
    }

    /**
     * The declarant correcting their own submission — a description typo,
     * a wrong IBAN, or (per the ownership+status guard baked into the
     * WHERE clause) fixing an accidental duplicate submission, but only
     * ever while it's still 'pending': once the penningmeester has paid or
     * rejected it, the record should reflect what was actually decided.
     */
    public static function member_update_reimbursement(int $id, int $member_id, array $data): bool {
        global $wpdb;
        $updated = $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            [
                'activity_id' => $data['activity_id'] ?: null,
                'member_note' => (string) ($data['member_note'] ?? ''),
                'amount'      => $data['amount'],
                'iban'        => $data['iban'],
            ],
            ['id' => $id, 'member_id' => $member_id, 'status' => 'pending']
        );
        return (bool) $updated;
    }

    /** The declarant withdrawing their own still-pending submission — e.g. an accidental duplicate. Same ownership+status guard as member_update_reimbursement(). */
    public static function withdraw_reimbursement(int $id, int $member_id): bool {
        global $wpdb;
        $updated = $wpdb->update(
            "{$wpdb->prefix}avb_reimbursements",
            ['status' => 'withdrawn'],
            ['id' => $id, 'member_id' => $member_id, 'status' => 'pending']
        );
        return (bool) $updated;
    }

    // -------------------------------------------------------------------
    // Transactions
    // -------------------------------------------------------------------

    /**
     * Language-independent transaction identity. ING translates its own
     * labels (Naam/Name, Omschrijving/Description, Valutadatum/Value date)
     * and changes date separators between exports; only the user's actual
     * payment memo plus stable transaction fields should affect dedupe.
     */
    public static function dedupe_hash(
        string $date,
        float $amount,
        string $iban,
        string $description,
        string $counterparty_name = '',
        string $direction = ''
    ): string {
        return hash('sha256', implode('|', [
            strtolower(trim($direction)),
            $date,
            number_format($amount, 2, '.', ''),
            strtoupper(preg_replace('/\s+/', '', $iban)),
            self::normalize_dedupe_text($counterparty_name),
            self::normalize_dedupe_description($description),
        ]));
    }

    private static function normalize_dedupe_description(string $description): string {
        // Prefer the payer's own memo and discard ING's translated wrapper.
        if (preg_match(
            '/(?:Omschrijving|Description):\s*(.*?)(?=\s+(?:IBAN|Datum\/Tijd|Date\/time|Valutadatum|Value date|Kenmerk|Reference|Overige partij|Other party|Mutatiesoort|Transaction type):|$)/iu',
            $description,
            $match
        )) {
            return self::normalize_dedupe_text($match[1]);
        }
        // Some ING-generated rows (notably service charges) have no
        // Omschrijving/Description wrapper at all. Their remaining labels
        // are still translated, e.g. "Valutadatum" versus "Value date".
        // Canonicalize every known label before hashing the whole fallback
        // text, otherwise the same mutation from an NL and EN export gets
        // two identities despite identical invoice/reference data.
        $description = preg_replace([
            '/\b(?:Naam|Name):/iu',
            '/\b(?:Omschrijving|Description):/iu',
            '/\b(?:Datum\/Tijd|Date\/time):/iu',
            '/\b(?:Valutadatum|Value date):/iu',
            '/\b(?:Kenmerk|Reference):/iu',
            '/\b(?:Overige partij|Other party):/iu',
            '/\b(?:Mutatiesoort|Transaction type):/iu',
        ], [
            'name:', 'description:', 'datetime:', 'valuedate:',
            'reference:', 'otherparty:', 'transactiontype:',
        ], $description);
        return self::normalize_dedupe_text($description);
    }

    private static function normalize_dedupe_text(string $value): string {
        $value = mb_strtolower(remove_accents(trim($value)));
        $value = preg_replace('/\b(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})\b/u', '$3$2$1', $value);
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }

    public static function transaction_exists(string $hash): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions WHERE dedupe_hash = %s", $hash
        ));
    }

    /** Finds a previous row with the same canonical identity, including legacy rows whose stored hash used the untranslated raw description. */
    public static function find_semantic_duplicate(array $transaction): ?object {
        global $wpdb;
        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_transactions
             WHERE transaction_date = %s AND amount = %f AND direction = %s AND UPPER(counterparty_iban) = UPPER(%s)
             ORDER BY id ASC",
            $transaction['transaction_date'],
            $transaction['amount'],
            $transaction['direction'],
            $transaction['counterparty_iban']
        ));
        $hash = self::dedupe_hash(
            $transaction['transaction_date'],
            (float) $transaction['amount'],
            $transaction['counterparty_iban'],
            $transaction['description'],
            $transaction['counterparty_name'] ?? '',
            $transaction['direction']
        );
        foreach ($candidates as $candidate) {
            $candidate_hash = self::dedupe_hash(
                $candidate->transaction_date,
                (float) $candidate->amount,
                $candidate->counterparty_iban,
                $candidate->description,
                $candidate->counterparty_name,
                $candidate->direction
            );
            if (hash_equals($hash, $candidate_hash)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Marks only harmless duplicate copies: no allocation and still waiting
     * for review. A linked/matched row is always preferred as survivor;
     * ambiguous matched duplicates are left untouched for human review.
     */
    public static function mark_semantic_transaction_duplicates(): int {
        global $wpdb;
        $transactions = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}avb_transactions ORDER BY id ASC") ?: [];
        $allocated_ids = array_fill_keys(array_map('intval', $wpdb->get_col(
            "SELECT DISTINCT transaction_id FROM {$wpdb->prefix}avb_transaction_allocations"
        )), true);
        $groups = [];
        foreach ($transactions as $transaction) {
            $hash = self::dedupe_hash(
                $transaction->transaction_date,
                (float) $transaction->amount,
                $transaction->counterparty_iban,
                $transaction->description,
                $transaction->counterparty_name,
                $transaction->direction
            );
            $groups[$hash][] = $transaction;
        }

        $marked = 0;
        foreach ($groups as $duplicates) {
            if (count($duplicates) < 2) {
                continue;
            }
            usort($duplicates, static function ($a, $b) use ($allocated_ids): int {
                $a_score = (isset($allocated_ids[(int) $a->id]) ? 2 : 0) + ($a->status === 'matched' ? 1 : 0);
                $b_score = (isset($allocated_ids[(int) $b->id]) ? 2 : 0) + ($b->status === 'matched' ? 1 : 0);
                return $b_score <=> $a_score ?: (int) $a->id <=> (int) $b->id;
            });
            $survivor = $duplicates[0];
            foreach (array_slice($duplicates, 1) as $duplicate) {
                $safe_unreviewed_incoming = in_array($duplicate->status, ['suggested', 'unmatched'], true);
                $safe_imported_outgoing = $duplicate->direction === 'out'
                    && $duplicate->status === 'ignored'
                    && ($duplicate->ignore_reason ?? '') === 'import_outgoing';
                if (($safe_unreviewed_incoming || $safe_imported_outgoing)
                    && !isset($allocated_ids[(int) $duplicate->id])) {
                    $wpdb->update(
                        "{$wpdb->prefix}avb_transactions",
                        ['status' => 'duplicate', 'duplicate_of' => (int) $survivor->id],
                        ['id' => (int) $duplicate->id]
                    );
                    $marked++;
                }
            }
        }
        return $marked;
    }

    /** @throws AVBK_Import_Exception if the row doesn't actually get written — this used to be silently swallowed (row_count still ticked up in the calling import loop, but no row ever existed; see incident 2026-10-07, a QR-paid congresbijdrage that vanished with zero error). */
    public static function insert_transaction(array $row): int {
        global $wpdb;
        $inserted = $wpdb->insert("{$wpdb->prefix}avb_transactions", [
            'import_batch_id'      => $row['import_batch_id'] ?? null,
            'transaction_date'     => $row['transaction_date'],
            'amount'               => $row['amount'],
            'direction'            => $row['direction'],
            'counterparty_name'    => $row['counterparty_name'] ?? '',
            'counterparty_iban'    => $row['counterparty_iban'] ?? '',
            'description'          => $row['description'] ?? '',
            'dedupe_hash'          => $row['dedupe_hash'],
            'duplicate_of'         => $row['duplicate_of'] ?? null,
            'status'               => $row['status'] ?? 'unmatched',
            'ignore_reason'        => $row['ignore_reason'] ?? '',
            'suggested_member_ids' => $row['suggested_member_ids'] ?? '',
            'suggested_type'       => $row['suggested_type'] ?? '',
            'source_row'           => $row['source_row'] ?? null,
        ]);
        if ($inserted === false) {
            throw new AVBK_Import_Exception(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception message not rendered to browser
                'Kon transactie niet opslaan (regel ' . ($row['source_row'] ?? '?') . '): ' . $wpdb->last_error
            );
        }
        return (int) $wpdb->insert_id;
    }

    public static function get_transaction(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_transactions WHERE id = %d", $id
        )) ?: null;
    }

    /** Tags an unallocated bank row with an activity; real allocations are immutable here. */
    public static function set_transaction_activity(int $id, int $activity_id): bool {
        global $wpdb;
        $has_allocations = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transaction_allocations WHERE transaction_id = %d",
            $id
        ));
        if ($has_allocations) {
            return false;
        }
        return $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['activity_id' => $activity_id ?: null],
            ['id' => $id],
            ['%d'],
            ['%d']
        ) !== false;
    }

    public static function update_transaction_status(int $id, string $status): void {
        global $wpdb;
        $data = ['status' => $status];
        if ($status !== 'ignored') {
            $data['ignore_reason'] = '';
        }
        // Whoever's request caused this transaction to become 'matched' —
        // covers both the manual confirm-transaction flow and the
        // automatic exact-IBAN/reference-code match at import time — is
        // the "first pair of eyes" a second person must differ from, see
        // second_approve_transaction().
        if ($status === 'matched') {
            $data['confirmed_by'] = get_current_user_id() ?: null;
        }
        $wpdb->update("{$wpdb->prefix}avb_transactions", $data, ['id' => $id]);
    }

    public static function ignore_transaction(int $id, string $reason): void {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => 'ignored', 'ignore_reason' => sanitize_key($reason)],
            ['id' => $id]
        );
        self::audit('transaction.ignored', 'transaction', $id, ['reason' => sanitize_key($reason)]);
    }

    /** Marks an incoming, unallocated transaction as a duplicate of another bank row. */
    public static function mark_transaction_duplicate(int $id, int $duplicate_of): bool {
        global $wpdb;
        if ($id <= 0 || $duplicate_of <= 0 || $id === $duplicate_of) {
            return false;
        }
        $transaction = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_transactions WHERE id = %d", $id));
        $survivor = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_transactions WHERE id = %d", $duplicate_of));
        if (!$transaction || !$survivor || $transaction->direction !== 'in' || !in_array($transaction->status, ['suggested', 'unmatched'], true)) {
            return false;
        }
        if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}avb_transaction_allocations WHERE transaction_id = %d", $id))) {
            return false;
        }
        $updated = $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => 'duplicate', 'duplicate_of' => $duplicate_of],
            ['id' => $id],
            ['%s', '%d'],
            ['%d']
        );
        if ($updated !== false) {
            self::audit('transaction.duplicate', 'transaction', $id, ['status' => [$transaction->status, 'duplicate'], 'duplicate_of' => $duplicate_of]);
        }
        return $updated !== false;
    }

    /**
     * Undoes a "dubbele betaling" mark: an incoming duplicate goes back to the
     * review queue, as 'suggested' when it still has member suggestions. A
     * duplicate never has allocations, so nothing else changes.
     *
     * @return string|null Why it can't be undone, or null when it was.
     */
    public static function unmark_transaction_duplicate(int $id): ?string {
        global $wpdb;
        $transaction = $id > 0 ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_transactions WHERE id = %d", $id)) : null;
        if (!$transaction) {
            return 'no_transaction';
        }
        if ($transaction->direction !== 'in' || $transaction->status !== 'duplicate') {
            return 'not_duplicate';
        }
        $status = trim((string) $transaction->suggested_member_ids) !== '' ? 'suggested' : 'unmatched';
        $updated = $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => $status, 'duplicate_of' => null],
            ['id' => $id, 'status' => 'duplicate']
        );
        if (!$updated) {
            return 'not_saved';
        }
        self::audit('transaction.unduplicated', 'transaction', $id, ['status' => ['duplicate', $status], 'duplicate_of' => (int) $transaction->duplicate_of]);
        return null;
    }

    /**
     * @return object[] Every 'matched' transaction not yet second-approved,
     * oldest first — includes ones confirmed before this feature existed
     * (confirmed_by NULL) and today's newly-matched ones alike, since the
     * four-eyes check was added retroactively for all of them.
     */
    public static function get_transactions_pending_second_approval(int $min_year = 0): array {
        global $wpdb;
        if ($min_year) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT t.*, b.filename AS import_filename, b.uploaded_at AS import_uploaded_at
                 FROM {$wpdb->prefix}avb_transactions t
                 LEFT JOIN {$wpdb->prefix}avb_import_batches b ON b.id = t.import_batch_id
                 WHERE t.status = 'matched' AND t.second_approved_by IS NULL AND YEAR(t.transaction_date) >= %d
                 ORDER BY t.transaction_date ASC, t.id ASC",
                $min_year
            )) ?: [];
        }
        return $wpdb->get_results(
            "SELECT t.*, b.filename AS import_filename, b.uploaded_at AS import_uploaded_at
             FROM {$wpdb->prefix}avb_transactions t
             LEFT JOIN {$wpdb->prefix}avb_import_batches b ON b.id = t.import_batch_id
             WHERE t.status = 'matched' AND t.second_approved_by IS NULL
             ORDER BY t.transaction_date ASC, t.id ASC"
        ) ?: [];
    }

    public static function count_pending_second_approval(int $min_year = 0): int {
        global $wpdb;
        if ($min_year) {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions
                 WHERE status = 'matched' AND second_approved_by IS NULL AND YEAR(transaction_date) >= %d",
                $min_year
            ));
        }
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions WHERE status = 'matched' AND second_approved_by IS NULL"
        );
    }

    /**
     * Records a second, independent sign-off. Refuses when the approver is
     * the very same person who confirmed it in the first place — the
     * entire point of a four-eyes check — but only when confirmed_by is
     * actually known; a legacy transaction confirmed before this feature
     * existed has no recorded confirmer to compare against, so anyone can
     * be its second approver.
     */
    public static function second_approve_transaction(int $id, int $user_id): bool {
        global $wpdb;
        $tx = self::get_transaction($id);
        if (!$tx || $tx->status !== 'matched' || $tx->second_approved_by) {
            return false;
        }
        if ($tx->confirmed_by && (int) $tx->confirmed_by === $user_id) {
            return false;
        }
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['second_approved_by' => $user_id, 'second_approved_at' => current_time('mysql')],
            ['id' => $id]
        );
        return true;
    }

    public static function update_transaction_suggestion(int $id, string $status, string $suggested_member_ids, string $suggested_type): void {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => $status, 'suggested_member_ids' => $suggested_member_ids, 'suggested_type' => $suggested_type],
            ['id' => $id]
        );
        // Deliberately doesn't touch draft_data — a saved draft is the
        // treasurer's own deliberate in-progress edit, and a recompute of
        // the *automatic* suggestion (which this row won't even use while
        // a draft exists — see get_transaction_draft()) must never
        // silently overwrite it.
    }

    /** Saves the treasurer's in-progress row edits (member/activity/amount) for transaction $id without touching fee_items/allocations/status — see get_transaction_draft(). */
    public static function save_transaction_draft(int $id, array $rows): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_transactions", ['draft_data' => wp_json_encode($rows)], ['id' => $id]);
    }

    /** The treasurer's saved-but-not-yet-confirmed rows for transaction $id, or null if there's no draft — used to rebuild the confirm form instead of the automatic suggestion. */
    public static function get_transaction_draft(int $id): ?array {
        global $wpdb;
        $json = $wpdb->get_var($wpdb->prepare("SELECT draft_data FROM {$wpdb->prefix}avb_transactions WHERE id = %d", $id));
        if (!$json) {
            return null;
        }
        $rows = json_decode($json, true);
        return is_array($rows) ? $rows : null;
    }

    /** Called once a transaction is actually confirmed (or the treasurer explicitly discards the draft) — a confirmed transaction, or one back to showing the automatic suggestion, has no in-progress draft left to keep. */
    public static function clear_transaction_draft(int $id): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_transactions", ['draft_data' => null], ['id' => $id]);
    }

    /** Rows still needing the treasurer's attention — everything else applied itself. */
    /**
     * $min_year: 0 for no filter, otherwise hides transactions dated before
     * it — same convention as get_transactions_pending_second_approval() and
     * get_transactions()'s 'min_year' arg, used so a closed book year's
     * stray unmatched/suggested transactions don't surface here by default
     * (see avbk_closed_through_year) even though this queue itself isn't
     * year-scoped the way balances/fee items are: an unreviewed incoming
     * payment still needs a human decision (match or "negeren") regardless
     * of which year it's dated, closing a year doesn't make that go away —
     * it's just not something the penningmeester needs nudged about by
     * default once that year is settled.
     */
    public static function get_review_queue(string $order = 'asc', int $min_year = 0): array {
        global $wpdb;
        $sql_order = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
        // $sql_order is whitelisted to the literal 'ASC' or 'DESC' just above
        // (ORDER BY direction can't be a prepare() placeholder); the table
        // names are WP's own prefix. No user input reaches the SQL.
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // A saved-but-unconfirmed draft (see save_transaction_draft()) is
        // deliberately parked, not forgotten — sorting it after everything
        // still at its automatic suggestion lets the treasurer work
        // straight down the list without re-hitting rows they already
        // handled, instead of that row staying wherever its transaction
        // date happened to sort it.
        if ($min_year) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT t.*, b.filename AS import_filename, b.uploaded_at AS import_uploaded_at
                 FROM {$wpdb->prefix}avb_transactions t
                 LEFT JOIN {$wpdb->prefix}avb_import_batches b ON b.id = t.import_batch_id
                 WHERE t.direction = 'in' AND t.status IN ('suggested', 'unmatched') AND YEAR(t.transaction_date) >= %d
                 ORDER BY (t.draft_data IS NOT NULL) ASC, t.transaction_date {$sql_order}, t.id {$sql_order}",
                $min_year
            )) ?: [];
        }
        return $wpdb->get_results(
            "SELECT t.*, b.filename AS import_filename, b.uploaded_at AS import_uploaded_at
             FROM {$wpdb->prefix}avb_transactions t
             LEFT JOIN {$wpdb->prefix}avb_import_batches b ON b.id = t.import_batch_id
             WHERE t.direction = 'in' AND t.status IN ('suggested', 'unmatched')
             ORDER BY (t.draft_data IS NOT NULL) ASC, t.transaction_date {$sql_order}, t.id {$sql_order}"
        ) ?: [];
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function count_review_queue(int $min_year = 0): int {
        global $wpdb;
        if ($min_year) {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions
                 WHERE direction = 'in' AND status IN ('suggested', 'unmatched') AND YEAR(transaction_date) >= %d",
                $min_year
            ));
        }
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions
             WHERE direction = 'in' AND status IN ('suggested', 'unmatched')"
        );
    }

    /**
     * @param int[] $member_ids
     * @return array<int,string> member_id => most recent transaction_date they were paid against, keyed only for members with at least one payment.
     */
    public static function get_last_payment_dates(array $member_ids): array {
        global $wpdb;
        if (!$member_ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($member_ids), '%d'));
        // $placeholders is a generated run of %d, one per id, filled in by prepare() below; PHPCS can't see that.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.member_id, MAX(t.transaction_date) AS last_payment
             FROM {$wpdb->prefix}avb_transaction_allocations a
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = a.transaction_id
             WHERE a.member_id IN ($placeholders)
             GROUP BY a.member_id",
            $member_ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->member_id] = $row->last_payment;
        }
        return $result;
    }

    public static function get_transactions(array $args = []): array {
        global $wpdb;
        $where = '1=1';
        $params = [];
        if (!empty($args['batch_id'])) {
            $where .= ' AND t.import_batch_id = %d';
            $params[] = (int) $args['batch_id'];
        }
        if (!empty($args['min_year'])) {
            $where .= ' AND YEAR(t.transaction_date) >= %d';
            $params[] = (int) $args['min_year'];
        }
        // $where is only ever the literal '1=1' or '1=1 AND import_batch_id
        // = %d', never raw input — prepare() below runs whenever $params
        // (the actual values) is non-empty. Calling prepare() unconditionally
        // would trip WP's "no placeholders" doing_it_wrong notice on the
        // empty-$args path, so PHPCS can't see this is already safe.
        $sql = "SELECT t.*, b.filename AS import_filename, b.uploaded_at AS import_uploaded_at
                FROM {$wpdb->prefix}avb_transactions t
                LEFT JOIN {$wpdb->prefix}avb_import_batches b ON b.id = t.import_batch_id
                WHERE $where ORDER BY t.transaction_date DESC, t.id DESC";
        if ($params) {
            $sql = $wpdb->prepare($sql, $params); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }
        return $wpdb->get_results($sql) ?: []; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    // -------------------------------------------------------------------
    // Allocations
    // -------------------------------------------------------------------

    public static function allocate(int $transaction_id, int $fee_item_id, int $member_id, float $amount): int {
        global $wpdb;
        if ($wpdb->insert("{$wpdb->prefix}avb_transaction_allocations", [
            'transaction_id' => $transaction_id,
            'fee_item_id'    => $fee_item_id,
            'member_id'      => $member_id,
            'amount'         => $amount,
        ]) === false) {
            throw new \RuntimeException('De verrekening is niet opgeslagen.');
        }
        $allocation_id = (int) $wpdb->insert_id;
        if ($allocation_id) {
            self::audit('allocation.added', 'transaction', $transaction_id, ['fee_item_id' => $fee_item_id, 'amount' => round($amount, 2), 'allocation_id' => $allocation_id], $member_id);
        }
        return $allocation_id;
    }

    public static function get_allocations_for_transaction(int $transaction_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_transaction_allocations WHERE transaction_id = %d",
            $transaction_id
        )) ?: [];
    }

    /** Rolls back an unsuccessful automatic allocation attempt. */
    public static function clear_transaction_allocations(int $transaction_id): void {
        global $wpdb;
        $snapshot = self::allocation_snapshot($transaction_id);
        if ($snapshot) {
            self::audit('allocation.cleared', 'transaction', $transaction_id, ['removed' => $snapshot]);
        }
        $wpdb->delete("{$wpdb->prefix}avb_transaction_allocations", ['transaction_id' => $transaction_id]);
    }

    // -------------------------------------------------------------------
    // Refunds (see AVBK_Refunds)
    // -------------------------------------------------------------------

    /** Links a refund and marks the outgoing transaction matched, ready for Tweede controle again. */
    /**
     * Links a refund: of a fee item ($fee_item_id), or of credit (no fee
     * item, $credit_transaction_id the incoming payment whose leftover is
     * paid back).
     */
    public static function insert_refund(int $transaction_id, ?int $fee_item_id, int $member_id, float $amount, ?int $credit_transaction_id = null): int {
        global $wpdb;
        $inserted = $wpdb->insert("{$wpdb->prefix}avb_refunds", [
            'transaction_id'        => $transaction_id,
            'fee_item_id'           => $fee_item_id,
            'credit_transaction_id' => $credit_transaction_id,
            'member_id'             => $member_id,
            'amount'         => round($amount, 2),
            'created_by'     => get_current_user_id() ?: null,
            'created_at'     => current_time('mysql'),
        ]);
        if (!$inserted) {
            return 0;
        }
        $refund_id = (int) $wpdb->insert_id;
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => 'matched', 'ignore_reason' => '', 'confirmed_by' => get_current_user_id() ?: null, 'second_approved_by' => null, 'second_approved_at' => null],
            ['id' => $transaction_id]
        );
        self::audit('refund.added', 'transaction', $transaction_id, array_filter(['fee_item_id' => $fee_item_id, 'credit_transaction_id' => $credit_transaction_id, 'amount' => round($amount, 2), 'refund_id' => $refund_id], static fn($v) => $v !== null), $member_id);
        return $refund_id;
    }

    /** Unlinks one refund; a transaction left without refunds goes back to ignored, as on import. */
    public static function delete_refund(int $refund_id): bool {
        global $wpdb;
        $refund = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_refunds WHERE id = %d", $refund_id));
        if (!$refund || !$wpdb->delete("{$wpdb->prefix}avb_refunds", ['id' => $refund_id])) {
            return false;
        }
        $transaction_id = (int) $refund->transaction_id;
        if (self::get_refunded_for_transaction($transaction_id) < 0.005) {
            $wpdb->update(
                "{$wpdb->prefix}avb_transactions",
                ['status' => 'ignored', 'ignore_reason' => 'import_outgoing', 'confirmed_by' => null, 'second_approved_by' => null, 'second_approved_at' => null],
                ['id' => $transaction_id]
            );
        } else {
            $wpdb->update(
                "{$wpdb->prefix}avb_transactions",
                ['second_approved_by' => null, 'second_approved_at' => null],
                ['id' => $transaction_id]
            );
        }
        self::audit('refund.removed', 'transaction', $transaction_id, ['fee_item_id' => (int) $refund->fee_item_id, 'credit_transaction_id' => (int) $refund->credit_transaction_id, 'amount' => (float) $refund->amount, 'refund_id' => $refund_id], (int) $refund->member_id);
        return true;
    }

    /** Unlinks every refund of an outgoing transaction, e.g. when Tweede controle sends it back. */
    public static function delete_refunds_for_transaction(int $transaction_id): void {
        foreach (self::get_refunds_for_transaction($transaction_id) as $refund) {
            self::delete_refund((int) $refund->id);
        }
    }

    public static function get_refunded_for_transaction(int $transaction_id): float {
        global $wpdb;
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}avb_refunds WHERE transaction_id = %d",
            $transaction_id
        ));
    }

    public static function get_refunded_for_fee_item(int $fee_item_id): float {
        global $wpdb;
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}avb_refunds WHERE fee_item_id = %d",
            $fee_item_id
        ));
    }

    /** @return object[] Refunds of a fee item with their transaction date, oldest first. */
    public static function get_refunds_for_fee_item(int $fee_item_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, t.transaction_date, t.counterparty_name
             FROM {$wpdb->prefix}avb_refunds r
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = r.transaction_id
             WHERE r.fee_item_id = %d
             ORDER BY t.transaction_date ASC, r.id ASC",
            $fee_item_id
        )) ?: [];
    }

    public static function get_refund(int $refund_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_refunds WHERE id = %d", $refund_id)) ?: null;
    }

    /** @return object[] Credit paid back to a member, with the outgoing transaction's date, newest first. */
    public static function get_credit_refunds_for_member(int $member_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, t.transaction_date, t.counterparty_name, t.counterparty_iban
             FROM {$wpdb->prefix}avb_refunds r
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = r.transaction_id
             WHERE r.member_id = %d AND r.credit_transaction_id IS NOT NULL
             ORDER BY t.transaction_date DESC, r.id DESC",
            $member_id
        )) ?: [];
    }

    /** @return array<int, float> Member id => credit paid back to them, all years. */
    public static function get_credit_refunded_by_member(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT member_id, SUM(amount) AS refunded FROM {$wpdb->prefix}avb_refunds
             WHERE credit_transaction_id IS NOT NULL GROUP BY member_id"
        ) ?: [];
        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row->member_id] = round((float) $row->refunded, 2);
        }
        return $totals;
    }

    /** @return object[] Credit refunds that paid back part of this incoming payment. */
    public static function get_credit_refunds_of_payment(int $credit_transaction_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_refunds WHERE credit_transaction_id = %d ORDER BY id ASC",
            $credit_transaction_id
        )) ?: [];
    }

    /** @return object[] */
    public static function get_refunds_for_transaction(int $transaction_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_refunds WHERE transaction_id = %d ORDER BY id ASC",
            $transaction_id
        )) ?: [];
    }

    /** @return string[] Accounts that paid towards a fee item. */
    public static function get_payer_ibans_for_fee_item(int $fee_item_id): array {
        global $wpdb;
        return $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT t.counterparty_iban
             FROM {$wpdb->prefix}avb_transaction_allocations a
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = a.transaction_id
             WHERE a.fee_item_id = %d AND t.counterparty_iban != ''",
            $fee_item_id
        )) ?: [];
    }

    /**
     * Outgoing transactions not (fully) linked as refund yet, from the first
     * payment towards the fee item on — a refund can't predate the payment.
     *
     * @return object[] Each with ->refunded.
     */
    public static function get_refund_candidate_transactions(int $fee_item_id): array {
        global $wpdb;
        $first_payment = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(t.transaction_date)
             FROM {$wpdb->prefix}avb_transaction_allocations a
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = a.transaction_id
             WHERE a.fee_item_id = %d",
            $fee_item_id
        ));
        return self::get_refund_candidates_since($first_payment !== '' ? $first_payment : '1970-01-01');
    }

    /**
     * Outgoing transactions not (fully) linked as refund yet, on or after a date.
     *
     * @return object[] Each with ->refunded.
     */
    public static function get_refund_candidates_since(string $since): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.transaction_date, t.amount, t.counterparty_name, t.counterparty_iban, t.description,
                    COALESCE(SUM(r.amount), 0) AS refunded
             FROM {$wpdb->prefix}avb_transactions t
             LEFT JOIN {$wpdb->prefix}avb_refunds r ON r.transaction_id = t.id
             WHERE t.direction = 'out' AND t.duplicate_of IS NULL
               AND t.status IN ('ignored', 'matched')
               AND t.transaction_date >= %s
             GROUP BY t.id
             HAVING refunded < t.amount
             ORDER BY t.transaction_date DESC, t.id DESC
             LIMIT 200",
            $since
        )) ?: [];
    }

    // -------------------------------------------------------------------
    // Reminders (see AVBK_Reminders)
    // -------------------------------------------------------------------

    /**
     * Every open fee item with something left to pay, outside closed years,
     * grouped per member: the same items the member page shows as open.
     *
     * @return array<int, object[]> member_id => items, each with ->paid and ->remaining.
     */
    public static function get_open_items_by_member(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT f.*, COALESCE(SUM(a.amount), 0) AS paid
             FROM {$wpdb->prefix}avb_fee_items f
             LEFT JOIN {$wpdb->prefix}avb_transaction_allocations a ON a.fee_item_id = f.id
             WHERE f.status = 'open'
             GROUP BY f.id
             HAVING f.amount_due - paid > 0.005
             ORDER BY f.member_id ASC, f.created_at ASC"
        ) ?: [];
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);
        $by_member = [];
        foreach ($rows as $item) {
            if ($closed_through_year && self::fee_item_book_year($item) <= $closed_through_year) {
                continue;
            }
            $item->paid = (float) $item->paid;
            $item->remaining = round((float) $item->amount_due - $item->paid, 2);
            $by_member[(int) $item->member_id][] = $item;
        }
        return $by_member;
    }

    /**
     * Per member: how often they were mailed about a payment and when last
     * (the first payment request counts as a reminder too, as do the
     * reminder rounds), and when the last payment request of any kind went
     * out (mail log, plus the older per-activity requests of
     * avb_payment_requests).
     *
     * @return array<int, array{reminders: int, last_reminder: ?string, last_request: ?string}>
     */
    public static function get_request_history(): array {
        global $wpdb;
        $history = [];
        $empty = ['reminders' => 0, 'last_reminder' => null, 'last_request' => null];
        $reminders = $wpdb->get_results(
            "SELECT member_id, COUNT(*) AS n, MAX(sent_at) AS last_sent FROM {$wpdb->prefix}avb_mail_log
             WHERE kind IN ('payment_request', 'reminder') AND status = 'sent' AND member_id IS NOT NULL GROUP BY member_id"
        ) ?: [];
        foreach ($reminders as $row) {
            $history[(int) $row->member_id] = ['reminders' => (int) $row->n, 'last_reminder' => $row->last_sent, 'last_request' => $row->last_sent];
        }
        $requests = $wpdb->get_results(
            "SELECT member_id, MAX(sent_at) AS last_sent FROM (
                 SELECT member_id, sent_at FROM {$wpdb->prefix}avb_mail_log
                 WHERE kind IN ('payment_request', 'reminder') AND status = 'sent' AND member_id IS NOT NULL
                 UNION ALL
                 SELECT member_id, requested_at AS sent_at FROM {$wpdb->prefix}avb_payment_requests
             ) r GROUP BY member_id"
        ) ?: [];
        foreach ($requests as $row) {
            $history[(int) $row->member_id] = ['last_request' => $row->last_sent] + ($history[(int) $row->member_id] ?? $empty);
        }
        return $history;
    }

    /** @return int[] Members with an open conversation they started themselves (a question or objection), for Herinneringen. */
    public static function get_open_dispute_member_ids(): array {
        global $wpdb;
        return array_map('intval', $wpdb->get_col("SELECT DISTINCT member_id FROM {$wpdb->prefix}avb_disputes WHERE status = 'open' AND started_by = 'member'") ?: []);
    }

    /**
     * Starts a round: one pending reminder per member. Returns the round id,
     * or the existing round's id when this request_key was used before (a
     * double click or a reload), so nothing is queued twice.
     *
     * @param array<int, array{member_id: int, fee_item_ids: int[], amount: float}> $reminders
     */
    public static function create_reminder_round(string $request_key, string $intro, array $reminders): int {
        global $wpdb;
        $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}avb_reminder_rounds WHERE request_key = %s", $request_key));
        if ($existing) {
            return $existing;
        }
        $inserted = $wpdb->insert("{$wpdb->prefix}avb_reminder_rounds", [
            'request_key' => $request_key,
            'intro'       => $intro,
            'created_by'  => get_current_user_id() ?: null,
            'created_at'  => current_time('mysql'),
        ]);
        if (!$inserted) {
            return 0;
        }
        $round_id = (int) $wpdb->insert_id;
        foreach ($reminders as $reminder) {
            $wpdb->insert("{$wpdb->prefix}avb_reminders", [
                'round_id'     => $round_id,
                'member_id'    => $reminder['member_id'],
                'fee_item_ids' => implode(',', array_map('intval', $reminder['fee_item_ids'])),
                'amount'       => round($reminder['amount'], 2),
            ]);
        }
        self::audit('reminders.round_started', 'reminder_round', $round_id, ['count' => count($reminders)]);
        return $round_id;
    }

    /**
     * Claims up to $limit pending reminders of a round for sending. A row is
     * only returned when this call changed it from pending to sending, so
     * two batches running at once never send the same reminder.
     *
     * @return object[]
     */
    public static function claim_pending_reminders(int $round_id, int $limit): array {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}avb_reminders WHERE round_id = %d AND status = 'pending' ORDER BY id ASC LIMIT %d",
            $round_id,
            $limit
        )) ?: [];
        $claimed = [];
        foreach ($ids as $id) {
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}avb_reminders SET status = 'sending' WHERE id = %d AND status = 'pending'",
                (int) $id
            ));
            if ($changed) {
                $claimed[] = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_reminders WHERE id = %d", (int) $id));
            }
        }
        return array_values(array_filter($claimed));
    }

    /** Records how a claimed reminder ended: sent, failed or skipped. */
    public static function finish_reminder(int $id, string $status, string $error = ''): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_reminders", [
            'status'  => $status,
            'error'   => mb_substr($error, 0, 255),
            'sent_at' => $status === 'sent' ? current_time('mysql') : null,
        ], ['id' => $id]);
    }

    public static function get_reminder_round(int $id): ?object {
        global $wpdb;
        $round = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_reminder_rounds WHERE id = %d", $id));
        if (!$round) {
            return null;
        }
        $round->counts = self::reminder_counts($id);
        return $round;
    }

    /** @return array{pending: int, sending: int, sent: int, failed: int, skipped: int} */
    public static function reminder_counts(int $round_id): array {
        global $wpdb;
        $counts = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}avb_reminders WHERE round_id = %d GROUP BY status",
            $round_id
        )) ?: [];
        foreach ($rows as $row) {
            $counts[$row->status] = (int) $row->n;
        }
        return $counts;
    }

    /** @return object[] The reminders of a round with their outcome. */
    public static function get_reminders_for_round(int $round_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reminders WHERE round_id = %d ORDER BY id ASC",
            $round_id
        )) ?: [];
    }

    /** @return object[] The latest rounds, newest first, each with ->counts. */
    public static function get_reminder_rounds(int $limit = 20): array {
        global $wpdb;
        $rounds = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_reminder_rounds ORDER BY created_at DESC, id DESC LIMIT %d",
            $limit
        )) ?: [];
        foreach ($rounds as $round) {
            $round->counts = self::reminder_counts((int) $round->id);
        }
        return $rounds;
    }

    /**
     * The days payment requests went out (mail log), newest first: they are
     * sent outside reminder rounds, so Eerdere rondes lists them per day.
     *
     * @return object[] Each with ->day (Y-m-d), ->sent, ->failed.
     */
    public static function get_payment_request_days(int $limit = 20): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(sent_at) AS day, SUM(status = 'sent') AS sent, SUM(status = 'failed') AS failed
             FROM {$wpdb->prefix}avb_mail_log WHERE kind = 'payment_request'
             GROUP BY DATE(sent_at) ORDER BY day DESC LIMIT %d",
            $limit
        )) ?: [];
    }

    // -------------------------------------------------------------------
    // Mail log (see avbk_mail())
    // -------------------------------------------------------------------

    /** @param array{kind: string, member_id: ?int, recipient: string, subject: string, body: string, is_html: bool, status: string, error: string} $mail */
    public static function log_mail(array $mail): void {
        global $wpdb;
        $wpdb->insert("{$wpdb->prefix}avb_mail_log", [
            'sent_at'   => current_time('mysql'),
            'kind'      => substr($mail['kind'], 0, 30),
            'member_id' => $mail['member_id'],
            'recipient' => mb_substr($mail['recipient'], 0, 255),
            'subject'   => mb_substr($mail['subject'], 0, 255),
            'body'      => $mail['body'],
            'is_html'   => $mail['is_html'] ? 1 : 0,
            'status'    => $mail['status'],
            'error'     => mb_substr($mail['error'], 0, 255),
            'sent_by'   => get_current_user_id() ?: null,
        ]);
    }

    /**
     * WHERE clause and values for the mail log filters.
     *
     * @param array{kind?: string, member_id?: int, status?: string, search?: string, month?: string, day?: string} $filters
     * @return array{0: string, 1: array<int, int|string>}
     */
    private static function mail_log_where(array $filters): array {
        global $wpdb;
        $where = ['1=1'];
        $values = [];
        $conditions = [
            'kind'      => 'kind = %s',
            'member_id' => 'member_id = %d',
            'status'    => 'status = %s',
        ];
        foreach ($conditions as $key => $sql) {
            if (!empty($filters[$key])) {
                $where[] = $sql;
                $values[] = $filters[$key];
            }
        }
        if (!empty($filters['search'])) {
            $where[] = '(recipient LIKE %s OR subject LIKE %s)';
            $like = '%' . $wpdb->esc_like($filters['search']) . '%';
            array_push($values, $like, $like);
        }
        if (!empty($filters['month']) && preg_match('/^\d{4}-\d{2}$/', $filters['month'])) {
            $where[] = "DATE_FORMAT(sent_at, '%%Y-%%m') = %s";
            $values[] = $filters['month'];
        }
        if (!empty($filters['day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['day'])) {
            $where[] = 'DATE(sent_at) = %s';
            $values[] = $filters['day'];
        }
        return [implode(' AND ', $where), $values];
    }

    /**
     * One page of the mail log, newest first, without bodies.
     *
     * @param array{kind?: string, member_id?: int, status?: string, search?: string, month?: string, day?: string} $filters
     * @return object[]
     */
    public static function get_mail_log(array $filters, int $limit = 50, int $offset = 0): array {
        global $wpdb;
        [$where, $values] = self::mail_log_where($filters);
        $values[] = $limit;
        $values[] = $offset;
        // $where holds only the fixed fragments of mail_log_where(); every value is bound by prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, sent_at, kind, member_id, recipient, subject, status, error, sent_by
             FROM {$wpdb->prefix}avb_mail_log WHERE $where
             ORDER BY sent_at DESC, id DESC LIMIT %d OFFSET %d",
            ...$values
        )) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /** @param array{kind?: string, member_id?: int, status?: string, search?: string, month?: string, day?: string} $filters */
    public static function count_mail_log(array $filters): int {
        global $wpdb;
        [$where, $values] = self::mail_log_where($filters);
        $sql = "SELECT COUNT(*) FROM {$wpdb->prefix}avb_mail_log WHERE $where";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed fragments; values bound by prepare() when there are any.
        return (int) $wpdb->get_var($values ? $wpdb->prepare($sql, ...$values) : $sql);
    }

    public static function get_logged_mail(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_mail_log WHERE id = %d", $id)) ?: null;
    }

    // -------------------------------------------------------------------
    // Expenses: explanations of outgoing transactions (see AVBK_Expenses)
    // -------------------------------------------------------------------

    /**
     * Saves an explanation and its side effects: the transaction becomes
     * matched (Tweede controle), a returned incoming payment is ignored as
     * 'returned', a pending reimbursement is marked paid.
     *
     * @param array<string, mixed> $data Columns of avb_expenses.
     */
    public static function insert_expense(array $data): int {
        global $wpdb;
        $user_id = get_current_user_id() ?: null;
        $related_id = (int) ($data['related_transaction_id'] ?? 0);
        $related = $related_id ? self::get_transaction($related_id) : null;
        $reimbursement_id = (int) ($data['reimbursement_id'] ?? 0);
        $reimbursement = $reimbursement_id ? self::get_reimbursement($reimbursement_id) : null;
        $related_previous = '';
        if ($related) {
            $related_previous = $related->status . ':' . $related->ignore_reason
                . (!empty($related->duplicate_of) ? ':' . (int) $related->duplicate_of : '');
        }
        $inserted = $wpdb->insert("{$wpdb->prefix}avb_expenses", $data + [
            'related_previous'          => $related_previous,
            'reimbursement_marked_paid' => $reimbursement && $reimbursement->status === 'pending' ? 1 : 0,
            'created_by'                => $user_id,
            'created_at'                => current_time('mysql'),
        ]);
        if (!$inserted) {
            return 0;
        }
        $expense_id = (int) $wpdb->insert_id;
        $transaction_id = (int) $data['transaction_id'];
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => 'matched', 'ignore_reason' => '', 'confirmed_by' => $user_id, 'second_approved_by' => null, 'second_approved_at' => null],
            ['id' => $transaction_id]
        );
        if ($related) {
            $wpdb->update("{$wpdb->prefix}avb_transactions", ['status' => 'ignored', 'ignore_reason' => 'returned', 'duplicate_of' => null], ['id' => $related_id]);
        }
        if ($reimbursement && $reimbursement->status === 'pending') {
            self::mark_reimbursement_paid($reimbursement_id, (int) $user_id);
        }
        self::audit('expense.added', 'transaction', $transaction_id, ['expense_id' => $expense_id, 'kind' => (string) $data['kind'], 'related_transaction_id' => $related_id ?: null, 'reimbursement_id' => $reimbursement_id ?: null, 'dispute_id' => !empty($data['dispute_id']) ? (int) $data['dispute_id'] : null]);
        return $expense_id;
    }

    /**
     * Changes an explanation's own fields (kind, category, supplier,
     * activity, dispute, note, document). A change takes back an earlier Tweede
     * controle: what was approved is no longer what is there.
     *
     * @param array<string, mixed> $data Only the fields that change.
     */
    public static function update_expense(int $expense_id, array $data): bool {
        global $wpdb;
        $expense = self::get_expense($expense_id);
        $data = array_intersect_key($data, array_flip(['kind', 'category', 'supplier', 'activity_id', 'dispute_id', 'note', 'document_path', 'document_name']));
        if (!$expense || !$data) {
            return false;
        }
        if ($wpdb->update("{$wpdb->prefix}avb_expenses", $data, ['id' => $expense_id]) === false) {
            return false;
        }
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['second_approved_by' => null, 'second_approved_at' => null],
            ['id' => (int) $expense->transaction_id]
        );
        self::audit('expense.updated', 'transaction', (int) $expense->transaction_id, ['expense_id' => $expense_id, 'fields' => array_keys($data)]);
        return true;
    }

    /**
     * Removes an explanation and undoes its side effects. Returns the stored
     * document name ('' when none) for the caller to delete, or null when the
     * expense doesn't exist.
     */
    public static function delete_expense(int $expense_id): ?string {
        global $wpdb;
        $expense = self::get_expense($expense_id);
        if (!$expense || !$wpdb->delete("{$wpdb->prefix}avb_expenses", ['id' => $expense_id])) {
            return null;
        }
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            ['status' => 'ignored', 'ignore_reason' => 'import_outgoing', 'confirmed_by' => null, 'second_approved_by' => null, 'second_approved_at' => null],
            ['id' => (int) $expense->transaction_id]
        );
        if ($expense->related_transaction_id && str_contains($expense->related_previous, ':')) {
            $parts = explode(':', $expense->related_previous, 3);
            $restore = ['status' => $parts[0], 'ignore_reason' => $parts[1]];
            if (isset($parts[2]) && (int) $parts[2] > 0) {
                $restore['duplicate_of'] = (int) $parts[2];
            }
            $wpdb->update("{$wpdb->prefix}avb_transactions", $restore, ['id' => (int) $expense->related_transaction_id]);
        }
        if ($expense->reimbursement_id && $expense->reimbursement_marked_paid) {
            $wpdb->update("{$wpdb->prefix}avb_reimbursements", ['status' => 'pending', 'paid_at' => null, 'paid_by' => null, 'decided_at' => null], ['id' => (int) $expense->reimbursement_id]);
        }
        self::audit('expense.removed', 'transaction', (int) $expense->transaction_id, ['expense_id' => $expense_id, 'kind' => (string) $expense->kind]);
        return (string) $expense->document_path;
    }

    public static function get_expense(int $id): ?object {
        global $wpdb;
        if (!$id) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_expenses WHERE id = %d", $id)) ?: null;
    }

    public static function get_expense_for_transaction(int $transaction_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_expenses WHERE transaction_id = %d", $transaction_id)) ?: null;
    }

    /** Whether an incoming payment is already explained as sent back. */
    public static function is_returned_payment(int $transaction_id): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}avb_expenses WHERE related_transaction_id = %d", $transaction_id));
    }

    /** The outgoing transaction that sent this incoming payment back, if any. */
    public static function get_return_of_payment(int $transaction_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_expenses WHERE related_transaction_id = %d", $transaction_id)) ?: null;
    }

    /** SQL condition for outgoing transactions without explanation or refund. */
    private static function unexplained_outgoing_where(): string {
        global $wpdb;
        return "t.direction = 'out' AND t.duplicate_of IS NULL AND t.status = 'ignored'
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_expenses e WHERE e.transaction_id = t.id)
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_refunds r WHERE r.transaction_id = t.id)";
    }

    /** @return object[] Outgoing transactions waiting for an explanation, oldest first. */
    public static function get_unexplained_outgoing(int $min_year = 0): array {
        global $wpdb;
        // The condition is a fixed string; only $min_year is a value, bound by prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $where = self::unexplained_outgoing_where();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.* FROM {$wpdb->prefix}avb_transactions t
             WHERE $where AND YEAR(t.transaction_date) >= %d
             ORDER BY t.transaction_date ASC, t.id ASC",
            $min_year
        )) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Outgoing bank payments of a year for the Overzicht: the total, and
     * how many and how much still wait for an explanation in Uitgaven.
     *
     * @return array{total: float, open_count: int, open_amount: float}
     */
    public static function get_outgoing_summary(int $year): array {
        global $wpdb;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is a fixed condition.
        $where = self::unexplained_outgoing_where();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COALESCE(SUM(t.amount), 0) AS total,
                    COALESCE(SUM(CASE WHEN $where THEN 1 ELSE 0 END), 0) AS open_count,
                    COALESCE(SUM(CASE WHEN $where THEN t.amount ELSE 0 END), 0) AS open_amount
             FROM {$wpdb->prefix}avb_transactions t
             WHERE t.direction = 'out' AND t.duplicate_of IS NULL AND YEAR(t.transaction_date) = %d",
            $year
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return [
            'total'       => round((float) ($row->total ?? 0), 2),
            'open_count'  => (int) ($row->open_count ?? 0),
            'open_amount' => round((float) ($row->open_amount ?? 0), 2),
        ];
    }

    public static function count_unexplained_outgoing(int $min_year = 0): int {
        global $wpdb;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $where = self::unexplained_outgoing_where();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions t WHERE $where AND YEAR(t.transaction_date) >= %d",
            $min_year
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Asks a member for the receipt of a payment; returns the request id,
     * or the existing one's when the payment was asked for before.
     */
    public static function create_document_request(int $transaction_id, int $member_id): int {
        global $wpdb;
        $existing = self::get_document_request_for_transaction($transaction_id);
        if ($existing) {
            return (int) $existing->id;
        }
        $inserted = $wpdb->insert("{$wpdb->prefix}avb_document_requests", [
            'transaction_id' => $transaction_id,
            'member_id'      => $member_id,
            'requested_by'   => get_current_user_id() ?: null,
            'requested_at'   => current_time('mysql'),
        ]);
        if (!$inserted) {
            return 0;
        }
        $id = (int) $wpdb->insert_id;
        self::audit('document_request.created', 'transaction', $transaction_id, ['document_request_id' => $id], $member_id);
        return $id;
    }

    public static function get_document_request(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_document_requests WHERE id = %d", $id)) ?: null;
    }

    public static function get_document_request_for_transaction(int $transaction_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_document_requests WHERE transaction_id = %d", $transaction_id)) ?: null;
    }

    /**
     * Requests still waiting for a member's upload, with the payment's
     * date, amount and description, oldest first.
     *
     * @param int[] $member_ids
     * @return object[]
     */
    public static function get_open_document_requests(array $member_ids): array {
        global $wpdb;
        $member_ids = array_values(array_filter(array_map('intval', $member_ids)));
        if (!$member_ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($member_ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is placeholders only.
        return $wpdb->get_results($wpdb->prepare(
            "SELECT d.*, t.transaction_date, t.amount, t.description
             FROM {$wpdb->prefix}avb_document_requests d
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = d.transaction_id
             WHERE d.member_id IN ($in) AND d.document_path = ''
             ORDER BY t.transaction_date ASC, d.id ASC",
            ...$member_ids
        )) ?: [];
    }

    /** The member's upload for a request; false when it already has one. */
    public static function attach_requested_document(int $id, string $path, string $name, int $member_id): bool {
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}avb_document_requests
             SET document_path = %s, document_name = %s, uploaded_by_member_id = %d, uploaded_at = %s
             WHERE id = %d AND document_path = ''",
            $path,
            mb_substr($name, 0, 255),
            $member_id,
            current_time('mysql'),
            $id
        ));
        if ($updated) {
            self::audit('document_request.uploaded', 'document_request', $id, [], $member_id);
        }
        return (bool) $updated;
    }

    /** Withdraws a request; returns its stored document ('' when none), or null when it doesn't exist. */
    public static function delete_document_request(int $id): ?string {
        global $wpdb;
        $request = self::get_document_request($id);
        if (!$request || !$wpdb->delete("{$wpdb->prefix}avb_document_requests", ['id' => $id])) {
            return null;
        }
        self::audit('document_request.withdrawn', 'transaction', (int) $request->transaction_id, ['document_request_id' => $id], (int) $request->member_id);
        return (string) $request->document_path;
    }

    /** @return object[] Explained outgoing transactions of a year, newest first, with the transaction's fields. */
    public static function get_expenses_for_year(int $year): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT e.*, t.transaction_date, t.amount, t.counterparty_name, t.description, t.second_approved_by
             FROM {$wpdb->prefix}avb_expenses e
             JOIN {$wpdb->prefix}avb_transactions t ON t.id = e.transaction_id
             WHERE YEAR(t.transaction_date) = %d
             ORDER BY t.transaction_date DESC, t.id DESC",
            $year
        )) ?: [];
    }

    /** @return string[] Categories used before, most used first. */
    public static function get_expense_categories(): array {
        global $wpdb;
        return $wpdb->get_col(
            "SELECT category FROM {$wpdb->prefix}avb_expenses WHERE category != '' GROUP BY category ORDER BY COUNT(*) DESC, category ASC LIMIT 50"
        ) ?: [];
    }

    /** @return object[] Incoming payments from the same account, before the outgoing one, not allocated and not sent back yet. */
    /** @return object[] Earlier unallocated incoming payments (including ones marked as duplicate) from the same account or with the same amount, not already explained as returned. */
    public static function get_returned_payment_candidates(object $outgoing): array {
        global $wpdb;
        $iban = trim((string) $outgoing->counterparty_iban);
        $amount = (float) $outgoing->amount;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.transaction_date, t.amount, t.status, t.ignore_reason, t.duplicate_of, t.counterparty_name, t.counterparty_iban, t.description
             FROM {$wpdb->prefix}avb_transactions t
             WHERE t.direction = 'in'
               AND t.status IN ('ignored', 'unmatched', 'suggested', 'duplicate')
               AND ((%s <> '' AND t.counterparty_iban = %s) OR ABS(t.amount - %f) < 0.005)
               AND t.transaction_date <= %s
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_expenses e WHERE e.related_transaction_id = t.id)
             ORDER BY t.transaction_date DESC LIMIT 20",
            $iban,
            $iban,
            $amount,
            $outgoing->transaction_date
        )) ?: [];
    }

    /** @return object[] Unexplained outgoing transfers on or after an incoming payment with the same amount, for marking the incoming payment as already returned from Te controleren. */
    public static function get_outgoing_return_candidates(object $incoming): array {
        global $wpdb;
        $amount = (float) $incoming->amount;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.transaction_date, t.amount, t.status, t.counterparty_name, t.counterparty_iban, t.description
             FROM {$wpdb->prefix}avb_transactions t
             WHERE t.direction = 'out' AND t.duplicate_of IS NULL
               AND t.status = 'ignored'
               AND ABS(t.amount - %f) < 0.005
               AND t.transaction_date >= %s
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_expenses e WHERE e.transaction_id = t.id)
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_refunds r WHERE r.transaction_id = t.id)
             ORDER BY t.transaction_date ASC, t.id ASC LIMIT 20",
            $amount,
            $incoming->transaction_date
        )) ?: [];
    }

    /** @return object[] Pending reimbursements and paid ones not linked to a transfer yet. */
    public static function get_reimbursement_candidates(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT r.* FROM {$wpdb->prefix}avb_reimbursements r
             WHERE r.status IN ('pending', 'paid')
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}avb_expenses e WHERE e.reimbursement_id = r.id)
             ORDER BY r.created_at DESC LIMIT 100"
        ) ?: [];
    }

    /**
     * Number of assigned incoming bank payments per year. Duplicate import
     * copies are deliberately excluded: they are bookkeeping safeguards,
     * not payments that should ever be assigned independently.
     *
     * @return array<int,int> year => transaction count, newest year first.
     */
    public static function get_assigned_payment_counts_by_year(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT YEAR(transaction_date) AS payment_year, COUNT(*) AS payment_count
             FROM {$wpdb->prefix}avb_transactions
             WHERE direction = 'in' AND duplicate_of IS NULL
               AND (status = 'matched' OR EXISTS (
                   SELECT 1 FROM {$wpdb->prefix}avb_transaction_allocations a WHERE a.transaction_id = {$wpdb->prefix}avb_transactions.id
               ))
             GROUP BY YEAR(transaction_date)
             ORDER BY payment_year DESC"
        ) ?: [];

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->payment_year] = (int) $row->payment_count;
        }
        return $counts;
    }

    /**
     * Sends every assigned incoming payment in one calendar year back to
     * the normal review queue. Bank rows/import history are preserved; only
     * their allocations and approvals are undone via the same safe path as
     * the per-transaction correction action.
     */
    public static function revert_assigned_payments_for_year(int $year): int {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}avb_transactions
             WHERE direction = 'in' AND duplicate_of IS NULL
               AND (status = 'matched' OR EXISTS (
                   SELECT 1 FROM {$wpdb->prefix}avb_transaction_allocations a WHERE a.transaction_id = {$wpdb->prefix}avb_transactions.id
               ))
               AND YEAR(transaction_date) = %d
             ORDER BY transaction_date ASC, id ASC",
            $year
        ));

        foreach ($ids as $id) {
            self::revert_transaction_to_review((int) $id);
        }
        self::audit('transactions.reverted_year', '', 0, ['year' => $year, 'count' => count($ids)]);
        return count($ids);
    }

    /**
     * Undoes a wrong confirmation spotted during second-controle: removes
     * every allocation this transaction made and puts it back in the
     * review queue (as 'suggested' when usable suggestion fields remain,
     * otherwise 'unmatched') to be redone
     * correctly. An ad-hoc "other" fee item (Drank/Overig/...) created
     * solely for this transaction is deleted outright rather than left
     * behind half-paid and orphaned; a real contribution/camp/event item
     * just has its allocation removed, which reopens it (remaining =
     * amount_due - paid is always computed live from allocations, never
     * stored) — the item itself is never touched.
     */
    /**
     * An outgoing transaction is linked as a refund or explained as an
     * expense; there is no review queue for it to go back to, so both are
     * undone and it waits under Uitgaven again.
     */
    private static function unlink_outgoing_transaction(int $transaction_id): void {
        self::delete_refunds_for_transaction($transaction_id);
        $expense = self::get_expense_for_transaction($transaction_id);
        $document = $expense ? (string) self::delete_expense((int) $expense->id) : '';
        if ($document !== '' && class_exists('AVBK_Reimbursements')) {
            wp_delete_file(AVBK_Reimbursements::receipts_dir() . '/' . basename($document));
        }
    }

    /** Credit paid back from a payment is no longer credit once the payment goes back to review: unlinks those refunds. */
    private static function unlink_credit_refunds_of_payment(int $transaction_id): void {
        foreach (self::get_credit_refunds_of_payment($transaction_id) as $credit_refund) {
            self::delete_refund((int) $credit_refund->id);
        }
    }

    public static function revert_transaction_to_review(int $transaction_id): void {
        global $wpdb;
        $transaction = self::get_transaction($transaction_id);
        if ($transaction && $transaction->direction === 'out') {
            self::unlink_outgoing_transaction($transaction_id);
            return;
        }
        self::unlink_credit_refunds_of_payment($transaction_id);
        self::audit('transaction.reverted', 'transaction', $transaction_id, [
            'status'  => [$transaction->status ?? '', 'review'],
            'removed' => self::allocation_snapshot($transaction_id),
        ]);
        $review_status = $transaction
            && (trim((string) $transaction->suggested_member_ids) !== '' || trim((string) $transaction->suggested_type) !== '')
                ? 'suggested'
                : 'unmatched';
        foreach (self::get_allocations_for_transaction($transaction_id) as $a) {
            $other_allocations = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transaction_allocations WHERE fee_item_id = %d AND id != %d",
                $a->fee_item_id, $a->id
            ));
            $wpdb->delete("{$wpdb->prefix}avb_transaction_allocations", ['id' => $a->id]);
            if (!$other_allocations) {
                $fee_item = self::get_fee_item((int) $a->fee_item_id);
                // Only the ad-hoc regels (Drank/Eten/Weekend/Overig, with
                // no avb_orders row) are safe to delete here — confirming
                // again just recreates one via create_other_fee_item(). A
                // tshirt/book order's fee item has no such recreation path
                // (incident 2026-10-29: reverting a transaction deleted an
                // order's only fee item, orphaning avb_orders.fee_item_id
                // and leaving nothing to re-pick for that order's amount on
                // re-confirm), so it must survive the revert — it goes back
                // to simply being open and unallocated, exactly as intended.
                $has_order = $fee_item ? (bool) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}avb_orders WHERE fee_item_id = %d",
                    $a->fee_item_id
                )) : false;
                if ($fee_item && $fee_item->type === 'other' && !$has_order) {
                    $wpdb->delete("{$wpdb->prefix}avb_fee_items", ['id' => $a->fee_item_id]);
                }
            }
        }
        $wpdb->update(
            "{$wpdb->prefix}avb_transactions",
            [
                'status'              => $review_status,
                'ignore_reason'       => '',
                'confirmed_by'        => null,
                'second_approved_by'  => null,
                'second_approved_at'  => null,
                'draft_data'          => null,
            ],
            ['id' => $transaction_id]
        );
    }

    // -------------------------------------------------------------------
    // Known IBANs — learned the first time a transaction is confirmed for
    // a member, so later imports from the same IBAN auto-match even with
    // a generic description.
    // -------------------------------------------------------------------

    /**
     * Adds this (iban, member) pairing if it's new — never removes any
     * other member already linked to the same IBAN (joint accounts
     * genuinely belong to more than one person).
     *
     * $confirmed marks whether this sighting is confident enough to also
     * grant credit eligibility (see get_credit_transactions_for_member()):
     * true for a single-payer match or a member's own self-registered
     * reimbursement IBAN, false for a sighting that only arose because
     * this member was ONE OF SEVERAL people whose item got paid from a
     * split transaction — that alone says this account paid for them, not
     * that they own or co-own it. Matching suggestions (find_candidates_*)
     * use every known IBAN regardless of $confirmed; only the credit
     * calculation filters on it. A pairing can be upgraded from
     * unconfirmed to confirmed by a later, more confident sighting, but
     * never downgraded by an earlier call losing a race.
     */
    public static function remember_iban(int $member_id, string $iban, string $account_name = '', bool $confirmed = true): void {
        global $wpdb;
        $iban = strtoupper(str_replace(' ', '', $iban));
        if ($iban === '') {
            return;
        }
        // ON DUPLICATE KEY UPDATE only fills in account_name if it was
        // still empty — a payment's counterparty_name is the bank's own
        // "tenaamstelling" and should win over a blank, but never overwrite
        // a name we already have from an earlier, possibly more complete,
        // sighting of the same (iban, member) pair.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}avb_known_ibans (member_id, iban, account_name, confirmed) VALUES (%d, %s, %s, %d)
             ON DUPLICATE KEY UPDATE
                account_name = IF(account_name = '', VALUES(account_name), account_name),
                confirmed = GREATEST(confirmed, VALUES(confirmed))",
            $member_id, $iban, $account_name, $confirmed ? 1 : 0
        ));
    }

    /**
     * Every distinct IBAN known system-wide, regardless of member — lets
     * the penningmeester search/pick an account outside the declarant's
     * own household (e.g. paying out to someone else entirely) when
     * correcting a reimbursement, rather than being limited to
     * get_known_ibans_for_member()'s narrower household scope.
     * @return object[] Each with ->iban and ->account_name.
     */
    public static function get_all_known_ibans(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT iban, MAX(account_name) AS account_name FROM {$wpdb->prefix}avb_known_ibans GROUP BY iban ORDER BY account_name, iban"
        );
    }

    /** Every member known to be associated with this IBAN — could be more than one (joint account). */
    public static function get_member_ids_by_iban(string $iban): array {
        global $wpdb;
        $iban = strtoupper(str_replace(' ', '', $iban));
        if ($iban === '') {
            return [];
        }
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT member_id FROM {$wpdb->prefix}avb_known_ibans WHERE iban = %s", $iban
        )));
    }

    /**
     * Same as get_member_ids_by_iban(), but confirmed owners only — e.g. a
     * housemate's known_ibans row that lets their own transfers be matched
     * from a parent's account, but isn't a confirmed claim that they're a
     * real co-owner of it. This is the narrower set that should actually be
     * treated as "also owns this account" (get_credit_transactions_for_member()
     * itself only grants a member visibility into a transaction's leftover
     * credit via a confirmed row).
     */
    public static function get_confirmed_member_ids_by_iban(string $iban): array {
        global $wpdb;
        $iban = strtoupper(str_replace(' ', '', $iban));
        if ($iban === '') {
            return [];
        }
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT member_id FROM {$wpdb->prefix}avb_known_ibans WHERE iban = %s AND confirmed = 1", $iban
        )));
    }

    /** Only confident when exactly one member is known for this IBAN — a shared/joint account is ambiguous and belongs in manual review, not an auto-match. */
    /**
     * The members each transaction involves: owners of its account and
     * members its money was allocated to or for.
     *
     * @param int[] $transaction_ids
     * @return array<int, int[]> Transaction id => member ids.
     */
    public static function get_members_involved_in_transactions(array $transaction_ids): array {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $transaction_ids)));
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is placeholders only.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id AS transaction_id, k.member_id FROM {$wpdb->prefix}avb_transactions t
             JOIN {$wpdb->prefix}avb_known_ibans k ON k.iban = t.counterparty_iban
             WHERE t.id IN ($in) AND t.counterparty_iban != ''
             UNION
             SELECT a.transaction_id, a.member_id FROM {$wpdb->prefix}avb_transaction_allocations a WHERE a.transaction_id IN ($in)
             UNION
             SELECT a.transaction_id, f.member_id FROM {$wpdb->prefix}avb_transaction_allocations a
             JOIN {$wpdb->prefix}avb_fee_items f ON f.id = a.fee_item_id WHERE a.transaction_id IN ($in)",
            ...array_merge($ids, $ids, $ids)
        )) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $involved = [];
        foreach ($rows as $row) {
            $involved[(int) $row->transaction_id][] = (int) $row->member_id;
        }
        return $involved;
    }

    public static function find_member_id_by_iban(string $iban): ?int {
        $member_ids = self::get_member_ids_by_iban($iban);
        return count($member_ids) === 1 ? $member_ids[0] : null;
    }

    /**
     * The reverse lookup — every IBAN seen for this member, their literal
     * housemates (same address — a shared account is often registered to
     * just one of them) and housemates' partners, most recently learned
     * first, deduped by IBAN. Used to suggest where to pay a reimbursement
     * (see AVBK_Reimbursements).
     *
     * Deliberately narrower than get_manageable_members(), which is
     * "family OR same address" (edit permissions) and would also pull in
     * grown-up children who've moved out — see
     * class-member-profile-form.php's own housemates/family_elsewhere
     * split for the same distinction, replicated here.
     * @return object[] Each with ->iban and ->account_name.
     */
    public static function get_known_ibans_for_member(int $member_id): array {
        global $wpdb;
        $household_ids = [$member_id];
        foreach (AVPVH_DB::get_manageable_members($member_id) as $hg) {
            if ((int) $hg->id !== $member_id && AVPVH_DB::has_same_address($member_id, (int) $hg->id)) {
                $household_ids[] = (int) $hg->id;
            }
        }
        $today = current_time('Y-m-d');
        foreach ($household_ids as $housemate_id) {
            foreach (AVPVH_DB::get_relationships($housemate_id) as $rel) {
                if ($rel->category !== 'partner') {
                    continue;
                }
                if ($rel->valid_from && $rel->valid_from > $today) {
                    continue;
                }
                if ($rel->valid_until && $rel->valid_until < $today) {
                    continue;
                }
                if (!in_array((int) $rel->other_id, $household_ids, true)) {
                    $household_ids[] = (int) $rel->other_id;
                }
            }
        }

        $placeholders = implode(',', array_fill(0, count($household_ids), '%d'));
        // $placeholders is a generated run of %d, one per id, filled in by prepare() below; PHPCS can't see that.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT iban, MAX(account_name) AS account_name, MAX(created_at) AS created_at, GROUP_CONCAT(DISTINCT member_id) AS holder_ids
             FROM {$wpdb->prefix}avb_known_ibans WHERE member_id IN ($placeholders)
             GROUP BY iban ORDER BY created_at DESC",
            $household_ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        return self::order_household_ibans($rows ?: [], $member_id, $household_ids);
    }

    /**
     * Incoming payments not assigned yet from a known account of this
     * member or a housemate (get_known_ibans_for_member()): received, but
     * not in the balance until the treasurer assigns them.
     *
     * @return object[]
     */
    public static function get_unassigned_incoming_for_member(int $member_id): array {
        $ibans = array_map(static fn($k) => (string) $k->iban, self::get_known_ibans_for_member($member_id));
        return self::get_unassigned_incoming_from_ibans($ibans);
    }

    /**
     * Incoming payments from these accounts that are not assigned yet: still
     * in Te controleren (unmatched or suggested), so not in any balance.
     * Newest first.
     *
     * @param string[] $ibans
     * @return object[]
     */
    public static function get_unassigned_incoming_from_ibans(array $ibans): array {
        global $wpdb;
        $ibans = array_values(array_unique(array_filter(array_map('strval', $ibans))));
        if (!$ibans) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ibans), '%s'));
        // $placeholders is a generated run of %s, one per IBAN, filled in by prepare() below; PHPCS can't see that.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, transaction_date, amount, counterparty_name, counterparty_iban, description, status, suggested_type
             FROM {$wpdb->prefix}avb_transactions
             WHERE direction = 'in' AND status IN ('unmatched', 'suggested') AND counterparty_iban IN ($placeholders)
             ORDER BY transaction_date DESC, id DESC",
            $ibans
        )) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
    }

    /**
     * Parents' accounts first, so a refund goes to whoever paid: accounts
     * of household members who are no child of another household member,
     * the member's own first, then the children's. Newest first within
     * each group (the order the rows come in).
     *
     * @param object[] $rows Each with ->holder_ids, comma-separated member ids.
     * @param int[]    $household_ids
     * @return object[]
     */
    public static function order_household_ibans(array $rows, int $member_id, array $household_ids): array {
        $children = array_values(array_filter($household_ids, static function (int $id) use ($household_ids): bool {
            foreach ($household_ids as $other) {
                if ($other !== $id && AVPVH_DB::is_parent_of($other, $id)) {
                    return true;
                }
            }
            return false;
        }));
        $rank = static function (object $row) use ($member_id, $household_ids, $children): int {
            $holders = array_intersect(array_map('intval', explode(',', (string) ($row->holder_ids ?? ''))), $household_ids);
            $parents = array_diff($holders, $children);
            if (!$parents) {
                return 2;
            }
            return in_array($member_id, $parents, true) ? 0 : 1;
        };
        usort($rows, static fn(object $a, object $b): int => $rank($a) <=> $rank($b));
        return $rows;
    }

    /**
     * Unlike get_known_ibans_for_member(), no household expansion — just
     * this member's own directly-attributed IBANs. Attribution is already
     * correct at the source (a parent paying for a child's fee gets
     * remember_iban()'d against the child, not the parent — see
     * AVBK_Import's confirm-handler), so showing a participant's own
     * account(s) here (e.g. the "Bank(en)" column on Activiteit
     * betalingen) shouldn't also surface a parent's or housemate's
     * unrelated account just because they share an address.
     * @return object[] Each with ->iban and ->account_name.
     */
    public static function get_own_known_ibans(int $member_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT iban, MAX(account_name) AS account_name, MAX(created_at) AS created_at
             FROM {$wpdb->prefix}avb_known_ibans WHERE member_id = %d
             GROUP BY iban ORDER BY created_at DESC",
            $member_id
        ));
    }

    /** Initial contents for a new/migrated site; runtime lookup never uses these arrays. */
    private static function seed_iban_bank_tables(): void {
        global $wpdb;
        $formats = [
            ['NL', 'Nederland', 5, 4],
            ['BE', 'België', 5, 3],
        ];
        foreach ($formats as [$country_code, $country_name, $position, $length]) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->prefix}avb_iban_country_formats
                 (country_code, country_name, bank_code_position, bank_code_length)
                 VALUES (%s, %s, %d, %d)",
                $country_code,
                $country_name,
                $position,
                $length
            ));
        }

        $codes = [
            ['NL', 'INGB', 'INGB', 'ING'],
            ['NL', 'RABO', 'RABO', 'Rabobank'],
            ['NL', 'ABNA', 'ABNA', 'ABN AMRO'],
            ['NL', 'TRIO', 'TRIO', 'Triodos Bank'],
            ['NL', 'SNSB', 'SNSB', 'SNS Bank'],
            ['NL', 'ASNB', 'ASNB', 'ASN Bank'],
            ['NL', 'RBRB', 'RBRB', 'RegioBank'],
            ['NL', 'KNAB', 'KNAB', 'Knab'],
            ['NL', 'BUNQ', 'BUNQ', 'bunq'],
            ['NL', 'FVLB', 'FVLB', 'Van Lanschot'],
            ['NL', 'REVO', 'REVO', 'Revolut'],
            ['BE', '694', '694', 'Deutsche Bank'],
            ['BE', '700', '709', 'Crelan'],
            ['BE', '719', '722', 'ABN AMRO'],
            ['BE', '725', '727', 'KBC Bank'],
            ['BE', '728', '729', 'CBC Banque'],
            ['BE', '730', '731', 'KBC Bank'],
            ['BE', '732', '732', 'CBC Banque'],
            ['BE', '733', '741', 'KBC Bank'],
            ['BE', '742', '742', 'CBC Banque'],
            ['BE', '743', '749', 'KBC Bank'],
            ['BE', '750', '765', 'Crelan'],
            ['BE', '772', '774', 'Crelan'],
            ['BE', '775', '799', 'Belfius'],
            ['BE', '800', '806', 'Crelan'],
            ['BE', '824', '824', 'ING België'],
            ['BE', '825', '826', 'Deutsche Bank'],
            ['BE', '828', '828', 'ING België'],
            ['BE', '830', '839', 'Belfius'],
            ['BE', '845', '845', 'Bank Degroof Petercam'],
            ['BE', '850', '853', 'Crelan'],
            ['BE', '859', '866', 'Crelan'],
            ['BE', '868', '868', 'KBC Bank'],
            ['BE', '871', '871', 'Bank Nagelmackers'],
            ['BE', '873', '873', 'bpost bank'],
            ['BE', '876', '876', 'MeDirect Bank'],
            ['BE', '877', '879', 'Bank Nagelmackers'],
            ['BE', '880', '881', 'ING België'],
            ['BE', '883', '884', 'ING België'],
            ['BE', '887', '888', 'ING België'],
            ['BE', '890', '899', 'vdk bank'],
            ['BE', '910', '910', 'ING België'],
            ['BE', '920', '920', 'ING België'],
            ['BE', '922', '923', 'ING België'],
            ['BE', '929', '931', 'ING België'],
            ['BE', '934', '934', 'ING België'],
            ['BE', '936', '936', 'ING België'],
            ['BE', '939', '939', 'ING België'],
            ['BE', '950', '959', 'Beobank'],
            ['BE', '960', '960', 'ABN AMRO'],
            ['BE', '961', '961', 'ING België'],
            ['BE', '963', '963', 'Crelan'],
            ['BE', '971', '971', 'ING België'],
            ['BE', '973', '973', 'Argenta Spaarbank'],
            ['BE', '975', '975', 'Crelan'],
            ['BE', '976', '976', 'ING België'],
            ['BE', '978', '980', 'Argenta Spaarbank'],
            ['BE', '981', '984', 'bpost bank'],
        ];
        foreach ($codes as [$country_code, $start, $end, $bank_name]) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->prefix}avb_iban_bank_codes
                 (country_code, code_start, code_end, bank_name) VALUES (%s, %s, %s, %s)",
                $country_code,
                $start,
                $end,
                $bank_name
            ));
        }
        self::clear_iban_bank_caches();
    }

    private static function clear_iban_bank_caches(): void {
        self::$iban_country_format_cache = null;
        self::$iban_bank_code_cache = null;
    }

    public static function get_iban_country_formats(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}avb_iban_country_formats ORDER BY country_code"
        ) ?: [];
    }

    public static function get_iban_bank_codes(string $country_code = ''): array {
        global $wpdb;
        $country_code = strtoupper(trim($country_code));
        if ($country_code !== '') {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}avb_iban_bank_codes
                 WHERE country_code = %s ORDER BY code_start, code_end, bank_name",
                $country_code
            )) ?: [];
        }
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}avb_iban_bank_codes
             ORDER BY country_code, code_start, code_end, bank_name"
        ) ?: [];
    }

    public static function save_iban_country_format(string $country_code, string $country_name, int $position, int $length): bool {
        global $wpdb;
        $country_code = strtoupper(trim($country_code));
        $country_name = trim($country_name);
        if (!preg_match('/^[A-Z]{2}$/', $country_code) || $country_name === ''
            || $position < 1 || $position > 34 || $length < 1 || $length > 16
            || $position + $length - 1 > 34) {
            return false;
        }
        $incompatible_codes = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_iban_bank_codes
             WHERE country_code = %s AND (CHAR_LENGTH(code_start) != %d OR CHAR_LENGTH(code_end) != %d)",
            $country_code,
            $length,
            $length
        ));
        if ($incompatible_codes > 0) {
            return false;
        }
        $result = $wpdb->replace("{$wpdb->prefix}avb_iban_country_formats", [
            'country_code' => $country_code,
            'country_name' => $country_name,
            'bank_code_position' => $position,
            'bank_code_length' => $length,
        ], ['%s', '%s', '%d', '%d']);
        self::clear_iban_bank_caches();
        return $result !== false;
    }

    public static function delete_iban_country_format(string $country_code): void {
        global $wpdb;
        $country_code = strtoupper(trim($country_code));
        if (!preg_match('/^[A-Z]{2}$/', $country_code)) {
            return;
        }
        $wpdb->query('START TRANSACTION');
        $wpdb->delete("{$wpdb->prefix}avb_iban_bank_codes", ['country_code' => $country_code], ['%s']);
        $wpdb->delete("{$wpdb->prefix}avb_iban_country_formats", ['country_code' => $country_code], ['%s']);
        $wpdb->query('COMMIT');
        self::clear_iban_bank_caches();
    }

    public static function save_iban_bank_code(int $id, string $country_code, string $start, string $end, string $bank_name): bool {
        global $wpdb;
        $country_code = strtoupper(trim($country_code));
        $start = strtoupper(preg_replace('/\s+/', '', $start));
        $end = strtoupper(preg_replace('/\s+/', '', $end !== '' ? $end : $start));
        $bank_name = trim($bank_name);
        $format = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_iban_country_formats WHERE country_code = %s",
            $country_code
        ));
        if (!$format || $bank_name === '' || !preg_match('/^[A-Z0-9]+$/', $start)
            || !preg_match('/^[A-Z0-9]+$/', $end)
            || strlen($start) !== (int) $format->bank_code_length
            || strlen($end) !== (int) $format->bank_code_length
            || strcmp($start, $end) > 0) {
            return false;
        }
        $overlap = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}avb_iban_bank_codes
             WHERE country_code = %s AND id != %d
               AND NOT (code_end < %s OR code_start > %s)
             LIMIT 1",
            $country_code,
            $id,
            $start,
            $end
        ));
        if ($overlap) {
            return false;
        }
        $data = [
            'country_code' => $country_code,
            'code_start' => $start,
            'code_end' => $end,
            'bank_name' => $bank_name,
        ];
        $result = $id
            ? $wpdb->update("{$wpdb->prefix}avb_iban_bank_codes", $data, ['id' => $id], ['%s', '%s', '%s', '%s'], ['%d'])
            : $wpdb->insert("{$wpdb->prefix}avb_iban_bank_codes", $data, ['%s', '%s', '%s', '%s']);
        self::clear_iban_bank_caches();
        return $result !== false;
    }

    public static function delete_iban_bank_code(int $id): void {
        global $wpdb;
        if ($id > 0) {
            $wpdb->delete("{$wpdb->prefix}avb_iban_bank_codes", ['id' => $id], ['%d']);
            self::clear_iban_bank_caches();
        }
    }

    /** First two letters of an IBAN — its country code (e.g. "NL"), empty for anything too short to have one. */
    public static function iban_country(string $iban): string {
        $iban = strtoupper(str_replace(' ', '', $iban));
        return mb_strlen($iban) >= 2 ? substr($iban, 0, 2) : '';
    }

    /** Readable bank name using the configured country format and code ranges. */
    public static function iban_bank_name(string $iban): string {
        global $wpdb;
        $iban = strtoupper(str_replace(' ', '', $iban));
        if (mb_strlen($iban) < 5) {
            return '';
        }
        if (self::$iban_country_format_cache === null) {
            self::$iban_country_format_cache = [];
            foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}avb_iban_country_formats") ?: [] as $format) {
                self::$iban_country_format_cache[$format->country_code] = $format;
            }
        }
        $country = self::iban_country($iban);
        $format = self::$iban_country_format_cache[$country] ?? null;
        if (!$format) {
            return substr($iban, 4, 4);
        }
        $position = max(0, (int) $format->bank_code_position - 1);
        $length = (int) $format->bank_code_length;
        if (strlen($iban) < $position + $length) {
            return '';
        }
        $code = substr($iban, $position, $length);
        if (self::$iban_bank_code_cache === null) {
            self::$iban_bank_code_cache = [];
            foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}avb_iban_bank_codes ORDER BY code_start, code_end") ?: [] as $row) {
                self::$iban_bank_code_cache[$row->country_code][] = $row;
            }
        }
        foreach (self::$iban_bank_code_cache[$country] ?? [] as $row) {
            if (strcmp($code, $row->code_start) >= 0 && strcmp($code, $row->code_end) <= 0) {
                return $row->bank_name;
            }
        }
        return $code;
    }

    // -------------------------------------------------------------------
    // Generic per-activity betaalverzoeklink + QR (not per-member) — see
    // AVBK_Admin's activity-payments handlers.
    // -------------------------------------------------------------------

    /** Strips any leading text before "https"/"http" — a pasted link is often prefixed with a share-message ("Bekijk mijn Tikkie: https://..."), and only the URL itself is worth keeping. Leaves the input as-is if no http(s) is found. */
    public static function strip_url_prefix(string $text): string {
        $text = trim($text);
        if (preg_match('/https?:\/\/\S+/i', $text, $m)) {
            return trim($m[0]);
        }
        return $text;
    }

    /** The saved generic betaalverzoek (link + QR) for an activity, or null if none is set. */
    public static function get_activity_payment_link(int $activity_id): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_activity_payment_links WHERE activity_id = %d",
            $activity_id
        ));
        if ($row && !self::is_https_payment_url((string) $row->payment_url)) {
            $row->payment_url = '';
        }
        return $row ?: null;
    }

    public static function is_https_payment_url(string $url): bool {
        $parts = wp_parse_url($url);
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** Saves/replaces the activity's generic betaalverzoeklink; pass '' to clear it without touching the QR. The URL is reduced via strip_url_prefix() before storing, matching what's shown. */
    public static function save_activity_payment_url(int $activity_id, string $url): void {
        global $wpdb;
        $url = self::strip_url_prefix($url);
        if ($url !== '' && !self::is_https_payment_url($url)) {
            throw new \InvalidArgumentException('Gebruik een geldige https://-betaallink.');
        }
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT activity_id FROM {$wpdb->prefix}avb_activity_payment_links WHERE activity_id = %d",
            $activity_id
        ));
        if ($exists) {
            $wpdb->update("{$wpdb->prefix}avb_activity_payment_links", ['payment_url' => $url], ['activity_id' => $activity_id]);
        } else {
            $wpdb->insert("{$wpdb->prefix}avb_activity_payment_links", ['activity_id' => $activity_id, 'payment_url' => $url]);
        }
    }

    /** Saves/replaces the activity's generic betaalverzoek-QR image (raw bytes) without touching the link. */
    public static function save_activity_payment_qr(int $activity_id, string $image_data, string $mime): void {
        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT activity_id FROM {$wpdb->prefix}avb_activity_payment_links WHERE activity_id = %d",
            $activity_id
        ));
        $fields = ['qr_image' => $image_data, 'qr_image_mime' => $mime];
        if ($exists) {
            $wpdb->update("{$wpdb->prefix}avb_activity_payment_links", $fields, ['activity_id' => $activity_id]);
        } else {
            $fields['activity_id'] = $activity_id;
            $wpdb->insert("{$wpdb->prefix}avb_activity_payment_links", $fields);
        }
    }

    /** Removes just the QR image, keeping any saved link. */
    public static function delete_activity_payment_qr(int $activity_id): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_activity_payment_links", ['qr_image' => null, 'qr_image_mime' => ''], ['activity_id' => $activity_id]);
    }

    /** Removes just the link, keeping any saved QR. */
    public static function delete_activity_payment_url(int $activity_id): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_activity_payment_links", ['payment_url' => ''], ['activity_id' => $activity_id]);
    }

    // -------------------------------------------------------------------
    // Activity deletion — answers avpvh-members' avpvh_activity_delete_blockers
    // filter (see avpvh-members PR #67, "Activiteit verwijderen" on de
    // Activiteiten-pagina) so a delete only succeeds once nothing here still
    // references the activity. avpvh-members checks its own participants;
    // this covers every avb_* table with its own activity_id column.
    // -------------------------------------------------------------------

    /** @param string[] $reasons */
    public static function activity_delete_blockers(array $reasons, int $activity_id): array {
        global $wpdb;

        // [singular label, plural label, COUNT query] — one per avb_* table
        // that carries activity_id. avb_book_orders/avb_orders/
        // avb_congress_registrations only reference an activity indirectly
        // via fee_item_id, so they're already covered: a still-open order
        // or registration implies its fee_item_id's avb_fee_items row is
        // still there too, which already blocks below.
        $sources = [
            ['tarief', 'tarieven', "SELECT COUNT(*) FROM {$wpdb->prefix}avb_activity_rates WHERE activity_id = %d"],
            ['contributie-/bijdragepost', 'contributie-/bijdrageposten', "SELECT COUNT(*) FROM {$wpdb->prefix}avb_fee_items WHERE activity_id = %d"],
            ['transactie', 'transacties', "SELECT COUNT(*) FROM {$wpdb->prefix}avb_transactions WHERE activity_id = %d"],
            ['aanmelding (sheet-import)', 'aanmeldingen (sheet-import)', "SELECT COUNT(*) FROM {$wpdb->prefix}avb_sheet_participation_meta WHERE activity_id = %d"],
            ['betaalverzoek', 'betaalverzoeken', "SELECT COUNT(*) FROM {$wpdb->prefix}avb_payment_requests WHERE activity_id = %d"],
            ['generiek betaalverzoek (link/QR)', 'generieke betaalverzoeken (link/QR)', "SELECT COUNT(*) FROM {$wpdb->prefix}avb_activity_payment_links WHERE activity_id = %d"],
        ];
        foreach ($sources as [$singular, $plural, $sql]) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is one of the hardcoded literal query templates in $sources above, not user input.
            $count = (int) $wpdb->get_var($wpdb->prepare($sql, $activity_id));
            if ($count > 0) {
                $reasons[] = $count . ' ' . ($count === 1 ? $singular : $plural);
            }
        }
        return $reasons;
    }

    /**
     * The sheet-import config saved per activity (AVBK_Sheet_Import::
     * get_config()/save_config(), option avbk_sheet_import_<id>) is just a
     * column-mapping/cache, never financial data — safe to discard once
     * activity_delete_blockers() already guaranteed nothing else references
     * the activity.
     */
    public static function cleanup_deleted_activity(int $activity_id): void {
        delete_option("avbk_sheet_import_{$activity_id}");
    }

    // -------------------------------------------------------------------
    // Congress/reunion public registration — see AVBK_Congress.
    // -------------------------------------------------------------------

    /**
     * Resolves a registrant to an avm_members row: exact e-mail match wins
     * (strongest signal — directory e-mail addresses are globally unique), then
     * optionally an exact first+last name match for trusted callers. Public
     * email confirmations pass false: email access does not prove a name.
     * Existing email addresses and identities are never changed here.
     *
     * Zero or ambiguous (>1) name matches both fall through to creating a
     * brand-new visitor member — cheap to reverse (deactivate/merge later)
     * versus the alternative of guessing wrong and attaching a payment to
     * the wrong person. The ambiguous case is flagged via $review_note so
     * the treasurer can spot and reconcile a likely duplicate.
     *
     * Returns ['member_id' => int, 'match_type' => 'email'|'name'|'new', 'review_note' => string].
     */
    public static function find_or_create_member_for_registration(
        string $first_name, string $suffix, string $last_name, string $email, string $phone, bool $allow_name_match = true
    ): array {
        // get_member_by_email('') matches any member whose own email is
        // blank (lowercase_email = '' on both sides) — a real bug for any
        // registration without an e-mail, not hypothetical: it merged
        // several distinct unmatched congress attendees into whichever one
        // of them got created (and so stored an empty email) first.
        $by_email = $email !== '' ? AVPVH_DB::get_member_by_email($email) : null;
        if ($by_email) {
            return ['member_id' => (int) $by_email->id, 'match_type' => 'email', 'review_note' => ''];
        }

        $matches = AVPVH_DB::find_members_by_name($first_name, $last_name);
        if ($allow_name_match && count($matches) === 1) {
            $member_id = (int) $matches[0]->id;
            // A matching name never authorizes an email or identity change.
            return ['member_id' => $member_id, 'match_type' => 'name', 'review_note' => ''];
        }

        $review_note = '';
        if (count($matches) > 1 || (!$allow_name_match && count($matches) > 0)) {
            $review_note = 'Mogelijk duplicaat — bestaande leden met dezelfde naam: '
                . implode(', ', array_map(fn($m) => avpvh_format_name($m, 'list'), $matches));
        }

        $base_uid = preg_replace('/[^a-z0-9._-]/', '.', strtolower("{$first_name}.{$last_name}"));
        $uid = $base_uid;
        $n = 1;
        while (AVPVH_Directory::user_exists($uid)) {
            $n++;
            $uid = "{$base_uid}{$n}";
        }
        $display_name = trim(preg_replace('/\s+/', ' ', "{$first_name} {$suffix} {$last_name}"));

        $created = AVPVH_Directory::create_user($uid, $email, $display_name);
        if (is_wp_error($created)) {
            // The registration itself must still succeed even if the directory
            // write fails (e.g. e-mail already claimed by an account with no
            // matching avm_members row) — record it unlinked so the
            // treasurer can create/link the member by hand.
            return ['member_id' => 0, 'match_type' => 'new', 'review_note' => 'Kon geen lid aanmaken: ' . $created->get_error_message()];
        }

        $member_id = AVPVH_DB::create_member($uid, $first_name, $suffix, $last_name, null, 'visitor');
        if ($phone !== '') {
            AVPVH_DB::update_member_with_audit($member_id, ['phone' => $phone], ['%s']);
        }
        return ['member_id' => $member_id, 'match_type' => 'new', 'review_note' => $review_note];
    }

    /** Insert-or-reuse this member's open event fee item for $description (e.g. one row per congress edition, deduped by description so a re-submitted registration is a no-op, not a duplicate charge). Returns the fee_item id. */
    /** $activity_id (optional): the event's own avm_activities.id (e.g. "Congres 2026") — lets an event fee item be traced back to its activity/rate, same as a camp fee item, without changing the dedupe key (still member+type+description, so a description change intentionally starts a fresh item). */
    public static function get_fee_item_for_member_activity(int $member_id, int $activity_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND activity_id = %d",
            $member_id, $activity_id
        )) ?: null;
    }

    public static function upsert_event_fee_item(int $member_id, string $description, float $amount, int $activity_id = 0): int {
        global $wpdb;
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_fee_items WHERE member_id = %d AND type = 'event' AND description = %s",
            $member_id, $description
        ));
        if ($existing) {
            return (int) $existing->id;
        }
        if ($wpdb->insert("{$wpdb->prefix}avb_fee_items", [
            'member_id'   => $member_id,
            'type'        => 'event',
            'activity_id' => $activity_id ?: null,
            'description' => $description,
            'amount_due'  => $amount,
        ]) === false) {
            throw new \RuntimeException('De bijdrage is niet opgeslagen.');
        }
        return (int) $wpdb->insert_id;
    }

    /**
     * $data may additionally carry 'extra_attendees' (array of
     * {name,email,allergies,photo_consent,newsletter} for people 2-5 on a
     * sheet-imported registration — JSON-encoded, or omitted entirely for
     * the plugin's own single-person public sign-up form),
     * 'sheet_timestamp' (the Google Form response's own timestamp, for
     * dedup on re-import) and 'status' (defaults to
     * 'pending_confirmation' — a sheet import passes 'confirmed' directly,
     * since there's no e-mail-link confirmation step for those).
     */
    public static function create_congress_registration(array $data): array {
        global $wpdb;
        $token = wp_generate_password(43, false, false);
        $wpdb->insert("{$wpdb->prefix}avb_congress_registrations", [
            'member_id'        => $data['member_id'] ?: null,
            'fee_item_id'      => $data['fee_item_id'] ?: null,
            'first_name'       => $data['first_name'],
            'suffix'           => $data['suffix'],
            'last_name'        => $data['last_name'],
            'email'            => $data['email'],
            'phone'            => $data['phone'],
            'match_type'       => $data['match_type'],
            'needs_review'     => $data['review_note'] !== '' ? 1 : 0,
            'review_note'      => $data['review_note'],
            'confirm_token'    => $token,
            'extra_attendees'  => isset($data['extra_attendees']) ? wp_json_encode($data['extra_attendees']) : null,
            'sheet_timestamp'  => $data['sheet_timestamp'] ?? null,
            'payer_name'       => $data['payer_name'] ?? '',
            'status'           => $data['status'] ?? 'pending_confirmation',
            'confirmed_at'     => ($data['status'] ?? '') === 'confirmed' ? current_time('mysql') : null,
        ]);
        return ['id' => (int) $wpdb->insert_id, 'token' => $token];
    }

    public static function get_congress_registration_by_token(string $token): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_congress_registrations WHERE confirm_token = %s", $token
        )) ?: null;
    }

    public static function get_congress_registration_by_sheet_timestamp(string $timestamp): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_congress_registrations WHERE sheet_timestamp = %s", $timestamp
        )) ?: null;
    }

    /** Idempotent — reopening the same confirmation link later just re-shows the QR without resetting confirmed_at. */
    public static function confirm_congress_registration(int $id): void {
        global $wpdb;
        self::with_confirmation_lock('avb_congress_registrations', $id, function () use ($wpdb, $id): void {
            $reg = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}avb_congress_registrations WHERE id = %d", $id));
            if (!$reg || $reg->status !== 'pending_confirmation') {
                return;
            }
            $match = !empty($reg->member_id)
                ? ['member_id' => (int) $reg->member_id, 'match_type' => $reg->match_type, 'review_note' => $reg->review_note]
                : self::find_or_create_member_for_registration($reg->first_name, $reg->suffix, $reg->last_name, $reg->email, $reg->phone, false);
            $member_id = (int) $match['member_id'];
            $fee_item_id = (int) ($reg->fee_item_id ?? 0);
            if (!$fee_item_id && $member_id) {
                $fee_item_id = AVBK_Congress::congress_fee_item($member_id);
            }
            if ($wpdb->update("{$wpdb->prefix}avb_congress_registrations", [
                'status' => 'confirmed',
                'confirmed_at' => current_time('mysql'),
                'member_id' => $member_id ?: null,
                'fee_item_id' => $fee_item_id ?: null,
                'match_type' => $match['match_type'],
                'needs_review' => $match['review_note'] !== '' ? 1 : 0,
                'review_note' => $match['review_note'],
            ], ['id' => $id]) === false) {
                throw new \RuntimeException('De aanmelding is niet bevestigd.');
            }
        });
    }

    public static function mark_congress_email_result(int $id, bool $sent, string $error = ''): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_congress_registrations", [
            'email_sent'  => (int) $sent,
            'email_error' => $error,
        ], ['id' => $id]);
    }

    // -------------------------------------------------------------------
    // -------------------------------------------------------------------
    // Orders (Jubileumboek, T-shirts, etc.)
    // -------------------------------------------------------------------

    public static function create_order(array $order_data, array $items = []): array {
        global $wpdb;
        $token = wp_generate_password(43, false, false);
        $order_type = sanitize_key($order_data['order_type'] ?? 'book') ?: 'book';

        $total_amount = 0.0;
        $total_qty = 0;
        $unit_price = 0.0;
        if (isset($order_data['total_amount'])) {
            $total_amount = (float) $order_data['total_amount'];
        }
        if (isset($order_data['quantity'])) {
            $total_qty = (int) $order_data['quantity'];
        }
        if (isset($order_data['unit_price'])) {
            $unit_price = (float) $order_data['unit_price'];
        }

        foreach ($items as $it) {
            $q = max(1, (int) ($it['quantity'] ?? 1));
            $p = (float) ($it['unit_price'] ?? 0.0);
            if (!isset($order_data['total_amount'])) {
                $total_amount += round($q * $p, 2);
            }
            if (!isset($order_data['quantity'])) {
                $total_qty += $q;
            }
            if ($unit_price === 0.0) {
                $unit_price = $p;
            }
        }
        if ($total_qty === 0) {
            $total_qty = 1;
        }

        $wpdb->insert("{$wpdb->prefix}avb_orders", [
            'order_type'          => $order_type,
            'member_id'           => !empty($order_data['member_id']) ? (int) $order_data['member_id'] : null,
            'fee_item_id'         => !empty($order_data['fee_item_id']) ? (int) $order_data['fee_item_id'] : null,
            'first_name'          => $order_data['first_name'] ?? '',
            'suffix'              => $order_data['suffix'] ?? '',
            'last_name'           => $order_data['last_name'] ?? '',
            'email'               => $order_data['email'] ?? '',
            'phone'               => $order_data['phone'] ?? '',
            'street'              => $order_data['street'] ?? '',
            'house_number'        => $order_data['house_number'] ?? '',
            'postal_code'         => $order_data['postal_code'] ?? '',
            'city'                => $order_data['city'] ?? '',
            'country'             => !empty($order_data['country']) ? $order_data['country'] : 'Nederland',
            'quantity'            => $total_qty,
            'unit_price'          => $unit_price,
            'total_amount'        => $total_amount,
            'attend_presentation' => !empty($order_data['attend_presentation']) ? 1 : 0,
            'keep_updated'        => !empty($order_data['keep_updated']) ? 1 : 0,
            'notes'               => $order_data['notes'] ?? null,
            'confirm_token'       => $token,
            'status'              => $order_data['status'] ?? 'pending_confirmation',
            'distribution_status' => $order_data['distribution_status'] ?? 'pending',
            'metadata'            => !empty($order_data['metadata']) ? (is_array($order_data['metadata']) ? wp_json_encode($order_data['metadata']) : $order_data['metadata']) : null,
            'confirmed_at'        => ($order_data['status'] ?? '') === 'confirmed' ? current_time('mysql') : null,
        ]);
        $order_id = (int) $wpdb->insert_id;

        foreach ($items as $item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unit_price = (float) ($item['unit_price'] ?? 0.0);
            $line_total = isset($item['total_price']) ? (float) $item['total_price'] : round($qty * $unit_price, 2);
            $wpdb->insert("{$wpdb->prefix}avb_order_items", [
                'order_id'    => $order_id,
                'item_key'    => sanitize_key($item['item_key'] ?? ''),
                'title'       => $item['title'] ?? '',
                'variant'     => $item['variant'] ?? '',
                'quantity'    => $qty,
                'unit_price'  => $unit_price,
                'total_price' => $line_total,
                'metadata'    => !empty($item['metadata']) ? (is_array($item['metadata']) ? wp_json_encode($item['metadata']) : $item['metadata']) : null,
            ]);
        }

        if ($order_id) {
            self::audit('order.created', 'order', $order_id, [
                'order_type'   => (string) ($order_data['order_type'] ?? ''),
                'quantity'     => (int) ($order_data['quantity'] ?? 0),
                'total_amount' => (float) ($order_data['total_amount'] ?? 0),
                'status'       => (string) ($order_data['status'] ?? 'pending_confirmation'),
                'items'        => array_map(static fn($item) => trim(($item['quantity'] ?? 1) . 'x ' . ($item['title'] ?? '') . ' ' . ($item['variant'] ?? '')), $items),
            ], !empty($order_data['member_id']) ? (int) $order_data['member_id'] : null);
        }

        return ['id' => $order_id, 'token' => $token];
    }

    public static function get_order_items(int $order_id): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_order_items WHERE order_id = %d ORDER BY id ASC", $order_id
        )) ?: [];
    }

    public static function get_order(int $id): ?object {
        global $wpdb;
        $order = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_orders WHERE id = %d", $id
        ));
        if (!$order) {
            return null;
        }
        $order->items = self::get_order_items((int) $order->id);
        $order->quantity = !empty($order->items) ? array_sum(array_column($order->items, 'quantity')) : 1;
        $order->unit_price = !empty($order->items) ? (float) $order->items[0]->unit_price : (float) $order->total_amount;
        // email_sent alone is not reliable evidence of failure: FluentSMTP's
        // Gmail-API connector sometimes has wp_mail() return false even
        // though the message was actually handed off and delivered (no
        // wp_mail_failed error ever fires for those) — confirmed by cross-
        // checking several "mislukt" orders against the actual mailbox,
        // which showed no bounce at all (incident 2026-10-19). email_error
        // is the only signal that has never been wrong in that check, so
        // only a real captured error counts as failed.
        $order->email_status = empty($order->email_error) ? 'sent' : 'failed';
        return $order;
    }

    /**
     * Lightweight lookup for linking a paid merchandise/book fee item
     * (category 'tshirt'/'book') back to its bestelling — just enough
     * (id, order_type) to build a link to admin.php?page=avbk-orders,
     * not the full get_order() with items/quantity.
     */
    public static function get_order_by_fee_item(int $fee_item_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT id, order_type FROM {$wpdb->prefix}avb_orders WHERE fee_item_id = %d", $fee_item_id
        )) ?: null;
    }

    public static function get_order_by_token(string $token): ?object {
        global $wpdb;
        $order = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_orders WHERE confirm_token = %s", $token
        ));
        if (!$order) {
            return null;
        }
        $order->items = self::get_order_items((int) $order->id);
        $order->quantity = !empty($order->items) ? array_sum(array_column($order->items, 'quantity')) : 1;
        $order->unit_price = !empty($order->items) ? (float) $order->items[0]->unit_price : (float) $order->total_amount;
        // email_sent alone is not reliable evidence of failure: FluentSMTP's
        // Gmail-API connector sometimes has wp_mail() return false even
        // though the message was actually handed off and delivered (no
        // wp_mail_failed error ever fires for those) — confirmed by cross-
        // checking several "mislukt" orders against the actual mailbox,
        // which showed no bounce at all (incident 2026-10-19). email_error
        // is the only signal that has never been wrong in that check, so
        // only a real captured error counts as failed.
        $order->email_status = empty($order->email_error) ? 'sent' : 'failed';
        return $order;
    }

    public static function confirm_order(int $id): void {
        global $wpdb;
        self::with_confirmation_lock('avb_orders', $id, function () use ($id, $wpdb): void {
            $order = self::get_order($id);
            if (!$order || $order->status === 'cancelled') {
                return;
            }

            $member_id = (int) ($order->member_id ?? 0);
            if ($member_id === 0 && !empty($order->email)) {
                $matched = self::find_member_by_email($order->email);
                if ($matched && !empty($matched->id)) {
                    $member_id = (int) $matched->id;
                } elseif (method_exists(__CLASS__, 'find_or_create_member_for_registration')) {
                    $res = self::find_or_create_member_for_registration(
                        $order->first_name,
                        $order->suffix ?? '',
                        $order->last_name,
                        $order->email,
                        $order->phone ?? '',
                        false
                    );
                    if (!empty($res['member_id'])) {
                        $member_id = (int) $res['member_id'];
                    }
                }
            }

            $fee_item_id = (int) ($order->fee_item_id ?? 0);
            if ($fee_item_id === 0 && $member_id > 0) {
                $total_amount = (float) $order->total_amount;
                if ($order->order_type === 'tshirt') {
                    $desc = !empty($order->items)
                        ? implode(', ', array_map(fn($it) => "{$it->quantity}x {$it->title} ({$it->variant})", $order->items))
                        : 'Lustrum T-shirt(s)';
                    $fee_item_id = self::create_tshirt_fee_item($member_id, (int) $order->quantity, $total_amount, $desc);
                } else {
                    $book_title = get_option('avbk_book_title', '') ?: 'Jubileumboek Doorgraven!';
                    $fee_item_id = self::create_book_fee_item($member_id, (int) $order->quantity, $total_amount, $book_title);
                }
            }

            if ($wpdb->update("{$wpdb->prefix}avb_orders", [
                'status' => 'confirmed',
                'confirmed_at' => ($order->confirmed_at ?? null) ?: current_time('mysql'),
                'member_id' => $member_id ?: null,
                'fee_item_id' => $fee_item_id ?: null,
            ], ['id' => $id]) === false) {
                throw new \RuntimeException('De bestelling is niet bevestigd.');
            }

            if ($fee_item_id > 0 && $member_id > 0) {
                $wpdb->update("{$wpdb->prefix}avb_fee_items", ['member_id' => $member_id], ['id' => $fee_item_id]);
            }
            if ($order->status !== 'confirmed' || (int) ($order->fee_item_id ?? 0) !== $fee_item_id) {
                self::audit('order.confirmed', 'order', $id, ['status' => [$order->status, 'confirmed'], 'fee_item_id' => $fee_item_id ?: null], $member_id ?: null);
            }
        });
    }

    /** Serialize token confirmation before resolving membership or creating charges. */
    private static function with_confirmation_lock(string $table, int $id, callable $confirm): void {
        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Kan de bevestiging niet starten.');
        }
        try {
            if ($wpdb->query($wpdb->prepare("SELECT id FROM {$wpdb->prefix}{$table} WHERE id = %d FOR UPDATE", $id)) === false) {
                throw new \RuntimeException('Kan de bevestiging niet vergrendelen.');
            }
            $confirm();
            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('Kan de bevestiging niet opslaan.');
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Deletes an order with its line items and releases its fee item. With
     * $send_email the customer gets the cancellation mail: $mail as
     * [subject, html] when the penningmeester edited it first (see
     * AVBK_Mail_Compose), otherwise order_cancellation_mail().
     *
     * @param array{0: string, 1: string}|null $mail
     */
    public static function delete_order(int $id, bool $send_email = false, ?array $mail = null): array {
        global $wpdb;
        $order = self::get_order($id);
        if (!$order) {
            return ['success' => false, 'error' => 'Bestelling niet gevonden.'];
        }
        // Before the fee item goes: the default mail says whether anything is left to pay.
        $mail ??= $send_email ? self::order_cancellation_mail($order) : null;

        $fee_item_outcome = self::release_order_fee_item($order);

        // Delete line items
        $wpdb->delete("{$wpdb->prefix}avb_order_items", ['order_id' => $id]);

        // Delete order row
        $wpdb->delete("{$wpdb->prefix}avb_orders", ['id' => $id]);
        self::audit_order_deleted($order, $fee_item_outcome, $send_email);

        // Optional notification email to the customer
        $mail_sent = null;
        if ($send_email && $mail && !empty($order->email) && is_email($order->email)) {
            $force_from = static fn() => avbk_role_email('info');
            $force_from_name = static fn() => 'AV Philips van Horne';
            add_filter('wp_mail_from', $force_from, PHP_INT_MAX);
            add_filter('wp_mail_from_name', $force_from_name, PHP_INT_MAX);
            try {
                $mail_sent = avbk_mail('order', isset($order->member_id) ? (int) $order->member_id : null, $order->email, $mail[0], $mail[1], ['Content-Type: text/html; charset=UTF-8']);
            } finally {
                remove_filter('wp_mail_from', $force_from, PHP_INT_MAX);
                remove_filter('wp_mail_from_name', $force_from_name, PHP_INT_MAX);
            }
        }

        return ['success' => true, 'mail_sent' => $mail_sent];
    }

    /**
     * The default cancellation mail of an order, as [subject, html]. When
     * nothing was paid on it yet, it says so: no payment is expected.
     *
     * @return array{0: string, 1: string}
     */
    public static function order_cancellation_mail(object $order): array {
        $is_tshirt = $order->order_type === 'tshirt';
        $type_label = $is_tshirt ? 'Jubileumkleding' : 'Jubileumboek';
        $item_description = $is_tshirt ? 'de jubileumkleding' : 'het jubileumboek';
        $first_name = trim((string) $order->first_name) ?: 'besteller';
        $nothing_paid = self::order_paid_amount($order) <= 0.005;
        $body = '<!doctype html><html><body style="font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; line-height: 1.5; color: #1d2327; max-width: 600px; margin: 0 auto; padding: 20px;">'
            . '<p>Beste ' . esc_html($first_name) . ',</p>'
            . '<p>Hierbij bevestigen we dat je bestelling (#' . (int) $order->id . ') voor <strong>' . esc_html($item_description) . '</strong> is geannuleerd.'
            . ($nothing_paid ? ' Je hoeft hiervoor dus niets te betalen.' : '') . '</p>'
            . '<p>Mocht je hier vragen over hebben, neem dan gerust contact op met de penningmeester via <a href="mailto:' . esc_attr(avbk_role_email('penningmeester')) . '" style="color: #2271b1; text-decoration: underline;">' . esc_html(avbk_role_email('penningmeester')) . '</a>.</p>'
            . '<hr style="border: 0; border-top: 1px solid #dcdcde; margin: 30px 0 20px;">'
            . '<p style="font-size: 13px; color: #646970;">'
            . 'Met vriendelijke groet,<br>'
            . '<strong>Archeologische Vereniging Philips van Horne</strong>'
            . '</p>'
            . '</body></html>';
        return ["Bestelling geannuleerd — {$type_label}", $body];
    }

    /** What was paid towards an order's fee item; 0 without one. */
    private static function order_paid_amount(object $order): float {
        global $wpdb;
        if (empty($order->fee_item_id)) {
            return 0.0;
        }
        return (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}avb_transaction_allocations WHERE fee_item_id = %d",
            (int) $order->fee_item_id
        ));
    }

    /**
     * A deleted order's fee item: removed when nothing was paid on it,
     * otherwise waived so the payment stays accounted for.
     *
     * @return string What happened, for the logboek; '' without a fee item.
     */
    private static function release_order_fee_item(object $order): string {
        global $wpdb;
        if (empty($order->fee_item_id)) {
            return '';
        }
        $fee_item_id = (int) $order->fee_item_id;
        if (self::order_paid_amount($order) <= 0.005) {
            $wpdb->delete("{$wpdb->prefix}avb_fee_items", ['id' => $fee_item_id]);
            return 'verwijderd';
        }
        $wpdb->update("{$wpdb->prefix}avb_fee_items", ['status' => 'waived'], ['id' => $fee_item_id]);
        return 'kwijtgescholden, er was al betaald';
    }

    /** Logboek snapshot of a deleted order: what it was and what happened to its fee item. */
    private static function audit_order_deleted(object $order, string $fee_item_outcome, bool $send_email): void {
        $member_id = empty($order->member_id) ? null : (int) $order->member_id;
        self::audit('order.deleted', 'order', (int) $order->id, [
            'order_type'        => (string) $order->order_type,
            'quantity'          => (int) $order->quantity,
            'total_amount'      => (float) $order->total_amount,
            'status'            => (string) $order->status,
            'items'             => array_map(static fn($item) => trim($item->quantity . 'x ' . $item->title . ' ' . $item->variant), (array) ($order->items ?? [])),
            'fee_item_id'       => empty($order->fee_item_id) ? null : (int) $order->fee_item_id,
            'fee_item'          => $fee_item_outcome ?: null,
            'cancellation_mail' => $send_email && !empty($order->email) && is_email($order->email),
        ], $member_id);
    }

    public static function delete_book_order(int $id, bool $send_email = false): array {
        return self::delete_order($id, $send_email);
    }

    public static function mark_order_email_result(int $id, bool $sent, string $error = ''): void {
        global $wpdb;
        $wpdb->update("{$wpdb->prefix}avb_orders", [
            'email_sent'  => (int) $sent,
            'email_error' => $error,
        ], ['id' => $id]);
    }

    public static function suggest_email_fix(string $email): ?string {
        $email = trim(mb_strtolower($email));
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return null;
        }
        [$local, $domain] = $parts;
        if ($local === '' || $domain === '') {
            return null;
        }

        $popular_domains = [
            'gmail.com',
            'hotmail.com',
            'outlook.com',
            'live.nl',
            'ziggo.nl',
            'kpnmail.nl',
            'kpnplanet.nl',
            'planet.nl',
            'hetnet.nl',
            'home.nl',
            'chello.nl',
            'upcmail.nl',
            'xs4all.nl',
            'yahoo.com',
            'icloud.com',
            'msn.com',
            'online.nl',
            'zonnet.nl',
            'tele2.nl',
            'telfort.nl',
        ];

        if (in_array($domain, $popular_domains, true)) {
            return null;
        }

        foreach ($popular_domains as $pop) {
            $lev = levenshtein($domain, $pop);
            if ($lev === 1 || ($lev === 2 && strlen($pop) >= 6 && count_chars($domain, 1) === count_chars($pop, 1))) {
                return $local . '@' . $pop;
            }
        }

        return null;
    }

    /** See get_order()'s own email_status comment — email_sent = 0 alone isn't reliable, only a captured email_error counts as failed. */
    public static function count_failed_order_emails(string $order_type = 'all'): int {
        global $wpdb;
        if ($order_type !== 'all' && $order_type !== '') {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}avb_orders WHERE status != 'cancelled' AND email_error != '' AND email_error IS NOT NULL AND order_type = %s",
                $order_type
            ));
        }
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_orders WHERE status != 'cancelled' AND email_error != '' AND email_error IS NOT NULL"
        );
    }

    public static function update_order_email(int $id, string $new_email, ?int $member_id = null, bool $confirm = false): array {
        global $wpdb;
        $order = self::get_order($id);
        if (!$order) {
            return ['success' => false, 'error' => 'Bestelling niet gevonden.'];
        }

        $new_email = sanitize_email($new_email);
        if (!is_email($new_email)) {
            return ['success' => false, 'error' => 'Ongeldig e-mailadres opgegeven.'];
        }

        $update_fields = ['email' => $new_email];
        if ($member_id !== null && $member_id > 0) {
            $update_fields['member_id'] = $member_id;
        }

        $wpdb->update("{$wpdb->prefix}avb_orders", $update_fields, ['id' => $id]);
        self::audit_order_email_change($order, $new_email, $update_fields['member_id'] ?? null);

        if ($member_id !== null && $member_id > 0 && !empty($order->fee_item_id)) {
            $wpdb->update("{$wpdb->prefix}avb_fee_items", ['member_id' => $member_id], ['id' => (int) $order->fee_item_id]);
        }

        if ($confirm && $order->status === 'pending_confirmation') {
            self::confirm_order($id);
        } elseif ($member_id !== null && $member_id > 0 && empty($order->fee_item_id)) {
            self::confirm_order($id);
        }

        return ['success' => true];
    }

    /** Logboek entry for a changed order e-mail address and/or member; nothing when both stayed the same. */
    private static function audit_order_email_change(object $order, string $new_email, ?int $new_member_id): void {
        $old_member_id = empty($order->member_id) ? null : (int) $order->member_id;
        $changes = [];
        if ((string) $order->email !== $new_email) {
            $changes['email'] = [(string) $order->email, $new_email];
        }
        if ($new_member_id !== null && $old_member_id !== $new_member_id) {
            $changes['member_id'] = [$old_member_id, $new_member_id];
        }
        if ($changes) {
            self::audit('order.email_changed', 'order', (int) $order->id, $changes, $new_member_id ?? $old_member_id);
        }
    }

    /** Sends the order's mail again, or $mail ([subject, HTML]) as checked on Mail controleren. */
    public static function resend_order_email(int $id, ?array $mail = null): array {
        $order = self::get_order($id);
        if (!$order) {
            return ['success' => false, 'error' => 'Bestelling niet gevonden.'];
        }
        $class = self::order_mail_class($order);
        return $class
            ? self::send_order_mail($order, $mail ?? $class::order_mail($order))
            : ['success' => false, 'error' => 'Geen e-mailmethode beschikbaar voor dit type bestelling.'];
    }

    /**
     * Sends an order's mail ([subject, HTML]) to the order's address and
     * records the result on the order (email_status / email_error).
     *
     * @param array{0: string, 1: string} $mail
     * @return array{success: bool, error: string}
     */
    public static function send_order_mail(object $order, array $mail): array {
        if (!is_email((string) $order->email)) {
            return ['success' => false, 'error' => 'Ongeldig e-mailadres.'];
        }
        [$subject, $body] = $mail;
        $mail_error = '';
        $capture_error = static function ($wp_error) use (&$mail_error): void {
            $mail_error = $wp_error->get_error_message();
        };
        add_action('wp_mail_failed', $capture_error);
        $sent = avbk_mail('order', isset($order->member_id) ? (int) $order->member_id : null, (string) $order->email, $subject, $body, ['Content-Type: text/html; charset=UTF-8']);
        remove_action('wp_mail_failed', $capture_error);
        self::mark_order_email_result((int) $order->id, $sent, $mail_error);
        return ['success' => $sent, 'error' => $mail_error];
    }

    /** The order's mail as [subject, HTML], without sending it; null for an order type without one. */
    public static function order_mail(object $order): ?array {
        $class = self::order_mail_class($order);
        return $class ? $class::order_mail($order) : null;
    }

    /** The class that writes this order type's mail, if it is loaded. */
    private static function order_mail_class(object $order): ?string {
        $class = ['tshirt' => 'AVBK_Tshirt_Order', 'book' => 'AVBK_Book_Order'][$order->order_type ?? ''] ?? null;
        return $class !== null && class_exists($class) ? $class : null;
    }

    public static function update_order_distribution(int $id, string $distribution_status): bool {
        global $wpdb;
        if (!in_array($distribution_status, ['pending', 'collected', 'distributed'], true)) {
            return false;
        }
        $before = self::get_order($id);
        $updated = $wpdb->update("{$wpdb->prefix}avb_orders", [
            'distribution_status' => $distribution_status,
        ], ['id' => $id]);
        if ($updated && $before && $before->distribution_status !== $distribution_status) {
            self::audit('order.distribution', 'order', $id, ['distribution_status' => [$before->distribution_status, $distribution_status]], !empty($before->member_id) ? (int) $before->member_id : null);
        }
        return $updated !== false;
    }

    public static function update_order_notes(int $id, string $notes): bool {
        global $wpdb;
        $before = self::get_order($id);
        $updated = $wpdb->update("{$wpdb->prefix}avb_orders", [
            'notes' => $notes,
        ], ['id' => $id], ['%s'], ['%d']);
        if ($updated && $before && (string) $before->notes !== $notes) {
            self::audit('order.notes', 'order', $id, ['notes' => [mb_substr((string) $before->notes, 0, 500), mb_substr($notes, 0, 500)]], !empty($before->member_id) ? (int) $before->member_id : null);
        }
        return $updated !== false;
    }

    public static function count_pending_distribution_orders(string $order_type = ''): int {
        global $wpdb;
        if ($order_type !== '') {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}avb_orders WHERE status = 'confirmed' AND distribution_status = 'pending' AND order_type = %s",
                $order_type
            ));
        }
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}avb_orders WHERE status = 'confirmed' AND distribution_status = 'pending'"
        );
    }

    public static function get_orders_for_member(int $member_id, string $order_type = ''): array {
        global $wpdb;
        if ($order_type !== '') {
            $orders = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}avb_orders WHERE member_id = %d AND order_type = %s ORDER BY created_at DESC",
                $member_id, $order_type
            )) ?: [];
        } else {
            $orders = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}avb_orders WHERE member_id = %d ORDER BY created_at DESC",
                $member_id
            )) ?: [];
        }
        foreach ($orders as $ord) {
            $ord->items = self::get_order_items((int) $ord->id);
            $ord->quantity = !empty($ord->items) ? array_sum(array_column($ord->items, 'quantity')) : 1;
            $ord->unit_price = !empty($ord->items) ? (float) $ord->items[0]->unit_price : (float) $ord->total_amount;
        }
        return $orders;
    }

    /**
     * Get orders with joined fee item and payment information, attaching line items.
     */
    public static function get_orders(array $args = []): array {
        global $wpdb;
        $where = ['1=1'];
        $params = [];

        if (!empty($args['order_type']) && $args['order_type'] !== 'all') {
            $where[] = "o.order_type = %s";
            $params[] = $args['order_type'];
        }
        if (!empty($args['status'])) {
            $where[] = "o.status = %s";
            $params[] = $args['status'];
        }
        if (!empty($args['distribution_status']) && $args['distribution_status'] !== 'all') {
            $where[] = "o.distribution_status = %s";
            $params[] = $args['distribution_status'];
        }
        if (!empty($args['presentation']) && $args['presentation'] === 'attend') {
            $where[] = "o.attend_presentation = 1";
        } elseif (!empty($args['presentation']) && $args['presentation'] === 'update') {
            $where[] = "o.keep_updated = 1";
        }
        if (!empty($args['search'])) {
            $like = '%' . $wpdb->esc_like(trim($args['search'])) . '%';
            $where[] = "(o.first_name LIKE %s OR o.last_name LIKE %s OR o.email LIKE %s OR o.city LIKE %s)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($args['email_status']) && $args['email_status'] === 'failed') {
            $where[] = "(o.email_sent = 0 OR (o.email_error != '' AND o.email_error IS NOT NULL))";
        } elseif (!empty($args['email_status']) && $args['email_status'] === 'sent') {
            $where[] = "(o.email_sent = 1 AND (o.email_error = '' OR o.email_error IS NULL))";
        }

        $where_sql = implode(' AND ', $where);

        // $where_sql is built only from the hardcoded literal fragments
        // above ('1=1', 'o.order_type = %s', ...) — every actual value
        // from $args goes through %s/%d placeholders into $params and is
        // bound below via prepare(); phpcs can't see that by just looking
        // at the $sql variable passed to get_results().
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
        $sql = "SELECT o.*,
                       f.amount_due AS fee_amount_due,
                       f.status AS fee_status,
                       COALESCE(SUM(a.amount), 0) AS fee_paid
                FROM {$wpdb->prefix}avb_orders o
                LEFT JOIN {$wpdb->prefix}avb_fee_items f ON f.id = o.fee_item_id
                LEFT JOIN {$wpdb->prefix}avb_transaction_allocations a ON a.fee_item_id = f.id
                WHERE {$where_sql}
                GROUP BY o.id
                ORDER BY o.created_at DESC";

        if (!empty($params)) {
            $sql = $wpdb->prepare($sql, ...$params);
        }

        $results = $wpdb->get_results($sql) ?: [];
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

        // Pre-fetch line items for all retrieved orders
        if (!empty($results)) {
            $order_ids = array_map(fn($r) => (int) $r->id, $results);
            $in_ids = implode(',', $order_ids);
            // $order_ids are int-cast ids just read back from our own
            // get_results() call above, never raw user input, so $in_ids
            // can only ever contain digits and commas.
            // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $all_items = $wpdb->get_results(
                "SELECT * FROM {$wpdb->prefix}avb_order_items WHERE order_id IN ({$in_ids}) ORDER BY id ASC"
            ) ?: [];
            // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            $items_by_order = [];
            foreach ($all_items as $it) {
                $items_by_order[(int) $it->order_id][] = $it;
            }

            foreach ($results as $row) {
                $row->items = $items_by_order[(int) $row->id] ?? [];
                $row->quantity = !empty($row->items) ? array_sum(array_column($row->items, 'quantity')) : 1;
                $row->unit_price = !empty($row->items) ? (float) $row->items[0]->unit_price : (float) $row->total_amount;
                // See get_order()'s own email_status comment — email_sent
                // alone isn't reliable, only a captured email_error is.
                $row->email_status = empty($row->email_error) ? 'sent' : 'failed';
            }
        } else {
            foreach ($results as $row) {
                $row->email_status = empty($row->email_error) ? 'sent' : 'failed';
            }
        }

        // Overview links carry exactly the fee items that made up that row's amount.
        if (isset($args['fee_item_ids'])) {
            $fee_item_ids = array_map('intval', (array) $args['fee_item_ids']);
            $results = array_values(array_filter($results, static fn($row) => in_array((int) $row->fee_item_id, $fee_item_ids, true)));
        }

        // Post-filter by payment status if requested
        if (!empty($args['payment_status'])) {
            $results = array_values(array_filter($results, function ($row) use ($args) {
                $is_paid = $row->fee_status === 'waived' || ((float) $row->fee_paid >= (float) $row->total_amount - 0.005);
                if ($args['payment_status'] === 'paid') {
                    return $is_paid;
                } elseif ($args['payment_status'] === 'open') {
                    return !$is_paid;
                }
                return true;
            }));
        }

        return $results;
    }

    /**
     * Aggregated inkoopmatrix for merchandise (e.g. T-shirts) — what's left
     * to order from the supplier/printer, not a running sales total (see
     * the stat cards above this table on the orders page for that).
     * Excludes an already-'distributed' order: it was already produced and
     * handed out, so it must not inflate what still needs to be ordered —
     * this matters in particular for an order added after the fact via
     * "Bestelling toevoegen (handmatig)" for something that was already
     * delivered before it ever entered this system.
     * Returns structured matrix: designs as rows, variants (sizes) as columns,
     * cell counts, row totals, column totals, grand total and revenue.
     */
    public static function get_order_matrix(string $order_type = 'tshirt'): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT i.title, i.variant, SUM(i.quantity) AS qty, SUM(i.total_price) AS eur
             FROM {$wpdb->prefix}avb_order_items i
             JOIN {$wpdb->prefix}avb_orders o ON o.id = i.order_id
             WHERE o.order_type = %s AND o.status = 'confirmed'
               AND o.distribution_status != 'distributed'
             GROUP BY i.title, i.variant
             ORDER BY i.title ASC, i.variant ASC",
            $order_type
        )) ?: [];

        $configured_sizes_str = get_option('avbk_tshirt_sizes', 'S, M, L, XL, XXL, 3XL');
        $variants = array_filter(array_map('trim', explode(',', $configured_sizes_str)));

        // Preload active configured designs if tshirt
        $designs = $order_type === 'tshirt' ? self::active_tshirt_designs() : [];

        $matrix = [];
        $totals_by_design = [];
        $totals_by_variant = [];
        $grand_total = 0;
        $total_revenue = 0.0;

        foreach ($rows as $row) {
            $design  = $row->title ?: 'Standaard';
            $variant = $row->variant ?: '-';
            $qty     = (int) $row->qty;
            $eur     = (float) $row->eur;

            if (!in_array($design, $designs, true)) {
                $designs[] = $design;
            }
            if (!in_array($variant, $variants, true) && $variant !== '-') {
                $variants[] = $variant;
            }

            if (!isset($matrix[$design])) {
                $matrix[$design] = [];
            }
            $matrix[$design][$variant] = ($matrix[$design][$variant] ?? 0) + $qty;
            $totals_by_design[$design] = ($totals_by_design[$design] ?? 0) + $qty;
            $totals_by_variant[$variant] = ($totals_by_variant[$variant] ?? 0) + $qty;
            $grand_total += $qty;
            $total_revenue += $eur;
        }

        return [
            'designs'           => $designs,
            'variants'          => array_values($variants),
            'cells'             => $matrix,
            'totals_by_design'  => $totals_by_design,
            'totals_by_variant' => $totals_by_variant,
            'grand_total'       => $grand_total,
            'total_revenue'     => $total_revenue,
        ];
    }

    /** The names of the active configured T-shirt designs, each once, in configured order. */
    private static function active_tshirt_designs(): array {
        $designs = [];
        $configured_designs = get_option('avbk_tshirt_designs', []);
        foreach (is_array($configured_designs) ? $configured_designs : [] as $d) {
            if (!empty($d['name']) && !in_array($d['name'], $designs, true) && !empty($d['active'])) {
                $designs[] = $d['name'];
            }
        }
        return $designs;
    }

    public static function create_book_fee_item(int $member_id, int $quantity, float $amount, string $book_title = ''): int {
        global $wpdb;
        $title = $book_title !== '' ? $book_title : (get_option('avbk_book_title', '') ?: 'Jubileumboek Doorgraven!');
        if ($wpdb->insert("{$wpdb->prefix}avb_fee_items", [
            'member_id'   => $member_id,
            'type'        => 'other',
            'year'        => (int) current_time('Y'),
            'activity_id' => null,
            'category'    => 'book',
            'description' => $title,
            'amount_due'  => $amount,
            'status'      => 'open',
        ]) === false) {
            throw new \RuntimeException('De bijdrage is niet opgeslagen.');
        }
        return (int) $wpdb->insert_id;
    }

    public static function create_tshirt_fee_item(int $member_id, int $quantity, float $amount, string $description = ''): int {
        global $wpdb;
        $title = $description !== '' ? $description : (get_option('avbk_tshirt_title', '') ?: 'Lustrum T-shirt(s)');
        if ($wpdb->insert("{$wpdb->prefix}avb_fee_items", [
            'member_id'   => $member_id,
            'type'        => 'other',
            'year'        => (int) current_time('Y'),
            'activity_id' => null,
            'category'    => 'tshirt',
            'description' => $title,
            'amount_due'  => $amount,
            'status'      => 'open',
        ]) === false) {
            throw new \RuntimeException('De bijdrage is niet opgeslagen.');
        }
        return (int) $wpdb->insert_id;
    }

    /**
     * A member's current address, with house_number including the addition
     * ("40-1"): orders keep one house number field, while avpvh-members
     * (db 2.27) stores the addition in its own column.
     */
    public static function get_member_active_address(int $member_id): ?object {
        global $wpdb;
        $address = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avm_addresses
             WHERE member_id = %d AND (valid_until IS NULL OR valid_until >= %s)
             ORDER BY valid_from DESC, id DESC LIMIT 1",
            $member_id, current_time('Y-m-d')
        )) ?: null;
        if ($address && ($address->house_number_addition ?? '') !== '' && method_exists('AVPVH_Address_Normalizer', 'format_house_number')) {
            $address->house_number = AVPVH_Address_Normalizer::format_house_number((string) $address->house_number, (string) $address->house_number_addition);
        }
        return $address;
    }

    /** "40-1" = "40 1 hoog" once avpvh-members can normalize; otherwise case-insensitive. */
    private static function same_house_number(string $left, string $right): bool {
        if (method_exists('AVPVH_Address_Normalizer', 'normalize_house_number')) {
            return AVPVH_Address_Normalizer::normalize_house_number($left) === AVPVH_Address_Normalizer::normalize_house_number($right);
        }
        return strcasecmp($left, $right) === 0;
    }

    public static function save_member_address(int $member_id, array $address_data): void {
        global $wpdb;
        $street       = trim((string) ($address_data['street'] ?? ''));
        $house_number = trim((string) ($address_data['house_number'] ?? ''));
        $postal_code  = trim((string) ($address_data['postal_code'] ?? ''));
        $city         = trim((string) ($address_data['city'] ?? ''));
        $country      = trim((string) ($address_data['country'] ?? 'Nederland')) ?: 'Nederland';

        if ($street === '' && $postal_code === '' && $city === '') {
            return;
        }

        $current = self::get_member_active_address($member_id);
        if ($current) {
            $same = (
                strcasecmp($current->street, $street) === 0 &&
                self::same_house_number((string) $current->house_number, $house_number) &&
                strcasecmp(str_replace(' ', '', $current->postal_code), str_replace(' ', '', $postal_code)) === 0 &&
                strcasecmp($current->city, $city) === 0 &&
                strcasecmp($current->country, $country) === 0
            );
            if ($same) {
                return;
            }

            // Close existing active address
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}avm_addresses
                 SET valid_until = %s
                 WHERE member_id = %d AND (valid_until IS NULL OR valid_until > %s)",
                current_time('Y-m-d'), $member_id, current_time('Y-m-d')
            ));
        }

        $row = [
            'member_id'    => $member_id,
            'street'       => $street,
            'house_number' => $house_number,
            'postal_code'  => $postal_code,
            'city'         => $city,
            'country'      => $country,
            'valid_from'   => current_time('Y-m-d'),
            'valid_until'  => null,
        ];
        // avpvh-members db 2.27 keeps the addition apart: "40-1" -> 40 / 1.
        if (method_exists('AVPVH_Address_Normalizer', 'split_house_number')) {
            [$row['house_number'], $row['house_number_addition']] = AVPVH_Address_Normalizer::split_house_number($house_number);
        }
        $wpdb->insert("{$wpdb->prefix}avm_addresses", $row);
    }

    // -------------------------------------------------------------------
    // Backward-compatible wrappers for Book orders
    // -------------------------------------------------------------------

    public static function create_book_order(array $data): array {
        $quantity   = max(1, (int) ($data['quantity'] ?? 1));
        $unit_price = (float) ($data['unit_price'] ?? 35.00);
        $total      = (float) ($data['total_amount'] ?? round($quantity * $unit_price, 2));
        $title      = get_option('avbk_book_title', 'Doorgraven! - 50 jaar AV Philips van Horne') ?: 'Doorgraven! - 50 jaar AV Philips van Horne';

        $order_data = array_merge($data, [
            'order_type'   => 'book',
            'total_amount' => $total,
        ]);

        $item = [
            'item_key'    => 'book',
            'title'       => $title,
            'variant'     => '',
            'quantity'    => $quantity,
            'unit_price'  => $unit_price,
            'total_price' => $total,
        ];

        return self::create_order($order_data, [$item]);
    }

    public static function get_book_order(int $id): ?object {
        return self::get_order($id);
    }

    public static function get_book_order_by_token(string $token): ?object {
        return self::get_order_by_token($token);
    }

    public static function confirm_book_order(int $id): void {
        self::confirm_order($id);
    }

    public static function mark_book_order_email_result(int $id, bool $sent, string $error = ''): void {
        self::mark_order_email_result($id, $sent, $error);
    }

    public static function update_book_order_distribution(int $id, string $distribution_status): bool {
        return self::update_order_distribution($id, $distribution_status);
    }

    public static function update_book_order_notes(int $id, string $notes): bool {
        return self::update_order_notes($id, $notes);
    }

    public static function count_pending_distribution_book_orders(): int {
        return self::count_pending_distribution_orders('book');
    }

    public static function get_book_orders_for_member(int $member_id): array {
        return self::get_orders_for_member($member_id, 'book');
    }

    public static function get_book_orders(array $args = []): array {
        return self::get_orders(array_merge($args, ['order_type' => 'book']));
    }

    /**
     * Looks up an existing member by primary or secondary email address.
     */
    public static function find_member_by_email(string $email): ?object {
        $email = trim(sanitize_email($email));
        if ($email === '') {
            return null;
        }

        if (class_exists('AVPVH_DB')) {
            if (method_exists('AVPVH_DB', 'get_member_by_email')) {
                $member = AVPVH_DB::get_member_by_email($email);
                if ($member) {
                    return $member;
                }
            }
            if (method_exists('AVPVH_DB', 'get_identity_by_email') && method_exists('AVPVH_DB', 'get_member')) {
                $ident = AVPVH_DB::get_identity_by_email($email);
                if ($ident && !empty($ident->member_id)) {
                    $member = AVPVH_DB::get_member((int) $ident->member_id);
                    if ($member) {
                        return $member;
                    }
                }
            }
        }

        if (function_exists('avpvh_get_member_by_email')) {
            $member = avpvh_get_member_by_email($email);
            if ($member) {
                return $member;
            }
        }

        return null;
    }

    /**
     * Checks whether a member has ever logged in before.
     */
    public static function member_has_logged_in(object $member, string $email = ''): bool {
        if (!empty($member->wp_user_id)) {
            return true;
        }

        if ($email === '' && !empty($member->email)) {
            $email = (string) $member->email;
        }

        if ($email !== '' && class_exists('AVPVH_DB') && method_exists('AVPVH_DB', 'get_login_stats_for_email')) {
            $stats = AVPVH_DB::get_login_stats_for_email($email);
            if (!empty($stats->first_login)) {
                return true;
            }
        }

        return false;
    }

    public static function create_photo_share_request(array $data): ?object {
        global $wpdb;
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = gmdate('Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS);

        $inserted = $wpdb->insert("{$wpdb->prefix}avb_photo_shares", [
            'member_id'     => !empty($data['member_id']) ? (int) $data['member_id'] : null,
            'wp_user_id'    => !empty($data['wp_user_id']) ? (int) $data['wp_user_id'] : null,
            'first_name'    => sanitize_text_field($data['first_name'] ?? ''),
            'suffix'        => sanitize_text_field($data['suffix'] ?? ''),
            'last_name'     => sanitize_text_field($data['last_name'] ?? ''),
            'email'         => sanitize_email($data['email'] ?? ''),
            'confirm_token' => $token,
            'status'        => 'pending_confirmation',
            'expires_at'    => $expires,
        ]);

        if (!$inserted) {
            return null;
        }

        return self::get_photo_share_by_id((int) $wpdb->insert_id);
    }

    public static function get_photo_share_by_id(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_photo_shares WHERE id = %d", $id
        )) ?: null;
    }

    public static function get_photo_share_by_token(string $token): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_photo_shares WHERE confirm_token = %s", $token
        )) ?: null;
    }

    public static function get_photo_share_by_email(string $email): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_photo_shares WHERE email = %s ORDER BY (status = 'confirmed') DESC, id DESC LIMIT 1",
            $email
        )) ?: null;
    }

    public static function get_photo_share_by_user_id(int $user_id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_photo_shares WHERE wp_user_id = %d ORDER BY (status = 'confirmed') DESC, id DESC LIMIT 1",
            $user_id
        )) ?: null;
    }

    public static function confirm_photo_share(int $id, string $folder_id, string $folder_url, string $folder_name): bool {
        global $wpdb;
        return false !== $wpdb->update(
            "{$wpdb->prefix}avb_photo_shares",
            [
                'status'            => 'confirmed',
                'confirmed_at'      => current_time('mysql', 1),
                'drive_folder_id'   => $folder_id,
                'drive_folder_url'  => $folder_url,
                'drive_folder_name' => $folder_name,
            ],
            ['id' => $id]
        );
    }

    public static function expire_photo_share(int $id): bool {
        global $wpdb;
        return false !== $wpdb->update(
            "{$wpdb->prefix}avb_photo_shares",
            ['status' => 'expired'],
            ['id' => $id]
        );
    }

    public static function cleanup_expired_photo_shares(): int {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $expired = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}avb_photo_shares WHERE status = 'pending_confirmation' AND expires_at < %s",
            $now
        ));

        $count = 0;
        foreach ($expired as $share) {
            if (!empty($share->drive_folder_id) && class_exists('\Avpvh\Frontend\Share_Drive')) {
                try {
                    \Avpvh\Frontend\Share_Drive::remove($share->drive_folder_id);
                } catch (\Throwable $e) {}
            }
            self::expire_photo_share((int) $share->id);
            $count++;
        }
        return $count;
    }

    public static function get_all_photo_shares(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}avb_photo_shares ORDER BY id DESC"
        ) ?: [];
    }

}
