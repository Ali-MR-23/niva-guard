<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The report of the connections seen, in two small tables of its own: one row per address, and one row per day with the totals. Every request only
 * adds its own numbers, so nothing is lost when several requests finish at the same moment and no large option is rewritten.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- the plugin's own table; its name comes from $wpdb->prefix, every value is prepared, and the numbers must be live (no cache)
final class NIVAWPG_Report {

    /** Structure version of the tables. */
    private const DB = 2;

    public const MAX_ROWS = 500;

    /** Different addresses kept per plugin and host; further ones are merged into a more general address. */
    private const PER_HOST = 40;

    /** Who waited for a connection: a visitor of the site, somebody in the dashboard, or nobody (cron and other background work). */
    public const WHO = ['visit', 'admin', 'cron'];

    /** One row in PHP. "m" and "m_t" are the number and duration of the connections that were really measured: what an address usually takes. */
    private const EMPTY_ROW = [
        'plugin' => '', 'host' => '', 'path' => '', 'method' => 'GET', 'ctx' => '', 'status' => '', 'count' => 0, 'blocked' => 0, 'cached' => 0, 'brk' => 0, 'errors' => 0, 'total' => 0.0, 'max' => 0.0, 'last' => 0,
        'visit' => 0, 'visit_t' => 0.0, 'admin' => 0, 'admin_t' => 0.0, 'cron' => 0, 'cron_t' => 0.0, 'm' => 0, 'm_t' => 0.0, 'cut' => 0, 'cut_t' => 0.0, 'blind' => 0, 'saved' => 0.0,
    ];

    /** Columns that are added up: key in PHP => column. */
    private const SUMS = [
        'count' => 'hits', 'blocked' => 'blocked', 'cached' => 'cached', 'brk' => 'skipped', 'errors' => 'errors', 'total' => 'total', 'visit' => 'visit_n', 'visit_t' => 'visit_t', 'admin' => 'admin_n', 'admin_t' => 'admin_t',
        'cron' => 'cron_n', 'cron_t' => 'cron_t', 'm' => 'known_n', 'm_t' => 'known_t', 'cut' => 'cut', 'saved' => 'saved',
    ];

    /** Columns of the table of addresses. */
    private const SEEN = [
        'id'       => 'char(32) NOT NULL',
        'plugin'   => "varchar(100) NOT NULL DEFAULT ''",
        'host'     => "varchar(190) NOT NULL DEFAULT ''",
        'path'     => 'text NOT NULL',
        'method'   => "varchar(12) NOT NULL DEFAULT ''",
        'ctx'      => "varchar(10) NOT NULL DEFAULT ''",
        'status'   => "varchar(10) NOT NULL DEFAULT ''",
        'hits'     => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'blocked'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'cached'   => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'skipped'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'errors'   => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'total'    => 'double NOT NULL DEFAULT 0',
        'longest'  => 'double NOT NULL DEFAULT 0',
        'last_at'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'visit_n'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'visit_t'  => 'double NOT NULL DEFAULT 0',
        'admin_n'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'admin_t'  => 'double NOT NULL DEFAULT 0',
        'cron_n'   => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'cron_t'   => 'double NOT NULL DEFAULT 0',
        'known_n'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'known_t'  => 'double NOT NULL DEFAULT 0',
        'cut'      => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'saved'    => 'double NOT NULL DEFAULT 0',
    ];

    /** Columns of the table of days; day 0 holds what was recorded before this table existed. */
    private const DAYS = [
        'day'    => 'int(10) unsigned NOT NULL',
        'who'    => "varchar(5) NOT NULL DEFAULT ''",
        'hits'   => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'avoided' => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'cut'    => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'blind'  => 'bigint(20) unsigned NOT NULL DEFAULT 0',
        'total'  => 'double NOT NULL DEFAULT 0',
        'saved'  => 'double NOT NULL DEFAULT 0',
    ];

    public static function table(): string {
        global $wpdb;

        return $wpdb->prefix . 'nivawpg_seen';
    }

    public static function days_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'nivawpg_days';
    }

    /** Did creating the table fail (a database user without the CREATE permission)? */
    public static function failed(): bool {
        return (int) NIVAWPG_Settings::state('db', 0) < 0;
    }

    /** Are the tables there? They are created on first use (also after an update, or on a new site of a network). */
    private static function ready(): bool {
        $db = (int) NIVAWPG_Settings::state('db', 0);

        if ($db === self::DB) {
            return true;
        }

        // Creating it failed before: try again after a day, not on every request
        return $db < 0 && time() + $db < DAY_IN_SECONDS ? false : self::install();
    }

    public static function install(): bool {
        global $wpdb;

        $suppress = $wpdb->suppress_errors();
        $ok = self::build(self::table(), self::SEEN, 'PRIMARY KEY  (id), KEY host (host(100))');
        $days = self::build(self::days_table(), self::DAYS, 'PRIMARY KEY  (day, who)');
        $wpdb->suppress_errors($suppress);

        // Written by one request only (the state is set right after it), so nothing is counted twice
        $first = $ok && $days && (int) NIVAWPG_Settings::state('db', 0) !== self::DB;
        NIVAWPG_Settings::set_state(['db' => $ok && $days ? self::DB : -time()]);

        if ($first) {
            self::import_old();
            self::adopt();
        }

        return $ok && $days;
    }

    /** Creates a table, or adds the columns an older version of it does not have. */
    private static function build(string $table, array $columns, string $keys): bool {
        global $wpdb;

        $define = static fn(array $names): array => array_map(static fn($c) => $c . ' ' . $columns[$c], $names);
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$table} (" . implode(', ', $define(array_keys($columns))) . ", {$keys}) {$wpdb->get_charset_collate()}");
        $missing = static fn(): array => array_values(array_diff(array_keys($columns), array_map('strtolower', (array) $wpdb->get_col("SHOW COLUMNS FROM {$table}"))));
        $add = $missing();

        if ($add && count($add) < count($columns)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN " . implode(', ADD COLUMN ', $define($add)));
            $add = $missing();
        }

        return !$add;
    }

    /** Rows recorded before the usual duration of an address and the daily totals were kept: both are worked out from what is there. */
    private static function adopt(): void {
        global $wpdb;

        $wpdb->query('UPDATE ' . self::table() . ' SET known_n = GREATEST(0, CAST(hits AS SIGNED) - CAST(blocked + cached + skipped AS SIGNED)), known_t = total WHERE known_n = 0 AND total > 0');
        $wpdb->query('INSERT IGNORE INTO ' . self::days_table() . " (day, who, hits, avoided, total) SELECT 0, '', SUM(hits), SUM(blocked + cached + skipped), SUM(total) FROM " . self::table() . ' HAVING SUM(hits) > 0');
    }

    /** Versions before 2.6.6 kept the report in one option; keys and tokens inside the old addresses are hidden on the way. */
    private static function import_old(): void {
        $old = get_option('nivawpg_seen', null);

        // delete_option() succeeds in one request only, so nothing is imported twice
        if ($old === null || !delete_option('nivawpg_seen') || !is_array($old)) {
            return;
        }

        $rows = [];

        foreach ($old as $e) {
            if (is_array($e) && !empty($e['host']) && is_string($e['host'])) {
                $e = array_merge(self::EMPTY_ROW, array_intersect_key($e, self::EMPTY_ROW));
                $e['path'] = NIVAWPG_Rules::mask((string) $e['path']);
                self::merge($rows, $e);
            }
        }

        self::write(self::limit($rows, array_keys($rows)));
    }

    public static function id(string $plugin, string $hostpath): string {
        return md5($plugin . '|' . $hostpath);
    }

    /** Adds one row to a list keyed by id. */
    private static function merge(array &$rows, array $e): void {
        $id = self::id($e['plugin'], $e['host'] . $e['path']);

        if (!isset($rows[$id])) {
            $rows[$id] = $e;

            return;
        }

        foreach (array_keys(self::SUMS) as $k) {
            $rows[$id][$k] += $e[$k];
        }

        $rows[$id]['max'] = max($rows[$id]['max'], $e['max']);

        if ($e['last'] >= $rows[$id]['last']) {
            $rows[$id]['last'] = $e['last'];
            $rows[$id]['ctx'] = $e['ctx'];
            $rows[$id]['status'] = $e['status'] !== '' ? $e['status'] : $rows[$id]['status'];
        }
    }

    /**
     * Adds the connections of this request to the report.
     *
     * @param array<string,array> $buffer id => row
     * @return array<string,array> The rows that were not known before.
     */
    public static function add(array $buffer): array {
        global $wpdb;

        if (!$buffer || !self::ready()) {
            return [];
        }

        foreach ($buffer as $id => $e) {
            $buffer[$id] = array_merge(self::EMPTY_ROW, $e);
        }

        $suppress = $wpdb->suppress_errors();
        $known = self::known($buffer);

        // A table is gone (for example the database was restored without it): create it again
        if ($wpdb->last_error !== '' && !self::install()) {
            $wpdb->suppress_errors($suppress);

            return [];
        }

        $buffer = self::estimate($buffer, $known);
        $fresh = array_keys(array_diff_key($buffer, array_filter($known, static fn($k) => $k['own'])));
        $rows = $fresh ? self::limit($buffer, $fresh) : $buffer;

        if (array_diff_key($rows, $buffer)) {
            $known = self::known($rows); // Some addresses were merged into a more general one, which may be known already
        }

        self::write($rows);
        self::write_days($buffer);

        if ($fresh) {
            self::trim();
        }

        $wpdb->suppress_errors($suppress);

        return array_diff_key($rows, array_filter($known, static fn($k) => $k['own'] && $k['hits'] > 0));
    }

    /**
     * What is known about these addresses, and about the hosts of connections that were avoided or cut short.
     *
     * @return array<string,array{own:bool,host:string,hits:int,n:int,t:float}> own = one of these addresses; n and t = measured connections and their duration
     */
    private static function known(array $rows): array {
        global $wpdb;

        $ids = array_map('strval', array_keys($rows));
        $hosts = array_values(array_unique(array_column(array_filter($rows, static fn($e) => $e['blocked'] || $e['cached'] || $e['brk'] || $e['cut']), 'host')));
        $list = static fn(array $a): string => implode(',', array_fill(0, count($a), '%s'));
        $sql = 'SELECT id, host, hits, known_n, known_t FROM ' . self::table() . ' WHERE id IN (' . $list($ids) . ')' . ($hosts ? ' OR host IN (' . $list($hosts) . ')' : '');
        $out = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, array_merge($ids, $hosts)), ARRAY_A) as $r) {
            $out[$r['id']] = ['own' => isset($rows[$r['id']]), 'host' => (string) $r['host'], 'hits' => (int) $r['hits'], 'n' => (int) $r['known_n'], 't' => (float) $r['known_t']];
        }

        return $out;
    }

    /**
     * Time that was not spent waiting: every connection that was avoided counts with the time its address usually took on this site (or, if the
     * address was never measured, the other addresses of the same host). Without any measurement nothing is claimed; such connections are only counted.
     */
    private static function estimate(array $rows, array $known): array {
        $host = [];

        foreach ($known as $k) {
            $host[$k['host']] = $host[$k['host']] ?? ['n' => 0, 't' => 0.0];
            $host[$k['host']]['n'] += $k['n'];
            $host[$k['host']]['t'] += $k['t'];
        }

        foreach ($rows as $id => $e) {
            $avoided = $e['blocked'] + $e['cached'] + $e['brk'];

            if (!$avoided && !$e['cut']) {
                continue;
            }

            $from = !empty($known[$id]['n']) ? $known[$id] : ($host[$e['host']] ?? ['n' => 0, 't' => 0.0]);

            if (!$from['n']) {
                $rows[$id]['blind'] = $avoided;
                continue;
            }

            $usual = $from['t'] / $from['n'];
            $rows[$id]['saved'] = $avoided * $usual + max(0.0, $e['cut'] * $usual - $e['cut_t']);
        }

        return $rows;
    }

    /** Merges new addresses into more general ones when a plugin already has many different addresses on the same host. */
    private static function limit(array $rows, array $fresh): array {
        global $wpdb;

        $count = [];
        $hosts = array_values(array_unique(array_column(array_intersect_key($rows, array_flip($fresh)), 'host')));

        foreach (array_chunk($hosts, 100) as $some) {
            $in = implode(',', array_fill(0, count($some), '%s'));

            foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT plugin, host, COUNT(*) AS n FROM ' . self::table() . " WHERE host IN ({$in}) GROUP BY plugin, host", $some), ARRAY_A) as $r) {
                $count[$r['plugin'] . '|' . $r['host']] = (int) $r['n'];
            }
        }

        $out = [];
        $is_fresh = array_flip($fresh);

        foreach ($rows as $id => $e) {
            if (isset($is_fresh[$id])) {
                $key = $e['plugin'] . '|' . $e['host'];
                $n = $count[$key] ?? 0;

                if ($n >= self::PER_HOST) {
                    $e['path'] = $n >= 2 * self::PER_HOST ? '/{id}' : NIVAWPG_Rules::widen($e['path']);
                }

                $new = self::id($e['plugin'], $e['host'] . $e['path']);
                $count[$key] = $n + (isset($out[$new]) ? 0 : 1);
            }

            self::merge($out, $e);
        }

        return $out;
    }

    private static function write(array $rows): void {
        global $wpdb;

        $types = array_map(static fn($k) => is_float(self::EMPTY_ROW[$k]) ? '%f' : '%d', array_keys(self::SUMS));
        $row = '(%s,%s,%s,%s,%s,%s,%s,%f,%d,' . implode(',', $types) . ')';

        foreach (array_chunk($rows, 50, true) as $chunk) {
            $args = [];

            foreach ($chunk as $id => $e) {
                array_push($args, (string) $id, mb_substr((string) $e['plugin'], 0, 100), mb_substr((string) $e['host'], 0, 190), (string) $e['path'], substr((string) $e['method'], 0, 12), substr((string) $e['ctx'], 0, 10), substr((string) $e['status'], 0, 10), (float) $e['max'], (int) $e['last']);

                foreach (array_keys(self::SUMS) as $k) {
                    $args[] = $e[$k];
                }
            }

            $wpdb->query($wpdb->prepare(
                'INSERT INTO ' . self::table() . ' (id, plugin, host, path, method, ctx, status, longest, last_at, ' . implode(', ', self::SUMS) . ') VALUES ' . implode(',', array_fill(0, count($chunk), $row))
                . ' ON DUPLICATE KEY UPDATE ' . self::add_up(self::SUMS) . ", longest = GREATEST(longest, VALUES(longest)), status = IF(VALUES(status) = '', status, VALUES(status)), ctx = VALUES(ctx), last_at = GREATEST(last_at, VALUES(last_at))",
                $args
            ));
        }
    }

    /** "hits = hits + VALUES(hits), …" */
    private static function add_up(array $columns): string {
        return implode(', ', array_map(static fn($c) => "{$c} = {$c} + VALUES({$c})", $columns));
    }

    /** Adds the connections of this request to the totals of today. */
    private static function write_days(array $rows): void {
        global $wpdb;

        $sum = [];

        foreach ($rows as $e) {
            foreach (self::WHO as $who) {
                if ($e[$who]) {
                    $sum[$who] = $sum[$who] ?? ['hits' => 0, 'avoided' => 0, 'cut' => 0, 'blind' => 0, 'total' => 0.0, 'saved' => 0.0];
                    $sum[$who]['hits'] += $e['count'];
                    $sum[$who]['avoided'] += $e['blocked'] + $e['cached'] + $e['brk'];

                    foreach (['cut', 'blind', 'total', 'saved'] as $k) {
                        $sum[$who][$k] += $e[$k];
                    }

                    break; // One request has one kind of visitor
                }
            }
        }

        foreach ($sum as $who => $n) {
            $sql = $wpdb->prepare(
                'INSERT INTO ' . self::days_table() . ' (day, who, ' . implode(', ', array_keys($n)) . ') VALUES (%d,%s,%d,%d,%d,%d,%f,%f) ON DUPLICATE KEY UPDATE ' . self::add_up(array_keys($n)),
                array_merge([(int) wp_date('Ymd'), $who], array_values($n))
            );

            if ($wpdb->query($sql) === false && self::install()) {
                $wpdb->query($sql); // The table was gone
            }
        }
    }

    /** Keeps the table small: rows not seen for a month go first, then the ones that cost the least time. */
    private static function trim(): void {
        global $wpdb;

        $over = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table()) - self::MAX_ROWS;

        if ($over <= 0) {
            return;
        }

        $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . self::table() . ' ORDER BY (last_at < %d) DESC, total ASC, last_at ASC LIMIT %d', time() - MONTH_IN_SECONDS, $over + (int) (self::MAX_ROWS / 10)));

        if ($ids) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '%s')) . ')', $ids));
        }
    }

    /** @return array<string,array> The report, the addresses that cost the most time first; keys: see EMPTY_ROW. */
    public static function rows(): array {
        global $wpdb;

        if (!self::ready()) {
            return [];
        }

        $suppress = $wpdb->suppress_errors();
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE hits > 0 ORDER BY total DESC, hits DESC LIMIT %d', self::MAX_ROWS), ARRAY_A);
        $wpdb->suppress_errors($suppress);
        $out = [];

        foreach ($rows as $r) {
            $e = ['plugin' => (string) $r['plugin'], 'host' => (string) $r['host'], 'path' => (string) $r['path'], 'method' => (string) $r['method'], 'ctx' => (string) $r['ctx'], 'status' => (string) $r['status'], 'max' => (float) $r['longest'], 'last' => (int) $r['last_at']];

            foreach (self::SUMS as $k => $column) {
                $e[$k] = is_float(self::EMPTY_ROW[$k]) ? (float) $r[$column] : (int) $r[$column];
            }

            $out[$r['id']] = $e;
        }

        return $out;
    }

    /** @return array<string,string[]> host => the plugins and themes that connect to it */
    public static function users(array $hosts): array {
        global $wpdb;

        if (!$hosts || !self::ready()) {
            return [];
        }

        $out = [];
        $sql = 'SELECT host, plugin FROM ' . self::table() . ' WHERE host IN (' . implode(',', array_fill(0, count($hosts), '%s')) . ') GROUP BY host, plugin ORDER BY SUM(hits) DESC';

        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, array_values($hosts)), ARRAY_A) as $r) {
            $out[$r['host']][] = (string) $r['plugin'];
        }

        return $out;
    }

    /**
     * The totals since the report was last cleared.
     *
     * @return array{since:int,sum:array<string,int|float>,who:array<string,array<string,int|float>>,days:array<int,array{total:float,saved:float}>} since = first day (Ymd, 0 = none yet)
     */
    public static function totals(): array {
        global $wpdb;

        $zero = ['hits' => 0, 'avoided' => 0, 'cut' => 0, 'blind' => 0, 'total' => 0.0, 'saved' => 0.0];
        $out = ['since' => 0, 'sum' => $zero, 'who' => array_fill_keys(self::WHO, $zero), 'days' => []];

        if (!self::ready()) {
            return $out;
        }

        $suppress = $wpdb->suppress_errors();
        $rows = (array) $wpdb->get_results('SELECT * FROM ' . self::days_table() . ' ORDER BY day', ARRAY_A);
        $wpdb->suppress_errors($suppress);

        foreach ($rows as $r) {
            $day = (int) $r['day'];
            $who = (string) $r['who'];

            foreach ($zero as $k => $type) {
                $n = is_float($type) ? (float) $r[$k] : (int) $r[$k];
                $out['sum'][$k] += $n;

                if (isset($out['who'][$who])) {
                    $out['who'][$who][$k] += $n;
                }
            }

            if ($day) {
                $out['since'] = $out['since'] ?: $day;
                $out['days'][$day]['total'] = ($out['days'][$day]['total'] ?? 0.0) + (float) $r['total'];
                $out['days'][$day]['saved'] = ($out['days'][$day]['saved'] ?? 0.0) + (float) $r['saved'];
            }
        }

        return $out;
    }

    /** Starts from zero. How long an address usually takes is remembered: without it, the time saved by its block could not be worked out any more. */
    public static function clear(): void {
        global $wpdb;

        if (self::ready()) {
            $zero = array_diff(self::SUMS, ['known_n', 'known_t']);
            $wpdb->query('DELETE FROM ' . self::table() . ' WHERE known_n = 0');
            $wpdb->query('UPDATE ' . self::table() . ' SET longest = 0, ' . implode(', ', array_map(static fn($c) => $c . ' = 0', $zero)));
            $wpdb->query('DELETE FROM ' . self::days_table());
        }
    }

    public static function drop(): void {
        global $wpdb;

        $wpdb->query('DROP TABLE IF EXISTS ' . self::table());
        $wpdb->query('DROP TABLE IF EXISTS ' . self::days_table());
    }

    /** Plain-text summary to copy and send. */
    public static function text(array $rows): string {
        $sum = array_intersect_key(self::EMPTY_ROW, self::SUMS);
        $plugins = [];

        foreach ($rows as $e) {
            foreach (array_keys($sum) as $k) {
                $sum[$k] += $e[$k];
            }

            $plugins[$e['plugin']] = ($plugins[$e['plugin']] ?? 0.0) + $e['total'];
        }

        arsort($plugins);
        $lines = [__('NIVA Guard — connection report', 'niva-guard')];
        $lines[] = sprintf(/* translators: 1: site URL, 2: date and time, 3: plugin version */ __('Site: %1$s | Date: %2$s UTC | Version: %3$s', 'niva-guard'), home_url(), gmdate('Y-m-d H:i'), NIVAWPG_VERSION);

        if (!$rows) {
            $lines[] = __('No connection has been recorded yet.', 'niva-guard');

            return implode("\n", $lines);
        }

        $lines[] = sprintf(/* translators: 1: number of connections, 2: number of addresses, 3: total wait in seconds, 4: errors */ __('Connections: %1$d | Addresses: %2$d | Total wait: %3$.1f s | Errors / no response: %4$d', 'niva-guard'), $sum['count'], count($rows), $sum['total'], $sum['errors']);
        $lines[] = sprintf(/* translators: 1: seconds visitors waited, 2: seconds in the dashboard, 3: seconds in background tasks */ __('Who waited: visitors %1$.1f s | dashboard %2$.1f s | background %3$.1f s', 'niva-guard'), $sum['visit_t'], $sum['admin_t'], $sum['cron_t']);
        $lines[] = sprintf(/* translators: 1: number of connections, 2: estimated seconds */ __('Avoided connections: %1$d | Time saved (estimate): %2$.1f s', 'niva-guard'), $sum['blocked'] + $sum['cached'] + $sum['brk'], $sum['saved']);
        $lines[] = '';
        $lines[] = __('— By plugin (total wait time):', 'niva-guard');

        foreach (array_slice($plugins, 0, 12, true) as $p => $t) {
            $lines[] = sprintf('  %-34s %.1f s', $p, $t);
        }

        $lines[] = '';
        $lines[] = __('— Slowest addresses:', 'niva-guard');

        foreach (array_slice($rows, 0, 20) as $e) {
            $lines[] = sprintf(/* translators: 1: address, 2: number of requests, 3: total seconds, 4: longest seconds, 5: errors, 6: plugin */ __('  %1$-60s  %2$d times  total %3$.1fs  max %4$.1fs  errors:%5$d  [%6$s]', 'niva-guard'), $e['host'] . $e['path'], $e['count'], $e['total'], $e['max'], $e['errors'], $e['plugin']);
        }

        return implode("\n", $lines);
    }
}
