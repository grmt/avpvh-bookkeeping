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
    require_once __DIR__ . '/avpvh-e2e/class-avbk-e2e-directory.php';
    AVPVH_Directory::set_backend(new AVBK_E2E_Directory());
}, 0);
