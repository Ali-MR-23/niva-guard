<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Settings → NIVA Guard: the menu entry, saving, and the other actions of the page.
 * The page itself is drawn by NIVAWPG_Page, which is loaded only when the page is opened.
 */
final class NIVAWPG_Admin {

    public const PAGE = 'niva-guard';

    /** Tabs of the page: overview, connections, dashboard, server and 404, advanced. */
    public const TABS = ['overview', 'links', 'dash', 'server', 'more'];

    public static function boot(): void {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('wp_ajax_nivawpg_scan', [self::class, 'scan_step']);
        add_filter('plugin_action_links_' . plugin_basename(NIVAWPG_FILE), [self::class, 'plugin_link']);

        foreach (['save', 'clear', 'download', 'loader', 'scan', 'server', 'brk_reset', 'purge', 'trial'] as $action) {
            add_action('admin_post_nivawpg_' . $action, [self::class, $action]);
        }
    }

    public static function menu(): void {
        $alerts = count(NIVAWPG_Alerts::keys());
        $title = 'NIVA Guard' . ($alerts ? ' <span class="awaiting-mod">' . esc_html(number_format_i18n($alerts)) . '</span>' : '');
        add_options_page('NIVA Guard', $title, 'manage_options', self::PAGE, [self::class, 'render']);
    }

    /** "Settings" link in the list of plugins. */
    public static function plugin_link(array $links): array {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Settings', 'niva-guard') . '</a>');

        return $links;
    }

    public static function render(): void {
        if (current_user_can('manage_options')) {
            require_once NIVAWPG_DIR . 'includes/class-nhg-page.php';
            NIVAWPG_Page::render();
        }
    }

    /** Styles and script are loaded on this settings page only. */
    public static function assets(string $hook): void {
        if ($hook !== 'settings_page_' . self::PAGE) {
            return;
        }

        wp_enqueue_style('nivawpg-admin', plugins_url('assets/admin.css', NIVAWPG_FILE), [], NIVAWPG_VERSION);
        wp_enqueue_script('nivawpg-admin', plugins_url('assets/admin.js', NIVAWPG_FILE), [], NIVAWPG_VERSION, true);
        wp_localize_script('nivawpg-admin', 'NIVAWPG_I18N', [
            'ajax'         => admin_url('admin-ajax.php'),
            'nonce'        => wp_create_nonce('nivawpg_scan'),
            'done'         => self::url(['scanned' => 1], 'more'),
            'digits'       => strpos(determine_locale(), 'fa') === 0 ? '۰۱۲۳۴۵۶۷۸۹' : '',
            'items'        => /* translators: %s: number of items */ __('%s items', 'niva-guard'),
            'more'         => /* translators: %s: number of items that are not shown yet */ __('Show more (%s left)', 'niva-guard'),
            'riskLicense'  => __('This item is of the “license” type. Blocking it may lock a theme or plugin. Turn on “cache” instead. Continue?', 'niva-guard'),
            'riskService'  => __('This item is needed for the plugin itself to work (SMS, orders, etc.). Continue?', 'niva-guard'),
            'riskPay'      => __('This address belongs to a payment, SMS or email service. Blocking it can stop orders, login codes or emails. Continue?', 'niva-guard'),
            'offPay'       => /* translators: %s: plugin name */ __('“%s” works with a payment, SMS or email service. Offline, your site can stop taking orders or sending codes. Continue?', 'niva-guard'),
            'offLicense'   => /* translators: %s: plugin name */ __('“%s” checks its license online. Offline, it may lock itself after a while. Continue?', 'niva-guard'),
            'recommended'  => /* translators: %s: number of items */ __('%s ads and notices selected. Save to apply.', 'niva-guard'),
            'unsaved'      => /* translators: %s: number of unsaved changes */ __('%s unsaved changes', 'niva-guard'),
            'noChange'     => __('No changes made', 'niva-guard'),
            'copied'       => __('Copied ✓', 'niva-guard'),
            'scanning'     => /* translators: 1: number of files, 2: finished plugins and themes, 3: all plugins and themes */ __('Reading… %1$s files, %2$s of %3$s plugins and themes', 'niva-guard'),
            'scanFailed'   => __('The server stopped answering. Press the button again to continue from here.', 'niva-guard'),
        ]);
    }

    /** Address of the page, with flags for the message it shows and the tab it opens. */
    public static function url(array $flags = [], string $tab = ''): string {
        return add_query_arg($flags, admin_url('options-general.php?page=' . self::PAGE)) . ($tab !== '' ? '#tab=' . $tab : '');
    }

    private static function back(array $flags, string $tab): void {
        wp_safe_redirect(self::url($flags, $tab));
        exit;
    }

    /** Stops here unless the user may change the settings (and, for shared files, may change those of the whole installation). */
    private static function allow(bool $files = false): void {
        if (!current_user_can('manage_options') || ($files && !NIVAWPG_Server::can_files())) {
            wp_die(esc_html__('You do not have permission to do this.', 'niva-guard'), '', ['response' => 403]);
        }
    }

    /* ───────────── Saving ───────────── */

    /** An address as it is stored: lower case, without the protocol and the query string, only characters an address can contain. */
    private static function address(string $line): string {
        $line = strtolower(trim(wp_strip_all_tags($line)));
        $line = (string) preg_replace(['#^[a-z]+://#', '/[?\#].*$/s'], '', $line);

        return substr((string) preg_replace('/[^\p{L}\p{N}.\/_%~!$&()*+,;=:@{}\[\]-]/u', '', $line), 0, 600);
    }

    /** Addresses ticked in the table. They travel as hexadecimal text, because cleaning a form field removes the %XX parts of an address. */
    private static function ticked($list): array {
        $out = [];

        foreach ((array) $list as $hex) {
            $hex = (string) $hex;
            $out[] = $hex !== '' && strlen($hex) % 2 === 0 && ctype_xdigit($hex) ? self::address((string) hex2bin($hex)) : '';
        }

        return $out;
    }

    public static function save(): void {
        self::allow();
        check_admin_referer('nivawpg_save');

        $in = map_deep(wp_unslash($_POST['nhg'] ?? []), 'sanitize_textarea_field'); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- map_deep() cleans every value
        $in = is_array($in) ? $in : [];
        $old = NIVAWPG_Settings::get();
        $new = NIVAWPG_Settings::defaults();
        $known = array_column(NIVAWPG_Rules::all(), null, 'id');

        foreach (['enabled', 'log', 'warn', 'deep', 'breaker', 'ui_core_news', 'ui_elementor', 'ui_notices', 'ui_yoast_feed', 'ui_pwsms', 'ui_jetpack', 'ui_parsidate', 'wipe'] as $k) {
            $new[$k] = !empty($in[$k]) ? 1 : 0;
        }

        foreach (['breaker_hours' => [1, 72], 'breaker_fails' => [1, 5], 'breaker_slow' => [2, 30], 'cache_hours' => [1, 72]] as $k => $range) {
            $new[$k] = max($range[0], min($range[1], (int) ($in[$k] ?? $new[$k])));
        }

        // Known connections
        foreach ((array) ($in['block'] ?? []) as $id => $v) {
            if (isset($known[$id])) {
                $new['block'][$id] = 1;
            }
        }

        foreach ((array) ($in['cache'] ?? []) as $id => $v) {
            if (!empty($known[$id]['cache'])) {
                $new['cache'][$id] = 1;
            }
        }

        // Addresses seen on this site, and the ones written by hand
        $manual = isset($_POST['nhg']['custom']) ? preg_split('/\R/u', (string) wp_unslash($_POST['nhg']['custom'])) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- address() reduces every line to the characters of an address
        $blocked = array_merge(self::ticked($in['disc'] ?? []), array_map([self::class, 'address'], $manual ?: []));
        $new['custom'] = array_values(array_unique(array_filter($blocked)));
        $new['custom_cache'] = array_values(array_unique(array_filter(self::ticked($in['cdisc'] ?? []))));
        $new['offline'] = array_values(array_unique(array_filter(array_map('strval', (array) ($in['offline'] ?? [])))));

        // Blocks on trial
        $hours = (int) ($in['trial_hours'] ?? 0);
        $new = NIVAWPG_Settings::trials($new, $old, self::keys($in['trial_shown'] ?? []), in_array($hours, NIVAWPG_Settings::TRIAL_HOURS, true) ? $hours : 0);
        $flags = array_diff_key($new['trial'], $old['trial']) ? ['trial' => 'new'] : [];

        // What is blocked for good needs no cache; after a trial the cache goes on as before
        $firm = array_diff_key(NIVAWPG_Settings::blocks($new), $new['trial']);
        $new['cache'] = array_filter($new['cache'], static fn($id) => !isset($firm['block:' . $id]), ARRAY_FILTER_USE_KEY);
        $new['custom_cache'] = array_values(array_filter($new['custom_cache'], static fn($address) => !isset($firm['custom:' . $address])));

        // Time limits per server; payment, SMS and e-mail services always keep their own
        foreach ((array) ($in['limit_host'] ?? []) as $i => $line) {
            $host = self::hosts([$line])[0] ?? '';
            $limit = (int) ($in['limit'][$i] ?? 0);

            if ($host === '' || !in_array($limit, NIVAWPG_Settings::LIMITS, true)) {
                continue;
            }

            if (NIVAWPG_Rules::vital($host . '/')) {
                $flags['limit'] = 'pay';
            } else {
                $new['limits'][$host] = $limit;
            }
        }

        // Dashboard
        $new['ui_keywords'] = implode("\n", array_filter(array_map('trim', preg_split('/\R/u', (string) ($in['ui_keywords'] ?? '')) ?: []), 'strlen'));
        $new['ui_widget_dirs'] = array_values(array_unique(array_filter(array_map('basename', array_map('strval', (array) ($in['ui_widget_dirs'] ?? []))))));
        $new['ui_widgets'] = self::chosen(NIVAWPG_Settings::widgets(), $in['ui_widgets'] ?? []);
        $new['ui_menus'] = self::chosen(array_diff_key(NIVAWPG_Settings::menus(), array_flip(NIVAWPG_Settings::PROTECTED_MENUS)), $in['ui_menus'] ?? []);

        // Circuit breaker: a host that is exempt from now on leaves the list of skipped hosts; switched off, the whole list is forgotten
        $new['breaker_off'] = self::hosts(array_merge((array) ($in['breaker_off'] ?? []), preg_split('/\R/u', (string) ($in['breaker_off_text'] ?? '')) ?: []));
        $watched = NIVAWPG_Settings::breaker();
        $keep = array_filter($watched, static function ($host) use ($new) {
            if (!$new['breaker']) {
                return false;
            }

            foreach ($new['breaker_off'] as $exempt) {
                if (NIVAWPG_Rules::on_domain((string) $host, $exempt)) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_KEY);

        if (count($keep) !== count($watched)) {
            update_option(NIVAWPG_Settings::BREAKER, $keep);
        }

        $tab = isset($_POST['nhg_tab']) ? sanitize_key(wp_unslash($_POST['nhg_tab'])) : '';
        $tab = in_array($tab, self::TABS, true) ? $tab : self::TABS[0];

        // Tools that write files of the whole installation. Whoever may not change them (a site administrator of a network) does not see them either;
        // their settings then stay as they are.
        if (!NIVAWPG_Server::can_files()) {
            foreach (NIVAWPG_Settings::FILE_KEYS as $k) {
                $new[$k] = $old[$k];
            }

            NIVAWPG_Settings::save($new);
            self::back(['saved' => 1] + $flags, $tab);
        }

        foreach (['loader_on', 'hb_on', 'f404_on', 'f404_strict', 'cron_off'] as $k) {
            $new[$k] = !empty($in[$k]) ? 1 : 0;
        }

        foreach (['hb_dash', 'hb_editor', 'hb_admin', 'hb_front'] as $k) {
            $new[$k] = in_array($in[$k] ?? '', NIVAWPG_Server::MODES, true) ? $in[$k] : $new[$k];
        }

        $new['files_ok'] = 1; // An explicit save allows creating and repairing the files of the tools that are switched on
        $new['hb_interval'] = max(15, min(3600, (int) ($in['hb_interval'] ?? $new['hb_interval'])));
        $new['f404_skip'] = NIVAWPG_Server::clean_skip(isset($_POST['nhg']['f404_skip']) ? sanitize_textarea_field(rawurldecode((string) wp_unslash($_POST['nhg']['f404_skip']))) : ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned after decoding, so an address with %XX parts survives
        $every = (int) ($in['cron_every'] ?? $new['cron_every']);
        $new['cron_every'] = in_array($every, NIVAWPG_Server::CRON_EVERY, true) ? $every : $new['cron_every'];

        NIVAWPG_Settings::save($new);
        self::back(['saved' => 1] + $flags + self::apply_files($new, $old, $tab), $tab);
    }

    /** Names of blocks ("kind:name") that travelled as hexadecimal text. */
    private static function keys($list): array {
        return array_values(array_filter(array_map(static fn($hex) => strlen((string) $hex) % 2 === 0 && ctype_xdigit((string) $hex) ? (string) hex2bin((string) $hex) : '', (array) $list)));
    }

    /** Decides about blocks on trial: keep them for good, or open them. Without a name the decision is for all that are still running. */
    public static function trial(): void {
        self::allow();
        check_admin_referer('nivawpg_trial');
        [$do, $hex] = array_pad(explode(':', isset($_POST['do']) ? sanitize_text_field(wp_unslash($_POST['do'])) : '', 2), 2, '');
        $s = NIVAWPG_Settings::get();
        $keys = $hex === '' ? array_keys(array_filter($s['trial'], static fn($until) => (int) $until > time())) : self::keys([$hex]);

        foreach (in_array($do, ['keep', 'open'], true) ? array_intersect($keys, array_map('strval', array_keys($s['trial']))) : [] as $key) {
            $s = NIVAWPG_Settings::with_block($s, $key, $do === 'keep');
            unset($s['trial'][$key]);
        }

        NIVAWPG_Settings::save($s);
        self::back(['trial' => $do === 'keep' ? 'kept' : 'opened'], 'links');
    }

    /** Creates, updates or removes the files after a save. Returns the flags of the problems to report; $tab becomes the tab that explains them. */
    private static function apply_files(array $new, array $old, string &$tab): array {
        $flags = [];

        if (!$new['loader_on']) {
            NIVAWPG_Setup::remove_loader();
        } elseif (!NIVAWPG_Setup::install_loader()['ok']) {
            $flags['loader'] = 'fail';
            $tab = 'more';
        }

        $files = NIVAWPG_Server::apply();

        // On Nginx there is no .htaccess to write; that is explained once, when the tool is switched on
        if ($new['f404_on'] && !$files['htaccess']['ok'] && ($files['htaccess']['code'] !== 'nginx' || empty($old['f404_on']))) {
            $flags['srv'] = $files['htaccess']['code'];
            $tab = 'server';
        }

        $cron = NIVAWPG_Server::sync_cron($new);

        if ($cron === 'rolled_back') {
            NIVAWPG_Settings::save(array_merge(NIVAWPG_Settings::get(), ['cron_off' => $new['cron_off'] ? 0 : 1]));
        }

        if (!in_array($cron, ['off', 'unchanged', 'ok', 'removed'], true)) {
            $flags['cron'] = $cron;
            $tab = 'server';
        }

        return $flags;
    }

    /** The ticked entries of a recorded list (compared in the cleaned form in which the browser sent them). */
    private static function chosen(array $list, $ticked): array {
        $ticked = array_flip(array_map('strval', (array) $ticked));

        return array_values(array_filter(array_map('strval', array_keys($list)), static fn($k) => isset($ticked[sanitize_textarea_field($k)])));
    }

    /** @return string[] Host names from lines that may also be full addresses. */
    private static function hosts(array $lines): array {
        $out = [];

        foreach ($lines as $line) {
            $host = (string) preg_replace(['#^[a-z]+://#', '#[/?\#:].*$#s'], '', strtolower(trim((string) $line)));

            if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host)) {
                $out[$host] = $host;
            }
        }

        return array_values($out);
    }

    /* ───────────── Other actions ───────────── */

    public static function clear(): void {
        self::allow();
        check_admin_referer('nivawpg_clear');
        NIVAWPG_Report::clear();
        NIVAWPG_Setup::clear_log();
        self::back(['cleared' => 1], 'overview');
    }

    /** Forgets the stored license answers. */
    public static function purge(): void {
        self::allow();
        check_admin_referer('nivawpg_purge');
        NIVAWPG_Engine::purge_cache();
        self::back(['purged' => 1], 'links');
    }

    /** Download of the text log or the summary report. */
    public static function download(): void {
        self::allow();
        check_admin_referer('nivawpg_download');
        $what = isset($_GET['what']) ? sanitize_key(wp_unslash($_GET['what'])) : 'report';
        $host = preg_replace('/[^a-z0-9.-]/i', '-', (string) wp_parse_url(home_url(), PHP_URL_HOST));

        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');

        if ($what === 'log' && is_file(NIVAWPG_Setup::log_path())) {
            header('Content-Disposition: attachment; filename="http-log-' . $host . '.txt"');
            readfile(NIVAWPG_Setup::log_path()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the plugin's own text log
        } else {
            header('Content-Disposition: attachment; filename="http-report-' . $host . '.txt"');
            echo "\xEF\xBB\xBF" . NIVAWPG_Report::text(NIVAWPG_Report::rows()) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text download (text/plain)
        }

        exit;
    }

    /** Releases one skipped host, or all of them. */
    public static function brk_reset(): void {
        self::allow();
        check_admin_referer('nivawpg_brk_reset');
        $host = isset($_POST['host']) ? sanitize_text_field(wp_unslash($_POST['host'])) : '';

        if ($host === '') {
            delete_option(NIVAWPG_Settings::BREAKER);
        } else {
            update_option(NIVAWPG_Settings::BREAKER, array_diff_key(NIVAWPG_Settings::breaker(), [$host => 1]));
        }

        self::back(['brk' => 1], 'more');
    }

    /** Actions of the "Server and 404" tab: install or remove the .htaccess block, rebuild 404.html, downloads. */
    public static function server(): void {
        self::allow(true);
        check_admin_referer('nivawpg_server');
        $do = isset($_GET['do']) ? sanitize_key(wp_unslash($_GET['do'])) : '';
        $s = NIVAWPG_Settings::get();
        $code = 'off';

        if ($do === 'dl404' || $do === 'dlhtaccess') {
            $nginx = NIVAWPG_Server::is_nginx();
            nocache_headers();

            if ($do === 'dl404') {
                header('Content-Type: text/html; charset=utf-8');
                header('Content-Disposition: attachment; filename="404.html"');
                echo NIVAWPG_Server::html404(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a complete HTML file as a download; its values are escaped in html404()
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . ($nginx ? 'nginx-fast-404.conf' : 'htaccess-fast-404.txt') . '"');
                echo ($nginx ? NIVAWPG_Server::nginx_snippet($s) : NIVAWPG_Server::htaccess_block($s)) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text download (text/plain)
            }

            exit;
        }

        if ($do === 'htaccess' && !empty($s['f404_on'])) {
            $r = NIVAWPG_Server::apply($s)['htaccess'];
            $code = $r['ok'] ? 'ok' : $r['code'];
        } elseif ($do === 'htaccess_remove') {
            $code = NIVAWPG_Server::remove_htaccess() ? 'removed' : 'unwritable';
        } elseif ($do === 'regen404' && !empty($s['f404_on'])) {
            $code = NIVAWPG_Server::sync_html(true) === 'unwritable' ? 'html_fail' : 'html_ok';
        }

        self::back(['srv' => $code], 'server');
    }

    /** Installs the early loader again. */
    public static function loader(): void {
        self::allow(true);
        check_admin_referer('nivawpg_loader');
        self::back(['loader' => NIVAWPG_Setup::install_loader()['ok'] ? 'ok' : 'fail'], 'more');
    }

    /** One step of the code scan; the page asks for the next one until it is finished. */
    public static function scan_step(): void {
        check_ajax_referer('nivawpg_scan');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }

        if (!empty($_POST['start'])) {
            NIVAWPG_Scan::start();
        }

        wp_send_json_success(NIVAWPG_Scan::step(4.0));
    }

    /** The same scan without JavaScript: as far as it gets in one request; pressing the button again continues. */
    public static function scan(): void {
        self::allow();
        check_admin_referer('nivawpg_scan');

        if (!NIVAWPG_Scan::pending()) {
            NIVAWPG_Scan::start();
        }

        self::back(['scanned' => NIVAWPG_Scan::step(20.0)['done'] ? 1 : 'more'], 'more');
    }
}
