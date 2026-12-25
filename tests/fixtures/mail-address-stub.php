<?php
/**
 * A stand-in for avpvh-members' avpvh_mbrs_mail_address() (1.0.199+):
 * $GLOBALS['chosen_address'][$member_id] is what it returns for that
 * member (an array, or null for nobody reachable); any other member gets
 * their own address from AVPVH_DB::get_member(). Fictional data only.
 */
function avpvh_mbrs_mail_address(int $member_id, string $purpose = 'club'): ?array {
    $GLOBALS['address_purposes'][] = $purpose;
    if (array_key_exists($member_id, $GLOBALS['chosen_address'] ?? [])) {
        return $GLOBALS['chosen_address'][$member_id];
    }
    $member = AVPVH_DB::get_member($member_id);
    return $member && !empty($member->email)
        ? ['email' => (string) $member->email, 'via' => 'self', 'member_id' => $member_id, 'name' => '']
        : null;
}
