<?php
/**
 * Clean-up on delete: generated files, log files, the report tables, stored answers and options (on a network: of every site).
 * The settings stay for a later installation, unless the user chose "Delete the settings too".
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function nivawpg_uninstall_site(): void
{
    NIVAWPG_Report::drop();
    NIVAWPG_Engine::delete_cached();

    // Log folder in uploads (current and earlier names)
    $up = wp_upload_dir(null, false);
    $base = rtrim((string) ($up['basedir'] ?? ''), '/\\');

    if ($base !== '') {
        foreach (['niva-guard', 'niva-wp-guard', 'niva-http-guard'] as $folder) {
            NIVAWPG_Fs::remove_dir($base . '/' . $folder);
        }
    }

    $settings = get_option('nivawpg_settings');
    $keep = is_array($settings) && !empty($settings['wipe']) ? [] : ['settings', 'widgets', 'menus'];

    // Options (current and earlier prefixes)
    foreach (['nivawpg_', 'nwg_', 'nhg_'] as $prefix) {
        foreach (array_diff(['settings', 'state', 'seen', 'widgets', 'menus', 'breaker', 'scan', 'scan_job', 'cron_last'], $keep) as $key) {
            delete_option($prefix . $key);
        }

        delete_transient($prefix . 'heal');
    }
}

function nivawpg_uninstall_cleanup(): void
{
    $dir = plugin_dir_path(__FILE__);

    // Another copy of the plugin is running (for example in the older folder "niva-wp-guard"): it still needs the shared settings and files
    if (defined('NIVAWPG_DIR') && wp_normalize_path(NIVAWPG_DIR) !== wp_normalize_path($dir)) {
        return;
    }

    if (!defined('NIVAWPG_VERSION')) {
        define('NIVAWPG_VERSION', '');
        define('NIVAWPG_FILE', $dir . 'niva-guard.php');
        define('NIVAWPG_DIR', $dir);
    }

    foreach (['settings', 'rules', 'fs', 'report', 'setup', 'server', 'engine'] as $name) {
        require_once $dir . 'includes/class-nhg-' . $name . '.php';
    }

    // Files outside the plugin folder: mu-plugins (current and earlier names), 404.html, .htaccess and wp-config.php blocks, .htaccess backups
    NIVAWPG_Setup::remove_loader();

    foreach (['niva-http-guard-loader', 'niva-wp-guard-loader'] as $name) {
        if (is_file(NIVAWPG_Server::mu_dir() . '/' . $name . '.php')) {
            wp_delete_file(NIVAWPG_Server::mu_dir() . '/' . $name . '.php');
        }
    }

    NIVAWPG_Server::remove_all();
    NIVAWPG_Server::remove_backups();

    if (!is_multisite()) {
        nivawpg_uninstall_site();

        return;
    }

    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $id) {
        switch_to_blog((int) $id);
        nivawpg_uninstall_site();
        restore_current_blog();
    }
}

nivawpg_uninstall_cleanup();
