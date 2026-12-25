<?php
/*
Plugin Name: NIVA Guard
Plugin URI: https://www.nivahost.net
Description: Control the outgoing connections of plugins and themes: log every connection with its timing (txt file and report), block ads, notices and news feeds, cache license responses (without cutting them off), limit how long a slow server may keep your site waiting, take chosen plugins offline, remove promotional dashboard widgets and notices, and skip failing hosts automatically. Every item has its own switch and setup is automatic on every new site.
Version: 2.7.1
Author: Ali Mohajer
Author URI: https://www.nivahost.net/wordpress-plugin-development
Requires at least: 6.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: niva-guard
*/

if (!defined('ABSPATH')) {
    exit;
}

// The legacy "NIVA HTTP Guard" plugin is still active: two copies must not run together.
if (defined('NHG_VERSION')) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-warning"><p><b>NIVA Guard:</b> ' . esc_html__('The old “NIVA HTTP Guard” plugin is still active. Deactivate it so the new version can work. Your settings are migrated automatically and you can delete the old plugin after the first load.', 'niva-guard') . '</p></div>';
    });

    return;
}

// Another copy of this plugin (for example the pre-2.6 folder "niva-wp-guard") is already running.
if (defined('NIVAWPG_VERSION')) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-warning"><p><b>NIVA Guard:</b> ' . esc_html__('Another copy of this plugin is already active. Deactivate the older one (folder “niva-wp-guard”); your settings are shared and nothing is lost.', 'niva-guard') . '</p></div>';
    });

    return;
}

define('NIVAWPG_VERSION', '2.7.1');
define('NIVAWPG_FILE', __FILE__);
define('NIVAWPG_DIR', plugin_dir_path(__FILE__));

require_once NIVAWPG_DIR . 'includes/class-nhg-settings.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-rules.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-fs.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-report.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-setup.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-server.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-direct.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-engine.php';
require_once NIVAWPG_DIR . 'includes/class-nhg-ui.php';

// The connection engine must register its filter before any other request is made
// (the optional mu-plugin loader includes this file before the other plugins).
NIVAWPG_Engine::boot();
NIVAWPG_Ui::boot();
NIVAWPG_Server::boot_cron_watch();

// Activation: create the log folder, and let the next admin page check the files of the tools that are switched on.
// No file outside the plugin folder (mu-plugins, 404.html, .htaccess) is created unless the user turns an option on.
register_activation_hook(NIVAWPG_FILE, static function () {
    NIVAWPG_Setup::ensure_log_dir();
    NIVAWPG_Settings::set_state(['heal' => 0]);
});

// Deactivation: remove the generated files (log and settings are kept). On a network they are shared by every site and belong to the main site.
register_deactivation_hook(NIVAWPG_FILE, static function () {
    if (is_main_site()) {
        NIVAWPG_Setup::remove_loader();
        NIVAWPG_Server::remove_all();
    }
});

add_action('pre_uninstall_plugin', [NIVAWPG_Setup::class, 'before_uninstall']);

// A deleted site of a network takes its report tables with it
if (is_multisite()) {
    add_filter('wpmu_drop_tables', static function ($tables) {
        $tables[] = NIVAWPG_Report::table();
        $tables[] = NIVAWPG_Report::days_table();

        return $tables;
    });
}

// Ajax requests also count as "admin", even those of visitors; only the code scan needs the settings page there
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which file is loaded; the scan checks its own nonce
if (is_admin() && (!wp_doing_ajax() || (isset($_REQUEST['action']) && $_REQUEST['action'] === 'nivawpg_scan'))) {
    require_once NIVAWPG_DIR . 'includes/class-nhg-admin.php';
    require_once NIVAWPG_DIR . 'includes/class-nhg-alerts.php';
    NIVAWPG_Admin::boot();
    NIVAWPG_Alerts::boot();
    add_action('admin_init', [NIVAWPG_Setup::class, 'maintain']);
}

// Fast 404 of 2.6.5 could close the login page (WordPress in its own folder, or a network). Nobody can open an admin page there,
// so after an update the first visit of the site refreshes its files.
if (!is_admin() && NIVAWPG_Settings::state('ver', '') !== NIVAWPG_VERSION && !empty(NIVAWPG_Settings::get()['f404_on'])) {
    add_action('init', [NIVAWPG_Setup::class, 'maintain'], 1);
}
