<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Server modules: Heartbeat control, fast 404 and WP-Cron control.
 * Each module creates its own standalone mu-plugin (its settings live inside the file). Fast 404 also
 * creates 404.html in the site root and adds a separate block to .htaccess (with a backup and automatic rollback).
 * On a network these files are shared by every site, so they always belong to the main site.
 */
final class NIVAWPG_Server {

    public const MU = [
        'heartbeat' => 'niva-guard-heartbeat.php',
        'fast404'   => 'niva-guard-fast-404.php',
    ];

    /** mu-plugin files of earlier versions (only removed, never created). */
    private const LEGACY_MU = ['niva-wp-guard-shortlink.php', 'niva-wp-guard-heartbeat.php', 'niva-wp-guard-fast-404.php'];

    public const MODES = ['default', 'interval', 'off'];

    private const BEGIN = '# BEGIN NIVA WP Guard';
    private const END = '# END NIVA WP Guard';
    private const MARK = 'nivawpg-404';
    private const MARK_OLD = 'nwg-404';
    /** Script files that scanners probe (answered with a fast 404 when they do not exist). */
    private const EXT_SCRIPT = 'php[0-9]?|pht(ml)?|phps|phar|cgi|pl|asp|aspx|jsp';
    /** Sensitive files: never served from outside, even when they exist (debug.log, backups …). */
    private const EXT_SENS = 'env|git|svn|bak|old|sql|log|ini|conf|swp';
    private const EXT = self::EXT_SCRIPT . '|' . self::EXT_SENS;
    private const DOTS = 'git|svn|hg|env|aws|ssh|DS_Store';
    /** WordPress's own entry files: always left alone. */
    private const CORE = 'index\.php|wp-login\.php|wp-cron\.php|xmlrpc\.php|wp-comments-post\.php|wp-signup\.php|wp-activate\.php|wp-trackback\.php|wp-links-opml\.php|wp-mail\.php';

    private static function has_mark(string $head): bool {
        return strpos($head, self::MARK) !== false || strpos($head, self::MARK_OLD) !== false;
    }

    /* ───────────── Paths ───────────── */

    public static function mu_dir(): string {
        return rtrim(WPMU_PLUGIN_DIR, '/\\');
    }

    /** May the current user change files that the whole installation shares? (On a network: the network administrator, on the main site.) */
    public static function can_files(): bool {
        return !is_multisite() || (is_main_site() && current_user_can('manage_network_options'));
    }

    private static function url_path(string $url): string {
        return rtrim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    }

    /**
     * Where this installation lives:
     *  base = the address of the site below the domain ('' or '/blog'),
     *  core = the folder of the WordPress files below it ('' or 'wp', when WordPress has its own folder),
     *  root = the folder that belongs to that address (with a trailing slash).
     *
     * @return array{base:string,core:string,root:string}
     */
    private static function layout(): array {
        static $memo = null;

        if ($memo !== null) {
            return $memo;
        }

        $main = is_multisite() ? get_main_site_id() : 0;
        $base = self::url_path((string) ($main ? get_blog_option($main, 'home') : get_option('home')));
        $site = self::url_path((string) ($main ? get_blog_option($main, 'siteurl') : get_option('siteurl')));
        $root = trailingslashit(wp_normalize_path(ABSPATH));
        $core = $site !== $base && strpos($site . '/', $base . '/') === 0 ? trim(substr($site, strlen($base)), '/') : '';

        if ($core !== '') {
            if (strtolower(substr($root, -strlen($core) - 2)) === strtolower('/' . $core . '/')) {
                $root = substr($root, 0, -strlen($core) - 1);
            } else {
                // The folder has another name than the address: only the WordPress folder itself is known for certain
                $base = $site;
                $core = '';
            }
        }

        return $memo = ['base' => $base, 'core' => $core, 'root' => $root];
    }

    /** The folder of the site's address (where the main index.php lives), with a trailing slash. */
    public static function root_path(): string {
        return self::layout()['root'];
    }

    /** Address of the site relative to the domain (for example '' or '/blog'). */
    public static function base_path(): string {
        return self::layout()['base'];
    }

    /**
     * Site folders that must stay reachable in strict mode, relative to the site address, taken from the real URLs
     * (so a renamed content folder works too).
     *
     * @return string[]
     */
    public static function core_dirs(): array {
        $base = self::base_path();
        $dirs = [];

        foreach ([admin_url(), includes_url(), plugins_url(), get_theme_root_uri()] as $url) {
            $path = (string) wp_parse_url($url, PHP_URL_PATH);
            $path = ($base !== '' && strpos($path, $base . '/') === 0) ? substr($path, strlen($base)) : $path;
            $path = trim($path, '/');

            if ($path !== '') {
                $dirs[] = $path;
            }
        }

        return array_values(array_unique($dirs));
    }

    /** A site of a network can put its own name before every address: /shop/wp-login.php */
    private static function site_prefix(): string {
        return is_multisite() && !is_subdomain_install() ? '(?:[_0-9a-z-]+/)?' : '';
    }

    /** Pattern (relative to the site address, without the first slash) of WordPress's own entry files. */
    private static function core_files_pattern(): string {
        $core = self::layout()['core'];

        return self::site_prefix() . ($core !== '' ? '(?:' . preg_quote($core, '~') . '/)?' : '') . '(?:' . self::CORE . ')';
    }

    /** Pattern of everything that stays reachable in strict mode: the entry files and the core, plugin and theme folders. */
    private static function allowed_pattern(): string {
        $dirs = implode('|', array_map(static fn($d) => preg_quote($d, '~') . '/', self::core_dirs()));

        return '(?:' . self::core_files_pattern() . '$|' . self::site_prefix() . '(?:' . $dirs . '))';
    }

    /**
     * Addresses the user keeps out of Fast 404, relative to the site address: "/old-page.php", "/old/*". Full URLs are shortened.
     *
     * @return string[]
     */
    public static function clean_skip(string $text): array {
        $out = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = rawurldecode(trim((string) preg_replace('#^[a-z]+://[^/]+#i', '', trim($line)))); // The server compares decoded addresses
            $line = (string) preg_replace('/[?\#].*$/', '', $line);
            $base = self::base_path();

            if ($base !== '' && strpos($line, $base . '/') === 0) {
                $line = substr($line, strlen($base));
            }

            $line = '/' . ltrim($line, '/');

            // Only letters, digits and plain address characters: the line also goes into .htaccess
            if ($line !== '/' && preg_match('~^[\p{L}\p{N}._+,;=:@/*-]+$~u', $line)) {
                $out[$line] = $line;
            }
        }

        return array_slice(array_values($out), 0, 100);
    }

    /** The same list as one pattern without the first slash ('' = empty list). */
    private static function skip_pattern(array $s): string {
        $list = array_map(static fn($l) => str_replace('\*', '.*', preg_quote(ltrim((string) $l, '/'), '~')), (array) ($s['f404_skip'] ?? []));

        return $list ? '(?:' . implode('|', $list) . ')' : '';
    }

    public static function mu_path(string $k): string {
        return self::mu_dir() . '/' . self::MU[$k];
    }

    public static function html_path(): string {
        return self::root_path() . '404.html';
    }

    public static function htaccess_path(): string {
        return self::root_path() . '.htaccess';
    }

    public static function is_nginx(): bool {
        $sw = strtolower(sanitize_text_field(wp_unslash((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''))));

        return strpos($sw, 'nginx') !== false && strpos($sw, 'apache') === false && strpos($sw, 'litespeed') === false;
    }

    public static function wanted(string $k, array $s): bool {
        return $k === 'heartbeat' ? !empty($s['hb_on']) : !empty($s['f404_on']);
    }

    /* ───────────── mu-plugins ───────────── */

    private static function mu_header(string $title): string {
        return "<?php\n/**\n * Plugin Name: NIVA Guard — " . $title . "\n * Description: Generated automatically by NIVA Guard. Do not edit: change it in Settings → NIVA Guard → Server. It is removed together with the plugin.\n */\n\nif (!defined('ABSPATH')) {\n    return;\n}\n\n";
    }

    public static function mu_code(string $k, array $s): string {
        if ($k === 'heartbeat') {
            $cfg = [
                'interval' => max(1, min(3600, (int) $s['hb_interval'])),
                'dash'     => in_array($s['hb_dash'], self::MODES, true) ? $s['hb_dash'] : 'default',
                'editor'   => in_array($s['hb_editor'], self::MODES, true) ? $s['hb_editor'] : 'default',
                'admin'    => in_array($s['hb_admin'], self::MODES, true) ? $s['hb_admin'] : 'default',
                'front'    => in_array($s['hb_front'], self::MODES, true) ? $s['hb_front'] : 'default',
            ];

            return self::mu_header('Heartbeat control') . '$nivawpg_hb = ' . var_export($cfg, true) /* phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- generates the PHP code of the mu-plugin file */ . <<<'PHP'
;

$nivawpg_hb_where = static function () {
    if (!is_admin()) {
        return 'front';
    }

    global $pagenow;

    if ($pagenow === 'index.php') {
        return 'dash';
    }

    if (in_array($pagenow, ['post.php', 'post-new.php', 'site-editor.php'], true)) {
        return 'editor';
    }

    return 'admin';
};

// "Slow": a longer Heartbeat interval. The editor and the post lists ask for a faster pulse by themselves; the minimum keeps them slow too.
// In the editor it never exceeds two minutes: WordPress releases a post that has not been heard of for 150 seconds.
add_filter('heartbeat_settings', static function ($settings) use ($nivawpg_hb, $nivawpg_hb_where) {
    $where = $nivawpg_hb_where();

    if (($nivawpg_hb[$where] ?? 'default') === 'interval') {
        $settings['interval'] = min((int) $nivawpg_hb['interval'], $where === 'editor' ? 120 : 3600);
        $settings['minimalInterval'] = min($settings['interval'], 600);
    }

    return $settings;
});

// "Off": the script is replaced by an empty stub so dependent scripts do not break
$nivawpg_hb_off = static function () use ($nivawpg_hb, $nivawpg_hb_where) {
    if (($nivawpg_hb[$nivawpg_hb_where()] ?? 'default') !== 'off') {
        return;
    }

    wp_deregister_script('heartbeat');
    wp_register_script('heartbeat', '', ['jquery'], null, true);
    wp_add_inline_script('heartbeat', 'window.wp=window.wp||{};wp.heartbeat=wp.heartbeat||{interval:function(){return 0},enqueue:function(){return false},dequeue:function(){return false},isEnqueued:function(){return false},connectNow:function(){},hasFocus:function(){return true},isHostUnreachable:function(){return false},hasConnectionError:function(){return false},suspend:function(){},resume:function(){}};');
};
add_action('wp_enqueue_scripts', $nivawpg_hb_off, 1);
add_action('admin_enqueue_scripts', $nivawpg_hb_off, 1);

PHP;
        }

        // fast404
        $at = self::layout();
        $skip = self::skip_pattern($s);
        $cfg = [
            'base'   => $at['base'],
            'up'     => $at['core'] === '' ? 0 : substr_count($at['core'], '/') + 1, // Folders between WordPress and the site address
            'strict' => !empty($s['f404_strict']) ? 1 : 0,
            'probe'  => '~\.(?:' . self::EXT . ')$|(?:^|/)\.(?:' . self::DOTS . ')(?:/|$)~i',
            'core'   => '~^/' . self::core_files_pattern() . '$~i',
            'allow'  => '~^/' . self::allowed_pattern() . '~i',
            'skip'   => $skip !== '' ? '~^/' . $skip . '$~i' : '',
        ];

        $code = self::mu_header('Fast 404') . '$nivawpg_f = ' . var_export($cfg, true) /* phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- generates the PHP code of the mu-plugin file */ . ';' . "\n" . <<<'PHP'
$nivawpg_f['root'] = rtrim(str_replace('\\', '/', $nivawpg_f['up'] ? dirname(ABSPATH, $nivawpg_f['up']) : ABSPATH), '/') . '/';

if (!function_exists('nivawpg_fast404_send')) {
    /** Sends the static 404 page and stops (no theme, CSS or JS). */
    function nivawpg_fast404_send($root)
    {
        if (!headers_sent()) {
            http_response_code(404);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('X-Robots-Tag: noindex, nofollow');
        }

        if (is_readable($root . '404.html')) {
            readfile($root . '404.html');
        } else {
            echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>404</title></head><body style="font-family:Arial,sans-serif;text-align:center;padding:15vh 20px"><h1 style="font-size:72px;margin:0">404</h1><p>Not found</p></body></html>';
        }

        exit;
    }
}

// 1) Early detection of scanner addresses: before plugins and theme are loaded
(static function ($f) {
    if (PHP_SAPI === 'cli' || empty($_SERVER['REQUEST_URI'])) {
        return;
    }

    $path = str_replace("\0", '', rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH)));
    $path = ($f['base'] !== '' && strpos($path, $f['base'] . '/') === 0) ? substr($path, strlen($f['base'])) : $path;

    if (!preg_match($f['probe'], $path) || ($f['skip'] !== '' && preg_match($f['skip'], $path))) {
        return;
    }

    // Is the web server running a real file (wp-login.php, wp-comments-post.php, wp-signup.php, a script of your own …)?
    // Then the address exists and is no probe. Only addresses that end up at the main index.php are unknown files.
    $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath((string) $_SERVER['SCRIPT_FILENAME']) : false;
    $exists = ($script !== false && $script !== realpath($f['root'] . 'index.php') && $script !== realpath(ABSPATH . 'index.php')) || is_file($f['root'] . ltrim($path, '/'));

    // WordPress answers its own entry files itself, even where the file is in another folder (/wp-login.php → /wp/wp-login.php).
    // Strict mode also closes existing script files outside the core, plugin and theme folders.
    if ($exists ? (!$f['strict'] || preg_match($f['allow'], $path)) : preg_match($f['core'], $path)) {
        return;
    }

    nivawpg_fast404_send($f['root']);
})($nivawpg_f);

// 2) Every other WordPress 404 is answered with the same light page instead of the theme's 404 page.
// Deliberately the last priority: old-slug redirects, URL guessing (redirect_guess_404_permalink), SEO redirects (Yoast/Rank Math/Redirection),
// sitemaps and short links get their chance first; the static 404 is sent only if none of them answered.
add_action('template_redirect', static function () use ($nivawpg_f) {
    if (is_404() && !is_robots() && !is_favicon() && !is_customize_preview()) {
        nivawpg_fast404_send($nivawpg_f['root']);
    }
}, 9999);

PHP;

        return $code . self::shortlink_php();
    }

    /** Part of the fast-404 rules, not a separate feature: without it ?p=ID would 404 for products/pages and shared short links would break. */
    private static function shortlink_php(): string {
        return <<<'PHP'
if (!defined('NIVAWPG_SHORTLINK')) {
    define('NIVAWPG_SHORTLINK', 1);

    // ?p=ID must work for every post type (product, page …), not only posts
    add_filter('request', static function ($vars) {
        if (isset($vars['p']) && !isset($vars['post_type'])) {
            $vars['post_type'] = 'any';
        }

        return $vars;
    });
}

PHP;
    }

    /** Creates, updates or removes the mu-plugin file according to the settings. */
    public static function sync_mu(string $k, array $s): string {
        $path = self::mu_path($k);
        $has = is_file($path);

        if (!self::wanted($k, $s)) {
            if ($has) {
                wp_delete_file($path);
            }

            return 'off';
        }

        $code = self::mu_code($k, $s);

        if ($has && NIVAWPG_Fs::get($path) === $code) {
            return 'ok';
        }

        $dir = self::mu_dir();

        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return 'unwritable';
        }

        return NIVAWPG_Fs::put($path, $code) ? 'ok' : 'unwritable';
    }

    /* ───────────── 404.html page ───────────── */

    public static function html404(): string {
        $fa = strpos(get_locale(), 'fa') === 0;
        $home = self::base_path() . '/';
        $brand = esc_html(wp_strip_all_tags((string) get_bloginfo('name')));

        $t = $fa ? [
            'lang' => 'fa', 'dir' => 'rtl',
            'font' => 'Vazirmatn, "Vazir", "Vazir FD", Tahoma, "Segoe UI", sans-serif',
            'title' => '۴۰۴ — صفحه پیدا نشد',
            'h1' => 'صفحه‌ای که دنبالش بودید پیدا نشد',
            'p' => 'ممکن است نشانی اشتباه وارد شده باشد یا صفحه جابه‌جا یا حذف شده باشد. از جستجو استفاده کنید یا به صفحه‌ی اصلی برگردید.',
            'ph' => 'جستجو در سایت…', 'search' => 'جستجو', 'home' => 'بازگشت به صفحه‌ی اصلی',
        ] : [
            'lang' => 'en', 'dir' => 'ltr',
            'font' => 'Arial, Helvetica, sans-serif',
            'title' => '404 — Page not found',
            'h1' => 'We could not find that page',
            'p' => 'The address may be mistyped, or the page may have been moved or removed. Try searching, or head back to the home page.',
            'ph' => 'Search the site…', 'search' => 'Search', 'home' => 'Back to home',
        ];

        $tpl = NIVAWPG_Fs::get(NIVAWPG_DIR . 'templates/404.html');
        $brand_html = $brand !== '' ? '  <span class="brand">' . $brand . "</span>\n" : '';

        return strtr($tpl, [
            '{{MARK}}'      => self::MARK,
            '{{LANG}}'      => $t['lang'],
            '{{DIR}}'       => $t['dir'],
            '{{FONT}}'      => $t['font'],
            '{{TITLE}}'     => $t['title'],
            '{{BRAND}}'     => $brand_html,
            '{{H1}}'        => $t['h1'],
            '{{P}}'         => $t['p'],
            '{{HOME}}'      => esc_attr($home),
            '{{PH}}'        => esc_attr($t['ph']),
            '{{SEARCH}}'    => $t['search'],
            '{{HOMELABEL}}' => $t['home'],
        ]);
    }

    /** 404.html is written only when it is missing or is this plugin's own file (it carries a marker); a custom file stays untouched. */
    public static function sync_html(bool $force = false): string {
        $path = self::html_path();
        $has = is_file($path);

        if ($has && !self::has_mark(NIVAWPG_Fs::head($path, 400))) {
            return 'custom';
        }

        $html = self::html404();

        if ($has && !$force && NIVAWPG_Fs::get($path) === $html) {
            return 'ok';
        }

        return NIVAWPG_Fs::put($path, $html) ? 'ok' : 'unwritable';
    }

    /* ───────────── .htaccess ───────────── */

    public static function htaccess_block(array $s): string {
        $base = self::base_path();
        $at = '^' . preg_quote($base, '~') . '/';
        $skip = self::skip_pattern($s);
        $skip = $skip !== '' ? 'RewriteCond %{REQUEST_URI} !' . $at . $skip . '$ [NC]' : '';
        $script = 'RewriteCond %{REQUEST_URI} \.(' . self::EXT_SCRIPT . ')$ [NC]';
        $stop = 'RewriteRule ^ - [R=404,L]';

        // Real files are never touched (!-f); WordPress's own entry files and folders are named too, because WordPress maps them itself
        // when it lives in its own folder or in a site of a network
        $known = is_multisite() ? self::allowed_pattern() : self::core_files_pattern() . '$';

        $l = [
            self::BEGIN, '# Fast 404 for scanner probes. Generated automatically; change it from Settings → NIVA Guard → Server.', 'ErrorDocument 404 ' . $base . '/404.html', '',
            '<IfModule mod_rewrite.c>', 'RewriteEngine On',
            '', '# Sensitive files (backups, logs, .env …)', 'RewriteCond %{REQUEST_URI} \.(' . self::EXT_SENS . ')$ [NC]', $skip, $stop,
            '', '# Script files that do not exist', $script, 'RewriteCond %{REQUEST_URI} !' . $at . $known . ' [NC]', $skip, 'RewriteCond %{REQUEST_FILENAME} !-f', $stop,
        ];

        if (!empty($s['f404_strict'])) {
            array_push($l, '', '# Strict mode: script files outside the core, plugin and theme folders', $script, 'RewriteCond %{REQUEST_URI} !' . $at . self::allowed_pattern() . ' [NC]', $skip, $stop);
        }

        array_push($l, '', 'RewriteRule (^|/)\.(' . self::DOTS . ')(/|$) - [NC,R=404,L]', '</IfModule>', self::END);

        // An empty exception line is left out; the empty lines between the parts stay
        return implode("\n", array_values(array_filter($l, static fn($line, $i) => $line !== '' || ($l[$i + 1] ?? '') === '<IfModule mod_rewrite.c>' || strpos((string) ($l[$i + 1] ?? ''), '#') === 0 || strpos((string) ($l[$i + 1] ?? ''), 'RewriteRule (^|/)') === 0, ARRAY_FILTER_USE_BOTH)));
    }

    /** For Nginx (no .htaccess): fake PHP probe files are handled by the mu-plugin. */
    public static function nginx_snippet(array $s): string {
        $base = self::base_path();
        $skip = self::skip_pattern($s);
        $not = $skip !== '' ? '^(?!' . preg_quote($base, '~') . '/' . $skip . '$).*' : '';

        return "# NIVA Guard — Fast 404 (Nginx)\n# PHP probe files are handled by the mu-plugin; this covers the other probe types.\nerror_page 404 {$base}/404.html;\nlocation = {$base}/404.html { internal; }\nlocation ~* \"{$not}\\.(phar|cgi|pl|asp|aspx|jsp|env|bak|old|sql|log|ini|conf|swp)$\" { return 404; }\nlocation ~ /\\.(git|svn|hg|env|aws|ssh|DS_Store) { return 404; }\n";
    }

    private static function with_block(string $cur, string $block): string {
        $cur = str_replace("\r\n", "\n", $cur);
        $re = '/' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '\n?/s';

        if (preg_match($re, $cur)) {
            return (string) preg_replace_callback($re, static fn() => $block . "\n", $cur, 1);
        }

        $p = strpos($cur, '# BEGIN WordPress');

        if ($p !== false) {
            return substr($cur, 0, $p) . $block . "\n\n" . substr($cur, $p);
        }

        return $block . "\n\n" . $cur;
    }

    /** Open minus closed <IfModule> tags of a file (0 for a well-formed file). */
    private static function module_balance(string $text): int {
        return (int) preg_match_all('/^\s*<IfModule\b/mi', $text) - (int) preg_match_all('/^\s*<\/IfModule>/mi', $text);
    }

    private static function without_block(string $cur): string {
        $cur = str_replace("\r\n", "\n", $cur);
        // The block and the blank line after it (added on install) are removed so the file returns exactly to its previous state
        $re = '/' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '\n\n?/s';

        return (string) preg_replace($re, '', $cur, 1);
    }

    /** off | nginx | ok | outdated | missing | unwritable */
    public static function htaccess_state(array $s): string {
        if (self::is_nginx()) {
            return 'nginx';
        }

        $path = self::htaccess_path();
        $cur = is_file($path) ? NIVAWPG_Fs::get($path) : '';
        $has = strpos($cur, self::BEGIN) !== false;

        if (empty($s['f404_on'])) {
            return $has ? 'outdated' : 'off';
        }

        if ($has) {
            return strpos(str_replace("\r\n", "\n", $cur), self::htaccess_block($s)) !== false ? 'ok' : 'outdated';
        }

        return NIVAWPG_Fs::can_put($path) ? 'missing' : 'unwritable';
    }

    private static function backup(string $path): void {
        if (!is_file($path)) {
            return;
        }

        NIVAWPG_Fs::copy($path, $path . '.nivawpg-backup-' . gmdate('Ymd-His'));
        $old = (array) glob($path . '.nivawpg-backup-*');
        sort($old);

        foreach (array_slice($old, 0, max(0, count($old) - 3)) as $f) {
            wp_delete_file($f);
        }
    }

    /** @return array{ok:bool,code:string} written | unchanged | unwritable | write | nginx */
    private static function install_htaccess(array $s): array {
        if (self::is_nginx()) {
            return ['ok' => false, 'code' => 'nginx'];
        }

        $path = self::htaccess_path();
        $exists = is_file($path);
        $cur = $exists ? NIVAWPG_Fs::get($path) : '';

        // A file that exists but could not be read must never be overwritten (the block would replace everything else)
        if ($exists && $cur === '' && (int) filesize($path) > 0) {
            return ['ok' => false, 'code' => 'write'];
        }

        $new = self::with_block($cur, self::htaccess_block($s));

        if ($new === str_replace("\r\n", "\n", $cur)) {
            return ['ok' => true, 'code' => 'unchanged'];
        }

        if (!NIVAWPG_Fs::can_put($path)) {
            return ['ok' => false, 'code' => 'unwritable'];
        }

        // Our block is balanced, so the number of open and closed <IfModule> tags must not change; if it does, nothing is written
        if (self::module_balance($new) !== self::module_balance($cur)) {
            return ['ok' => false, 'code' => 'write'];
        }

        self::backup($path);

        return NIVAWPG_Fs::put($path, $new) ? ['ok' => true, 'code' => 'written'] : ['ok' => false, 'code' => 'write'];
    }

    public static function remove_htaccess(): bool {
        $path = self::htaccess_path();

        if (!is_file($path)) {
            return true;
        }

        $cur = NIVAWPG_Fs::get($path);

        if (strpos($cur, self::BEGIN) === false) {
            return true;
        }

        if (!NIVAWPG_Fs::can_put($path)) {
            return false;
        }

        $out = self::without_block($cur);

        // Never write a file whose <IfModule> balance changed
        if (self::module_balance($out) !== self::module_balance($cur)) {
            return false;
        }

        self::backup($path);

        return NIVAWPG_Fs::put($path, $out);
    }

    /* ───────────── Safety net: check the site after a change and undo it if needed ───────────── */

    /** @return array{0:string,1:string|null} Path and content of a shared file before a change (null = it did not exist). */
    private static function snapshot(string $path): array {
        return [$path, is_file($path) ? NIVAWPG_Fs::get($path) : null];
    }

    private static function restore(array $snapshot): void {
        [$path, $old] = $snapshot;

        if ($old === null) {
            if (is_file($path)) {
                wp_delete_file($path);
            }
        } elseif (NIVAWPG_Fs::get($path) !== $old) {
            NIVAWPG_Fs::put($path, $old);
        }
    }

    /**
     * Status codes of addresses that must never stop working: the home page, the login page, admin-ajax and the comment form
     * (0 = no answer; then this server cannot reach itself and the check says nothing).
     *
     * @return array<string,int>
     */
    private static function probe(): array {
        $urls = ['home' => home_url('/'), 'login' => wp_login_url(), 'ajax' => admin_url('admin-ajax.php'), 'comment' => site_url('wp-comments-post.php')];
        $out = [];
        $start = microtime(true);

        foreach ($urls as $k => $url) {
            $r = wp_remote_get(add_query_arg('nivawpg_check', bin2hex(random_bytes(4)), $url), [
                'timeout'     => 6,
                'redirection' => 0,
                'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests to the same site
                'headers'     => ['Cache-Control' => 'no-cache'],
            ]);

            $out[$k] = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);

            if ($out[$k] === 200 && preg_match('/(?:Parse|Fatal) error(?:<\/b>)?:/', wp_remote_retrieve_body($r))) {
                $out[$k] = 500; // A server that prints errors answers 200
            }

            if ($out[$k] === 0 || microtime(true) - $start > 12) {
                break;
            }
        }

        return $out;
    }

    /** Did an address that worked before stop working? */
    private static function broke(array $before, array $after): bool {
        foreach ($after as $k => $code) {
            $was = $before[$k] ?? 0;

            if ($was > 0 && $was < 500 && ($code >= 500 || ($code === 404 && $was !== 404))) {
                return true;
            }
        }

        return false;
    }

    /* ───────────── WordPress cron (wp-config.php) ───────────── */

    /** Interval in minutes (60 and up = hours). */
    public const CRON_EVERY = [1, 5, 10, 15, 30, 60, 120, 180, 240, 300, 360];

    /** Cron schedule expression for the given interval (minutes). */
    public static function cron_schedule(int $minutes): string {
        if ($minutes >= 60) {
            $h = (int) ($minutes / 60);

            return $h === 1 ? '0 * * * *' : '0 */' . $h . ' * * *';
        }

        return $minutes === 1 ? '* * * * *' : '*/' . $minutes . ' * * * *';
    }

    private const CFG_BEGIN = '// BEGIN NIVA WP Guard cron';
    private const CFG_END = '// END NIVA WP Guard cron';

    public static function config_path(): string {
        $path = ABSPATH . 'wp-config.php';
        $up = dirname(untrailingslashit(ABSPATH));

        // WordPress allows wp-config.php one folder above the root
        if (!is_file($path) && is_file($up . '/wp-config.php') && !is_file($up . '/wp-settings.php')) {
            $path = $up . '/wp-config.php';
        }

        return $path;
    }

    /** Apart from this plugin's own block, did the user define DISABLE_WP_CRON? '' = no, 'on' = the built-in cron is off, 'off' = defined as false. */
    private static function cfg_external(string $c): string {
        if (!preg_match('/^(?!\s*(?:\/\/|#|\*|\/\*)).*define\s*\(\s*[\'"]DISABLE_WP_CRON[\'"]\s*,\s*([^)]*)\)/mi', self::cfg_strip($c), $m)) {
            return '';
        }

        return in_array(strtolower(trim($m[1], " \t\n\r\"'")), ['false', '0', '', 'null'], true) ? 'off' : 'on';
    }

    private static function cfg_strip(string $c): string {
        return (string) preg_replace('/[ \t]*' . preg_quote(self::CFG_BEGIN, '/') . '.*?' . preg_quote(self::CFG_END, '/') . '[^\r\n]*(?:\r?\n){0,2}/s', '', $c);
    }

    private static function cfg_insert(string $c): ?string {
        $eol = strpos($c, "\r\n") !== false ? "\r\n" : "\n";
        $block = self::CFG_BEGIN . $eol . "define( 'DISABLE_WP_CRON', true );" . $eol . self::CFG_END . $eol . $eol;

        foreach (['/^[ \t]*\/\*\s*That\'s all/mi', '/^[ \t]*require_once\s+ABSPATH\s*\.\s*[\'"]wp-settings\.php/mi'] as $re) {
            if (preg_match($re, $c, $m, PREG_OFFSET_CAPTURE)) {
                return substr($c, 0, $m[0][1]) . $block . substr($c, $m[0][1]);
            }
        }

        return null;
    }

    /** Is this still valid PHP? */
    private static function valid_php(string $code): bool {
        if (!function_exists('token_get_all')) {
            return true;
        }

        try {
            token_get_all($code, TOKEN_PARSE);
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }

    /**
     * Adds or removes DISABLE_WP_CRON in wp-config.php. No backup copy is created (a wp-config backup could be downloaded from outside):
     * the file is replaced in one step, and the previous content is put back if the site stops answering afterwards.
     *
     * @return string off | ok | removed | unchanged | custom | custom_off | unwritable | write | rolled_back | nomarker
     */
    public static function sync_cron(array $s): string {
        $want = !empty($s['cron_off']);
        $path = self::config_path();
        $cur = NIVAWPG_Fs::get($path);

        if ($cur === '') {
            return $want ? 'unwritable' : 'off';
        }

        $has = strpos($cur, self::CFG_BEGIN) !== false;

        if (!$want && !$has) {
            return 'off';
        }

        $ext = self::cfg_external($cur);

        if ($want && !$has && $ext !== '') {
            return $ext === 'on' ? 'custom' : 'custom_off';
        }

        $new = $want ? self::cfg_insert(self::cfg_strip($cur)) : self::cfg_strip($cur);

        if ($new === null) {
            return 'nomarker';
        }

        if ($new === $cur) {
            return 'unchanged';
        }

        if (!NIVAWPG_Fs::can_put($path)) {
            return 'unwritable';
        }

        if (self::valid_php($cur) && !self::valid_php($new)) {
            return 'write';
        }

        $before = self::probe();

        if (!NIVAWPG_Fs::put($path, $new)) {
            return 'write';
        }

        if (($before['home'] ?? 0) > 0 && self::broke($before, self::probe())) {
            NIVAWPG_Fs::put($path, $cur);

            return 'rolled_back';
        }

        return $want ? 'ok' : 'removed';
    }

    /** State for display: ok | custom | custom_off | missing | unwritable | stale | off */
    public static function cron_status(array $s): string {
        $path = self::config_path();
        $c = NIVAWPG_Fs::get($path);
        $has = strpos($c, self::CFG_BEGIN) !== false;
        $ext = $c !== '' ? self::cfg_external($c) : '';

        if (!empty($s['cron_off'])) {
            if ($has) {
                return 'ok';
            }

            return $ext !== '' ? ($ext === 'on' ? 'custom' : 'custom_off') : (NIVAWPG_Fs::can_put($path) ? 'missing' : 'unwritable');
        }

        return $has ? 'stale' : ($ext === 'on' ? 'custom' : 'off');
    }

    /**
     * Server cron commands (cPanel / DirectAdmin …) matched to this site's PHP version.
     *
     * @return array{every:int,schedule:string,command:string,alt:string,php:string,bin:string}
     */
    public static function cron_info(array $s): array {
        $every = (int) ($s['cron_every'] ?? 5);
        $every = in_array($every, self::CRON_EVERY, true) ? $every : 5;
        $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $bin = '/usr/local/bin/ea-php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
        $dir = rtrim(str_replace('\\', '/', ABSPATH), '/');
        $dir = preg_match('/\s/', $dir) ? '"' . $dir . '"' : $dir;

        $nd = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
        $run = static fn(string $php_bin): string => $php_bin . ' -q ' . $dir . '/wp-cron.php >/dev/null 2>&1';
        $url = site_url('wp-cron.php') . '?doing_wp_cron';
        $variants = [
            ['cPanel — domain-specific PHP version (ea-php' . $nd . ')', $run($bin)],
            ['cPanel — general (server default PHP)', $run('/usr/local/bin/php')],
            ['cPanel — /opt/cpanel path', $run('/opt/cpanel/ea-php' . $nd . '/root/usr/bin/php')],
            ['cPanel / CloudLinux — alt-php', $run('/opt/alt/php' . $nd . '/usr/bin/php')],
            ['DirectAdmin', $run('/usr/local/php' . $nd . '/bin/php')],
            ['Plesk', $run('/opt/plesk/php/' . $php . '/bin/php')],
            ['PHP (any host)', $run('php')],
            ['WP-CLI', 'cd ' . $dir . ' && wp cron event run --due-now >/dev/null 2>&1'],
            ['wget', 'wget -q -O /dev/null "' . $url . '" >/dev/null 2>&1'],
            ['curl', 'curl -s -o /dev/null "' . $url . '" >/dev/null 2>&1'],
        ];

        return [
            'every'    => $every,
            'schedule' => self::cron_schedule($every),
            'command'  => $bin . ' -q ' . $dir . '/wp-cron.php >/dev/null 2>&1',
            'alt'      => 'wget -q -O /dev/null "' . site_url('wp-cron.php') . '?doing_wp_cron" >/dev/null 2>&1',
            'php'      => $php,
            'bin'      => $bin,
            'variants' => $variants,
        ];
    }

    public const CRON_LAST = 'nivawpg_cron_last';

    /**
     * Records the last cron run: active only when this request is a cron run (wp-cron.php).
     * A successful run ends without a fatal error; a failed run is recorded separately with its error message.
     */
    public static function boot_cron_watch(): void {
        if (!defined('DOING_CRON') || !DOING_CRON) {
            return;
        }

        $t0 = microtime(true);
        $jobs = 0;

        add_filter('pre_unschedule_event', static function ($pre) use (&$jobs) {
            ++$jobs;

            return $pre;
        }, 10, 1);

        register_shutdown_function(static function () use ($t0, &$jobs): void {
            $e = error_get_last();
            $fatal = $e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
            $row = ['time' => time(), 'secs' => round(microtime(true) - $t0, 1), 'jobs' => $jobs, 'how' => PHP_SAPI === 'cli' ? 'cli' : 'web'];
            $d = (array) get_option(self::CRON_LAST, []);

            if ($fatal) {
                $d['fail'] = $row + ['msg' => substr(wp_strip_all_tags((string) $e['message']), 0, 160)];
            } else {
                $d['ok'] = $row;
            }

            update_option(self::CRON_LAST, $d, false);

            // A short note in the autoloaded state, so the dashboard knows about a failed run without another query
            if ((bool) NIVAWPG_Settings::state('cron_fail', 0) !== $fatal) {
                NIVAWPG_Settings::set_state(['cron_fail' => $fatal ? time() : 0]);
            }
        });
    }

    /** @return array{ok:array<string,mixed>,fail:array<string,mixed>,next:int} */
    public static function cron_last(): array {
        $d = (array) get_option(self::CRON_LAST, []);
        $jobs = function_exists('_get_cron_array') ? _get_cron_array() : [];

        return [
            'ok'   => (array) ($d['ok'] ?? []),
            'fail' => (array) ($d['fail'] ?? []),
            'next' => is_array($jobs) && $jobs ? (int) min(array_keys($jobs)) : 0,
        ];
    }

    /** Time at which the oldest scheduled task that is still waiting should have run; 0 = there is none. */
    public static function cron_due(): int {
        $jobs = function_exists('_get_cron_array') ? _get_cron_array() : [];
        $first = is_array($jobs) && $jobs ? (int) min(array_keys($jobs)) : 0;

        return $first <= time() ? $first : 0;
    }

    /** Minutes the oldest scheduled task is overdue; 0 means no problem. */
    public static function cron_overdue(int $every): int {
        $due = self::cron_due();
        $late = $due ? time() - $due : 0;

        return $late > max(900, $every * 180) ? (int) floor($late / 60) : 0;
    }

    /* ───────────── Apply and maintain ───────────── */

    /**
     * After the settings are saved (and on repair): the mu files, 404.html and, when requested, .htaccess are brought in line.
     * If a page that worked before no longer answers after Fast 404 was installed or changed, everything is put back and Fast 404 is switched off.
     *
     * @return array{mu:array<string,string>,html:string,htaccess:array{ok:bool,code:string}}
     */
    public static function apply(?array $s = null, bool $with_htaccess = true): array {
        $s = $s ?? NIVAWPG_Settings::get();
        $out = ['mu' => ['heartbeat' => self::sync_mu('heartbeat', $s)], 'html' => 'off', 'htaccess' => ['ok' => true, 'code' => 'off']];

        self::drop_legacy_mu();

        if (empty($s['f404_on'])) {
            $out['mu']['fast404'] = self::sync_mu('fast404', $s);
            self::remove_html();

            if ($with_htaccess) {
                self::remove_htaccess();
            }

            return $out;
        }

        $files = array_map([self::class, 'snapshot'], [self::mu_path('fast404'), self::html_path(), self::htaccess_path()]);
        $changes = $files[0][1] !== self::mu_code('fast404', $s) || ($with_htaccess && in_array(self::htaccess_state($s), ['missing', 'outdated'], true));
        $before = $changes ? self::probe() : [];

        $out['mu']['fast404'] = self::sync_mu('fast404', $s);
        $out['html'] = self::sync_html();

        if ($with_htaccess) {
            $out['htaccess'] = self::install_htaccess($s);
        }

        if (($before['home'] ?? 0) > 0 && self::broke($before, self::probe())) {
            array_map([self::class, 'restore'], $files);
            NIVAWPG_Settings::save(array_merge(NIVAWPG_Settings::get(), ['f404_on' => 0]));

            if ($files[0][1] !== null || strpos((string) $files[2][1], self::BEGIN) !== false) {
                self::sync_mu('fast404', ['f404_on' => 0]);
                self::remove_html();
                self::remove_htaccess();
            }

            $out = ['mu' => ['fast404' => 'off'] + $out['mu'], 'html' => 'off', 'htaccess' => ['ok' => false, 'code' => 'rolled_back']];
        }

        return $out;
    }

    /** Removes mu-plugin files created by earlier versions. */
    private static function drop_legacy_mu(): void {
        foreach (self::LEGACY_MU as $name) {
            $path = self::mu_dir() . '/' . $name;

            if (is_file($path)) {
                wp_delete_file($path);
            }
        }
    }

    private static function remove_html(): void {
        $path = self::html_path();

        if (is_file($path) && self::has_mark(NIVAWPG_Fs::head($path, 400))) {
            wp_delete_file($path);
        }
    }

    /** On deactivation everything the plugin created outside its folder is removed. */
    public static function remove_all(): void {
        self::drop_legacy_mu();

        foreach (array_keys(self::MU) as $k) {
            if (is_file(self::mu_path($k))) {
                wp_delete_file(self::mu_path($k));
            }
        }

        self::remove_html();
        self::remove_htaccess();
        self::sync_cron(['cron_off' => 0]);
    }

    /** On delete: the .htaccess backups this plugin made. */
    public static function remove_backups(): void {
        foreach ((array) scandir(self::root_path()) as $name) {
            if (strpos((string) $name, '.htaccess.nivawpg-') === 0) {
                wp_delete_file(self::root_path() . $name);
            }
        }
    }

    /** Silent repair (every 12 hours in the admin, and after an update): recreates missing files and refreshes those of an earlier version. */
    public static function heal(bool $updated = false): void {
        $s = NIVAWPG_Settings::get();

        if (empty($s['files_ok'])) {
            return; // The user has not saved the settings yet; no file is created
        }

        $state = self::htaccess_state($s);
        self::apply($s, !empty($s['f404_on']) && ($state === 'missing' || ($updated && $state === 'outdated')));
    }

    /** State of each part for the tab. */
    public static function status(array $s): array {
        $mu = [];

        foreach (array_keys(self::MU) as $k) {
            $path = self::mu_path($k);
            $want = self::wanted($k, $s);

            if (!$want) {
                $mu[$k] = is_file($path) ? 'outdated' : 'off';
            } elseif (!is_file($path)) {
                $mu[$k] = NIVAWPG_Fs::writable(self::mu_dir()) || (!is_dir(self::mu_dir()) && NIVAWPG_Fs::writable(dirname(self::mu_dir()))) ? 'missing' : 'unwritable';
            } else {
                $mu[$k] = NIVAWPG_Fs::get($path) === self::mu_code($k, $s) ? 'ok' : 'outdated';
            }
        }

        $hp = self::html_path();
        $html = 'off';

        if (!empty($s['f404_on'])) {
            if (!is_file($hp)) {
                $html = NIVAWPG_Fs::can_put($hp) ? 'missing' : 'unwritable';
            } elseif (!self::has_mark(NIVAWPG_Fs::head($hp, 400))) {
                $html = 'custom';
            } else {
                $html = 'ok';
            }
        }

        return ['mu' => $mu, 'html' => $html, 'htaccess' => self::htaccess_state($s)];
    }
}
