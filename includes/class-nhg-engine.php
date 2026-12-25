<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Connection engine: logging (with timing), blocking, license response cache, offline plugins and time limits.
 * Only requests that come from a plugin or a theme are examined; requests made by WordPress core (updates …) are left alone.
 */
class NIVAWPG_Engine {

    /** Answers bigger than this are not cached (bytes). */
    private const MAX_CACHED = 524288;

    /** @var array<string,array> Rows of this request for the report. */
    private static array $buffer = [];

    /** @var array<string,array{0:float,1:string,2:string,3:string}> url => [start, row id, host, address] */
    private static array $timers = [];

    /** @var array<string,array{0:string,1:int}> url => [cache key, lifetime] */
    private static array $pending = [];

    /** @var array<string,float> url => time limit in force for its host (seconds) */
    private static array $limited = [];

    private static bool $booted = false;

    /** The report of this request was already written: later connections are written at once. */
    private static bool $flushed = false;

    /** @var string[] Slow lines of this request for the text file. */
    private static array $slow_lines = [];

    public static function boot(): void {
        if (self::$booted) {
            return; // Called by the loader and by the normal load; it only boots once
        }

        self::$booted = true;
        add_filter('http_request_args', [self::class, 'limit'], PHP_INT_MAX, 2);
        add_filter('pre_http_request', [self::class, 'pre'], 1, 3);
        add_filter('http_response', [self::class, 'store_cache'], 10, 3);
        add_action('http_api_debug', [self::class, 'timing'], 10, 5);
        add_action('shutdown', [self::class, 'flush'], PHP_INT_MAX); // After the other plugins, some of which connect during shutdown

        $s = NIVAWPG_Settings::get();

        if (!empty($s['deep']) && !empty($s['enabled'])) {
            NIVAWPG_Stream::enable();
        }
    }

    /* ───────────── Who is connecting, and where to ───────────── */

    /** Calling plugin or theme found in the backtrace; null = WordPress core. */
    private static function caller(): ?string {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- needed to find the plugin that made the request
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $f) {
            $owner = isset($f['file']) ? self::owner(str_replace('\\', '/', $f['file'])) : '';

            if ($owner !== '') {
                return $owner;
            }
        }

        return null;
    }

    /** The plugin (folder name, or file name for a plugin that is a single file) or "theme:name" a file belongs to; '' = WordPress core or this plugin. */
    private static function owner(string $file): string {
        static $memo = [];

        if (isset($memo[$file])) {
            return $memo[$file];
        }

        $own = str_replace('\\', '/', dirname(__DIR__));
        $core = str_replace('\\', '/', ABSPATH);

        if (strpos($file, $own . '/') === 0 || strpos($file, $core . WPINC . '/') === 0 || strpos($file, $core . 'wp-admin/') === 0) {
            return $memo[$file] = '';
        }

        // Plugins linked from another folder: PHP reports their real path
        foreach ((array) ($GLOBALS['wp_plugin_paths'] ?? []) as $link => $real) {
            if (strpos($file, rtrim(str_replace('\\', '/', (string) $real), '/') . '/') === 0) {
                return $memo[$file] = basename((string) $link);
            }
        }

        // Only the part below the WordPress folder counts: the site itself may live in a folder called "plugins"
        $rel = strpos($file, $core) === 0 ? '/' . substr($file, strlen($core)) : $file;

        // The outermost folder decides (a theme can have a "plugins" folder of its own); the plugin folders can be renamed in wp-config.php
        static $re = null;
        $re = $re ?? '#/(' . implode('|', array_map(static fn($d) => preg_quote($d, '#'), array_unique(['mu-plugins', 'plugins', 'themes', basename(WPMU_PLUGIN_DIR), basename(WP_PLUGIN_DIR)]))) . ')/([^/]+)(/?)#';

        if (!preg_match($re, $rel, $m)) {
            return $memo[$file] = '';
        }

        if ($m[1] === 'themes') {
            return $memo[$file] = $m[3] === '/' ? 'theme:' . $m[2] : '';
        }

        $name = $m[3] === '/' ? $m[2] : (string) preg_replace('/\.php$/i', '', $m[2]);

        return $memo[$file] = preg_match('/^niva-(?:wp-|http-)?guard/', $name) ? '' : $name;
    }

    /**
     * The parts of an address the engine needs; null = internal request (this site itself).
     *
     * @return array{host:string,address:string,path:string}|null address = the real host and path (for the rules); path = the masked path (for the report)
     */
    private static function target(string $url): ?array {
        static $own = [];

        $p = wp_parse_url($url);
        $host = strtolower(is_array($p) ? (string) ($p['host'] ?? '') : '');
        $blog = get_current_blog_id();
        $own[$blog] = $own[$blog] ?? (string) preg_replace('/^www\./', '', strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));

        if ($host === '' || preg_replace('/^www\./', '', $host) === $own[$blog] || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return null;
        }

        $path = (string) ($p['path'] ?? '');

        return ['host' => $host, 'address' => $host . $path, 'path' => NIVAWPG_Rules::mask($path)];
    }

    private static function context(): string {
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return 'cron';
        }

        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return 'ajax';
        }

        if (defined('REST_REQUEST') && REST_REQUEST) {
            return 'rest';
        }

        return is_admin() ? 'admin' : 'site';
    }

    /** Who waits for the connections of this request: 'visit' = a visitor of the site, 'admin' = somebody in the dashboard, 'cron' = nobody (background work). */
    public static function who(): string {
        $agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

        // Besides the cron and the command line: requests the site sends to itself, such as the queues of shop and backup plugins. WordPress signs them with its address.
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI) || (strpos($agent, 'WordPress/') === 0 && strpos($agent, (string) home_url()) !== false)) {
            return 'cron';
        }

        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $rest = (defined('REST_REQUEST') && REST_REQUEST) || strpos($uri, '/' . rest_get_url_prefix() . '/') !== false || strpos($uri, 'rest_route=') !== false;

        if ($rest || wp_doing_ajax()) {
            // Both the site and the dashboard load data this way; the page it was asked from makes the difference
            $from = isset($_SERVER['HTTP_REFERER']) ? (string) wp_parse_url(sanitize_url(wp_unslash($_SERVER['HTTP_REFERER'])), PHP_URL_PATH) : '';

            return strpos($from, '/wp-admin/') !== false ? 'admin' : 'visit';
        }

        return is_admin() ? 'admin' : 'visit';
    }

    /** Counts the connection in the rows of this request; returns its id. */
    private static function note(string $plugin, array $t, string $method, array $s): string {
        $id = NIVAWPG_Report::id($plugin, $t['host'] . $t['path']);

        if (!empty($s['log'])) {
            $who = self::who();
            $e = self::$buffer[$id] ?? [
                'plugin' => $plugin, 'host' => $t['host'], 'path' => $t['path'], 'method' => $method, 'ctx' => self::context(), 'status' => '', 'last' => time(), 'who' => $who, 'count' => 0, 'blocked' => 0, 'cached' => 0, 'brk' => 0, 'errors' => 0,
                'total' => 0.0, 'max' => 0.0, $who => 0, $who . '_t' => 0.0, 'm' => 0, 'm_t' => 0.0, 'cut' => 0, 'cut_t' => 0.0,
            ];
            $e['count']++;
            $e[$e['who']]++;
            self::$buffer[$id] = $e;
        }

        return $id;
    }

    /** Is this address closed by the user: a manual address, the ParsiDate option or a known connection? */
    private static function closed(string $address, array $s): bool {
        foreach ((array) $s['custom'] as $line) {
            if ($line !== '' && NIVAWPG_Rules::matches($line, $address)) {
                return true;
            }
        }

        // ParsiDate module: sponsors list and the wp-parsi.com news feed
        if (!empty($s['ui_parsidate']) && (NIVAWPG_Rules::matches(NIVAWPG_Rules::PARSI_RAW, $address) || NIVAWPG_Rules::matches('wp-parsi.com/', $address))) {
            return true;
        }

        if (!empty($s['block'])) {
            foreach (NIVAWPG_Rules::all() as $r) {
                if (!empty($s['block'][$r['id']]) && NIVAWPG_Rules::matches($r['match'], $address)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Offline plugin: everything except wordpress.org is closed. */
    private static function offline(string $plugin, string $host, array $s): bool {
        return in_array($plugin, (array) $s['offline'], true) && !NIVAWPG_Rules::on_domain($host, 'wordpress.org');
    }

    /** The entry of the time limits that counts for a host: the host itself, or the nearest domain above it ('' = none). */
    public static function limit_entry(string $host, array $limits): string {
        $best = '';

        foreach (array_keys($limits) as $domain) {
            $domain = (string) $domain;

            if (strlen($domain) > strlen($best) && NIVAWPG_Rules::on_domain($host, $domain)) {
                $best = $domain;
            }
        }

        return $best;
    }

    /**
     * The time limit the user has set for a host; 0 = none. Payment, SMS and e-mail services keep their own time, and so does everything that happens
     * while a customer is paying: an order must not stay unpaid because an answer came a second too late.
     */
    private static function limit_of(string $host, string $address, array $s): float {
        $best = self::limit_entry($host, (array) $s['limits']);

        return $best === '' || NIVAWPG_Rules::vital($address) || self::paying() ? 0.0 : (float) $s['limits'][$best];
    }

    /* ───────────── WordPress HTTP API ───────────── */

    /** Shortens the time a plugin is ready to wait for a host that has a limit. Downloads need their time and are left alone. */
    public static function limit($args, $url) {
        unset(self::$limited[(string) $url]);
        $s = NIVAWPG_Settings::get();

        if (empty($s['enabled']) || empty($s['limits']) || !is_array($args) || !empty($args['stream'])) {
            return $args;
        }

        $t = self::target((string) $url);
        $limit = $t === null ? 0.0 : self::limit_of($t['host'], $t['address'], $s);

        if ($limit > 0 && (float) ($args['timeout'] ?? 0) > $limit && self::caller() !== null) {
            self::$limited[(string) $url] = $limit;
            $args['timeout'] = $limit;
        }

        return $args;
    }

    public static function pre($pre, $args, $url) {
        if ($pre !== false) {
            return $pre;
        }

        $s = NIVAWPG_Settings::get();

        if (empty($s['enabled'])) {
            return $pre;
        }

        $plugin = self::caller();
        $t = $plugin === null ? null : self::target((string) $url);

        if ($t === null) {
            return $pre;
        }

        $args = (array) $args;
        $id = self::note($plugin, $t, strtoupper((string) ($args['method'] ?? 'GET')), $s);

        // 1) Closed by the user
        if (self::closed($t['address'], $s)) {
            return self::blocked($id, $t);
        }

        // 2) Stored answer
        if (self::cacheable($t['address'], (string) $url, $args, $s)) {
            $key = self::cache_key($args, (string) $url);
            $hit = get_transient($key);

            if (is_array($hit) && isset($hit['body'])) {
                self::count($id, 'cached');
                $hit['headers'] = self::headers((array) ($hit['headers'] ?? []));

                return $hit; // No connection
            }

            self::$pending[(string) $url] = [$key, max(1, (int) $s['cache_hours']) * HOUR_IN_SECONDS];
        }

        // 3) Offline plugin
        if (self::offline($plugin, $t['host'], $s)) {
            return self::blocked($id, $t);
        }

        // 4) Circuit breaker: a host that keeps failing or is slow is skipped until the period ends
        if (!empty($s['breaker'])) {
            $b = NIVAWPG_Settings::breaker();

            if (isset($b[$t['host']]) && (int) $b[$t['host']]['until'] > time() && !self::brk_exempt($t['host'], $t['address'], $s)) {
                self::count($id, 'brk');

                return new WP_Error('nivawpg_breaker', 'NIVA Guard: host temporarily skipped (' . $t['host'] . ')');
            }
        }

        if (!empty($s['log']) || !empty($s['breaker'])) {
            self::$timers[(string) $url] = [microtime(true), $id, $t['host'], $t['address']];
        }

        return $pre;
    }

    /** Counts a connection that was answered here, without going out. */
    private static function count(string $id, string $what): void {
        if (isset(self::$buffer[$id])) {
            self::$buffer[$id][$what]++;
        }

        if (self::$flushed) {
            self::flush();
        }
    }

    private static function blocked(string $id, array $t): WP_Error {
        self::count($id, 'blocked');

        return new WP_Error('nivawpg_blocked', 'Blocked by NIVA Guard: ' . $t['host'] . $t['path']);
    }

    /** Record the response time. */
    public static function timing($response, $context, $class, $args, $url): void {
        if ($context !== 'response' || !isset(self::$timers[(string) $url])) {
            return;
        }

        [$t0, $id, $host, $address] = self::$timers[(string) $url];
        unset(self::$timers[(string) $url]);
        $dt = microtime(true) - $t0;
        $s = NIVAWPG_Settings::get();

        // A request that did not wait for the answer says nothing about the health of the host
        if (!empty($s['breaker']) && (!isset($args['blocking']) || $args['blocking']) && !self::brk_exempt($host, $address, $s)) {
            self::breaker_record($host, $response, $dt, $s);
        }

        $limit = self::$limited[(string) $url] ?? 0.0;
        unset(self::$limited[(string) $url]);
        self::finish($id, $dt, is_wp_error($response) ? 'ERR' : (string) wp_remote_retrieve_response_code($response), is_wp_error($response), $limit);
    }

    /** End of a connection: its duration and result go to the report, a slow one also to the text file. */
    private static function finish(string $id, float $dt, string $status, bool $error, float $limit = 0.0): void {
        if (!isset(self::$buffer[$id])) {
            return;
        }

        $e = self::$buffer[$id];
        $cut = $limit > 0 && $error && $dt > $limit - 0.1; // Stopped by the time limit
        $e['total'] += $dt;
        $e[$e['who'] . '_t'] += $dt;
        $e['max'] = max($e['max'], $dt);
        $e['status'] = $cut ? 'CUT' : $status;
        $e['errors'] += $error ? 1 : 0;

        if ($cut) {
            $e['cut']++;
            $e['cut_t'] += $dt;
        } elseif ($limit <= 0) {
            $e['m']++; // What this address usually takes is only measured without a limit
            $e['m_t'] += $dt;
        }

        self::$buffer[$id] = $e;

        if ($dt >= 0.5) {
            self::$slow_lines[] = gmdate('Y-m-d H:i:s') . ' | ' . ($cut ? 'LIMIT ' : 'SLOW ') . number_format($dt, 2, '.', '') . 's | ' . ($error ? 'ERROR' : $status) . ' | ' . $e['plugin'] . ' | ' . $e['host'] . $e['path'];
        }

        if (self::$flushed) {
            self::flush();
        }
    }

    /* ───────────── Direct PHP connections (deep tracking) ───────────── */

    /**
     * Direct PHP connection (from the stream wrapper): logs it and says whether to block it.
     *
     * @return array{id:string,block:bool,limit:float}|null null = not logged or checked (core, internal address)
     */
    public static function direct(string $url, string $method = 'GET'): ?array {
        $s = NIVAWPG_Settings::get();

        if (empty($s['enabled']) || empty($s['deep'])) {
            return null;
        }

        $plugin = self::caller();
        $t = $plugin === null ? null : self::target($url);

        if ($t === null) {
            return null;
        }

        $id = self::note($plugin, $t, 'PHP-' . $method, $s);
        $block = self::closed($t['address'], $s) || self::offline($plugin, $t['host'], $s);

        if ($block) {
            self::count($id, 'blocked');
        }

        return ['id' => $id, 'block' => $block, 'limit' => $s['limits'] ? self::limit_of($t['host'], $t['address'], $s) : 0.0];
    }

    /** End of a direct connection: record the duration. */
    public static function direct_done(string $id, float $dt, bool $ok, float $limit = 0.0): void {
        self::finish($id, $dt, $ok ? 'OK' : 'ERR', !$ok, $limit);
    }

    /* ───────────── Circuit breaker ───────────── */

    /**
     * Never skipped: hosts the user exempted, licenses, payment / SMS / e-mail services, and anything that happens while a customer is paying
     * (so an unknown payment gateway is safe too).
     */
    public static function brk_exempt(string $host, string $address, array $s): bool {
        foreach ((array) ($s['breaker_off'] ?? []) as $h) {
            if (NIVAWPG_Rules::on_domain($host, (string) $h)) {
                return true;
            }
        }

        foreach (NIVAWPG_Rules::all() as $r) {
            if (NIVAWPG_Rules::matches($r['match'], $address)) {
                if (in_array($r['type'], ['license', 'pay'], true)) {
                    return true;
                }

                if (in_array($r['type'], ['ad', 'news'], true)) {
                    return false;
                }
            }
        }

        return NIVAWPG_Rules::vital($address) || self::paying();
    }

    /** Is this request a checkout or a payment gateway's callback? */
    private static function paying(): bool {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- only looks at the kind of request; nothing is stored or changed
        if (isset($_GET['wc-api']) || isset($_GET['edd-listener'])) {
            return true;
        }

        $ajax = isset($_GET['wc-ajax']) ? sanitize_key(wp_unslash($_GET['wc-ajax'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($ajax === 'checkout') {
            return true;
        }

        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';

        return (bool) preg_match('#/wc-api/|/wc/store(?:/v\d+)?/checkout|/order-(?:pay|received)/#', $uri);
    }

    /** Record the result of a connection for the breaker: an error or a response slower than the limit is a failure. */
    private static function breaker_record(string $host, $response, float $dt, array $s): void {
        $err = is_wp_error($response);

        if ($err && strpos((string) $response->get_error_code(), 'nivawpg_') === 0) {
            return; // Our own blocking is not a host failure
        }

        $b = NIVAWPG_Settings::breaker();

        if (!$err && $dt < max(1, (float) $s['breaker_slow'])) {
            if (isset($b[$host])) {
                unset($b[$host]); // Healthy again
                update_option(NIVAWPG_Settings::BREAKER, $b);
            }

            return;
        }

        $e = $b[$host] ?? ['fails' => 0, 'until' => 0, 'trips' => 0, 't' => 0, 'err' => ''];
        $now = time();
        $probe = $e['until'] > 0 && $now >= $e['until']; // First try after the skip period ended

        if ($now - (int) $e['t'] > HOUR_IN_SECONDS && !$probe) {
            $e['fails'] = 0; // Old failures no longer count
        }

        $e['fails']++;
        $e['t'] = $now;
        $e['err'] = mb_substr($err ? (string) $response->get_error_message() : 'slow ' . number_format($dt, 1, '.', '') . 's', 0, 120);

        if ($probe || $e['fails'] >= max(1, (int) $s['breaker_fails'])) {
            $e['until'] = $now + max(1, (int) $s['breaker_hours']) * HOUR_IN_SECONDS;
            $e['trips']++;
            $e['fails'] = 0;
        }

        $b[$host] = $e;

        if (count($b) > 100) {
            uasort($b, static fn($x, $y) => $y['t'] <=> $x['t']);
            $b = array_slice($b, 0, 100, true);
        }

        update_option(NIVAWPG_Settings::BREAKER, $b);
    }

    /* ───────────── License cache ───────────── */

    /**
     * Is caching on for this address? Downloads and requests that do not wait for an answer are never cached, and neither is the moment
     * a license is activated or deactivated: that must always reach the real server.
     */
    private static function cacheable(string $address, string $url, array $args, array $s): bool {
        if ((empty($s['cache']) && empty($s['custom_cache'])) || !empty($args['stream']) || (isset($args['blocking']) && !$args['blocking'])) {
            return false;
        }

        $body = $args['body'] ?? '';
        $ask = (string) wp_parse_url($url, PHP_URL_QUERY) . '&' . (is_string($body) ? $body : wp_json_encode($body));

        if (preg_match('/(?:^|[&="])(?:de)?activat(?:e|ion)(?:[_-](?:license|key|site))?(?:$|[&"])/i', $ask)) {
            return false;
        }

        foreach ((array) $s['custom_cache'] as $line) {
            if ($line !== '' && NIVAWPG_Rules::matches($line, $address)) {
                return true;
            }
        }

        if (!empty($s['cache'])) {
            foreach (NIVAWPG_Rules::all() as $r) {
                if (!empty($r['cache']) && !empty($s['cache'][$r['id']]) && NIVAWPG_Rules::matches($r['match'], $address)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** One stored answer per method, address, body and credentials (a key sent in a header belongs to the question too). */
    private static function cache_key(array $args, string $url): string {
        $body = $args['body'] ?? '';
        $headers = [];

        foreach (is_array($args['headers'] ?? null) ? $args['headers'] : [] as $k => $v) {
            if (preg_match('/auth|key|token|licen[sc]e|secret|domain/i', (string) $k)) {
                $headers[strtolower((string) $k)] = is_scalar($v) ? (string) $v : wp_json_encode($v);
            }
        }

        ksort($headers);

        return 'nivawpg_c_' . (int) NIVAWPG_Settings::state('cache_gen', 0) . '_' . md5(($args['method'] ?? 'GET') . '|' . $url . '|' . (is_string($body) ? $body : wp_json_encode($body)) . '|' . wp_json_encode($headers));
    }

    /** Headers in the form WordPress uses: names are found whatever their letter case is. */
    private static function headers(array $headers) {
        foreach (['WpOrg\Requests\Utility\CaseInsensitiveDictionary', 'Requests_Utility_CaseInsensitiveDictionary'] as $class) {
            if (class_exists($class)) {
                return new $class($headers);
            }
        }

        return array_change_key_case($headers, CASE_LOWER);
    }

    /** Store a successful (200) response for addresses with caching on; "not valid" answers are never stored, so a renewed license works at once. */
    public static function store_cache($response, $args, $url) {
        if (empty(self::$pending[(string) $url])) {
            return $response;
        }

        [$key, $ttl] = self::$pending[(string) $url];
        unset(self::$pending[(string) $url]);

        if (is_array($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $body = (string) ($response['body'] ?? '');

            if ($body !== '' && strlen($body) <= self::MAX_CACHED && !self::negative($body)) {
                $headers = $response['headers'] ?? [];
                set_transient($key, [
                    'headers'       => is_object($headers) && method_exists($headers, 'getAll') ? $headers->getAll() : (array) $headers,
                    'body'          => $body,
                    'response'      => $response['response'] ?? ['code' => 200, 'message' => 'OK'],
                    'cookies'       => [],
                    'filename'      => null,
                    'http_response' => null,
                ], $ttl);
            }
        }

        return $response;
    }

    /** Does the answer say "invalid", "expired", "error" …? */
    public static function negative(string $body): bool {
        $data = json_decode($body, true);

        if (is_array($data)) {
            return self::negative_data($data, 0);
        }

        if ($data === false || $data === 0 || strtolower(trim($body)) === 'null') {
            return true;
        }

        if (is_string($data)) {
            $body = $data;
        }

        // Plain text or XML: only a short answer is a verdict
        return strlen($body) < 2000 && (bool) preg_match('/\b(?:invalid|expired|inactive|not[ _-]?(?:valid|active|found|activated)|denied|revoked|suspended|disabled|failed|error)\b/i', wp_strip_all_tags($body));
    }

    private static function negative_data(array $data, int $depth): bool {
        foreach ($data as $k => $v) {
            $k = strtolower((string) $k);

            if (is_array($v)) {
                if ((in_array($k, ['error', 'errors'], true) && $v) || ($depth < 2 && self::negative_data($v, $depth + 1))) {
                    return true;
                }

                continue;
            }

            if (in_array($k, ['success', 'valid', 'is_valid', 'isvalid', 'active', 'is_active', 'activated', 'verified', 'ok', 'result', 'status', 'license', 'license_status', 'state'], true)
                && ($v === false || $v === 0 || in_array(strtolower(trim((string) $v)), ['0', 'false', 'no', 'invalid', 'inactive', 'expired', 'disabled', 'revoked', 'suspended', 'blocked', 'failed', 'fail', 'error', 'denied', 'missing', 'not_found', 'not found', 'not_active', 'site_inactive', 'deactivated', 'invalid_item_id', 'item_name_mismatch', 'no_activations_left', 'key_mismatch'], true))) {
                return true;
            }

            if (in_array($k, ['error', 'errors', 'error_code', 'error_message'], true) && $v !== null && $v !== false && !in_array((string) $v, ['', '0', 'none', 'null', 'false'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Forgets every stored answer: the next question goes to the real server again. */
    public static function purge_cache(): void {
        NIVAWPG_Settings::set_state(['cache_gen' => (int) NIVAWPG_Settings::state('cache_gen', 0) + 1]); // Also covers an external object cache
        self::delete_cached();
    }

    /** Removes the stored answers from the options table. */
    public static function delete_cached(): void {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function to delete transients by prefix
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('_transient_nivawpg_c_') . '%', $wpdb->esc_like('_transient_timeout_nivawpg_c_') . '%'));
    }

    /** Number of stored answers (0 when an external object cache holds them). */
    public static function cached_count(): int {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live number for the settings page
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_nivawpg_c_' . (int) NIVAWPG_Settings::state('cache_gen', 0) . '_') . '%'));
    }

    /* ───────────── Report ───────────── */

    /** Write the report in one batch at the end of the request. */
    public static function flush(): void {
        self::$flushed = true;

        if ((!self::$buffer && !self::$slow_lines) || !function_exists('wp_salt')) {
            return;
        }

        $buffer = self::$buffer;
        $slow = self::$slow_lines;
        self::$buffer = [];
        self::$slow_lines = [];

        try {
            $lines = [];

            foreach (NIVAWPG_Report::add($buffer) as $e) {
                $lines[] = gmdate('Y-m-d H:i:s') . ' | ' . $e['plugin'] . ' | ' . $e['ctx'] . ' | ' . $e['method'] . ' | ' . $e['host'] . $e['path'] . ' | start';
            }

            NIVAWPG_Setup::append_log(array_merge($lines, $slow));
        } catch (\Throwable $e) {
            return; // The report must never break a page
        }
    }
}
