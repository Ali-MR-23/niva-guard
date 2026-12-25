<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Deep tracking (off by default):
 *  1) NIVAWPG_Stream: an http/https stream wrapper for connections that bypass the WordPress HTTP API
 *     (file_get_contents('http…'), fopen, copy, simplexml_load_file …). They are logged and blocked when a rule says so.
 *  2) NIVAWPG_Scan: a static scan of plugin code for curl_exec / fsockopen …, which cannot be intercepted live in plain PHP.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions -- a stream wrapper has to call the native stream functions
final class NIVAWPG_Stream {

    /** @var resource|null Set by PHP automatically. */
    public $context;

    /** @var resource|false */
    private $fh = false;

    private static bool $on = false;

    private const PROTOS = ['http', 'https'];

    public static function enable(): void {
        if (self::$on || !ini_get('allow_url_fopen')) {
            return;
        }

        foreach (self::PROTOS as $p) {
            if (!in_array($p, stream_get_wrappers(), true)) {
                continue;
            }

            stream_wrapper_unregister($p);
            stream_wrapper_register($p, self::class, STREAM_IS_URL);
        }

        self::$on = true;
    }

    /** To really open the address, PHP's own wrapper is restored for a moment. */
    private static function native(): void {
        foreach (self::PROTOS as $p) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- PHP warns when the wrapper was already restored
            @stream_wrapper_unregister($p);
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same reason
            @stream_wrapper_restore($p);
        }
    }

    private static function mine(): void {
        foreach (self::PROTOS as $p) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the wrapper may not be registered
            @stream_wrapper_unregister($p);
            stream_wrapper_register($p, self::class, STREAM_IS_URL);
        }
    }

    public function stream_open($path, $mode, $options, &$opened_path): bool {
        $method = 'GET';

        if (is_resource($this->context)) {
            $o = stream_context_get_options($this->context);
            $method = strtoupper((string) ($o['http']['method'] ?? 'GET'));
        }

        $info = null;

        try {
            $info = NIVAWPG_Engine::direct((string) $path, $method);
        } catch (\Throwable $e) {
            $info = null; // A logging error must never break the connection
        }

        if ($info && $info['block']) {
            if ($options & STREAM_REPORT_ERRORS) {
                trigger_error('Blocked by NIVA Guard: ' . esc_html($path), E_USER_WARNING); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- must be reported like any other wrapper error
            }

            return false;
        }

        $limit = (float) ($info['limit'] ?? 0);
        $undo = $limit > 0 ? $this->shorten($limit) : null;
        $limit = $undo ? $limit : 0.0;
        $t0 = microtime(true);
        self::native();

        try {
            $this->fh = is_resource($this->context) ? fopen($path, $mode, false, $this->context) : fopen($path, $mode);
        } finally {
            self::mine();

            if ($undo) {
                $undo();
            }
        }

        if ($info) {
            NIVAWPG_Engine::direct_done($info['id'], microtime(true) - $t0, $this->fh !== false, $limit);
        }

        return $this->fh !== false;
    }

    /** Sets a shorter time limit for the connection that is opened next; the returned function puts the earlier value back. Null = it does not wait longer anyway. */
    private function shorten(float $limit): ?\Closure {
        $context = $this->context;
        $own = is_resource($context) ? (stream_context_get_options($context)['http']['timeout'] ?? null) : null;

        if ($own !== null) { // The plugin's own limit goes before the one of PHP
            if ((float) $own <= $limit) {
                return null;
            }

            stream_context_set_option($context, 'http', 'timeout', $limit);

            return static function () use ($context, $own): void {
                stream_context_set_option($context, 'http', 'timeout', $own);
            };
        }

        $php = (string) ini_get('default_socket_timeout');

        if ((float) $php <= $limit || !function_exists('ini_set')) {
            return null;
        }

        ini_set('default_socket_timeout', (string) (int) ceil($limit)); // phpcs:ignore WordPress.PHP.IniSet -- only while this one connection is opened

        return static function () use ($php): void {
            ini_set('default_socket_timeout', $php); // phpcs:ignore WordPress.PHP.IniSet -- back to the value of the server
        };
    }

    public function stream_read($count) {
        return fread($this->fh, $count);
    }

    public function stream_write($data) {
        return fwrite($this->fh, $data);
    }

    public function stream_eof(): bool {
        return feof($this->fh);
    }

    public function stream_close(): void {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    public function stream_flush(): bool {
        return is_resource($this->fh) ? fflush($this->fh) : false;
    }

    public function stream_tell() {
        return ftell($this->fh);
    }

    public function stream_seek($offset, $whence): bool {
        return fseek($this->fh, $offset, $whence) === 0;
    }

    public function stream_stat() {
        return is_resource($this->fh) ? fstat($this->fh) : false;
    }

    public function stream_set_option($option, $arg1, $arg2): bool {
        if (!is_resource($this->fh)) {
            return false;
        }

        if ($option === STREAM_OPTION_BLOCKING) {
            return stream_set_blocking($this->fh, (bool) $arg1);
        }

        if ($option === STREAM_OPTION_READ_TIMEOUT) {
            return stream_set_timeout($this->fh, (int) $arg1, (int) $arg2);
        }

        return false;
    }

    public function url_stat($path, $flags) {
        return false; // file_exists('http://…') is always false in PHP
    }
}

// phpcs:enable WordPress.WP.AlternativeFunctions

/**
 * Static scan: it only reads files and neither runs nor blocks anything. The result is a possibility, not a connection that happened.
 * It works in short steps (the page asks for the next one), so a site with many plugins never runs into the time limit of the server.
 */
final class NIVAWPG_Scan {

    public const OPTION = 'nivawpg_scan';
    public const JOB = 'nivawpg_scan_job';

    private const MAX_FILE = 2097152; // 2 MB
    private const MAX_FILES = 40;
    private const SKIP_DIRS = ['node_modules', '.git', 'tests', 'test', 'languages'];

    private const CALLS = [
        'curl'  => '\b(?:curl_init|curl_exec|curl_multi_exec)\s*\(',
        'sock'  => '\b(?:fsockopen|pfsockopen|stream_socket_client)\s*\(',
        'fopen' => '\b(?:file_get_contents|fopen|readfile|copy|get_headers|simplexml_load_file)\s*\(\s*[\'"]https?:\/\/',
    ];

    /** @return array{time:int,partial:bool,files:int,plugins:array<string,array>} */
    public static function get(): array {
        $r = get_option(self::OPTION, []);

        return is_array($r) && isset($r['plugins']) ? $r : ['time' => 0, 'partial' => false, 'files' => 0, 'plugins' => []];
    }

    /** Is there a scan that was started but not finished? */
    public static function pending(): bool {
        return is_array(get_option(self::JOB, null));
    }

    /** Starts a new scan: a list of all plugins, mu-plugins and themes; their folders are then read step by step. */
    public static function start(): void {
        $stack = [];

        foreach ([WP_PLUGIN_DIR => '', WPMU_PLUGIN_DIR => 'mu:', get_theme_root() => 'theme:'] as $root => $prefix) {
            foreach (is_dir($root) ? (array) scandir($root) : [] as $name) {
                $name = (string) $name;
                $path = $root . '/' . $name;

                // Not this plugin itself, its loader and its server tools
                if ($name === '' || $name[0] === '.' || $name === 'index.php' || $name === basename(dirname(NIVAWPG_FILE)) || preg_match('/^niva-(?:wp-|http-)?guard/', $name)) {
                    continue;
                }

                if (is_dir($path) || substr($name, -4) === '.php') {
                    $stack[] = ['path' => $path, 'slug' => $prefix . preg_replace('/\.php$/', '', $name), 'top' => $path, 'from' => 0];
                }
            }
        }

        update_option(self::JOB, ['stack' => array_reverse($stack), 'total' => count($stack), 'files' => 0, 'plugins' => []], false);
    }

    /**
     * Continues the scan for a few seconds.
     *
     * @return array{done:bool,files:int,checked:int,total:int}
     */
    public static function step(float $seconds): array {
        $job = get_option(self::JOB, null);

        if (!is_array($job) || !isset($job['stack'])) {
            self::start();
            $job = get_option(self::JOB, []);
        }

        $end = microtime(true) + $seconds;

        while ($job['stack'] && microtime(true) < $end) {
            $item = array_pop($job['stack']);

            if (is_file($item['path'])) {
                self::scan_file($item['path'], $item['slug'], $job, false);
            } elseif (is_dir($item['path'])) {
                self::scan_dir($item, $job, $end);
            }
        }

        // Folders of one plugin follow each other on the list, so the entries that still wait are the ones that were not opened yet
        $left = count(array_filter($job['stack'], static fn($i) => $i['path'] === $i['top'] && $i['from'] === 0));
        $progress = ['done' => !$job['stack'], 'files' => $job['files'], 'checked' => $job['total'] - $left, 'total' => $job['total']];

        if ($job['stack']) {
            update_option(self::JOB, $job, false);

            return $progress;
        }

        // Finished: only plugins with findings, own code first
        uasort($job['plugins'], static fn($a, $b) => [$b['own_n'], $b['lib_n']] <=> [$a['own_n'], $a['lib_n']]);
        update_option(self::OPTION, ['time' => time(), 'partial' => false, 'files' => $job['files'], 'plugins' => $job['plugins']], false);
        delete_option(self::JOB);

        return $progress;
    }

    /** Reads the PHP files of one folder and puts its subfolders on the list. If the time is up, the folder goes back to continue from there. */
    private static function scan_dir(array $item, array &$job, float $end): void {
        $names = array_values((array) scandir($item['path']));
        $dirs = [];

        for ($i = $item['from'], $n = count($names); $i < $n; $i++) {
            $name = (string) $names[$i];
            $path = $item['path'] . '/' . $name;

            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }

            if (is_dir($path)) {
                if (!is_link($path) && !in_array($name, self::SKIP_DIRS, true)) {
                    $dirs[] = ['path' => $path, 'from' => 0] + $item;
                }

                continue;
            }

            if (strtolower(substr($name, -4)) !== '.php' || (int) filesize($path) > self::MAX_FILE) {
                continue;
            }

            // Bundled libraries (Composer, Guzzle, nusoap …) are counted apart from the plugin's own code
            $lib = (bool) preg_match('#/(?:vendor|vendor_prefixed|vendors|libs?|libraries|third[-_]?party|sdk)/|nusoap|guzzle|phpseclib|/requests/#i', substr($path, strlen($item['top'])));
            self::scan_file($path, $item['slug'], $job, $lib);

            if (microtime(true) > $end) {
                $dirs[] = ['from' => $i + 1] + $item;
                break;
            }
        }

        array_push($job['stack'], ...array_reverse($dirs));
    }

    private static function scan_file(string $file, string $slug, array &$job, bool $lib): void {
        $job['files']++;
        $code = NIVAWPG_Fs::get($file);

        // Most files contain none of these calls; one look at the whole file is much faster than going through its lines
        if ($code === '' || !preg_match('/' . implode('|', self::CALLS) . '/i', $code)) {
            return;
        }

        $lines = preg_split('/\R/', $code) ?: [];
        $hits = [];

        foreach ($lines as $i => $line) {
            if (self::is_comment($line)) {
                $lines[$i] = '';

                continue;
            }

            foreach (self::CALLS as $kind => $re) {
                if (preg_match('/' . $re . '/i', $line)) {
                    $hits[$kind][] = $i + 1;
                }
            }
        }

        if (!$hits) {
            return;
        }

        $e = $job['plugins'][$slug] ?? ['own_n' => 0, 'lib_n' => 0, 'kinds' => [], 'files' => []];
        $n = 0;

        foreach ($hits as $kind => $at) {
            $n += count($at);
            $e['kinds'][$kind] = true;
        }

        $e[$lib ? 'lib_n' : 'own_n'] += $n;

        if (count($e['files']) < self::MAX_FILES) {
            $rel = ltrim(str_replace(wp_normalize_path(WP_CONTENT_DIR), '', wp_normalize_path($file)), '/');
            $e['files'][] = ['f' => $rel, 'lib' => $lib, 'k' => array_map(static fn($at) => array_slice($at, 0, 4), $hits), 'n' => $n, 'h' => self::hosts(implode("\n", $lines))];
        }

        $job['plugins'][$slug] = $e;
    }

    private static function is_comment(string $line): bool {
        $t = ltrim($line);

        return $t === '' || $t[0] === '*' || $t[0] === '#' || strncmp($t, '//', 2) === 0 || strncmp($t, '/*', 2) === 0;
    }

    /** Fixed addresses and IPs written in the code (possible destinations, not connections that happened). */
    private static function hosts(string $code): array {
        $hosts = [];
        $found = [];

        if (preg_match_all('#https?://([a-z0-9][a-z0-9.-]*\.[a-z]{2,}|\d{1,3}(?:\.\d{1,3}){3})(?::\d+)?#i', $code, $m)) {
            $hosts = $m[1];
        }

        // A domain without http inside a quoted string (like 'api.mixpanel.com')
        if (preg_match_all('#[\'"]((?:[a-z0-9-]+\.)+(?:com|net|org|io|ir|co|ai|me|app|dev|cloud))(?::\d+)?(?:/[^\'"\s]*)?[\'"]#i', $code, $m)) {
            $hosts = array_merge($hosts, $m[1]);
        }

        foreach ($hosts as $h) {
            $h = strtolower($h);

            // Documentation and standards, not destinations
            if (!preg_match('#(^|\.)(w3\.org|php\.net|example\.(com|org)|schemas?\.|xmlsoap\.org|xmlns|apache\.org|gnu\.org|github\.com|wordpress\.org|localhost|127\.0\.0\.1|0\.0\.0\.0)$#', $h) && strpos($h, 'schemas.') !== 0) {
                $found[$h] = true;
            }
        }

        return array_slice(array_keys($found), 0, 10);
    }
}
