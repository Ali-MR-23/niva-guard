<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Dashboard modules: each one runs only when its switch is on.
 * Removing a widget means its callback never runs, so its feed and banner are not fetched from an external server.
 */
class NIVAWPG_Ui {

    /** @var array<string,string> Items of the admin menu on this page, collected before any of them is hidden: slug => title. */
    private static array $menu = [];

    public static function boot(): void {
        add_action('wp_dashboard_setup', [self::class, 'dashboard'], 9999);
        add_action('admin_menu', [self::class, 'menus'], PHP_INT_MAX);
        add_action('admin_head', [self::class, 'late_menus'], 0); // Plugins such as WP-Parsidate add their menu at PHP_INT_MAX, after our first pass
        add_action('admin_enqueue_scripts', [self::class, 'notice_script']);
        add_action('admin_enqueue_scripts', [self::class, 'yoast_feed_script']);
        self::pwsms_ads();

        // Official Jetpack offline mode: no connection to WordPress.com (for sites that do not use Jetpack)
        add_filter('jetpack_offline_mode', static function ($v) {
            return self::on('ui_jetpack') ? true : $v;
        });
    }

    private static function on(string $key): bool {
        $s = NIVAWPG_Settings::get();

        return !empty($s['enabled']) && !empty($s[$key]);
    }

    /**
     * Adds what this page shows to a stored list. The list is written only when something new appeared, and only for an administrator who
     * uses the language of the site (two users with different languages would otherwise keep rewriting the titles).
     *
     * @param array<string,mixed> $found
     */
    private static function remember(string $option, array $found): void {
        $hash = md5((string) wp_json_encode($found));

        if (!$found || !current_user_can('manage_options') || NIVAWPG_Settings::state($option) === $hash) {
            return; // Nothing new; the stored list was not even read
        }

        $list = $old = (array) get_option($option, []);
        $same_language = get_user_locale() === get_locale();

        foreach ($found as $k => $v) {
            if (!isset($list[$k]) || $same_language) {
                $list[$k] = $v;
            }
        }

        $new = $list != $old; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- on purpose: the order of the items does not matter

        if ($new) {
            update_option($option, $list, false);
        }

        // After an update the stored list is complete already; noting that once saves reading it on every admin page
        if ($new || NIVAWPG_Settings::state($option) === null) {
            NIVAWPG_Settings::set_state([$option => $hash]);
        }
    }

    /** @return array<string,string> Admin menu items to choose from: the ones on this page, and ticked ones that are not there at the moment. */
    public static function menu_list(array $ticked): array {
        $list = self::$menu + array_intersect_key(NIVAWPG_Settings::menus(), array_flip($ticked));

        return array_diff_key($list, array_flip(NIVAWPG_Settings::PROTECTED_MENUS));
    }

    public static function late_menus(): void {
        self::menus();
        self::remember(NIVAWPG_Settings::MENUS, self::$menu);
    }

    /**
     * Admin menu: records every top-level item and only hides the ticked ones.
     * Nothing is really removed: the plugin stays active and its page still opens with a direct link.
     */
    public static function menus(): void {
        global $menu;

        if (!is_array($menu)) {
            return;
        }

        foreach ($menu as $item) {
            if (empty($item[2]) || (isset($item[4]) && strpos((string) $item[4], 'wp-menu-separator') !== false)) {
                continue;
            }

            $label = (string) preg_replace('#<span[^>]*class="[^"]*(?:awaiting-mod|update-plugins)[^"]*".*$#is', '', (string) $item[0]);
            $title = trim(preg_replace(['/\s*\d+\s*(اطلاعیه|اعلان|notifications?|updates?|به‌روزرسانی).*$/ui', '/\s*\d+\s*$/u'], '', wp_strip_all_tags($label)));
            self::$menu[(string) $item[2]] = $title !== '' ? $title : (string) $item[2];
        }

        $s = NIVAWPG_Settings::get();

        if (empty($s['enabled'])) {
            return;
        }

        foreach ((array) $s['ui_menus'] as $slug) {
            if (!in_array($slug, NIVAWPG_Settings::PROTECTED_MENUS, true)) {
                remove_menu_page($slug);
            }
        }
    }

    /** Records every dashboard widget of this site (id, title and source plugin) so it can be ticked for removal. */
    private static function record_widgets(): void {
        global $wp_meta_boxes;
        $found = [];

        foreach ((array) ($wp_meta_boxes['dashboard'] ?? []) as $context => $priorities) {
            foreach ((array) $priorities as $boxes) {
                foreach ((array) $boxes as $id => $box) {
                    if (!$box || empty($box['callback'])) {
                        continue;
                    }

                    $file = self::callback_file($box['callback']);
                    $source = 'WordPress core';

                    if (preg_match('#/(?:mu-)?plugins/([^/]+?)(?:/|\.php$)#', $file, $m)) {
                        $source = $m[1];
                    } elseif (preg_match('#/themes/([^/]+)/#', $file, $m)) {
                        $source = 'Theme: ' . $m[1];
                    }

                    $found[(string) $id] = ['title' => trim(wp_strip_all_tags((string) ($box['title'] ?? $id))), 'source' => $source, 'context' => (string) $context];
                }
            }
        }

        self::remember(NIVAWPG_Settings::WIDGETS, $found); // Widgets seen before stay in the list
    }

    public static function dashboard(): void {
        global $wp_meta_boxes;

        if (empty($wp_meta_boxes['dashboard'])) {
            return;
        }

        self::record_widgets(); // Always (before any removal) so the list is complete

        $s = NIVAWPG_Settings::get();

        if (empty($s['enabled'])) {
            return;
        }

        if (!empty($s['ui_parsidate'])) {
            // Any widget whose code lives in wp-parsidate (the ParsiDate widget with its external banner and feed)
            $s['ui_widget_dirs'] = array_merge((array) $s['ui_widget_dirs'], ['wp-parsidate']);
        }

        foreach ((array) $s['ui_widgets'] as $wid) {
            foreach (['normal', 'side', 'column3', 'column4'] as $ctx) {
                remove_meta_box($wid, 'dashboard', $ctx);
            }
        }

        if (!empty($s['ui_core_news'])) {
            foreach (['dashboard_primary', 'dashboard_secondary'] as $id) {
                remove_meta_box($id, 'dashboard', 'side');
                remove_meta_box($id, 'dashboard', 'normal');
            }
        }

        if (!empty($s['ui_elementor'])) {
            remove_meta_box('e-dashboard-overview', 'dashboard', 'normal');
            remove_meta_box('e-dashboard-overview', 'dashboard', 'side');
        }

        $dirs = array_filter((array) $s['ui_widget_dirs']);

        if (!$dirs) {
            return;
        }

        foreach ($wp_meta_boxes['dashboard'] as $context => $priorities) {
            foreach ($priorities as $boxes) {
                foreach ((array) $boxes as $id => $box) {
                    if (!$box || empty($box['callback'])) {
                        continue;
                    }

                    $file = self::callback_file($box['callback']);

                    foreach ($dirs as $slug) {
                        if ($file !== '' && (strpos($file, '/plugins/' . $slug . '/') !== false || strpos($file, '/plugins/' . $slug . '.php') !== false)) {
                            remove_meta_box($id, 'dashboard', $context);
                        }
                    }
                }
            }
        }
    }

    private static function callback_file($cb): string {
        try {
            if (is_array($cb)) {
                $ref = new ReflectionMethod($cb[0], $cb[1]);
            } elseif (is_string($cb) && strpos($cb, '::') !== false) {
                $ref = new ReflectionMethod($cb);
            } else {
                $ref = new ReflectionFunction($cb);
            }

            return str_replace('\\', '/', (string) $ref->getFileName());
        } catch (Throwable $e) {
            return '';
        }
    }

    /** Small inline script of this plugin for admin pages (added with wp_add_inline_script). */
    private static function inline_js(string $js): void {
        if (!wp_script_is('nivawpg-ui', 'registered')) {
            wp_register_script('nivawpg-ui', false, [], NIVAWPG_VERSION, true);
        }

        wp_enqueue_script('nivawpg-ui');
        wp_add_inline_script('nivawpg-ui', $js);
    }

    /**
     * Hides promotional admin notices by keyword (error and "new version" notices are left alone). Only what a person can read counts: the text
     * and the descriptions of images. The address of a link says nothing (a security warning may link to the settings of any plugin); addresses
     * are compared only when the keyword itself is an address, or when the notice has no text at all.
     */
    public static function notice_script(): void {
        if (!self::on('ui_notices')) {
            return;
        }

        $s = NIVAWPG_Settings::get();
        $words = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $s['ui_keywords']))));

        if (!$words) {
            return;
        }

        self::inline_js(
            "document.addEventListener('DOMContentLoaded', function () {\n"
            . '    var hide = ' . wp_json_encode($words, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ", keep = ['نسخه جدید', 'نسخهٔ جدید', 'new version'];\n"
            . <<<'JS'
    // Spaces, zero-width joiners and letter case are ignored so a keyword still matches when the notice uses a double space or a half-space
    var norm = function (v) { return String(v).replace(/[\u200c\u200d\u200b]/g, '').replace(/\s+/g, ' ').trim().toLowerCase(); };
    var has = function (text) { return function (word) { return word !== '' && text.indexOf(word) !== -1; }; };
    var hideN = hide.map(norm), keepN = keep.map(norm);
    document.querySelectorAll('.notice, .updated, .update-nag, div.error, .is-dismissible').forEach(function (el) {
        // Errors and WordPress's own update message always stay visible (by class, not by text: the dismiss button of every notice says "اخطار")
        if (el.classList.contains('notice-error') || el.classList.contains('error') || el.classList.contains('nivawpg-alert') || el.querySelector('a[href*="update-core.php"]')) { return; }
        var body = el.cloneNode(true);
        body.querySelectorAll('.notice-dismiss, .screen-reader-text, script, style, template').forEach(function (b) { b.remove(); });
        var attr = function (name) { return Array.prototype.map.call(body.querySelectorAll('[' + name + ']'), function (n) { return n.getAttribute(name); }).join(' '); };
        var text = norm(body.textContent + ' ' + attr('alt') + ' ' + attr('title') + ' ' + attr('aria-label')), links = norm(attr('href') + ' ' + attr('src'));
        var hit = hideN.some(has(text)) || (text ? hideN.filter(function (word) { return /[.\/]/.test(word); }) : hideN).some(has(links));
        if (hit && !keepN.some(has(text))) { el.style.display = 'none'; }
    });
});
JS
        );
    }

    /** Hides only the English feed part of the Yoast widget; the SEO score stays. */
    public static function yoast_feed_script(string $hook = ''): void {
        if ($hook !== 'index.php' || !self::on('ui_yoast_feed')) {
            return;
        }

        self::inline_js(<<<'JS'
(function () {
    function hideFeed() {
        document.querySelectorAll('#dashboard-widgets .postbox').forEach(function (box) {
            var head = box.querySelector('h2');
            if (!head || !/yoast/i.test(head.textContent)) { return; }
            var inside = box.querySelector('.inside') || box, all = inside.querySelectorAll('*');
            for (var i = 0; i < all.length; i++) {
                var el = all[i];
                if (el.children.length || el.tagName === 'A' || !/yoast\.com/i.test(el.textContent)) { continue; }
                var node = el;
                while (node.parentElement && node.parentElement !== inside && !node.previousElementSibling) { node = node.parentElement; }
                if (node === inside || /امتیاز سئو/.test(node.textContent)) { return; }
                for (var n = node; n; n = n.nextElementSibling) { if (n.style) { n.style.display = 'none'; } }
                return;
            }
        });
    }
    hideFeed();
    new MutationObserver(hideFeed).observe(document.getElementById('dashboard-widgets') || document.body, {childList: true, subtree: true});
})();
JS
        );
    }
    /** Switches off the built-in ads of the Persian WooCommerce SMS plugin (without touching its code). */
    private static function pwsms_ads(): void {
        add_filter('pre_option_pwoosms_ads_noticemelli', static function ($v) {
            return self::on('ui_pwsms') ? 1 : $v;
        });
        add_filter('pre_option_pwsms_notices', static function ($v) {
            return self::on('ui_pwsms') ? [] : $v;
        });
        add_filter('pre_transient_pwsms_notice_all', static function ($v) {
            return self::on('ui_pwsms') ? 'DISMISS' : $v;
        });
    }
}
