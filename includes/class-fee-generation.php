<?php
defined('ABSPATH') || exit;

/**
 * Fee items generate themselves — the treasurer's only routine task stays
 * "upload the bank export":
 *  - contribution fee items: a daily cron tick (cheap to run daily since
 *    upserting an already-open item is a harmless no-op / self-heals if
 *    the rate table gets corrected mid-year) creates/refreshes this
 *    year's item for every active member, and makes each one a
 *    participant of that year's Contributie activity.
 *  - camp fee items: created/refreshed live whenever activity participation
 *    is saved (avpvh_activity_participation_saved, fired from avpvh-members'
 *    AVPVH_DB::save_participation()), so they track nights/attendance
 *    right up to camp time without any admin action.
 */
class AVBK_Fee_Generation implements AVBK_Component {

    const CRON_HOOK = 'avbk_generate_contribution_fees';

    public function register(): void {
        add_action(self::CRON_HOOK, [self::class, 'generate_contribution_fees']);
        add_action('avpvh_activity_participation_saved', [$this, 'on_activity_participation_saved'], 10, 3);
        add_filter('avpvh_activity_participation_delete_blocked', [self::class, 'participation_delete_blocked'], 10, 2);
        add_action('avpvh_activity_participation_deleted', [self::class, 'on_activity_participation_deleted'], 10, 3);

        // Profile edits: AVBK_Member_Fee_Status listens to avpvh-members'
        // avpvh_mbrs_member_changed and calls generate_contribution_fee_for_member().
    }

    public static function schedule_cron(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(strtotime('tomorrow 03:00'), 'daily', self::CRON_HOOK);
        }
    }

    /** Creates/refreshes every active member's contribution fee item for $year (defaults to the current year). */
    public static function generate_contribution_fees(?int $year = null): void {
        $year = $year ?? (int) current_time('Y');
        $activity = self::get_contribution_activity($year);
        if (!$activity || !AVBK_DB::get_activity_rates((int) $activity->id)) {
            return; // no "Contributie {year}" activity or no rates configured yet — nothing to generate
        }

        foreach (AVPVH_DB::get_members(['status' => 'active']) as $member) {
            self::generate_contribution_fee_item((int) $member->id, $year, $activity);
        }
    }

    /**
     * Waives $year's contribution items of a member who became fee-exempt
     * after they were made. An item that already received money stays as
     * it is: whether to refund or keep that is the treasurer's call.
     */
    private static function waive_unpaid_contribution(int $member_id, int $year): void {
        foreach (AVBK_DB::get_contribution_items_with_payments([$member_id], $year) as $item) {
            if ($item->status === 'open' && (float) $item->paid < 0.005) {
                AVBK_DB::waive_fee_item((int) $item->id);
            }
        }
    }

    /**
     * True when $year's contribution is set up but no rate covers this
     * active member (a child younger than the youngest bracket, say), so no
     * item is ever made for them: they owe nothing, rather than an item
     * having been missed.
     */
    public static function owes_no_contribution(int $member_id, int $year): bool {
        $activity = self::get_contribution_activity($year);
        if (!$activity || !AVBK_DB::get_activity_rates((int) $activity->id)) {
            return false;
        }
        $member = AVPVH_DB::get_member($member_id);
        return $member && $member->status === 'active'
            && self::compute_activity_rate($member, $activity, 1, "$year-01-01") === null;
    }

    /** Recomputes one member immediately after a change to them (see AVBK_Member_Fee_Status). */
    public static function generate_contribution_fee_for_member(int $member_id, ?int $year = null): bool {
        $year = $year ?? (int) current_time('Y');
        $activity = self::get_contribution_activity($year);
        if (!$activity || !AVBK_DB::get_activity_rates((int) $activity->id)) {
            return false;
        }
        return self::generate_contribution_fee_item($member_id, $year, $activity);
    }

    private static function generate_contribution_fee_item(int $member_id, int $year, object $activity): bool {
        $member = AVPVH_DB::get_member($member_id);
        if (!$member || $member->status !== 'active') {
            return false;
        }
        self::ensure_contribution_participation($member_id, (int) $activity->id);
        // Ere-lid (or any future flag with affects_fees=1 — see AVPVH_DB's
        // "Member flags" section) never gets a contribution item generated,
        // and one made before the flag was set is waived.
        if (AVPVH_DB::member_is_fee_exempt($member_id)) {
            self::waive_unpaid_contribution($member_id, $year);
            return false;
        }
        $computed = self::compute_activity_rate($member, $activity, 1, "$year-01-01");
        if (!$computed) {
            return false;
        }
        $label = $computed['rate']->label !== '' ? " ({$computed['rate']->label})" : '';
        AVBK_DB::upsert_contribution_fee_item(
            $member_id,
            $year,
            $computed['amount'],
            "Contributie {$year}{$label}",
            $computed['is_estimated'],
            $computed['reason'],
            (int) $activity->id,
            $computed['reason'] !== '' ? ['estimate' => $computed['reason']] : []
        );
        return true;
    }

    /**
     * Every active member takes part in the year's contribution, so
     * Deelname en betalingen lists all of them, also an ere-lid or a young
     * child who owes nothing. Only adds a missing participation: an
     * existing one, with its notes, is left as it is.
     */
    private static function ensure_contribution_participation(int $member_id, int $activity_id): void {
        if (!AVPVH_DB::get_participation($member_id, $activity_id)) {
            AVPVH_DB::save_participation($member_id, $activity_id, ['nights' => null]);
        }
    }

    /** The "Contributie" activity for $year (an avm_camps row, name "Contributie" + year=$year — same convention as a camp), or null if it doesn't exist yet. Created by the 1.8 migration for years with pre-existing rates; otherwise the treasurer creates it via Activiteiten same as a camp. */
    private static function get_contribution_activity(int $year): ?object {
        return AVPVH_DB::get_activity_by_name_year('Contributie', $year);
    }

    /**
     * Pure calculation, no writes — what $member owes for $activity (a
     * camp, "Contributie {year}", or any other activity) based on today's
     * inputs (status, birth date/year, rate table) and $quantity (nights
     * for a camp, 1 for anything else). Shared by generate_contribution_fees()/
     * generate_camp_fee_item() (which write the result), find_stale_fee_items()
     * (which only compares it against what's already stored), and
     * AVBK_Congress::handle_register() (a congress signup is just another
     * activity), so none of them can ever drift apart. Public for that
     * last reason. Null when no rate
     * bracket/table covers this member at all. $reference_date is what the
     * member's age is evaluated at (a camp's own start date, or 1 January
     * of a contribution year) — not "now", so past/future years and camps
     * still compute correctly.
     */
    public static function compute_activity_rate(object $member, object $activity, int $quantity, string $reference_date): ?array {
        $is_estimated = false;
        $reason = '';
        $rate = null;
        $activity_id = (int) $activity->id;

        // A kenmerk-gebonden tarief ("Oud-docent PvH" -> €25) wins over
        // everything else — it's an explicit per-person override the
        // treasurer set, not a derived category like age/student.
        $member_flag_ids = wp_list_pluck(AVPVH_DB::get_flags_for_member((int) $member->id), 'id');
        if ($member_flag_ids) {
            $rate = AVBK_DB::get_rate_for_flags($activity_id, $member_flag_ids);
        }

        // Student is a status flag, not an age bracket (a 22-year-old
        // can be either) — it wins over age when set and a student
        // rate is actually configured.
        // Studentstatus is measured on 1 January of the activity year. A
        // year-specific historical value wins over the member's current
        // checkbox, so recalculating 2025 in 2026 cannot change the tariff.
        $status_year = (int) substr($reference_date, 0, 4);
        if (AVBK_DB::is_member_student_for_year($member, $status_year)) {
            $rate = AVBK_DB::get_student_activity_rate($activity_id);
        }
        if (!$rate) {
            if (!empty($member->birth_date)) {
                $age = self::age_on((string) $member->birth_date, $reference_date);
                $rate = AVBK_DB::get_rate_for_age($activity_id, $age);
            } elseif (!empty($member->birth_year)) {
                // Only the birth *year* is known — a real, if
                // imprecise, age beats the no-date-at-all fallback
                // below (a known 11-year-old shouldn't get bumped to
                // the adult rate just because the exact day is lost).
                $age = self::age_from_year((int) $member->birth_year, $reference_date);
                $rate = AVBK_DB::get_rate_for_age($activity_id, $age);
                if ($rate) {
                    $is_estimated = true;
                    $reason = "Alleen geboortejaar {$member->birth_year} bekend — leeftijd bij benadering ({$age} jaar).";
                }
            } else {
                // No birth date on file at all — assume adult rather
                // than silently skipping the member entirely; flag it
                // so the treasurer can verify/correct instead of the
                // fee item just never existing.
                $rate = AVBK_DB::get_adult_activity_rate($activity_id);
                $is_estimated = true;
                $reason = 'Leeftijd niet bekend — volwassen tarief aangenomen.';
            }
        }
        if (!$rate) {
            return null;
        }
        return [
            'amount'       => round((float) $rate->rate * $quantity, 2),
            'rate'         => $rate,
            'is_estimated' => $is_estimated,
            'reason'       => $reason,
        ];
    }

    /**
     * The flat-price event's default price_per_person, unless $member has
     * a kenmerk with its own rate row for $activity_id (see
     * get_rate_for_flags()) — same override compute_activity_rate() gives
     * age-bracketed activities, for the flat-price ones (Congres/...) that
     * never go through compute_activity_rate() at all.
     */
    public static function event_price_for_member(int $member_id, int $activity_id, float $default_price): float {
        $flag_ids = wp_list_pluck(AVPVH_DB::get_flags_for_member($member_id), 'id');
        $rate = $flag_ids ? AVBK_DB::get_rate_for_flags($activity_id, $flag_ids) : null;
        return $rate ? (float) $rate->rate : $default_price;
    }

    public function on_activity_participation_saved(int $member_id, int $activity_id, int $participation_id): void {
        // A manually added participant in a sheet-backed flat-price event
        // (e.g. a congress) must get the same event fee as someone imported
        // from the sheet. Previously only the importer created that fee;
        // saving the participation in avpvh-members therefore left nothing
        // for a bank payment to be allocated to.
        if (class_exists('AVBK_Sheet_Import')) {
            $config = AVBK_Sheet_Import::get_config($activity_id);
            $flat_price = (float) ($config['price_per_person'] ?? 0);
            if ($flat_price > 0) {
                $activity = AVPVH_DB::get_activity($activity_id);
                AVBK_DB::upsert_event_fee_item(
                    $member_id,
                    $activity ? $activity->name : 'Activiteit',
                    self::event_price_for_member($member_id, $activity_id, $flat_price),
                    $activity_id
                );
                return;
            }
        }

        $participation = AVPVH_DB::get_participation_by_id($participation_id);
        if (!$participation) {
            return;
        }
        if (!$participation->nights) {
            // Nothing to charge until nights are known. A fee from before,
            // when nights were set, no longer counts: remove it if unpaid;
            // a paid one shows up among the stale fee items.
            AVBK_DB::remove_unpaid_activity_fee_item($member_id, $activity_id, 'nights_zero');
            return;
        }
        self::generate_camp_fee_item($member_id, $activity_id, (int) $participation->nights);
    }

    /**
     * avpvh-members asks before deleting a participation: refuse while
     * money was paid towards its fee item, which must be refunded or
     * settled first.
     *
     * @param mixed $blocked false, or an earlier refusal (WP_Error).
     * @return mixed
     */
    public static function participation_delete_blocked($blocked, object $participation) {
        if ($blocked) {
            return $blocked;
        }
        $item = AVBK_DB::get_activity_fee_item((int) $participation->member_id, (int) $participation->activity_id);
        $paid = $item ? AVBK_DB::get_fee_item_paid((int) $item->id) : 0.0;
        if ($paid <= 0.005) {
            return false;
        }
        return new WP_Error(
            'avbk_participation_paid',
            sprintf('Er is al € %s betaald; betaal dat eerst terug of verreken het.', number_format($paid, 2, ',', '.'))
        );
    }

    /** The participation is gone: its unpaid fee item goes too. */
    public static function on_activity_participation_deleted(int $member_id, int $activity_id, int $participation_id): void {
        AVBK_DB::remove_unpaid_activity_fee_item($member_id, $activity_id, 'participation_deleted');
    }

    /**
     * Backfill/refresh every existing participation record for one activity
     * — needed because the live hook above only fires on a *new* save.
     * Participation entered before this plugin existed (or before a rate
     * was configured) never generated a fee item on its own; this is the
     * one-click catch-up for that. Returns how many fee items were
     * created/updated.
     */
    public static function generate_camp_fees(int $activity_id): int {
        $count = 0;
        foreach (AVPVH_DB::get_participation_for_activity($activity_id) as $participation) {
            if (!$participation->nights) {
                if (AVBK_DB::remove_unpaid_activity_fee_item((int) $participation->member_id, $activity_id, 'nights_zero') === 'removed') {
                    $count++;
                }
                continue;
            }
            if (self::generate_camp_fee_item((int) $participation->member_id, $activity_id, (int) $participation->nights)) {
                $count++;
            }
        }
        return $count;
    }

    private static function generate_camp_fee_item(int $member_id, int $activity_id, int $nights): bool {
        $member = AVPVH_DB::get_member($member_id);
        $activity = AVPVH_DB::get_activity($activity_id);
        if (!$member || !$activity) {
            return false;
        }
        // Age at the activity's own start date, not "now" — a member's age
        // bracket for a past or future camp must reflect their age *then*.
        $reference_date = $activity->start_date ?: current_time('Y-m-d');
        $computed = self::compute_activity_rate($member, $activity, $nights, $reference_date);
        if (!$computed) {
            return false; // no bracket covers this age, or no rates configured at all yet
        }
        $label = $computed['rate']->label !== '' ? " ({$computed['rate']->label})" : '';
        $description = trim('Kamp ' . $activity->name . ' ' . $activity->year) . $label;
        AVBK_DB::upsert_camp_fee_item(
            $member_id, $activity_id, $computed['amount'], $description, $computed['is_estimated'], $computed['reason'],
            ['nights' => $nights] + ($computed['reason'] !== '' ? ['estimate' => $computed['reason']] : [])
        );
        return true;
    }

    /**
     * Open contribution/camp fee items in unclosed book years whose stored amount no longer
     * matches what today's inputs (current nights on file, current birth
     * date/year, current rate table) would produce — the general form of
     * a bug once fixed by hand for one member (birth date added after her
     * fee item was generated) and another (nights corrected after
     * generation): a fee item only ever refreshes on the next
     * participation save or a manual "genereren/bijwerken" click, so any
     * other edit leaves it silently stale until someone happens to
     * notice. Surfaced on the
     * Overzicht page so that stops being "until someone happens to
     * notice."
     */
    public static function find_stale_fee_items(): array {
        $stale = [];
        $members = [];
        $camps = [];
        $closed_through_year = (int) get_option('avbk_closed_through_year', 0);

        foreach (AVBK_DB::get_open_contribution_and_camp_fee_items() as $item) {
            // An open fee item can still belong to closed books. Historical
            // amounts are no longer candidates for recalculation.
            if ($closed_through_year && AVBK_DB::fee_item_book_year($item) <= $closed_through_year) {
                continue;
            }
            $member_id = (int) $item->member_id;
            if (!array_key_exists($member_id, $members)) {
                $members[$member_id] = AVPVH_DB::get_member($member_id);
            }
            $member = $members[$member_id];
            if (!$member) {
                continue; // member since removed entirely — out of scope here
            }

            if ($item->type === 'contribution') {
                $year = (int) $item->year;
                $activity = self::get_contribution_activity($year);
                $computed = $activity ? self::compute_activity_rate($member, $activity, 1, "$year-01-01") : null;
            } else {
                $activity_id = (int) $item->activity_id;
                if (!array_key_exists($activity_id, $camps)) {
                    $camps[$activity_id] = AVPVH_DB::get_activity($activity_id);
                }
                $activity = $camps[$activity_id];
                $participation = AVPVH_DB::get_participation($member_id, $activity_id);
                $nights = $participation ? (int) $participation->nights : 0;
                $computed = ($nights && $activity) ? self::compute_activity_rate($member, $activity, $nights, $activity->start_date ?: current_time('Y-m-d')) : null;
                if (!$nights && (float) $item->amount_due > 0.005) {
                    // No nights (or no participation) left, yet the fee
                    // stayed because it was paid: it should be nothing now.
                    $computed = ['amount' => 0.0];
                }
            }

            if ($computed && abs($computed['amount'] - (float) $item->amount_due) > 0.005) {
                $stale[] = (object) [
                    'item'            => $item,
                    'member'          => $member,
                    'current_amount'  => $computed['amount'],
                ];
            }
        }
        return $stale;
    }

    /**
     * Age in whole years as of $reference_date (not "now" — needed to
     * generate correct rates for past/future years). Public so admin
     * screens can show "why this rate" too (e.g. the review queue).
     */
    public static function age_on(string $birth_date, string $reference_date): int {
        $birth = new \DateTime($birth_date);
        $ref = new \DateTime($reference_date);
        return $birth->diff($ref)->y;
    }

    /**
     * Approximate age from a birth *year* alone (day/month unknown) —
     * reference year minus birth year, i.e. assuming a 1 January birthday.
     * Can be off by up to a year in either direction depending on the real
     * birthday, which is exactly why every caller flags the result as
     * estimated; still real information, unlike the "no birth date at all"
     * fallback. Public for the same reason age_on() is — admin screens
     * showing "why this rate" need it too.
     */
    public static function age_from_year(int $birth_year, string $reference_date): int {
        return (int) (new \DateTime($reference_date))->format('Y') - $birth_year;
    }
}
