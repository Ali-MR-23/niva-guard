<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Warnings about things that go wrong silently: the scheduled tasks of WordPress have stopped, or a server is being skipped by the circuit breaker.
 * They are shown on the dashboard and on the settings page, with a number beside the menu entry; each one can be hidden for a week.
 * Finding them needs no query: everything is read from options WordPress has loaded already.
 */
final class NIVAWPG_Alerts {

    /** @var array<int,string[]> Alerts per site id: "cron" (tasks do not run), "cron_fail" (the last run broke off) and "host:name". */
    private static array $keys = [];

    public static function boot(): void {
        add_action('admin_notices', [self::class, 'dashboard']);
        add_action('admin_post_nivawpg_quiet', [self::class, 'quiet']);
    }

    /** @return string[] */
    public static function keys(): array {
        $blog = get_current_blog_id();

        if (isset(self::$keys[$blog])) {
            return self::$keys[$blog];
        }

        $s = NIVAWPG_Settings::get();
        $keys = [];

        if (!empty($s['warn'])) {
            if (self::cron_stopped($s)) {
                $keys[] = 'cron';
            } elseif (NIVAWPG_Settings::state('cron_fail', 0)) {
                $keys[] = 'cron_fail';
            }

            foreach (!empty($s['enabled']) && !empty($s['breaker']) ? NIVAWPG_Settings::breaker() : [] as $host => $e) {
                if ((int) ($e['until'] ?? 0) > time()) {
                    $keys[] = 'host:' . $host;
                }
            }
        }

        $quiet = (array) NIVAWPG_Settings::state('quiet', []);

        return self::$keys[$blog] = array_values(array_filter($keys, static fn($k) => (int) ($quiet[$k] ?? 0) < time()));
    }

    /** Do the scheduled tasks of WordPress no longer run? */
    private static function cron_stopped(array $s): bool {
        $due = NIVAWPG_Server::cron_due();
        $own = !empty($s['cron_off']);
        $server = $own || (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON);
        $grace = $own ? max(15, 3 * (int) $s['cron_every']) * MINUTE_IN_SECONDS : ($server ? 3 : 1) * HOUR_IN_SECONDS;

        if (!$due || time() - $due <= $grace) {
            return false;
        }

        if ($server) {
            return true;
        }

        // The built-in cron is started by visits: after a quiet night the first page finds old tasks. Only a task that is still waiting ten minutes later has a problem.
        [$task, $seen] = array_pad((array) NIVAWPG_Settings::state('cron_late', []), 2, 0);

        if ((int) $task !== $due) {
            NIVAWPG_Settings::set_state(['cron_late' => [$due, time()]]);

            return false;
        }

        return time() - (int) $seen > 10 * MINUTE_IN_SECONDS;
    }

    public static function dashboard(): void {
        $screen = get_current_screen();

        if ($screen && $screen->id === 'dashboard' && current_user_can('manage_options')) {
            self::show();
        }
    }

    /** Prints the alerts as WordPress notices. */
    public static function show(): void {
        $keys = self::keys();

        if (!$keys) {
            return;
        }

        require_once NIVAWPG_DIR . 'includes/class-nhg-page.php'; // Names of plugins, dates and digits are written as on the settings page
        $hosts = array_map(static fn($k) => substr($k, 5), array_filter($keys, static fn($k) => strpos($k, 'host:') === 0));

        if (in_array('cron', $keys, true)) {
            self::notice('cron', __('Scheduled tasks are not running.', 'niva-guard'), [esc_html(self::cron_text())], 'server', __('Set up the server cron job', 'niva-guard'));
        } elseif (in_array('cron_fail', $keys, true)) {
            $fail = NIVAWPG_Server::cron_last()['fail'];
            self::notice('cron_fail', __('The last run of the scheduled tasks broke off with an error.', 'niva-guard'), [
                esc_html__('The tasks that were still waiting did not run. Give this message to the developer of the plugin it names:', 'niva-guard') . ' <code dir="ltr">' . esc_html((string) ($fail['msg'] ?? '')) . '</code>',
            ], 'server', __('Cron activity', 'niva-guard'));
        }

        if ($hosts) {
            self::notice('hosts', __('Some servers do not answer and are being skipped.', 'niva-guard'), self::host_lines($hosts), 'more', __('Release or exempt a server', 'niva-guard'));
        }
    }

    private static function cron_text(): string {
        $late = sprintf(/* translators: %s: time span such as 5 minutes */ __('The oldest task should have run %s ago (scheduled posts, emails, backups, shop jobs).', 'niva-guard'), NIVAWPG_Page::digits(human_time_diff(NIVAWPG_Server::cron_due())));

        if (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) {
            $why = __('WordPress starts them during visits, and that does not work on this site; often the host blocks requests of a site to itself. A server cron job solves this.', 'niva-guard');
        } elseif (NIVAWPG_Server::can_files()) {
            $why = __('The built-in cron is switched off, and no server cron job arrives. Check it in your hosting panel; the right command is in the settings.', 'niva-guard');
        } else {
            $why = __('The built-in cron is switched off, and no server cron job arrives for this site. Tell the administrator of the network.', 'niva-guard');
        }

        return $late . ' ' . $why;
    }

    /** @param string[] $hosts */
    private static function host_lines(array $hosts): array {
        $state = NIVAWPG_Settings::breaker();
        $users = NIVAWPG_Report::users($hosts);
        $lines = [];

        foreach (array_slice($hosts, 0, 5) as $host) {
            $line = sprintf(/* translators: 1: server name, 2: date and time */ esc_html__('%1$s is skipped until %2$s.', 'niva-guard'), '<b><bdi dir="ltr">' . esc_html($host) . '</bdi></b>', esc_html(NIVAWPG_Page::date((int) $state[$host]['until'])));

            if (!empty($users[$host])) {
                $line .= ' ' . sprintf(/* translators: %s: names of plugins */ esc_html__('Used by: %s', 'niva-guard'), '<bdi>' . esc_html(implode(wp_get_list_item_separator(), array_map([NIVAWPG_Page::class, 'name'], $users[$host]))) . '</bdi>');
            }

            $lines[] = $line;
        }

        if (count($hosts) > 5) {
            $lines[] = sprintf(/* translators: %s: number of servers */ esc_html__('And %s more.', 'niva-guard'), esc_html(NIVAWPG_Page::digits((string) (count($hosts) - 5))));
        }

        return $lines;
    }

    /** @param string[] $lines Escaped HTML */
    private static function notice(string $what, string $title, array $lines, string $tab, string $button): void {
        $quiet = wp_nonce_url(admin_url('admin-post.php?action=nivawpg_quiet&what=' . $what), 'nivawpg_quiet');
        // Text at the start of the line and the buttons at its end (from right to left: on the left); on a narrow screen they go below the text.
        // The style is written here because the dashboard does not load the style sheet of the settings page.
        echo '<div class="notice notice-warning nivawpg-alert" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0 24px"><p style="flex:1 1 360px"><b>NIVA Guard: ' . esc_html($title) . '</b><br>' . wp_kses(implode('<br>', $lines), ['b' => [], 'br' => [], 'bdi' => ['dir' => []], 'code' => ['dir' => []]]) . '</p>'
            . '<p style="display:flex;flex-wrap:wrap;align-items:center;gap:6px 16px"><a class="button" href="' . esc_url(NIVAWPG_Admin::url([], $tab)) . '">' . esc_html($button) . '</a> <a class="button-link" href="' . esc_url($quiet) . '">' . esc_html__('Hide for a week', 'niva-guard') . '</a></p></div>';
    }

    /** Hides an alert for a week. */
    public static function quiet(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'niva-guard'), '', ['response' => 403]);
        }

        check_admin_referer('nivawpg_quiet');
        $what = isset($_GET['what']) ? sanitize_key(wp_unslash($_GET['what'])) : '';
        $quiet = array_filter((array) NIVAWPG_Settings::state('quiet', []), static fn($until) => (int) $until > time());

        foreach (self::keys() as $key) {
            if ($key === $what || ($what === 'hosts' && strpos($key, 'host:') === 0)) {
                $quiet[$key] = time() + WEEK_IN_SECONDS;
            }
        }

        NIVAWPG_Settings::set_state(['quiet' => $quiet]);
        wp_safe_redirect(wp_get_referer() ?: NIVAWPG_Admin::url());
        exit;
    }
}
