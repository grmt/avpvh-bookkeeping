<?php
/**
 * avpvh-members' directory on the wp-env test site, which has no LDAP:
 * nobody is in a group and every change fails. Loaded by avpvh-e2e.php.
 */

defined('ABSPATH') || exit;

final class AVBK_E2E_Directory implements AVPVH_Directory_Backend {
    private function none(): WP_Error {
        return new WP_Error('avpvh_e2e_no_directory', 'The test site has no directory.');
    }
    public function get_user(string $uid): ?array {
        return null;
    }
    public function create_user(string $uid, string $mail, string $display_name): true|WP_Error {
        return $this->none();
    }
    public function update_user(string $uid, array $fields): true|WP_Error {
        return $this->none();
    }
    public function delete_user(string $uid): true|WP_Error {
        return $this->none();
    }
    public function list_groups(): array|WP_Error {
        return [];
    }
    public function get_user_groups(string $uid): array|WP_Error {
        return [];
    }
    public function get_all_group_memberships(): array|WP_Error {
        return [];
    }
    public function add_to_group(string $uid, string $group): true|WP_Error {
        return $this->none();
    }
    public function remove_from_group(string $uid, string $group): true|WP_Error {
        return $this->none();
    }
    public function list_users(): array|WP_Error {
        return [];
    }
    public function test_connection(): true|WP_Error {
        return $this->none();
    }
}
