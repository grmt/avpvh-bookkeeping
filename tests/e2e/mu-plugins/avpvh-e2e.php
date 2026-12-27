<?php
/**
 * Plugin Name: avpvh-bookkeeping browser tests
 * Description: Only on the wp-env test site (.wp-env.json maps this folder to
 * wp-content/mu-plugins). Loads wp-plugin-ci's test login. Never part of
 * the plugin.
 */

defined('ABSPATH') || exit;

if (wp_get_environment_type() !== 'local') {
    return;
}

require_once WP_CONTENT_DIR . '/plugins/avpvh-bookkeeping/node_modules/wp-plugin-ci/playwright/mu-plugins/wp-plugin-ci-test-login.php';

