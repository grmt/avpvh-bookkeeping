<?php
/**
 * Plugin Name: avpvh-bookkeeping browser tests
 * Description: Only on the wp-env test site (.wp-env.json maps this folder to
 * wp-content/mu-plugins). Loads wp-plugin-ci's test login and gives
 * avpvh-members a directory without LDAP. Never part of the plugin.
 */

defined('ABSPATH') || exit;

if (wp_get_environment_type() !== 'local') {
    return;
}

require_once WP_CONTENT_DIR . '/plugins/avpvh-bookkeeping/node_modules/wp-plugin-ci/playwright/mu-plugins/wp-plugin-ci-test-login.php';

/**
 * The test site has no LDAP: users come from avpvh-members' directory cache
 * (filled by tests/e2e/seed.php) and nobody is in a group.
 */
add_action('plugins_loaded', static function (): void {
    if (!interface_exists('AVPVH_Directory_Backend')) {
        return;
    }
    AVPVH_Directory::set_backend(new class implements AVPVH_Directory_Backend {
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
    });
}, 0);
