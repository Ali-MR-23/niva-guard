<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stores and reads the settings (a single option), the small internal state and the lists collected from this site.
 */
class NIVAWPG_Settings {

    public const OPTION = 'nivawpg_settings';
    public const STATE = 'nivawpg_state';
    public const WIDGETS = 'nivawpg_widgets';
    public const MENUS = 'nivawpg_menus';
    public const BREAKER = 'nivawpg_breaker';

    /** Kinds of blocks that can be on trial, the lengths a trial can have (hours), and how long an ended one stays in the list (seconds). */
    private const BLOCKS = ['block', 'custom', 'offline'];
    public const TRIAL_HOURS = [1, 24, 72, 168];
    private const TRIAL_MEMORY = 14 * DAY_IN_SECONDS;

    /** Longest waits that can be chosen for a host (seconds). */
    public const LIMITS = [1, 2, 3, 5, 8, 10, 15];

    /** Menus that can never be hidden, so the way to these settings stays open. */
    public const PROTECTED_MENUS = ['index.php', 'options-general.php', 'plugins.php'];

    /** Settings of the tools that write files shared by the whole installation (on a network: main site and network administrator only). */
    public const FILE_KEYS = ['loader_on', 'files_ok', 'hb_on', 'hb_interval', 'hb_dash', 'hb_editor', 'hb_admin', 'hb_front', 'f404_on', 'f404_strict', 'f404_skip', 'cron_off', 'cron_every'];

    /** @var array<int,array> Settings per site id (a network can switch sites within one request). */
    private static array $cache = [];

    public static function defaults(): array {
        return [
            'enabled'       => 1,   // Master switch
            'log'           => 1,   // Log connections
            'block'         => [],  // known rule id => 1 (blocked)
            'cache'         => [],  // known rule id => 1 (response cached)
            'custom'        => [],  // custom addresses (host/path) to block
            'custom_cache'  => [],  // addresses seen on this site (host/path) whose answer is cached
            'offline'       => [],  // slugs of plugins taken fully offline
            'trial'         => [],  // blocks on trial: "block:rule id", "custom:address" or "offline:slug" => the time at which it opens again
            'limits'        => [],  // host => longest wait in seconds
            'warn'          => 1,   // warn in the dashboard when the scheduled tasks stop or a host is being skipped
            'ui_core_news'  => 0,   // WordPress core news widgets
            'ui_elementor'  => 0,   // Elementor news widget
            'ui_widget_dirs' => [], // remove dashboard widgets coded by these plugins
            'ui_widgets'    => [],  // ids of the dashboard widgets ticked for removal (from the detected list)
            'ui_notices'    => 0,   // hide promotional notices by keyword
            'ui_keywords'   => '',  // notice keywords (one per line)
            'ui_yoast_feed' => 0,   // hide the Yoast widget feed
            'ui_pwsms'      => 0,   // switch off the Persian WooCommerce SMS ads
            'ui_parsidate'  => 0,   // ParsiDate: hide the dashboard widget (external banner and feed) and close its connections
            'ui_menus'      => [],  // slugs of admin menu items that are only hidden (not removed)
            'ui_jetpack'    => 0,   // official Jetpack offline mode (no connection to WordPress.com)
            'deep'          => 0,   // deep tracking: direct PHP connections (file_get_contents / fopen over http)
            'breaker'       => 0,   // auto circuit breaker: a host that keeps failing or is slow is skipped for a while
            'breaker_hours' => 6,   // how long a failing host is skipped
            'breaker_fails' => 2,   // failures in a row before it activates
            'breaker_off'   => [],  // hosts the breaker never skips (exempt)
            'breaker_slow'  => 5,   // a response slower than this (seconds) also counts as a failure
            'loader_on'     => 0,   // mu-plugin loader (created only with the user's consent)
            'files_ok'      => 0,   // the user saved the settings; enabled files may now be repaired automatically
            'hb_on'         => 0,   // Heartbeat control (separate mu-plugin)
            'hb_interval'   => 300, // interval of the "slow" mode in seconds
            'hb_dash'       => 'interval', // default | interval | off
            'hb_editor'     => 'interval',
            'hb_admin'      => 'interval',
            'hb_front'      => 'off',
            'f404_on'       => 0,   // fast 404 (mu-plugin + 404.html + .htaccess)
            'f404_strict'   => 0,   // also close existing script files outside core/plugins/themes
            'f404_skip'     => [],  // addresses fast 404 leaves to WordPress (for example old .php addresses that are redirected)
            'cron_off'      => 0,   // DISABLE_WP_CRON in wp-config.php (a real server cron takes over)
            'cron_every'    => 5,   // interval of the server cron (minutes)
            'cache_hours'   => 6,
            'wipe'          => 0,   // delete the settings together with the plugin
        ];
    }

    public static function get(): array {
        $blog = get_current_blog_id();

        if (!isset(self::$cache[$blog])) {
            $saved = get_option(self::OPTION, null);

            if ($saved === null) {
                $saved = self::first_time();
            }

            $saved = is_array($saved) ? $saved : [];
            $s = array_merge(self::defaults(), $saved);

            // Older installs that already have the loader or mu files keep that state
            if (!array_key_exists('loader_on', $saved) && class_exists('NIVAWPG_Setup') && is_file(NIVAWPG_Setup::loader_path())) {
                $s['loader_on'] = 1;
            }

            if (!array_key_exists('files_ok', $saved) && class_exists('NIVAWPG_Server')) {
                foreach (array_keys(NIVAWPG_Server::MU) as $k) {
                    if (is_file(NIVAWPG_Server::mu_path($k))) {
                        $s['files_ok'] = 1;
                    }
                }
            }

            self::$cache[$blog] = self::settle($s);
        }

        return self::$cache[$blog];
    }

    /**
     * WordPress says that there are no settings. A persistent object cache can say so by mistake (for example during an update), and storing
     * empty settings would then replace the real ones; so the database is asked once before anything is stored.
     */
    private static function first_time(): array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the cache is what is being checked here
        $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION));
        $asked = $wpdb->last_error === ''; // Without an answer nothing is known, and nothing is stored

        if ($stored !== null) {
            foreach (['notoptions', 'alloptions', self::OPTION] as $key) {
                wp_cache_delete($key, 'options'); // Wrong; WordPress reads them again
            }

            $stored = maybe_unserialize($stored);

            return is_array($stored) ? $stored : [];
        }

        $saved = self::migrate_legacy();

        if ($asked) {
            add_option(self::OPTION, $saved); // Stored once, so an unsaved installation does not look for it on every page
        }

        return $saved;
    }

    /* ───────────── Blocks on trial ───────────── */

    /** The settings as they count now: a block whose trial has ended is open again, without anybody having to do anything. */
    private static function settle(array $s): array {
        foreach (is_array($s['trial']) ? $s['trial'] : [] as $key => $until) {
            if ((int) $until <= time()) {
                $s = self::with_block($s, (string) $key, false);
            }
        }

        return $s;
    }

    /** Turns one block ("kind:name") on or off in the given settings. */
    public static function with_block(array $s, string $key, bool $on): array {
        [$kind, $name] = array_pad(explode(':', $key, 2), 2, '');

        if ($name === '' || !in_array($kind, self::BLOCKS, true)) {
            return $s;
        }

        if ($kind === 'block') {
            unset($s['block'][$name]);
            $s['block'] += $on ? [$name => 1] : [];

            return $s;
        }

        $s[$kind] = array_values(array_diff((array) $s[$kind], [$name]));

        if ($on) {
            $s[$kind][] = $name;
        }

        return $s;
    }

    /** @return array<string,bool> Everything that is blocked in the given settings, as "kind:name" => true. */
    public static function blocks(array $s): array {
        $out = [];

        foreach (self::BLOCKS as $kind) {
            foreach ($kind === 'block' ? array_keys(array_filter((array) $s[$kind])) : (array) $s[$kind] as $name) {
                $out[$kind . ':' . $name] = true;
            }
        }

        return $out;
    }

    /**
     * Brings the trials up to date when the settings are saved.
     *
     * @param array    $new   New settings. A block whose trial ended while the page was open is taken out of them.
     * @param array    $old   Settings before.
     * @param string[] $shown Trials that were running when the page was drawn.
     * @param int      $hours Length of the trial for blocks that are new in this save (0 = no trial).
     */
    public static function trials(array $new, array $old, array $shown, int $hours): array {
        $now = time();
        $before = self::blocks($old);
        $trial = array_filter((array) $old['trial'], static fn($until) => (int) $until > $now - self::TRIAL_MEMORY);

        foreach (array_keys(self::blocks($new)) as $key) {
            $until = (int) ($trial[$key] ?? 0);

            if ($until > $now) {
                continue; // Still running
            }

            if ($until && in_array($key, $shown, true)) {
                $new = self::with_block($new, $key, false); // The old page still showed it as blocked
                continue;
            }

            unset($trial[$key]);

            if ($hours > 0 && !isset($before[$key])) {
                $trial[$key] = $now + $hours * HOUR_IN_SECONDS;
            }
        }

        $on = self::blocks($new);
        $new['trial'] = array_filter($trial, static fn($until, $key) => (int) $until <= $now || isset($on[$key]), ARRAY_FILTER_USE_BOTH);

        return $new;
    }

    /** One-time copy of settings and lists from the earlier option names: nwg_* (2.x) or nhg_* (NIVA HTTP Guard). */
    private static function migrate_legacy(): array {
        foreach (['nwg_', 'nhg_'] as $old_prefix) {
            $old = get_option($old_prefix . 'settings', null);

            if (!is_array($old)) {
                continue;
            }

            foreach (['seen' => 'nivawpg_seen', 'widgets' => self::WIDGETS, 'menus' => self::MENUS, 'breaker' => self::BREAKER, 'scan' => 'nivawpg_scan'] as $k => $new) {
                $v = get_option($old_prefix . $k, null);

                if ($v !== null && get_option($new, null) === null) {
                    update_option($new, $v, false);
                }
            }

            return $old;
        }

        return [];
    }

    public static function save(array $new): void {
        update_option(self::OPTION, array_merge(self::defaults(), $new));
        unset(self::$cache[get_current_blog_id()]);
    }

    /* ───────────── Internal state (versions and times, one autoloaded option) ───────────── */

    /** @return mixed */
    public static function state(string $key, $default = null) {
        $s = get_option(self::STATE, []);

        return is_array($s) && array_key_exists($key, $s) ? $s[$key] : $default;
    }

    public static function set_state(array $values): void {
        $s = get_option(self::STATE, []);
        update_option(self::STATE, array_merge(is_array($s) ? $s : [], $values), true);
    }

    /* ───────────── Lists collected from this site ───────────── */

    /** @return array<string,array{title:string,source:string,context:string}> Widgets seen on this site's dashboard. */
    public static function widgets(): array {
        $w = get_option(self::WIDGETS, []);

        return is_array($w) ? $w : [];
    }

    /** @return array<string,string> Top-level admin menus seen: slug => title. */
    public static function menus(): array {
        $m = get_option(self::MENUS, []);

        return is_array($m) ? $m : [];
    }

    /** @return array<string,array{fails:int,until:int,trips:int,t:int,err:string}> Breaker state per host. */
    public static function breaker(): array {
        $b = get_option(self::BREAKER, []);

        return is_array($b) ? $b : [];
    }
}
