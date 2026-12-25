<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads and writes the files the plugin creates outside its own folder (mu-plugins, 404.html, .htaccess, wp-config.php) and its log folder.
 *
 * Only WordPress's direct driver is used: no FTP connection is ever opened and no credentials are asked for. A path that PHP itself cannot write
 * returns false, and the settings page then shows download buttons and manual instructions instead of writing automatically.
 */
final class NIVAWPG_Fs {

    /** @var WP_Filesystem_Direct|null */
    private static $fs = null;

    /** @return WP_Filesystem_Direct */
    private static function fs() {
        if (self::$fs === null) {
            if (!class_exists('WP_Filesystem_Direct', false)) {
                require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
                require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            }

            self::$fs = new WP_Filesystem_Direct(null);
        }

        return self::$fs;
    }

    public static function get(string $path): string {
        $c = $path !== '' && is_file($path) ? self::fs()->get_contents($path) : false;

        return is_string($c) ? $c : '';
    }

    /** Only the beginning of the file (to read the marker). */
    public static function head(string $path, int $bytes = 400): string {
        return substr(self::get($path), 0, $bytes);
    }

    /**
     * Writes a file in one step: the new content goes to a temporary file beside the target, is read back, and only then takes its place.
     * A full disk, a quota or an interrupted request can therefore never leave a cut-off wp-config.php or .htaccess behind.
     */
    public static function put(string $path, string $data): bool {
        if (is_link($path)) {
            $path = (string) realpath($path); // The link stays; the file behind it is changed
        }

        if ($path === '' || !self::can_put($path)) {
            return false;
        }

        $fs = self::fs();
        $exists = is_file($path);
        $mode = $exists ? (int) fileperms($path) & 0777 : 0;
        $mode = $mode > 0 ? $mode : (defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
        $done = false;

        if (self::writable(dirname($path))) {
            $tmp = self::tmp_name($path);

            if (!$fs->put_contents($tmp, $data, $mode) || $fs->get_contents($tmp) !== $data) {
                self::drop($tmp);

                return false; // Nothing was changed
            }

            // A file that belongs to another user is not replaced, so it keeps its owner (it is written in place below)
            if (!$exists || fileowner($tmp) === fileowner($path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem::move() deletes the target first; rename() replaces it in one step
                $done = @rename($tmp, $path);
            }

            self::drop($tmp);
        }

        if (!$done && !self::put_in_place($path, $data, $exists)) {
            return false;
        }

        clearstatcache(true, $path);

        if (substr($path, -4) === '.php') {
            if (!function_exists('wp_opcache_invalidate')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }

            wp_opcache_invalidate($path, true); // Otherwise the server could keep running the previous version
        }

        return true;
    }

    /** Writes over the existing file, reads it back and restores the previous content if anything is missing. */
    private static function put_in_place(string $path, string $data, bool $exists): bool {
        $old = $exists ? self::fs()->get_contents($path) : '';

        if (!is_string($old)) {
            return false;
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- keeps the owner and the mode of the file
        if (file_put_contents($path, $data, LOCK_EX) === strlen($data) && self::fs()->get_contents($path) === $data) {
            return true;
        }

        if ($exists) {
            file_put_contents($path, $old, LOCK_EX);
        } else {
            self::drop($path);
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

        return false;
    }

    /**
     * The temporary copy of wp-config.php also ends in .php, so it could never be downloaded as text; every other one ends in .tmp,
     * because WordPress would load a second .php file from the mu-plugins folder.
     */
    private static function tmp_name(string $path): string {
        $base = basename($path);
        $rand = bin2hex(random_bytes(5));

        return dirname($path) . '/' . ($base === 'wp-config.php' ? 'wp-config-nivawpg-' . $rand . '.php' : $base . '.nivawpg-' . $rand . '.tmp');
    }

    private static function drop(string $path): void {
        if (is_file($path)) {
            wp_delete_file($path);
        }
    }

    public static function copy(string $from, string $to): bool {
        return is_file($from) && (bool) self::fs()->copy($from, $to, true, (int) fileperms($from) & 0777);
    }

    public static function move(string $from, string $to): bool {
        return (bool) self::fs()->move($from, $to, true);
    }

    /** Removes a folder with everything in it (only used for the plugin's own log folder). */
    public static function remove_dir(string $dir): bool {
        return is_dir($dir) ? (bool) self::fs()->delete($dir, true) : true;
    }

    public static function writable(string $path): bool {
        return $path !== '' && (bool) self::fs()->is_writable($path);
    }

    /** Can this file be written (or created, when it does not exist yet)? */
    public static function can_put(string $path): bool {
        return self::writable(file_exists($path) ? $path : dirname($path));
    }
}
