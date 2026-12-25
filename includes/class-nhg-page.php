<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Draws Settings → NIVA Guard. Saving and the other actions are in NIVAWPG_Admin.
 */
final class NIVAWPG_Page {

    private const FA_DIGITS = ['0' => "\u{06F0}", '1' => "\u{06F1}", '2' => "\u{06F2}", '3' => "\u{06F3}", '4' => "\u{06F4}", '5' => "\u{06F5}", '6' => "\u{06F6}", '7' => "\u{06F7}", '8' => "\u{06F8}", '9' => "\u{06F9}"];

    /** Kinds of direct connections found by the code scan. */
    private const KINDS = ['curl' => 'curl', 'sock' => 'socket', 'fopen' => 'file_get_contents / fopen'];

    /** @var array<string,mixed> Settings */
    private static array $s = [];

    /** @var array<string,array> Report, slowest address first */
    private static array $rows = [];

    /** @var array<string,mixed> Totals of the report, see NIVAWPG_Report::totals() */
    private static array $totals = [];

    /** @var array<string,string> Active plugins: slug => name */
    private static array $active = [];

    public static function render(): void {
        self::$s = NIVAWPG_Settings::get();
        self::$rows = NIVAWPG_Report::rows();
        self::$totals = NIVAWPG_Report::totals();
        self::$active = self::active_plugins();
        $items = self::items();
        $sum = self::$totals['sum'];

        $tabs = [
            'overview' => [__('Overview', 'niva-guard'), null],
            'links'    => [__('Connections', 'niva-guard'), count(array_filter(array_column($items, 'rel')))],
            'dash'     => [__('Dashboard', 'niva-guard'), null],
            'server'   => [__('Server and 404', 'niva-guard'), null],
            'more'     => [__('Advanced', 'niva-guard'), null],
        ];
        ?>
        <div class="wrap nhg">
            <noscript><style>.nhg .nhg-panel{display:block;margin-top:24px}.nhg .nhg-tabs,.nhg .nhg-tools{display:none}.nhg .nhg-try[hidden]{display:flex}</style></noscript>
            <div class="nhg-top">
                <h1>NIVA Guard <span class="nhg-pill<?php echo self::$s['enabled'] ? '' : ' off'; ?>"><?php echo self::$s['enabled'] ? esc_html__('Active', 'niva-guard') : esc_html__('Inactive', 'niva-guard'); ?></span></h1>
                <dl class="nhg-sum">
                    <div><dt><?php esc_html_e('Connections recorded', 'niva-guard'); ?></dt><dd><?php echo esc_html(self::num($sum['hits'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Total wait', 'niva-guard'); ?></dt><dd><?php echo esc_html(self::time($sum['total'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Avoided', 'niva-guard'); ?></dt><dd><?php echo esc_html(self::num($sum['avoided'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Time saved', 'niva-guard'); ?></dt><dd><?php echo esc_html(self::time($sum['saved'])); ?></dd></div>
                </dl>
            </div>
            <hr class="wp-header-end">
            <?php self::messages(); ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="nhg-form" autocomplete="off">
                <input type="hidden" name="action" value="nivawpg_save">
                <input type="hidden" name="nhg_tab" id="nhg-tab-field" value="overview">
                <?php wp_nonce_field('nivawpg_save'); ?>

                <div class="nhg-tabs" role="tablist" aria-label="NIVA Guard">
                    <?php foreach ($tabs as $id => $tab) : ?>
                        <button type="button" class="nhg-tab<?php echo $id === 'overview' ? ' on' : ''; ?>" role="tab" id="nhg-tab-<?php echo esc_attr($id); ?>" aria-controls="nhg-p-<?php echo esc_attr($id); ?>" aria-selected="<?php echo $id === 'overview' ? 'true' : 'false'; ?>"<?php echo $id === 'overview' ? '' : ' tabindex="-1"'; ?> data-tab="<?php echo esc_attr($id); ?>"><?php echo esc_html($tab[0]); ?><?php if ($tab[1] !== null) : ?> <em><?php echo esc_html(self::num($tab[1])); ?></em><?php endif; ?></button>
                    <?php endforeach; ?>
                </div>

                <?php foreach (array_keys($tabs) as $id) : ?>
                    <section class="nhg-panel<?php echo $id === 'overview' ? ' on' : ''; ?>" role="tabpanel" id="nhg-p-<?php echo esc_attr($id); ?>" aria-labelledby="nhg-tab-<?php echo esc_attr($id); ?>">
                        <?php
                        if ($id === 'overview') {
                            self::overview();
                        } elseif ($id === 'links') {
                            self::links($items);
                        } elseif ($id === 'dash') {
                            self::dash();
                        } elseif ($id === 'server') {
                            self::server();
                        } else {
                            self::more();
                        }
                        ?>
                    </section>
                <?php endforeach; ?>

                <div class="nhg-save">
                    <?php submit_button(__('Save settings', 'niva-guard'), 'primary', 'submit', false); ?>
                    <span class="nhg-dirty" id="nhg-dirty" role="status"><?php esc_html_e('No changes made', 'niva-guard'); ?></span>
                    <label class="nhg-try" id="nhg-try" hidden><span><?php esc_html_e('New blocks', 'niva-guard'); ?></span>
                        <select name="nhg[trial_hours]">
                            <option value="0"><?php esc_html_e('stay until I open them', 'niva-guard'); ?></option>
                            <?php foreach ([1 => __('on trial for 1 hour', 'niva-guard'), 24 => __('on trial for 1 day', 'niva-guard'), 72 => __('on trial for 3 days', 'niva-guard'), 168 => __('on trial for 1 week', 'niva-guard')] as $h => $label) : ?>
                                <option value="<?php echo (int) $h; ?>"><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
            </form>

            <?php foreach (['clear', 'purge', 'brk_reset', 'scan', 'trial'] as $action) : // Buttons inside the settings form belong to these forms ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="nhg-do-<?php echo esc_attr($action); ?>" hidden>
                    <input type="hidden" name="action" value="nivawpg_<?php echo esc_attr($action); ?>">
                    <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('nivawpg_' . $action)); ?>">
                </form>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /* ───────────── Overview ───────────── */

    private static function overview(): void {
        // As long as nothing was avoided, the question is where the time goes; after that, what the settings bring
        if (self::$totals['sum']['avoided'] || self::$totals['sum']['cut']) {
            self::saved();
            self::breakdown();
        } else {
            self::breakdown();
            self::saved();
        }
        ?>
        <div class="nhg-card">
            <?php self::head(__('General status', 'niva-guard'), __('The master switch turns all blocking and modules on or off at once.', 'niva-guard')); ?>
            <div class="nhg-body">
                <div class="nhg-opts">
                    <?php
                    self::option('enabled', __('Plugin enabled', 'niva-guard'), __('Off = no connection is touched.', 'niva-guard'));
                    self::option('log', __('Log connections', 'niva-guard'), __('A timed report, in a txt file and in the database.', 'niva-guard'));
                    self::option('warn', __('Warn me in the dashboard', 'niva-guard'), __('When the scheduled tasks stop running, or while the circuit breaker skips a server.', 'niva-guard'));
                    ?>
                </div>
                <p class="nhg-hint"><?php
                    self::html(sprintf(
                        /* translators: 1: blocked count, 2: cached count, 3: offline plugins count, 4: number of servers with a time limit */
                        __('Status summary: <b>%1$s</b> blocked, <b>%2$s</b> cached, <b>%3$s</b> plugins offline, <b>%4$s</b> servers with a time limit.', 'niva-guard'),
                        self::num(count(array_filter((array) self::$s['block'])) + count((array) self::$s['custom'])),
                        self::num(count(array_filter((array) self::$s['cache'])) + count((array) self::$s['custom_cache'])),
                        self::num(count((array) self::$s['offline'])),
                        self::num(count((array) self::$s['limits']))
                    ));
                ?></p>
            </div>
        </div>
        <?php
    }

    /** @return array<string,string> Who waited for a connection */
    private static function groups(): array {
        return ['visit' => __('Visitors', 'niva-guard'), 'admin' => __('Dashboard', 'niva-guard'), 'cron' => __('Background', 'niva-guard')];
    }

    /** Time saved: a comparison without and with this plugin, and the last days. */
    private static function saved(): void {
        $sum = self::$totals['sum'];
        $days = self::$totals['days'];
        $with = array_sum(array_column($days, 'total'));
        $without = $with + array_sum(array_column($days, 'saved'));
        ?>
        <div class="nhg-card">
            <?php self::head(__('Time saved', 'niva-guard'), __('An estimate: every connection that was blocked, answered from the cache, skipped or cut short counts with the time its address usually took on this site.', 'niva-guard')); ?>
            <div class="nhg-body">
                <?php if (!$sum['avoided'] && !$sum['cut']) : ?>
                    <p class="nhg-empty"><?php esc_html_e('Nothing has been saved yet. Block, cache or limit the addresses that cost the most time; from then on the time saved is counted here.', 'niva-guard'); ?></p>
                <?php else : ?>
                    <div class="nhg-two nhg-saved">
                        <div>
                            <p class="nhg-hero"><b><span aria-hidden="true">≈</span> <?php echo esc_html(self::time($sum['saved'])); ?></b> <span><?php echo esc_html(self::$totals['since'] ? sprintf(/* translators: %s: date */ __('less waiting since %s', 'niva-guard'), self::day(self::$totals['since'])) : __('less waiting', 'niva-guard')); ?></span></p>
                            <?php if ($without > $with) : ?>
                                <dl class="nhg-compare">
                                    <div><dt><?php esc_html_e('Without NIVA Guard', 'niva-guard'); ?></dt><dd><span class="nhg-bar"><i class="wait" style="width:<?php echo esc_attr(self::share($with, $without)); ?>"></i><i class="saved" style="width:<?php echo esc_attr(self::share($without - $with, $without)); ?>"></i></span><b><?php echo esc_html(self::time($without)); ?></b></dd></div>
                                    <div><dt><?php esc_html_e('With NIVA Guard', 'niva-guard'); ?></dt><dd><span class="nhg-bar"><i class="wait" style="width:<?php echo esc_attr(self::share($with, $without)); ?>"></i></span><b><?php echo esc_html(self::time($with)); ?></b></dd></div>
                                </dl>
                            <?php endif; ?>
                            <p class="nhg-hint"><?php
                                $parts = [];

                                foreach (self::groups() as $who => $label) {
                                    if (self::$totals['who'][$who]['saved'] > 0) {
                                        $parts[] = $label . ' ' . self::time(self::$totals['who'][$who]['saved']);
                                    }
                                }

                                $notes = array_filter([
                                    $parts ? sprintf(/* translators: %s: list such as Visitors 5 min, Dashboard 12 min */ __('Saved for: %s.', 'niva-guard'), implode(wp_get_list_item_separator(), $parts)) : '',
                                    $sum['avoided'] ? sprintf(/* translators: %s: number of connections */ __('Connections avoided: %s.', 'niva-guard'), self::num($sum['avoided'])) : '',
                                    $sum['cut'] ? sprintf(/* translators: %s: number of connections */ __('Cut short by a time limit: %s.', 'niva-guard'), self::num($sum['cut'])) : '',
                                    $sum['blind'] ? sprintf(/* translators: %s: number of connections */ __('For %s of them there was no earlier measurement, so their time is not included.', 'niva-guard'), self::num($sum['blind'])) : '',
                                ]);
                                echo esc_html(implode(' ', $notes));
                            ?></p>
                        </div>
                        <?php if (count($days) > 1) { self::days($days); } ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /** Waited and saved time per day, as columns and as a table. */
    private static function days(array $days): void {
        $today = new \DateTimeImmutable('today', wp_timezone());
        $length = max(7, min(30, 1 + (int) $today->diff(\DateTimeImmutable::createFromFormat('!Ymd', (string) self::$totals['since'], wp_timezone()) ?: $today)->days));
        $list = [];

        for ($i = $length - 1; $i >= 0; $i--) {
            $day = (int) $today->modify("-{$i} days")->format('Ymd');
            $list[$day] = $days[$day] ?? ['total' => 0.0, 'saved' => 0.0];
        }

        $top = max(0.001, max(array_map(static fn($d) => $d['total'] + $d['saved'], $list)));
        ?>
        <div class="nhg-days">
            <h3><?php echo esc_html(sprintf(/* translators: %s: number of days */ __('Last %s days', 'niva-guard'), self::num($length))); ?></h3>
            <p class="nhg-key"><span><i class="saved"></i><?php esc_html_e('Saved', 'niva-guard'); ?></span><span><i class="wait"></i><?php esc_html_e('Waited', 'niva-guard'); ?></span></p>
            <div class="nhg-plot" aria-hidden="true">
                <span class="nhg-plot-top"><?php echo esc_html(self::time($top)); ?></span>
                <ul>
                    <?php foreach ($list as $day => $d) : ?>
                        <li data-tip="<?php echo esc_attr(self::day($day) . "\n" . sprintf(/* translators: %s: time */ __('Saved: %s', 'niva-guard'), self::time($d['saved'])) . "\n" . sprintf(/* translators: %s: time */ __('Waited: %s', 'niva-guard'), self::time($d['total']))); ?>"><?php foreach (['saved' => 'saved', 'total' => 'wait'] as $k => $class) : if ($d[$k] > 0) : ?><i class="<?php echo esc_attr($class); ?>" style="height:<?php echo esc_attr(self::share($d[$k], $top)); ?>"></i><?php endif; endforeach; ?></li>
                    <?php endforeach; ?>
                </ul>
                <p><span><?php echo esc_html(self::day((int) array_key_first($list))); ?></span><span><?php esc_html_e('Today', 'niva-guard'); ?></span></p>
            </div>
            <details>
                <summary><?php esc_html_e('Show as a table', 'niva-guard'); ?></summary>
                <table class="nhg-tbl nhg-plain-tbl">
                    <thead><tr><th><?php esc_html_e('Day', 'niva-guard'); ?></th><th><?php esc_html_e('Waited', 'niva-guard'); ?></th><th><?php esc_html_e('Saved', 'niva-guard'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach (array_reverse($list, true) as $day => $d) : if ($d['total'] + $d['saved'] <= 0) { continue; } ?>
                        <tr><td><?php echo esc_html(self::day($day)); ?></td><td><?php echo esc_html(self::time($d['total'])); ?></td><td><?php echo esc_html(self::time($d['saved'])); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        </div>
        <?php
    }

    /** Where the time goes: for everyone, and for each group on its own. */
    private static function breakdown(): void {
        $log = NIVAWPG_Setup::log_path();
        $has_log = $log !== '' && is_file($log);
        $time = ['' => array_sum(array_column(self::$rows, 'total'))];

        foreach (NIVAWPG_Report::WHO as $who) {
            $time[$who] = array_sum(array_column(self::$rows, $who . '_t'));
        }

        $older = array_sum(array_column(self::$rows, 'count')) - array_sum(array_column(self::$rows, 'visit')) - array_sum(array_column(self::$rows, 'admin')) - array_sum(array_column(self::$rows, 'cron'));
        ?>
        <div class="nhg-card" id="nhg-where">
            <?php self::head(__('Where the time goes', 'niva-guard'), __('How long your site waited for other servers, by plugin. Choose a plugin to see its addresses.', 'niva-guard')); ?>
            <div class="nhg-body">
                <?php if (NIVAWPG_Report::failed()) : ?>
                    <p class="nhg-note bad"><?php esc_html_e('The report table could not be created in the database, so connections are only written to the log file. Ask your host whether the database user may create tables.', 'niva-guard'); ?></p>
                <?php endif; ?>
                <?php if (empty(self::$s['log'])) : ?>
                    <p class="nhg-note"><?php esc_html_e('Recording is off, so this report does not grow. Turn on “Log connections” below.', 'niva-guard'); ?></p>
                <?php endif; ?>

                <?php if (!self::$rows) : ?>
                    <p class="nhg-empty"><?php esc_html_e('There is no report yet. Work with the site and the dashboard for a few minutes and check again.', 'niva-guard'); ?></p>
                <?php else : ?>
                    <div class="nhg-seg nhg-whoseg" role="group" aria-label="<?php esc_attr_e('Who waited', 'niva-guard'); ?>">
                        <button type="button" class="on" aria-pressed="true" data-who=""><?php esc_html_e('Everyone', 'niva-guard'); ?> <b><?php echo esc_html(self::time($time[''])); ?></b></button>
                        <?php foreach (self::groups() as $who => $label) : ?>
                            <button type="button" aria-pressed="false" data-who="<?php echo esc_attr($who); ?>"><i class="<?php echo esc_attr($who); ?>"></i><?php echo esc_html($label); ?> <b><?php echo esc_html(self::time($time[$who])); ?></b></button>
                        <?php endforeach; ?>
                    </div>
                    <p class="nhg-hint"><?php esc_html_e('Visitors: pages of the site. Dashboard: you and other users in wp-admin. Background: the cron and other work nobody waits for.', 'niva-guard'); ?><?php if ($older > 0) : ?> <?php esc_html_e('Older records do not say who waited; they only count under “Everyone”.', 'niva-guard'); ?><?php endif; ?></p>

                    <?php foreach (array_keys($time) as $who) : ?>
                        <div data-group="<?php echo esc_attr($who); ?>"<?php echo $who === '' ? '' : ' hidden'; ?>><?php self::ranking($who, (float) $time[$who]); ?></div>
                    <?php endforeach; ?>

                    <p class="nhg-acts">
                        <button type="button" class="button button-primary" data-open="links"><?php esc_html_e('Block or cache addresses', 'niva-guard'); ?></button>
                        <a class="button" href="<?php echo esc_url(self::download('report')); ?>"><?php esc_html_e('Download summary report', 'niva-guard'); ?></a>
                        <?php if ($has_log) : ?><a class="button" href="<?php echo esc_url(self::download('log')); ?>"><?php esc_html_e('Download txt', 'niva-guard'); ?> (<?php echo esc_html(self::digits((string) size_format((int) filesize($log)))); ?>)</a><?php endif; ?>
                        <button type="submit" form="nhg-do-clear" class="button nhg-warn" data-confirm="<?php esc_attr_e('Clear the connection report, the time saved and the log file?', 'niva-guard'); ?>"><?php esc_html_e('Clear the connection report', 'niva-guard'); ?></button>
                    </p>
                    <details class="nhg-details">
                        <summary><?php esc_html_e('Report text', 'niva-guard'); ?></summary>
                        <textarea id="nhg-report" rows="10" readonly dir="auto" aria-label="<?php esc_attr_e('Report text', 'niva-guard'); ?>"><?php echo esc_textarea(NIVAWPG_Report::text(self::$rows)); ?></textarea>
                        <?php self::copy('nhg-report'); ?>
                    </details>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /** The plugins that cost the most time and the slowest addresses, for one group ('' = everyone). */
    private static function ranking(string $who, float $all): void {
        [$n, $t] = $who === '' ? ['count', 'total'] : [$who, $who . '_t'];
        $rows = array_filter(self::$rows, static fn($r) => $r[$n] > 0);

        if (!$rows) {
            echo '<p class="nhg-empty nhg-gap">' . esc_html__('No connection has been recorded for this group yet.', 'niva-guard') . '</p>';

            return;
        }

        uasort($rows, static fn($a, $b) => [$b[$t], $b[$n]] <=> [$a[$t], $a[$n]]);
        $by = [];

        foreach ($rows as $r) {
            foreach (['total', 'visit_t', 'admin_t', 'cron_t'] as $k) {
                $by[$r['plugin']][$k] = ($by[$r['plugin']][$k] ?? 0.0) + $r[$k];
            }
        }

        uasort($by, static fn($a, $b) => $b[$t] <=> $a[$t]);
        $top = array_slice(array_filter($by, static fn($p) => $p[$t] > 0), 0, 6, true);
        $rest = $all - array_sum(array_column($top, $t));
        $longest = $top ? (float) reset($top)[$t] : 1.0;

        if ($top) {
            echo '<ul class="nhg-rank">';

            foreach ($top as $slug => $p) {
                echo '<li><button type="button" data-find="' . esc_attr((string) $slug) . '">' . esc_html(self::name((string) $slug)) . '</button>';
                self::bar($p, $longest, $who);
                echo '<b>' . esc_html(self::time($p[$t])) . '</b></li>';
            }

            if ($rest > 0.0005) {
                echo '<li><span>' . esc_html__('Others', 'niva-guard') . '</span><span></span><b>' . esc_html(self::time($rest)) . '</b></li>';
            }

            echo '</ul>';
        }
        ?>
        <h3><?php esc_html_e('Slowest addresses', 'niva-guard'); ?></h3>
        <table class="nhg-tbl nhg-stack nhg-ten">
            <?php $last = $who === '' ? __('Maximum', 'niva-guard') : __('Average', 'niva-guard'); ?>
            <thead><tr><th><?php esc_html_e('Address', 'niva-guard'); ?></th><th><?php esc_html_e('Plugin / theme', 'niva-guard'); ?></th><th><?php esc_html_e('Count', 'niva-guard'); ?></th><th><?php esc_html_e('Total wait', 'niva-guard'); ?></th><th><?php echo esc_html($last); ?></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($rows, 0, 10) as $r) :
                $value = $who === '' ? $r['max'] : $r[$t] / $r[$n]; ?>
                <tr>
                    <td class="nhg-wide"><?php self::address($r['host'] . $r['path']); ?></td>
                    <td data-l="<?php esc_attr_e('Plugin / theme', 'niva-guard'); ?>"><?php echo esc_html(self::name($r['plugin'])); ?></td>
                    <td data-l="<?php esc_attr_e('Count', 'niva-guard'); ?>"><?php echo esc_html(self::num($r[$n])); ?></td>
                    <td data-l="<?php esc_attr_e('Total wait', 'niva-guard'); ?>"><b><?php echo esc_html(self::time($r[$t])); ?></b></td>
                    <td data-l="<?php echo esc_attr($last); ?>"<?php echo $value >= 5 ? ' class="nhg-slow"' : ''; ?>><?php echo esc_html(self::time($value)); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /** One bar for a waiting time, split by who waited. The numbers are always written beside it. */
    private static function bar(array $r, float $longest, string $who = ''): void {
        $parts = [];

        foreach ($who === '' ? NIVAWPG_Report::WHO : [$who] as $w) {
            $parts[$w] = (float) $r[$w . '_t'];
        }

        if ($who === '') {
            $parts['old'] = max(0.0, $r['total'] - array_sum($parts));
        }

        echo '<span class="nhg-bar" aria-hidden="true">';

        foreach ($parts as $class => $t) {
            if ($t > 0.0005) {
                echo '<i class="' . esc_attr($class) . '" style="width:' . esc_attr(self::share($t, $longest)) . '"></i>';
            }
        }

        echo '</span>';
    }

    /* ───────────── Connections ───────────── */

    /**
     * Rows of the connections table: every known connection, and every address of the report that belongs to none of them.
     *
     * @return array<int,array<string,mixed>> Longest total wait first
     */
    private static function items(): array {
        $texts = NIVAWPG_Rules::texts();
        $rules = NIVAWPG_Rules::all();
        $empty = ['count' => 0, 'total' => 0.0, 'max' => 0.0, 'blocked' => 0, 'cached' => 0, 'errors' => 0, 'cut' => 0, 'saved' => 0.0, 'visit' => 0, 'visit_t' => 0.0, 'admin' => 0, 'admin_t' => 0.0, 'cron' => 0, 'cron_t' => 0.0, 'plugins' => []];
        $stats = [];
        $other = [];

        foreach (self::$rows as $r) {
            $address = $r['host'] . $r['path'];
            $known = false;

            foreach ($rules as $rule) {
                if (NIVAWPG_Rules::matches($rule['match'], $address)) {
                    $stats[$rule['id']] = self::sum_up($stats[$rule['id']] ?? $empty, $r);
                    $known = true;
                }
            }

            if (!$known) {
                $other[$address] = self::sum_up($other[$address] ?? $empty, $r); // The same address of two plugins has one switch
            }
        }

        $items = [];

        foreach ($rules as $rule) {
            $id = $rule['id'];
            $st = $stats[$id] ?? $empty;
            $block = !empty(self::$s['block'][$id]);
            $cache = !empty(self::$s['cache'][$id]);
            $items[] = [
                'key' => 'block:' . $id, 'block_name' => 'nhg[block][' . $id . ']', 'cache_name' => empty($rule['cache']) ? '' : 'nhg[cache][' . $id . ']', 'value' => '1',
                'from' => $texts[$id][0] ?? $id, 'title' => $texts[$id][1] ?? $id, 'address' => $rule['match'], 'type' => $rule['type'], 'stats' => $st, 'block' => $block, 'cache' => $cache,
                'rel' => $st['count'] > 0 || $block || $cache || NIVAWPG_Rules::applies($id),
            ];
        }

        // Switched-on addresses keep their row after the report was cleared
        foreach ((array) self::$s['custom_cache'] as $address) {
            $other += [$address => $empty];
        }

        foreach ($other as $address => $st) {
            $address = (string) $address;
            $type = NIVAWPG_Rules::guess_type($address);
            $cache = in_array($address, (array) self::$s['custom_cache'], true);
            $items[] = [
                'key' => 'custom:' . $address, 'block_name' => 'nhg[disc][]', 'cache_name' => $cache || in_array($type, ['license', 'update'], true) ? 'nhg[cdisc][]' : '', 'value' => bin2hex($address),
                'from' => implode(wp_get_list_item_separator(), array_map([self::class, 'name'], array_map('strval', array_keys($st['plugins'])))), 'title' => '', 'address' => $address, 'type' => $type, 'stats' => $st,
                'block' => in_array($address, (array) self::$s['custom'], true), 'cache' => $cache, 'rel' => true,
            ];
        }

        usort($items, static fn($a, $b) => [$b['stats']['total'], $b['stats']['count'], $b['rel'], $a['from'], $a['title']] <=> [$a['stats']['total'], $a['stats']['count'], $a['rel'], $b['from'], $b['title']]);

        return $items;
    }

    private static function sum_up(array $st, array $r): array {
        foreach (['count', 'total', 'blocked', 'cached', 'errors', 'cut', 'saved', 'visit', 'visit_t', 'admin', 'admin_t', 'cron', 'cron_t'] as $k) {
            $st[$k] += $r[$k];
        }

        $st['max'] = max($st['max'], $r['max']);
        $st['plugins'][$r['plugin']] = true;

        return $st;
    }

    /** @param array<int,array<string,mixed>> $items */
    private static function links(array $items): void {
        $types = NIVAWPG_Rules::types();
        $per_type = array_count_values(array_column($items, 'type'));
        $top = $items ? max(0.001, (float) $items[0]['stats']['total']) : 1.0;
        $in_table = [];

        foreach ($items as $it) {
            if ($it['title'] === '') {
                $in_table[$it['address']] = true;
            }
        }

        self::trials();
        ?>
        <div class="nhg-card">
            <div class="nhg-head">
                <h2><?php esc_html_e('Connections', 'niva-guard'); ?></h2>
                <p><?php esc_html_e('“Block” closes the connection completely. “Cache” is for licenses: the same valid response is kept for a few hours and the license is not cut off.', 'niva-guard'); ?></p>
            </div>
            <div class="nhg-tools">
                <div class="nhg-line">
                    <div class="nhg-seg" role="group" aria-label="<?php esc_attr_e('Connections', 'niva-guard'); ?>">
                        <button type="button" class="on" aria-pressed="true" data-scope="rel"><?php esc_html_e('Relevant to this site', 'niva-guard'); ?> <em><?php echo esc_html(self::num(count(array_filter(array_column($items, 'rel'))))); ?></em></button>
                        <button type="button" aria-pressed="false" data-scope="all"><?php esc_html_e('All connections', 'niva-guard'); ?> <em><?php echo esc_html(self::num(count($items))); ?></em></button>
                    </div>
                    <select id="nhg-who" form="" aria-label="<?php esc_attr_e('Who waited', 'niva-guard'); ?>">
                        <option value=""><?php esc_html_e('Everyone', 'niva-guard'); ?></option>
                        <?php foreach (self::groups() as $who => $label) : ?>
                            <option value="<?php echo esc_attr($who); ?>"><?php echo esc_html(sprintf(/* translators: %s: Visitors, Dashboard or Background */ __('Only: %s', 'niva-guard'), $label)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="search" id="nhg-q" form="" placeholder="<?php esc_attr_e('Search: plugin, domain or description…', 'niva-guard'); ?>" aria-label="<?php esc_attr_e('Search: plugin, domain or description…', 'niva-guard'); ?>">
                    <button type="button" class="button" id="nhg-recommend"><?php esc_html_e('Select recommended (ads and notices)', 'niva-guard'); ?></button>
                    <button type="button" class="button" id="nhg-none"><?php esc_html_e('Clear all', 'niva-guard'); ?></button>
                </div>
                <div class="nhg-filterrow">
                <div class="nhg-filters" role="group" aria-label="<?php esc_attr_e('Type', 'niva-guard'); ?>">
                    <button type="button" class="on" aria-pressed="true" data-type=""><?php esc_html_e('All', 'niva-guard'); ?></button>
                    <?php foreach ($types as $type => $t) : if (empty($per_type[$type])) { continue; } ?>
                        <button type="button" aria-pressed="false" data-type="<?php echo esc_attr($type); ?>"><?php self::type($type); ?></button>
                    <?php endforeach; ?>
                    <button type="button" aria-pressed="false" data-type="__seen"><?php esc_html_e('Seen only', 'niva-guard'); ?></button>
                    <button type="button" aria-pressed="false" data-type="__on"><?php esc_html_e('Switched on', 'niva-guard'); ?></button>
                </div>
                <span class="nhg-count" id="nhg-count" role="status"></span>
                </div>
                <p class="nhg-key"><?php foreach (self::groups() as $who => $label) : ?><span><i class="<?php echo esc_attr($who); ?>"></i><?php echo esc_html($label); ?></span><?php endforeach; ?></p>
            </div>
            <table class="nhg-tbl nhg-links" id="nhg-links">
                <thead><tr><th><?php esc_html_e('Description and address', 'niva-guard'); ?></th><th><?php esc_html_e('Type', 'niva-guard'); ?></th><th><?php esc_html_e('Impact on speed', 'niva-guard'); ?></th><th><?php esc_html_e('Block', 'niva-guard'); ?></th><th><?php esc_html_e('Cache', 'niva-guard'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($items as $it) :
                    $name = $it['title'] !== '' ? $it['title'] : $it['address'];
                    $slugs = implode(' ', array_keys($it['stats']['plugins']));
                    $until = (int) (self::$s['trial'][$it['key']] ?? 0); ?>
                    <tr<?php foreach (NIVAWPG_Report::WHO as $who) { echo $it['stats'][$who] ? ' data-' . esc_attr($who) . '="' . esc_attr((string) round($it['stats'][$who . '_t'], 3)) . '"' : ''; } ?> data-rel="<?php echo $it['rel'] ? 1 : 0; ?>" data-type="<?php echo esc_attr($it['type']); ?>" data-seen="<?php echo $it['stats']['count'] ? 1 : 0; ?>" data-q="<?php echo esc_attr(strtolower($it['from'] . ' ' . $it['title'] . ' ' . $it['address'] . ' ' . $slugs)); ?>">
                        <td class="nhg-c-main">
                            <small><?php echo esc_html($it['from']); ?></small>
                            <?php if ($it['title'] !== '') : ?><b><?php echo esc_html($it['title']); ?></b><?php endif; ?>
                            <?php self::address($it['address']); ?>
                            <?php if ($until > time()) : ?><span class="nhg-tag nhg-ontrial"><?php echo esc_html(sprintf(/* translators: %s: time span such as 5 hours */ __('On trial, opens again in %s', 'niva-guard'), self::digits(human_time_diff($until)))); ?></span><?php endif; ?>
                        </td>
                        <td class="nhg-c-type"><?php self::type($it['type']); ?></td>
                        <td class="nhg-c-cost"><?php self::cost($it['stats'], $top); ?></td>
                        <td class="nhg-c-block"><?php self::mini($it['block_name'], $it['value'], $it['block'], __('Block', 'niva-guard'), $name, 'nhg-block bad', ['data-type' => $it['type'], 'data-rec' => !empty($types[$it['type']][2]) && $it['rel'] ? '1' : '0']); ?></td>
                        <td class="nhg-c-cache"><?php if ($it['cache_name'] !== '') { self::mini($it['cache_name'], $it['value'], $it['cache'], __('Cache', 'niva-guard'), $name, 'nhg-cache'); } ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="nhg-empty" id="nhg-nothing" hidden><?php esc_html_e('Nothing matches. Change the filter or the search.', 'niva-guard'); ?></p>
            <p class="nhg-morebar" id="nhg-morebar" hidden><button type="button" class="button" id="nhg-more"></button></p>
            <div class="nhg-body"><p class="nhg-note"><?php esc_html_e('Blocking “license”, “payment / SMS” and “plugin function” items can lock a theme or stop orders, login codes and emails. For licenses, “cache” is safer. If both are on, block wins.', 'niva-guard'); ?></p></div>
        </div>

        <?php self::limits(); ?>

        <div class="nhg-card">
            <?php self::head(__('Take a whole plugin offline', 'niva-guard'), __('All external connections of the selected plugin are closed (only wordpress.org stays open). Use it only for plugins that do not need the internet or a license.', 'niva-guard')); ?>
            <div class="nhg-tools"><div class="nhg-line"><input type="search" id="nhg-q2" form="" placeholder="<?php esc_attr_e('Search plugin…', 'niva-guard'); ?>" aria-label="<?php esc_attr_e('Search plugin…', 'niva-guard'); ?>"></div></div>
            <div class="nhg-body">
                <div class="nhg-chips" id="nhg-offline">
                    <?php foreach (self::offline_choices() as $slug => $c) : ?>
                        <label class="nhg-chip" data-q="<?php echo esc_attr(strtolower($c['name'] . ' ' . $slug)); ?>"><span class="nhg-sw bad"><input type="checkbox" class="nhg-off" name="nhg[offline][]" value="<?php echo esc_attr($slug); ?>" data-risk="<?php echo esc_attr($c['risk']); ?>" data-name="<?php echo esc_attr($c['name']); ?>"<?php checked(in_array((string) $slug, (array) self::$s['offline'], true)); ?>><span></span></span><span><?php echo esc_html($c['name']); ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="nhg-grid">
            <div class="nhg-card">
                <?php self::head(__('License response cache time', 'niva-guard'), __('A successful license response is kept for this long so the server is not contacted every time.', 'niva-guard')); ?>
                <div class="nhg-body">
                    <div class="nhg-stepper" data-min="1" data-max="72">
                        <button type="button" data-step="-1" aria-label="<?php esc_attr_e('Less', 'niva-guard'); ?>">−</button>
                        <input type="number" name="nhg[cache_hours]" min="1" max="72" value="<?php echo (int) self::$s['cache_hours']; ?>" inputmode="numeric" aria-label="<?php esc_attr_e('Cache time in hours', 'niva-guard'); ?>">
                        <button type="button" data-step="1" aria-label="<?php esc_attr_e('More', 'niva-guard'); ?>">+</button>
                        <span><?php esc_html_e('hours', 'niva-guard'); ?></span>
                        <div class="nhg-filters" role="group" aria-label="<?php esc_attr_e('Preset values', 'niva-guard'); ?>">
                            <?php foreach ([1 => __('1 hour', 'niva-guard'), 6 => __('6 hours', 'niva-guard'), 12 => __('12 hours', 'niva-guard'), 24 => __('1 day', 'niva-guard'), 72 => __('3 days', 'niva-guard')] as $h => $label) : ?>
                                <button type="button" aria-pressed="false" data-val="<?php echo (int) $h; ?>"><?php echo esc_html($label); ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php $stored = NIVAWPG_Engine::cached_count(); ?>
                    <p class="nhg-acts"><button type="submit" form="nhg-do-purge" class="button"<?php disabled($stored, 0); ?>><?php echo esc_html(sprintf(/* translators: %s: number of stored answers */ __('Forget the stored answers (%s)', 'niva-guard'), self::num($stored))); ?></button></p>
                    <p class="nhg-hint"><?php esc_html_e('Use this after you renew or change a license, so the new answer is read at once.', 'niva-guard'); ?></p>
                </div>
            </div>

            <div class="nhg-card">
                <div class="nhg-head">
                    <h2><label for="nhg-custom"><?php esc_html_e('Manual blocking', 'niva-guard'); ?></label></h2>
                    <p><?php self::html(__('One address per line in the form <code>domain/path</code> (prefix); for example <code>example.com/ads/</code>', 'niva-guard')); ?></p>
                </div>
                <div class="nhg-body">
                    <textarea id="nhg-custom" name="nhg[custom]" rows="6" dir="ltr" placeholder="example.com/ads/"><?php echo esc_textarea(implode("\n", array_filter((array) self::$s['custom'], static fn($a) => !isset($in_table[$a])))); ?></textarea>
                    <p class="nhg-hint"><?php self::html(__('Write <code>{id}</code> for a part that changes, such as an order number: <code>example.com/orders/{id}/</code>', 'niva-guard')); ?></p>
                </div>
            </div>
        </div>
        <?php
    }

    /** Share of the total waiting time, with the numbers behind it. */
    private static function cost(array $st, float $top): void {
        if (!$st['count']) {
            echo '<span class="nhg-dim">' . esc_html__('Not seen yet', 'niva-guard') . '</span>';

            return;
        }

        $facts = [sprintf(/* translators: %s: number of requests */ __('%s times', 'niva-guard'), self::num($st['count']))];

        foreach (['blocked' => /* translators: %s: number of requests */ __('%s blocked', 'niva-guard'), 'cached' => /* translators: %s: number of requests */ __('%s from cache', 'niva-guard'), 'errors' => /* translators: %s: number of requests */ __('%s failed', 'niva-guard'), 'cut' => /* translators: %s: number of requests */ __('%s cut short', 'niva-guard')] as $k => $text) {
            if ($st[$k] > 0) {
                $facts[] = sprintf($text, self::num($st[$k]));
            }
        }

        self::bar($st, $top);
        echo '<span class="nhg-facts"><b>' . esc_html(self::time($st['total'])) . '</b> ' . esc_html(implode(wp_get_list_item_separator(), $facts));

        if ($st['max'] > 0) {
            echo esc_html(wp_get_list_item_separator()) . '<span' . ($st['max'] >= 5 ? ' class="nhg-slow"' : '') . '>' . esc_html(sprintf(/* translators: %s: longest wait time */ __('max %s', 'niva-guard'), self::time($st['max']))) . '</span>';
        }

        echo '</span>';
        $who = [];

        foreach (self::groups() as $k => $label) {
            if ($st[$k . '_t'] > 0.0005) {
                $who[] = str_replace(' ', "\u{a0}", $label . ' ' . self::time($st[$k . '_t']));
            }
        }

        if ($st['saved'] > 0) {
            $who[] = str_replace(' ', "\u{a0}", sprintf(/* translators: %s: time */ __('saved about %s', 'niva-guard'), self::time($st['saved'])));
        }

        if ($who) {
            echo '<span class="nhg-facts">' . esc_html(implode(wp_get_list_item_separator(), $who)) . '</span>';
        }
    }

    /* ───────────── Blocks on trial ───────────── */

    /** What a block is called: "block:rule id", "custom:address" or "offline:slug". */
    private static function block_name(string $key): array {
        [$kind, $name] = explode(':', $key, 2);

        if ($kind === 'offline') {
            return [self::name($name), __('The whole plugin is offline', 'niva-guard'), false];
        }

        if ($kind === 'custom') {
            return [$name, '', true];
        }

        $text = NIVAWPG_Rules::texts()[$name] ?? [$name, ''];

        return [$text[1] !== '' ? $text[1] : $text[0], $text[0], false];
    }

    private static function trials(): void {
        $trial = array_map('intval', (array) self::$s['trial']);

        if (!$trial) {
            return;
        }

        asort($trial);
        $running = array_filter($trial, static fn($until) => $until > time());
        ?>
        <div class="nhg-card" id="nhg-trials">
            <?php self::head(__('Blocks on trial', 'niva-guard'), __('Check whether the site, orders and logins still work. If you do not decide, a block opens again by itself when its time is over.', 'niva-guard')); ?>
            <div class="nhg-body">
                <table class="nhg-tbl nhg-stack nhg-trials">
                    <thead><tr><th><?php esc_html_e('Block', 'niva-guard'); ?></th><th><?php esc_html_e('Status', 'niva-guard'); ?></th><th><?php esc_html_e('Your decision', 'niva-guard'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($trial as $key => $until) :
                        [$name, $note, $address] = self::block_name((string) $key);
                        $on = $until > time(); ?>
                        <tr>
                            <td class="nhg-wide"><?php if ($address) { self::address($name); } else { echo '<b>' . esc_html($name) . '</b>'; } ?><?php if ($note !== '') : ?> <small class="nhg-dim"><?php echo esc_html($note); ?></small><?php endif; ?></td>
                            <td data-l="<?php esc_attr_e('Status', 'niva-guard'); ?>"><span class="nhg-state <?php echo $on ? 'info' : 'warn'; ?>"><?php echo esc_html($on
                                ? sprintf(/* translators: %s: time span such as 5 hours */ __('Blocked, opens again in %s', 'niva-guard'), self::digits(human_time_diff($until)))
                                : sprintf(/* translators: %s: date and time */ __('Trial ended, open again since %s', 'niva-guard'), self::date($until))); ?></span></td>
                            <td class="nhg-decide">
                                <button type="submit" form="nhg-do-trial" name="do" value="keep:<?php echo esc_attr(bin2hex((string) $key)); ?>" class="button"><?php echo $on ? esc_html__('Keep the block', 'niva-guard') : esc_html__('Block for good', 'niva-guard'); ?></button>
                                <button type="submit" form="nhg-do-trial" name="do" value="open:<?php echo esc_attr(bin2hex((string) $key)); ?>" class="button"><?php echo $on ? esc_html__('Open now', 'niva-guard') : esc_html__('Leave it open', 'niva-guard'); ?></button>
                                <?php if ($on) : ?><input type="hidden" name="nhg[trial_shown][]" value="<?php echo esc_attr(bin2hex((string) $key)); ?>"><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (count($running) > 1) : ?>
                    <p class="nhg-acts">
                        <button type="submit" form="nhg-do-trial" name="do" value="keep" class="button"><?php esc_html_e('Keep all blocks', 'niva-guard'); ?></button>
                        <button type="submit" form="nhg-do-trial" name="do" value="open" class="button"><?php esc_html_e('Open all now', 'niva-guard'); ?></button>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /* ───────────── Time limit per server ───────────── */

    private static function limits(): void {
        $limits = (array) self::$s['limits'];
        $hosts = [];

        foreach (self::$rows as $r) {
            $h = $hosts[$r['host']] ?? ['total' => 0.0, 'max' => 0.0, 'm' => 0, 'm_t' => 0.0, 'cut' => 0, 'plugins' => []];

            foreach (['total', 'm', 'm_t', 'cut'] as $k) {
                $h[$k] += $r[$k];
            }

            $h['max'] = max($h['max'], $r['max']);
            $h['plugins'][$r['plugin']] = self::name($r['plugin']);
            $hosts[$r['host']] = $h;
        }

        // Servers that made somebody wait for a second or longer, and the ones that have a limit already
        $slow = array_slice(array_filter($hosts, static fn($h) => $h['max'] >= 1), 0, 15, true);

        foreach (array_keys($limits) as $host) {
            $slow += [$host => $hosts[$host] ?? null];
        }

        $select = static function (int $value, string $none, string $label): void {
            echo '<input type="hidden" name="nhg[limit_host][]" value="' . esc_attr($label) . '">';
            self::limit_select($value, $none, sprintf(/* translators: %s: server name */ __('Time limit for %s', 'niva-guard'), $label));
        };
        ?>
        <div class="nhg-card" id="nhg-limits">
            <?php self::head(__('Time limit per server', 'niva-guard'), __('Plugins decide themselves how long they wait for a server, often 10 to 30 seconds. With a limit the server is still asked, but nobody waits longer than this.', 'niva-guard')); ?>
            <div class="nhg-body">
                <?php if ($slow) : ?>
                    <table class="nhg-tbl nhg-stack nhg-limits">
                        <thead><tr><th><?php esc_html_e('Server', 'niva-guard'); ?></th><th><?php esc_html_e('Usual time', 'niva-guard'); ?></th><th><?php esc_html_e('Maximum', 'niva-guard'); ?></th><th><?php esc_html_e('Wait at most', 'niva-guard'); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($slow as $host => $h) :
                            $host = (string) $host;
                            $value = (int) ($limits[$host] ?? 0);
                            $usual = $h && $h['m'] ? $h['m_t'] / $h['m'] : 0.0;
                            $parent = $value ? '' : NIVAWPG_Engine::limit_entry($host, $limits); ?>
                            <tr>
                                <td class="nhg-wide"><b><bdi dir="ltr"><?php echo esc_html($host); ?></bdi></b><?php if ($h) : ?> <small class="nhg-dim"><?php echo esc_html(implode(wp_get_list_item_separator(), array_slice($h['plugins'], 0, 3))); ?></small><?php endif; ?></td>
                                <td data-l="<?php esc_attr_e('Usual time', 'niva-guard'); ?>"><?php echo $usual > 0 ? esc_html(self::time($usual)) : '—'; ?></td>
                                <td data-l="<?php esc_attr_e('Maximum', 'niva-guard'); ?>"<?php echo $h && $h['max'] >= 5 ? ' class="nhg-slow"' : ''; ?>><?php echo $h && $h['max'] > 0 ? esc_html(self::time($h['max'])) : '—'; ?></td>
                                <td data-l="<?php esc_attr_e('Wait at most', 'niva-guard'); ?>">
                                    <?php if (NIVAWPG_Rules::vital($host . '/')) : ?>
                                        <span class="nhg-dim"><?php esc_html_e('Payment, SMS or email: keeps its own time', 'niva-guard'); ?></span>
                                    <?php else : ?>
                                        <div class="nhg-limit"><?php
                                            $select($value, $parent !== '' ? sprintf(/* translators: %s: domain name */ __('Like %s', 'niva-guard'), $parent) : __('No limit', 'niva-guard'), $host);

                                            if ($h && $h['cut']) {
                                                echo '<small class="nhg-dim">' . esc_html(sprintf(/* translators: %s: number of requests */ __('%s cut short', 'niva-guard'), self::num($h['cut']))) . '</small>';
                                            }

                                            if ($value && $usual > $value) {
                                                echo '<small class="nhg-state warn">' . esc_html__('This server usually needs longer', 'niva-guard') . '</small>';
                                            }
                                        ?></div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else : ?>
                    <p class="nhg-empty"><?php esc_html_e('No server has made your site wait for a second or longer yet.', 'niva-guard'); ?></p>
                <?php endif; ?>
                <div class="nhg-row nhg-addlimit">
                    <label class="nhg-label" for="nhg-limit-host"><?php esc_html_e('Another server', 'niva-guard'); ?></label>
                    <input type="text" id="nhg-limit-host" name="nhg[limit_host][]" dir="ltr" placeholder="api.example.com" autocapitalize="none" spellcheck="false">
                    <?php self::limit_select(0, __('No limit', 'niva-guard'), __('Time limit for this server', 'niva-guard')); ?>
                </div>
                <p class="nhg-hint"><?php esc_html_e('Choose more than the usual time: a plugin that is cut off gets no answer that time. A limit also covers the subdomains. Downloads and payment, SMS and email services always keep their own time. If the circuit breaker is on, reaching the limit counts as a failure.', 'niva-guard'); ?></p>
            </div>
        </div>
        <?php
    }

    private static function limit_select(int $value, string $none, string $label): void {
        echo '<select name="nhg[limit][]" aria-label="' . esc_attr($label) . '"><option value="0">' . esc_html($none) . '</option>';

        foreach (NIVAWPG_Settings::LIMITS as $n) {
            echo '<option value="' . (int) $n . '"' . selected($value, $n, false) . '>' . esc_html(sprintf(/* translators: %s: number of seconds */ __('%s s', 'niva-guard'), self::num($n))) . '</option>';
        }

        echo '</select>';
    }

    /** @return array<string,array{name:string,risk:string}> Plugins that can be taken offline, with the reason to ask first (pay, license or nothing). */
    private static function offline_choices(): array {
        $names = self::$active;
        $risk = [];

        foreach (self::$rows as $r) {
            $names += [$r['plugin'] => self::name($r['plugin'])];
            $type = NIVAWPG_Rules::guess_type($r['host'] . $r['path']);

            if ($type === 'pay' || ($type === 'license' && empty($risk[$r['plugin']]))) {
                $risk[$r['plugin']] = $type;
            }
        }

        // Plugins that are off at the moment keep their switch
        foreach ((array) self::$s['offline'] as $slug) {
            $names += [(string) $slug => self::name((string) $slug)];
        }

        $out = [];

        foreach ($names as $slug => $name) {
            $slug = (string) $slug;
            $sells = preg_match('/pay(?:ment|pal|ping|star)?(?:$|[^a-z])|gateway|checkout|stripe|zarin|zibal|idpay|shaparak|mellat|sadad|digipay|snapp|torobpay|sms|payamak|otp|digits|smtp|mailer/i', $slug . ' ' . $name);
            $out[$slug] = ['name' => $name, 'risk' => $sells ? 'pay' : ($risk[$slug] ?? '')];
        }

        return $out;
    }

    /* ───────────── Dashboard ───────────── */

    private static function dash(): void {
        $widgets = NIVAWPG_Settings::widgets();
        $menus = NIVAWPG_Ui::menu_list((array) self::$s['ui_menus']);
        ?>
        <div class="nhg-grid">
            <div class="nhg-card">
                <?php self::head(__('Ready-made widgets and ads', 'niva-guard'), __('Each item is switched on separately.', 'niva-guard')); ?>
                <div class="nhg-body nhg-opts">
                    <?php
                    self::option('ui_core_news', __('WordPress news widget', 'niva-guard'), __('“Events and News” and the planet news.', 'niva-guard'));
                    self::option('ui_parsidate', __('ParsiDate: external widget and feed', 'niva-guard'), __('Hides the ParsiDate dashboard widget (external banner and news feed) and closes its sponsors.json and wp-parsi.com connections. The Jalali calendar stays untouched.', 'niva-guard'));
                    self::option('ui_elementor', __('Elementor news widget', 'niva-guard'), __('Version and tool ads.', 'niva-guard'));
                    self::option('ui_yoast_feed', __('Yoast widget feed', 'niva-guard'), __('The SEO score stays; only the English feed is hidden.', 'niva-guard'));
                    self::option('ui_jetpack', __('Jetpack: offline mode', 'niva-guard'), __('The connection to WordPress.com and the Jetpack connections (including the bundle inside WooCommerce) are cut.', 'niva-guard'));
                    self::option('ui_pwsms', __('Persian WooCommerce SMS ads', 'niva-guard'), __('The national SMS banner and plugin install suggestions.', 'niva-guard'));
                    ?>
                </div>
            </div>
            <div class="nhg-card">
                <?php self::head(__('Hide promotional notices', 'niva-guard'), __('Errors and “new version” notices always stay.', 'niva-guard')); ?>
                <div class="nhg-body">
                    <?php self::option('ui_notices', __('Enable the keyword filter for notices', 'niva-guard')); ?>
                    <textarea name="nhg[ui_keywords]" rows="6" aria-label="<?php esc_attr_e('One keyword per line, for example: Digits jacket', 'niva-guard'); ?>" placeholder="<?php esc_attr_e('One keyword per line, for example: Digits jacket', 'niva-guard'); ?>"><?php echo esc_textarea(self::$s['ui_keywords']); ?></textarea>
                    <p class="nhg-hint"><?php esc_html_e('The filter looks at the text of a notice. To match its links as well, write a part of their address, such as example.com/offer.', 'niva-guard'); ?></p>
                </div>
            </div>
        </div>

        <div class="nhg-card">
            <?php self::head(__('Dashboard widgets of this site', 'niva-guard'), __('All the widgets that have been seen on this site\'s dashboard, with the name of the plugin that created them. A ticked widget is never created, so its feed and ad banner are not fetched from an external server either.', 'niva-guard')); ?>
            <div class="nhg-body">
                <?php if (!$widgets) : ?>
                    <p class="nhg-empty"><?php self::html(sprintf(/* translators: %s: URL of the Dashboard page */ __('There is no list yet. Open the <a href="%s">Dashboard</a> page once and come back here.', 'niva-guard'), esc_url(admin_url('index.php')))); ?></p>
                <?php else : ?>
                    <div class="nhg-opts">
                        <?php foreach ($widgets as $id => $w) :
                            $id = (string) $id; ?>
                            <label class="nhg-opt"><span class="nhg-sw bad"><input type="checkbox" name="nhg[ui_widgets][]" value="<?php echo esc_attr($id); ?>"<?php checked(in_array($id, (array) self::$s['ui_widgets'], true)); ?>><span></span></span><span><b><?php echo esc_html(($w['title'] ?? '') !== '' ? $w['title'] : $id); ?></b><small><?php echo esc_html(self::widget_source((string) ($w['source'] ?? ''))); ?> (<bdi dir="ltr"><?php echo esc_html($id); ?></bdi>)</small></span></label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="nhg-card">
            <?php self::head(__('Admin menu', 'niva-guard'), __('Every ticked item is hidden from the side menu. The plugin stays active and its settings still open by direct address. “Dashboard”, “Settings” and “Plugins” are not in this list so you never lose access.', 'niva-guard')); ?>
            <div class="nhg-body">
                <?php if (!$menus) : ?>
                    <p class="nhg-empty"><?php esc_html_e('There is no list yet. Open another admin page and come back here.', 'niva-guard'); ?></p>
                <?php else : ?>
                    <div class="nhg-chips">
                        <?php foreach ($menus as $slug => $title) :
                            $slug = (string) $slug; ?>
                            <label class="nhg-chip"><span class="nhg-sw bad"><input type="checkbox" name="nhg[ui_menus][]" value="<?php echo esc_attr($slug); ?>"<?php checked(in_array($slug, (array) self::$s['ui_menus'], true)); ?>><span></span></span><span><?php echo esc_html($title); ?></span></label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="nhg-card">
            <?php self::head(__('Remove dashboard widgets of the selected plugins', 'niva-guard'), __('The widget code does not run and its feed and banner are not fetched from an external server.', 'niva-guard')); ?>
            <div class="nhg-body">
                <div class="nhg-chips">
                    <?php foreach (self::$active + array_combine((array) self::$s['ui_widget_dirs'], (array) self::$s['ui_widget_dirs']) as $slug => $name) :
                        $slug = (string) $slug; ?>
                        <label class="nhg-chip"><span class="nhg-sw bad"><input type="checkbox" name="nhg[ui_widget_dirs][]" value="<?php echo esc_attr($slug); ?>"<?php checked(in_array($slug, (array) self::$s['ui_widget_dirs'], true)); ?>><span></span></span><span><?php echo esc_html($name); ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php
    }

    /* ───────────── Server and 404 ───────────── */

    private static function server(): void {
        if (!NIVAWPG_Server::can_files()) {
            echo '<div class="nhg-card"><div class="nhg-body"><p class="nhg-empty">' . esc_html__('These tools change files that every site of the network shares. The network administrator can use them in the settings of the main site.', 'niva-guard') . '</p></div></div>';

            return;
        }

        $files = NIVAWPG_Server::status(self::$s);
        $texts = [
            'ok'         => [__('Installed', 'niva-guard'), 'ok'],
            'missing'    => [__('Not installed', 'niva-guard'), 'warn'],
            'outdated'   => [__('Outdated — it is updated when you save', 'niva-guard'), 'warn'],
            'stale'      => [__('Still present — it is removed when you save', 'niva-guard'), 'warn'],
            'unwritable' => [__('Not writable', 'niva-guard'), 'bad'],
            'custom'     => [__('Your own file (kept untouched)', 'niva-guard'), 'info'],
            'custom_on'  => [__('Off by your own line (kept untouched)', 'niva-guard'), 'info'],
            'custom_off' => [__('On by your own line (kept untouched)', 'niva-guard'), 'warn'],
            'nginx'      => [__('Not used on Nginx', 'niva-guard'), 'off'],
            'off'        => [__('Off', 'niva-guard'), 'off'],
        ];
        $state = static function (string $label, string $code) use ($texts): void {
            self::state($label, ...($texts[$code] ?? $texts['off']));
        };
        $url = static fn(string $do): string => wp_nonce_url(admin_url('admin-post.php?action=nivawpg_server&do=' . $do), 'nivawpg_server');
        $on = !empty(self::$s['f404_on']);
        $nginx = NIVAWPG_Server::is_nginx();
        $modes = ['default' => __('WordPress default', 'niva-guard'), 'interval' => __('Slow down (use the interval)', 'niva-guard'), 'off' => __('Turn off', 'niva-guard')];
        ?>
        <div class="nhg-grid">
            <div class="nhg-card">
                <?php self::head(__('Fast 404', 'niva-guard'), __('Scanner bots probe hundreds of strange addresses (.env, backup files, fake PHP files). Instead of loading WordPress, the database, CSS and JS for each one, a light static 404 page is returned immediately.', 'niva-guard')); ?>
                <div class="nhg-body">
                    <div class="nhg-opts">
                        <?php
                        self::option('f404_on', __('Enable fast 404', 'niva-guard'), __('Every address that does not exist gets one light page instead of the 404 page of your theme. Files that do exist, such as wp-comments-post.php and wp-signup.php, keep working.', 'niva-guard'));
                        self::option('f404_strict', __('Strict mode', 'niva-guard'), __('Also blocks existing script files outside the WordPress core, plugins and themes folders. May break custom scripts placed in the site root.', 'niva-guard'));
                        ?>
                    </div>
                    <div class="nhg-field">
                        <label class="nhg-label" for="nhg-skip"><?php esc_html_e('Addresses that WordPress should answer itself (one per line)', 'niva-guard'); ?></label>
                        <textarea id="nhg-skip" name="nhg[f404_skip]" rows="3" dir="ltr" placeholder="/old-product.php"><?php echo esc_textarea(implode("\n", (array) self::$s['f404_skip'])); ?></textarea>
                        <p class="nhg-hint"><?php self::html(__('For old addresses that you redirect, such as <code>/old-product.php</code>. An asterisk stands for anything: <code>/old-shop/*</code>', 'niva-guard')); ?></p>
                    </div>
                    <h3><?php esc_html_e('Installation status', 'niva-guard'); ?></h3>
                    <?php
                    $state(__('mu-plugin file', 'niva-guard'), $files['mu']['fast404']);
                    $state(__('404.html page', 'niva-guard'), $files['html']);
                    $state(__('.htaccess block', 'niva-guard'), $files['htaccess'] === 'outdated' && !$on ? 'stale' : $files['htaccess']);
                    ?>
                    <p class="nhg-acts">
                        <?php if ($on && !$nginx) : ?><a class="button" href="<?php echo esc_url($url('htaccess')); ?>"><?php self::say(__('Install / repair .htaccess', 'niva-guard')); ?></a><?php endif; ?>
                        <?php if ($on) : ?><a class="button" href="<?php echo esc_url($url('regen404')); ?>"><?php self::say(__('Regenerate 404.html', 'niva-guard')); ?></a><?php endif; ?>
                        <?php if (!$nginx && $files['htaccess'] !== 'off') : ?><a class="button" href="<?php echo esc_url($url('htaccess_remove')); ?>"><?php self::say(__('Remove .htaccess block', 'niva-guard')); ?></a><?php endif; ?>
                    </p>
                    <details class="nhg-details"<?php echo $on && (in_array($files['htaccess'], ['unwritable', 'nginx'], true) || $files['html'] === 'unwritable') ? ' open' : ''; ?>>
                        <summary><?php self::say($nginx ? __('Nginx configuration', 'niva-guard') : __('Install by hand', 'niva-guard')); ?></summary>
                        <p class="nhg-hint"><?php self::say($nginx ? __('Nginx does not use .htaccess; add this to your server configuration. Fake PHP files are handled by the mu-plugin.', 'niva-guard') : __('If automatic installation is not possible, put 404.html in the main folder of your site (where .htaccess is) and add this code to the top of .htaccess (before “# BEGIN WordPress”).', 'niva-guard')); ?></p>
                        <textarea id="nhg-snip" class="nhg-code" readonly rows="12" dir="ltr" aria-label="<?php echo esc_attr(self::t($nginx ? __('Nginx configuration', 'niva-guard') : __('Code to add to .htaccess', 'niva-guard'))); ?>"><?php echo esc_textarea($nginx ? NIVAWPG_Server::nginx_snippet(self::$s) : NIVAWPG_Server::htaccess_block(self::$s)); ?></textarea>
                        <p class="nhg-acts">
                            <?php self::copy('nhg-snip', '', false); ?>
                            <a class="button" href="<?php echo esc_url($url('dlhtaccess')); ?>"><?php self::say($nginx ? __('Download Nginx snippet', 'niva-guard') : __('Download .htaccess snippet', 'niva-guard')); ?></a>
                            <a class="button" href="<?php echo esc_url($url('dl404')); ?>"><?php self::say(__('Download 404.html', 'niva-guard')); ?></a>
                        </p>
                    </details>
                </div>
            </div>

            <div class="nhg-card">
                <?php self::head(__('Heartbeat control', 'niva-guard'), __('WordPress sends a background request (Heartbeat) every 15–60 seconds for autosave, post locking and notices. On weak hosts this alone can overload the server. Control it separately for each part of the site.', 'niva-guard')); ?>
                <div class="nhg-body">
                    <?php self::option('hb_on', __('Enable heartbeat control', 'niva-guard'), __('A separate mu-plugin file is created; off = default WordPress behavior.', 'niva-guard')); ?>
                    <div class="nhg-field">
                        <?php foreach (['hb_dash' => __('Dashboard', 'niva-guard'), 'hb_editor' => __('Post editor', 'niva-guard'), 'hb_admin' => __('Other admin pages', 'niva-guard'), 'hb_front' => __('Front-end (visitors)', 'niva-guard')] as $key => $label) : ?>
                            <label class="nhg-row"><span class="nhg-label"><?php echo esc_html($label); ?></span>
                                <select name="nhg[<?php echo esc_attr($key); ?>]">
                                    <?php foreach ($modes as $mode => $text) : ?><option value="<?php echo esc_attr($mode); ?>"<?php selected(self::$s[$key], $mode); ?>><?php echo esc_html($text); ?></option><?php endforeach; ?>
                                </select>
                            </label>
                        <?php endforeach; ?>
                        <?php self::number('hb_interval', __('Interval when slowed (seconds)', 'niva-guard'), 15, 3600, __('For example 300 = every 5 minutes, 600 = every 10 minutes. The post editor never waits longer than 120 seconds, so that autosave and post locking keep working.', 'niva-guard')); ?>
                    </div>
                    <p class="nhg-note"><?php esc_html_e('Turning it off in the post editor disables autosave and post locking while editing.', 'niva-guard'); ?></p>
                    <?php $state(__('mu-plugin file', 'niva-guard'), $files['mu']['heartbeat']); ?>
                </div>
            </div>
        </div>
        <?php
        self::cron($state);
    }

    private static function cron(callable $state): void {
        $c = NIVAWPG_Server::cron_info(self::$s);
        $last = NIVAWPG_Server::cron_last();
        $late = !empty(self::$s['cron_off']) ? NIVAWPG_Server::cron_overdue($c['every']) : 0;
        $status = NIVAWPG_Server::cron_status(self::$s);
        $ago = static fn(int $t): string => self::date($t) . ' (' . sprintf(/* translators: %s: time span such as 5 minutes */ __('%s ago', 'niva-guard'), self::digits(human_time_diff($t))) . ')';
        ?>
        <div class="nhg-card">
            <?php self::head(__('WordPress cron (wp-cron)', 'niva-guard'), __('By default WordPress runs its scheduled tasks (scheduled posts, emails, backups, WooCommerce jobs) during visitors’ page loads. This slows pages down and wastes resources. Turn it off here and let the server run it on a fixed schedule instead.', 'niva-guard')); ?>
            <div class="nhg-body nhg-two">
                <div>
                    <?php self::option('cron_off', __('Disable the built-in WordPress cron', 'niva-guard'), __('Adds DISABLE_WP_CRON to wp-config.php. Add the server cron job below first, otherwise scheduled tasks stop running.', 'niva-guard')); ?>
                    <h3><?php esc_html_e('Cron activity', 'niva-guard'); ?></h3>
                    <?php
                    $state(__('wp-config.php setting', 'niva-guard'), $status === 'custom' ? 'custom_on' : $status);
                    self::state(__('Last successful run', 'niva-guard'), $last['ok'] ? $ago((int) $last['ok']['time']) : __('Not recorded yet', 'niva-guard'), $last['ok'] ? 'ok' : 'off');

                    if ($last['ok']) {
                        self::state(__('Run by', 'niva-guard'), ($last['ok']['how'] ?? 'web') === 'cli' ? __('Server cron command', 'niva-guard') : __('Web request (visitor or URL)', 'niva-guard'), 'plain');
                    }

                    if ($last['fail'] && (int) $last['fail']['time'] > (int) ($last['ok']['time'] ?? 0)) {
                        self::state(__('Last failed run', 'niva-guard'), $ago((int) $last['fail']['time']) . ' — ' . (string) $last['fail']['msg'], 'bad');
                    }

                    if ($last['next']) {
                        self::state(__('Next scheduled task', 'niva-guard'), self::date($last['next']) . ($last['next'] > time() ? ' (' . sprintf(/* translators: %s: time span such as 5 minutes */ __('in %s', 'niva-guard'), self::digits(human_time_diff($last['next']))) . ')' : ''), 'plain');
                    }

                    if ($late) {
                        echo '<p class="nhg-note bad">' . esc_html(sprintf(/* translators: %s: number of minutes */ __('Scheduled tasks are %s minutes overdue. Check that the server cron job below exists.', 'niva-guard'), self::num($late))) . '</p>';
                    }
                    ?>
                </div>
                <div>
                    <label class="nhg-row"><span class="nhg-label"><?php esc_html_e('Run the server job every', 'niva-guard'); ?></span>
                        <select name="nhg[cron_every]" id="nhg-cron-every">
                            <?php foreach (NIVAWPG_Server::CRON_EVERY as $m) : ?>
                                <option value="<?php echo (int) $m; ?>" data-sched="<?php echo esc_attr(NIVAWPG_Server::cron_schedule($m)); ?>"<?php selected($c['every'], $m); ?>><?php echo esc_html($m < 60 ? sprintf(/* translators: %s: number of minutes */ __('%s minutes', 'niva-guard'), self::num($m)) : ($m === 60 ? __('1 hour', 'niva-guard') : sprintf(/* translators: %s: number of hours */ __('%s hours', 'niva-guard'), self::num($m / 60)))); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <p class="nhg-hint"><?php esc_html_e('5 minutes suits most sites and shops, 15 minutes is enough for a blog. Use 1 minute only if you need exact timing; more frequent runs only load the server.', 'niva-guard'); ?> <?php esc_html_e('Longer intervals (hours) lower the server load the most, but scheduled posts, emails and WooCommerce jobs then run later (up to that interval).', 'niva-guard'); ?></p>
                    <h3><?php esc_html_e('Cron job for cPanel', 'niva-guard'); ?></h3>
                    <p class="nhg-hint"><?php esc_html_e('In cPanel open “Cron Jobs” → “Add New Cron Job”. Enter the schedule (or choose the matching “Common Settings”), paste the command and save.', 'niva-guard'); ?></p>
                    <label class="nhg-label" for="nhg-cron-cmd"><?php echo esc_html(sprintf(/* translators: %s: PHP version such as 8.2 */ __('Command (matches this site’s PHP %s)', 'niva-guard'), $c['php'])); ?></label>
                    <textarea id="nhg-cron-cmd" class="nhg-code nhg-cronline" data-cmd="<?php echo esc_attr($c['command']); ?>" readonly rows="3" dir="ltr"><?php echo esc_textarea($c['schedule'] . ' ' . $c['command']); ?></textarea>
                    <?php self::copy('nhg-cron-cmd', __('Copy command only', 'niva-guard')); ?>
                    <p class="nhg-hint"><?php esc_html_e('This is the full line (schedule + command), ready for crontab. In the cPanel form, enter the schedule in the time fields and paste only the part after it into the Command field.', 'niva-guard'); ?></p>
                    <details class="nhg-details">
                        <summary><?php esc_html_e('Other panels and alternative command', 'niva-guard'); ?></summary>
                        <?php foreach ($c['variants'] as $i => $v) : ?>
                            <label class="nhg-label" for="nhg-cron-v<?php echo (int) $i; ?>"><bdi><?php echo esc_html($v[0]); ?></bdi></label>
                            <textarea id="nhg-cron-v<?php echo (int) $i; ?>" class="nhg-code nhg-cronline" data-cmd="<?php echo esc_attr($v[1]); ?>" readonly rows="2" dir="ltr"><?php echo esc_textarea($c['schedule'] . ' ' . $v[1]); ?></textarea>
                            <?php self::copy('nhg-cron-v' . (int) $i); ?>
                        <?php endforeach; ?>
                        <label class="nhg-label" for="nhg-cron-cfg"><?php esc_html_e('If wp-config.php cannot be changed automatically, add this line above “That’s all, stop editing!”:', 'niva-guard'); ?></label>
                        <textarea id="nhg-cron-cfg" class="nhg-code" readonly rows="1" dir="ltr">define( 'DISABLE_WP_CRON', true );</textarea>
                        <?php self::copy('nhg-cron-cfg'); ?>
                    </details>
                </div>
            </div>
        </div>
        <?php
    }

    /* ───────────── Advanced ───────────── */

    private static function more(): void {
        $watched = empty(self::$s['breaker']) ? [] : NIVAWPG_Settings::breaker();
        ?>
        <div class="nhg-grid nhg-side">
            <div class="nhg-card">
                <?php self::head(__('Auto circuit breaker', 'niva-guard'), __('Some servers sometimes cannot reach external services and wait 5 to 15 seconds every time. With this option, a host that keeps failing or is slow in a row is skipped for a while without waiting.', 'niva-guard')); ?>
                <div class="nhg-body">
                    <?php
                    self::option('breaker', __('Enable', 'niva-guard'), __('Off by default. License, payment, SMS and email services are never skipped.', 'niva-guard'));
                    self::number('breaker_hours', __('How long a failing host is skipped (hours)', 'niva-guard'), 1, 72);
                    self::number('breaker_fails', __('Consecutive failures before it activates', 'niva-guard'), 1, 5);
                    self::number('breaker_slow', __('A response slower than this (seconds) also counts as a failure', 'niva-guard'), 2, 30);
                    ?>
                    <div class="nhg-field">
                        <label class="nhg-label" for="nhg-exempt"><?php esc_html_e('Exempt hosts (one per line)', 'niva-guard'); ?></label>
                        <textarea id="nhg-exempt" name="nhg[breaker_off_text]" rows="4" dir="ltr" placeholder="example.com"><?php echo esc_textarea(implode("\n", array_diff((array) self::$s['breaker_off'], array_map('strval', array_keys($watched))))); ?></textarea>
                        <p class="nhg-hint"><?php esc_html_e('These hosts (and their subdomains) are never skipped, even if they are slow or failing. You can also exempt hosts from the table beside this one.', 'niva-guard'); ?></p>
                    </div>
                </div>
            </div>
            <div class="nhg-card">
                <?php self::head(__('Hosts being watched', 'niva-guard'), __('Only failures recorded since this option was switched on are shown. After the skip period ends it tries once more; if the host is healthy it is removed from the list.', 'niva-guard')); ?>
                <div class="nhg-body">
                    <?php if (!$watched) : ?>
                        <p class="nhg-empty"><?php esc_html_e('No host has been recorded yet.', 'niva-guard'); ?></p>
                    <?php else : ?>
                        <table class="nhg-tbl nhg-stack nhg-hosts">
                            <thead><tr><th><?php esc_html_e('Host', 'niva-guard'); ?></th><th><?php esc_html_e('Status', 'niva-guard'); ?></th><th><?php esc_html_e('Times activated', 'niva-guard'); ?></th><th><?php esc_html_e('Last error', 'niva-guard'); ?></th><th><?php esc_html_e('Exempt from the breaker', 'niva-guard'); ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($watched as $host => $e) :
                                $host = (string) $host;
                                $skipped = (int) ($e['until'] ?? 0) > time(); ?>
                                <tr>
                                    <td class="nhg-wide"><b><bdi dir="ltr"><?php echo esc_html($host); ?></bdi></b></td>
                                    <td data-l="<?php esc_attr_e('Status', 'niva-guard'); ?>">
                                        <?php if ($skipped) : ?>
                                            <span class="nhg-state bad"><?php echo esc_html(sprintf(/* translators: %s: date and time */ __('Skipped until %s', 'niva-guard'), self::date((int) $e['until']))); ?></span>
                                            <button type="submit" form="nhg-do-brk_reset" name="host" value="<?php echo esc_attr($host); ?>" class="button button-small"><?php esc_html_e('Release', 'niva-guard'); ?></button>
                                        <?php else : ?>
                                            <span class="nhg-state warn"><?php echo (int) ($e['fails'] ?? 0) > 0 ? esc_html(sprintf(/* translators: %s: number of consecutive failures so far */ __('Counting (%s)', 'niva-guard'), self::num($e['fails']))) : esc_html__('Waiting for next try', 'niva-guard'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-l="<?php esc_attr_e('Times activated', 'niva-guard'); ?>"><?php echo esc_html(self::num($e['trips'] ?? 0)); ?></td>
                                    <td data-l="<?php esc_attr_e('Last error', 'niva-guard'); ?>"><bdi><?php echo esc_html((string) ($e['err'] ?? '')); ?></bdi></td>
                                    <td data-l="<?php esc_attr_e('Exempt from the breaker', 'niva-guard'); ?>"><?php self::mini('nhg[breaker_off][]', $host, in_array($host, (array) self::$s['breaker_off'], true), __('Exempt from the breaker', 'niva-guard'), $host, 'nhg-plain'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <p class="nhg-acts"><button type="submit" form="nhg-do-brk_reset" class="button"><?php esc_html_e('Release all (clear the list)', 'niva-guard'); ?></button></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="nhg-grid nhg-side">
            <div>
                <div class="nhg-card">
                    <div class="nhg-head">
                        <h2><?php esc_html_e('Direct PHP connections', 'niva-guard'); ?></h2>
                        <p><?php self::html(__('Connections that bypass the WordPress API and go through <code>file_get_contents(\'http…\')</code> or <code>fopen</code> are also recorded in the same table and log (tag "PHP-GET"), and the blocking rules apply to them too.', 'niva-guard')); ?></p>
                    </div>
                    <div class="nhg-body">
                        <?php self::option('deep', __('Enable deep tracking', 'niva-guard'), __('Off by default. Try it on a test site first.', 'niva-guard')); ?>
                        <?php if (!ini_get('allow_url_fopen')) : ?><p class="nhg-note bad"><?php esc_html_e('allow_url_fopen is disabled on this host; this section has no effect.', 'niva-guard'); ?></p><?php endif; ?>
                        <p class="nhg-hint"><?php self::html(__('Limits: <code>curl_exec</code> and <code>fsockopen</code> cannot be intercepted live in plain PHP; the code scan finds them. If a plugin reads <code>$http_response_header</code> or <code>get_headers()</code>, it may not receive the header data while this option is on; if anything breaks, turn this switch off. Requests made by WordPress core itself (without a calling plugin) are left untouched.', 'niva-guard')); ?></p>
                    </div>
                </div>
                <?php if (NIVAWPG_Server::can_files()) :
                    $status = NIVAWPG_Setup::loader_status(); ?>
                    <div class="nhg-card">
                        <?php self::head(__('mu-plugin loader', 'niva-guard'), __('Makes the plugin load before all the others so no connection escapes it.', 'niva-guard')); ?>
                        <div class="nhg-body">
                            <?php
                            self::option('loader_on', __('Load before other plugins (mu-plugin loader)', 'niva-guard'), __('Creates one small file in wp-content/mu-plugins. Nothing is created outside the plugin folder until you turn this on and save.', 'niva-guard'));
                            $wanted = !empty(self::$s['loader_on']);

                            if ($wanted || in_array($status, ['installed', 'outdated'], true)) {
                                self::state(__('mu-plugin file', 'niva-guard'), ...([
                                    'installed'  => [__('Installed and active', 'niva-guard'), 'ok'],
                                    'outdated'   => [__('Outdated', 'niva-guard'), 'warn'],
                                    'unwritable' => [__('The mu-plugins folder is not writable', 'niva-guard'), 'bad'],
                                ][$status] ?? [__('Not installed', 'niva-guard'), 'warn']));
                            }

                            if ($wanted && $status !== 'installed') {
                                echo '<p class="nhg-acts"><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=nivawpg_loader'), 'nivawpg_loader')) . '">' . esc_html__('Install / repair again', 'niva-guard') . '</a></p>';
                            }
                            ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="nhg-card">
                    <?php self::head(__('When the plugin is deleted', 'niva-guard'), __('Your settings are kept, so they are back when you install the plugin again. The report, the log and the files outside the plugin folder are always removed.', 'niva-guard')); ?>
                    <div class="nhg-body">
                        <?php self::option('wipe', __('Delete the settings too', 'niva-guard'), ''); ?>
                    </div>
                </div>
            </div>

            <div class="nhg-card">
                <div class="nhg-head">
                    <h2><?php esc_html_e('Plugin code scan', 'niva-guard'); ?></h2>
                    <p><?php self::html(__('Reads the PHP files of all plugins and themes and lists where <code>curl</code>, <code>fsockopen</code> or <code>file_get_contents(\'http…\')</code> is written directly. It does not run or block anything; it only tells you which plugin has the “ability to connect silently”.', 'niva-guard')); ?></p>
                </div>
                <?php self::scan(); ?>
            </div>
        </div>
        <?php
    }

    /** Result of the code scan. */
    private static function scan(): void {
        $scan = NIVAWPG_Scan::get();
        ?>
        <div class="nhg-body">
            <p class="nhg-acts">
                <button type="submit" form="nhg-do-scan" class="button button-primary" id="nhg-scan"><?php esc_html_e('Scan plugin code', 'niva-guard'); ?></button>
                <?php if (!empty($scan['time'])) : ?><span class="nhg-hint"><?php echo esc_html(sprintf(/* translators: 1: date and time, 2: number of files */ __('Last scan: %1$s, %2$s files', 'niva-guard'), self::date((int) $scan['time']), self::num($scan['files']))); ?></span><?php endif; ?>
            </p>
            <div id="nhg-scanbar" hidden><progress max="100" value="0" aria-labelledby="nhg-scantext"></progress><p class="nhg-hint" id="nhg-scantext" role="status"></p></div>
            <?php if (!empty($scan['time']) && !$scan['plugins']) : ?><p class="nhg-empty"><?php esc_html_e('Nothing found.', 'niva-guard'); ?></p><?php endif; ?>

            <?php foreach ($scan['plugins'] as $slug => $e) :
                $files = (array) ($e['files'] ?? []);
                $hosts = [];

                foreach ($files as $f) {
                    $hosts += array_flip((array) ($f['h'] ?? []));
                } ?>
                <details class="nhg-found">
                    <summary>
                        <b><?php echo esc_html(self::name((string) $slug)); ?></b>
                        <span class="nhg-tag own"><?php echo esc_html(sprintf(/* translators: %s: number of places in the code */ __('Own code: %s', 'niva-guard'), self::num($e['own_n']))); ?></span>
                        <span class="nhg-tag"><?php echo esc_html(sprintf(/* translators: %s: number of places in the code */ __('Libraries: %s', 'niva-guard'), self::num($e['lib_n']))); ?></span>
                        <?php if ($hosts) : ?><small><bdi dir="ltr"><?php echo esc_html(implode('  ', array_slice(array_keys($hosts), 0, 3)) . (count($hosts) > 3 ? ' …' : '')); ?></bdi></small><?php endif; ?>
                    </summary>
                    <table class="nhg-tbl nhg-stack">
                        <thead><tr><th><?php esc_html_e('File', 'niva-guard'); ?></th><th><?php esc_html_e('Type', 'niva-guard'); ?></th><th><?php esc_html_e('Line', 'niva-guard'); ?></th><th><?php esc_html_e('Site / fixed IP inside the file', 'niva-guard'); ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($files as $f) :
                            $lines = array_unique(array_merge([], ...array_values((array) $f['k'])));
                            sort($lines); ?>
                            <tr>
                                <td class="nhg-wide"><?php self::address($f['f']); ?><?php if (!empty($f['lib'])) : ?> <span class="nhg-tag"><?php esc_html_e('Library', 'niva-guard'); ?></span><?php endif; ?></td>
                                <td data-l="<?php esc_attr_e('Type', 'niva-guard'); ?>"><bdi dir="ltr"><?php echo esc_html(implode(', ', array_map(static fn($k) => self::KINDS[$k] ?? $k, array_keys((array) $f['k'])))); ?></bdi></td>
                                <td data-l="<?php esc_attr_e('Line', 'niva-guard'); ?>"><bdi dir="ltr"><?php echo esc_html(implode(', ', array_slice($lines, 0, 6))); ?></bdi></td>
                                <td data-l="<?php esc_attr_e('Site / fixed IP inside the file', 'niva-guard'); ?>"><?php if (!empty($f['h'])) : ?><bdi dir="ltr"><?php echo esc_html(implode('  ', $f['h'])); ?></bdi><?php else : ?><span class="nhg-dim"><?php esc_html_e('No fixed address — the destination comes from settings or input at run time', 'niva-guard'); ?></span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endforeach; ?>
            <?php if ($scan['plugins']) : ?><p class="nhg-note"><?php esc_html_e('A high count inside libraries is usually harmless. False positives are possible too (for example curl for a local address); to be sure, look for that plugin in the connections table.', 'niva-guard'); ?></p><?php endif; ?>
        </div>
        <?php
    }

    /* ───────────── Messages after an action ───────────── */

    private static function messages(): void {
        // Flags of our own redirects: they only choose one of the texts below, nothing is stored from them
        $q = static fn(string $key): string => isset($_GET[$key]) ? sanitize_key(wp_unslash($_GET[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $good = [];
        $bad = [];
        $info = [];

        foreach ([
            'saved'   => __('✓ Settings saved.', 'niva-guard'),
            'cleared' => __('✓ Connection report and log file cleared.', 'niva-guard'),
            'purged'  => __('✓ The stored license answers were removed.', 'niva-guard'),
            'brk'     => __('✓ Skipped hosts were released.', 'niva-guard'),
        ] as $key => $text) {
            if ($q($key) !== '') {
                $good[] = $text;
            }
        }

        $trial = [
            'new'    => __('✓ The new blocks are on trial. If you do not keep them, they open again by themselves.', 'niva-guard'),
            'kept'   => __('✓ The block stays.', 'niva-guard'),
            'opened' => __('✓ The connection is open.', 'niva-guard'),
        ][$q('trial')] ?? '';

        if ($trial !== '') {
            $good[] = $trial;
        }

        if ($q('limit') !== '') {
            $info[] = __('Payment, SMS and email services always keep their own time, so they got no limit.', 'niva-guard');
        }

        if ($q('scanned') === 'more') {
            $info[] = __('The scan is not finished yet. Press “Scan plugin code” again to continue.', 'niva-guard');
        } elseif ($q('scanned') !== '') {
            $good[] = __('✓ Plugin code scan completed.', 'niva-guard');
        }

        if ($q('loader') === 'ok') {
            $good[] = __('✓ Loader installed.', 'niva-guard');
        } elseif ($q('loader') !== '') {
            $bad[] = __('✕ Loader installation failed (the mu-plugins folder is not writable).', 'niva-guard');
        }

        switch ($q('srv')) {
            case '':
                break;
            case 'ok':
                $good[] = '✓ ' . __('.htaccess is up to date (a backup was saved).', 'niva-guard');
                break;
            case 'removed':
                $good[] = '✓ ' . __('The .htaccess block was removed.', 'niva-guard');
                break;
            case 'html_ok':
                $good[] = '✓ ' . __('404.html was regenerated.', 'niva-guard');
                break;
            case 'nginx':
                $info[] = __('This server uses Nginx, which does not use .htaccess. Use the Nginx snippet below.', 'niva-guard');
                break;
            case 'off':
                $bad[] = '✕ ' . __('Enable Fast 404 and save first.', 'niva-guard');
                break;
            case 'html_fail':
                $bad[] = '✕ ' . __('Could not write 404.html — download it and upload it to the site root.', 'niva-guard');
                break;
            case 'rolled_back':
                $bad[] = '✕ ' . __('The site returned a server error after the change, so .htaccess was restored and Fast 404 was switched off.', 'niva-guard');
                break;
            default:
                $bad[] = '✕ ' . __('Could not write .htaccess — download the snippet below and add it yourself.', 'niva-guard');
        }

        switch ($q('cron')) {
            case '':
                break;
            case 'custom':
            case 'custom_off':
                $info[] = __('DISABLE_WP_CRON is already defined in wp-config.php by you, so it was left untouched.', 'niva-guard');
                break;
            case 'rolled_back':
                $bad[] = '✕ ' . __('The site returned a server error after the change, so wp-config.php was restored.', 'niva-guard');
                break;
            case 'nomarker':
                $bad[] = '✕ ' . __('Could not find the right place in wp-config.php — add the line shown in the cron card yourself.', 'niva-guard');
                break;
            default:
                $bad[] = '✕ ' . __('wp-config.php could not be changed automatically — add the line shown in the cron card yourself.', 'niva-guard');
        }

        foreach (['bad' => $bad, 'info' => $info, 'good' => $good] as $tone => $list) {
            foreach ($list as $text) {
                echo '<div class="nhg-flash ' . esc_attr($tone) . '" role="' . ($tone === 'bad' ? 'alert' : 'status') . '">' . esc_html(self::t($text)) . '</div>';
            }
        }

        $ended = count(array_filter((array) self::$s['trial'], static fn($until) => (int) $until <= time()));

        if ($ended) {
            echo '<div class="nhg-flash info nhg-withbtn" role="status">' . esc_html(sprintf(/* translators: %s: number of blocks */ __('Trials that have ended: %s. These connections are open again.', 'niva-guard'), self::num($ended))) . ' <button type="button" class="button" data-open="links">' . esc_html__('Decide', 'niva-guard') . '</button></div>';
        }

        NIVAWPG_Alerts::show();
    }

    /* ───────────── Building blocks ───────────── */

    private static function head(string $title, string $text = ''): void {
        echo '<div class="nhg-head"><h2>' . esc_html(self::t($title)) . '</h2>' . ($text !== '' ? '<p>' . esc_html(self::t($text)) . '</p>' : '') . '</div>';
    }

    /** A switch with a title and an explanation. */
    private static function option(string $key, string $title, string $hint = ''): void {
        echo '<label class="nhg-opt"><span class="nhg-sw"><input type="checkbox" name="nhg[' . esc_attr($key) . ']" value="1"' . checked(!empty(self::$s[$key]), true, false) . '><span></span></span><span><b>' . esc_html(self::t($title)) . '</b>' . ($hint !== '' ? '<small>' . esc_html(self::t($hint)) . '</small>' : '') . '</span></label>';
    }

    /** A switch in a table; its label is read out completely and shown beside it on a phone. */
    private static function mini(string $name, string $value, bool $on, string $label, string $of, string $class, array $data = []): void {
        echo '<label class="nhg-mini"><span class="nhg-sw' . (strpos($class, 'bad') !== false ? ' bad' : '') . '"><input type="checkbox" class="' . esc_attr($class) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" aria-label="' . esc_attr($label . ': ' . $of) . '"';

        foreach ($data as $k => $v) {
            echo ' ' . esc_attr($k) . '="' . esc_attr($v) . '"';
        }

        checked($on);
        echo '><span></span></span><span class="nhg-mini-t" aria-hidden="true">' . esc_html($label) . '</span></label>';
    }

    private static function number(string $key, string $label, int $min, int $max, string $hint = ''): void {
        echo '<label class="nhg-row"><span class="nhg-label">' . esc_html($label) . '</span><input type="number" class="small-text" name="nhg[' . esc_attr($key) . ']" min="' . (int) $min . '" max="' . (int) $max . '" value="' . (int) self::$s[$key] . '"></label>' . ($hint !== '' ? '<p class="nhg-hint">' . esc_html($hint) . '</p>' : '');
    }

    /** One line of a status list. */
    private static function state(string $label, string $text, string $tone): void {
        echo '<div class="nhg-row"><span>' . esc_html(self::t($label)) . '</span><span class="nhg-state ' . esc_attr($tone) . '">' . esc_html(self::t($text)) . '</span></div>';
    }

    private static function type(string $type): void {
        $t = NIVAWPG_Rules::types()[$type] ?? ['—', '#4b5563'];
        echo '<span class="nhg-type"><i style="background:' . esc_attr($t[1]) . '"></i>' . esc_html($t[0]) . '</span>';
    }

    /** A web address: written left to right, but aligned with the text around it. */
    private static function address(string $address): void {
        echo '<span class="nhg-addr"><bdi dir="ltr">' . str_replace('/', '/<wbr>', esc_html($address)) . '</bdi></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here; <wbr> lets a long address break after a slash
    }

    /** "Copy" button of a text box, and optionally one for the part in its data-cmd. */
    private static function copy(string $target, string $second = '', bool $paragraph = true): void {
        echo $paragraph ? '<p class="nhg-acts">' : '';
        echo '<button type="button" class="button nhg-copy" data-target="' . esc_attr($target) . '">' . esc_html__('Copy', 'niva-guard') . '</button>';

        if ($second !== '') {
            echo ' <button type="button" class="button nhg-copy" data-part="cmd" data-target="' . esc_attr($target) . '">' . esc_html($second) . '</button>';
        }

        echo $paragraph ? '</p>' : '';
    }

    private static function download(string $what): string {
        return wp_nonce_url(admin_url('admin-post.php?action=nivawpg_download&what=' . $what), 'nivawpg_download');
    }

    /* ───────────── Texts, numbers and names ───────────── */

    private static function say(string $text): void {
        echo esc_html(self::t($text));
    }

    /** A text of ours with simple formatting. */
    private static function html(string $text): void {
        echo wp_kses(self::t($text), ['b' => [], 'code' => [], 'a' => ['href' => []]]);
    }

    /** Names that start with a dot or a digit fall apart in a right-to-left sentence ("404.html" would read "html.404"); an invisible mark keeps them together. */
    private static function t(string $text): string {
        return is_rtl() ? (string) preg_replace('/(?<![A-Za-z0-9_\/.\x{200E}-])(?=\.(?:htaccess|env)\b|404\.html|# BEGIN|\/old)/u', "\u{200E}", $text) : $text;
    }

    public static function digits(string $text): string {
        return strpos(determine_locale(), 'fa') === 0 ? strtr($text, self::FA_DIGITS) : $text; // Persian digits only for Persian
    }

    /** @param int|float $n */
    private static function num($n, int $decimals = 0): string {
        if (strpos(determine_locale(), 'fa') === 0) {
            return strtr(number_format((float) $n, $decimals, '.', ','), self::FA_DIGITS + ['.' => "\u{066B}", ',' => "\u{066C}"]);
        }

        return number_format_i18n((float) $n, $decimals);
    }

    private static function time(float $s): string {
        if ($s < 1) {
            $text = sprintf(/* translators: %s: number of milliseconds */ __('%s ms', 'niva-guard'), self::num(round($s * 1000)));
        } elseif ($s < 120) {
            $text = sprintf(/* translators: %s: number of seconds */ __('%s s', 'niva-guard'), self::num($s, 1));
        } elseif ($s < 2 * HOUR_IN_SECONDS) {
            $text = sprintf(/* translators: %s: number of minutes */ __('%s min', 'niva-guard'), self::num($s / 60, 1));
        } else {
            $text = sprintf(/* translators: %s: number of hours */ __('%s h', 'niva-guard'), self::num($s / HOUR_IN_SECONDS, 1));
        }

        return str_replace(' ', "\u{00A0}", $text); // A number and its unit stay on one line
    }

    /** Width or height of a part of a chart. */
    private static function share(float $part, float $all): string {
        return number_format($all > 0 ? min(100, max(0.6, 100 * $part / $all)) : 0, 2, '.', '') . '%';
    }

    /** A day of the report (Ymd) as a date. */
    private static function day(int $day): string {
        $d = \DateTimeImmutable::createFromFormat('!Ymd', (string) $day, wp_timezone());

        return $d ? self::digits((string) wp_date('Y/m/d', $d->getTimestamp())) : '';
    }

    public static function date(int $time): string {
        return self::digits((string) wp_date('Y/m/d H:i', $time));
    }

    /** Readable name of a plugin or theme in the report. */
    public static function name(string $slug): string {
        self::$active = self::$active ?: self::active_plugins();

        if (isset(self::$active[$slug])) {
            return self::$active[$slug];
        }

        if (strpos($slug, 'theme:') === 0) {
            $theme = wp_get_theme(substr($slug, 6));

            return sprintf(/* translators: %s: theme name */ __('Theme: %s', 'niva-guard'), $theme->exists() ? wp_strip_all_tags($theme->get('Name')) : substr($slug, 6));
        }

        return strpos($slug, 'mu:') === 0 ? substr($slug, 3) : $slug;
    }

    /** Display label of a widget source (stored in English). */
    private static function widget_source(string $source): string {
        if ($source === 'WordPress core') {
            return __('WordPress core', 'niva-guard');
        }

        return self::name(strpos($source, 'Theme: ') === 0 ? 'theme:' . substr($source, 7) : $source);
    }

    /** @return array<string,string> Slug => name of the active plugins, without this one. */
    private static function active_plugins(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all = get_plugins();
        $files = (array) get_option('active_plugins', []);
        $files = is_multisite() ? array_merge($files, array_keys((array) get_site_option('active_sitewide_plugins', []))) : $files;
        $out = [];

        foreach ($files as $file) {
            $file = (string) $file;

            if ($file !== plugin_basename(NIVAWPG_FILE)) {
                $slug = strpos($file, '/') !== false ? dirname($file) : basename($file, '.php');
                $out[$slug] = isset($all[$file]['Name']) ? wp_strip_all_tags($all[$file]['Name']) : $slug;
            }
        }

        natcasesort($out);

        return $out;
    }
}
