<?php
/**
 * Overview
 *
 * The Core › Overview screen: one place that answers "is this site OK?".
 * Shows the environment (live / staging, search engines, password,
 * maintenance), the latest Security Audit result, autoload size, image
 * optimization progress and recent 404s, plus a "Needs attention" list
 * that links to each fix. Read-only: it never runs a check itself, so it
 * stays cheap to load.
 *
 * @package CDG_Core
 * @since 1.15.0
 */

declare(strict_types=1);

class CDG_Core_Overview
{
    private CDG_Core $plugin;

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $s       = $this->plugin->get_settings();
        $env     = CDG_Core_Site_Access::detect_environment($this->plugin);
        $audit   = get_transient(CDG_Core_Security_Audit::TRANSIENT_KEY);
        $autoload = CDG_Core_Autoload_Audit::summary();
        $images  = CDG_Core_WebP_Bulk::summary();
        $notfound = $this->not_found_summary();

        $issues = $this->issues($s, $env, $audit, $autoload, $images);

        ?>
        <div class="wrap cdg-v2 cdg-ov">
            <?php
            CDG_Core_Admin::page_header(
                __('Overview', 'cdg-core'),
                '<a class="cdg-btn cdg-btn-secondary" href="' . esc_url(CDG_Core_Admin::settings_url()) . '">' . esc_html__('All settings', 'cdg-core') . '</a>'
            );
            ?>

            <?php $this->environment_card($s, $env); ?>

            <div class="cdg-ov-tiles">
                <?php
                // Security audit
                if (is_array($audit) && !empty($audit['results'])) {
                    $checks = (array) $audit['results'];
                    $passed = count(array_filter($checks, static fn($c) => ($c['status'] ?? '') === 'pass'));
                    $total  = count($checks);
                    $bad    = $total - $passed;
                    $this->tile(
                        __('Security audit', 'cdg-core'),
                        sprintf(/* translators: 1: passed, 2: total */ __('%1$d of %2$d', 'cdg-core'), $passed, $total),
                        $total ? (int) round($passed / $total * 100) : 0,
                        $bad ? 'warn' : 'ok',
                        $bad
                            ? sprintf(_n('%d check to review', '%d checks to review', $bad, 'cdg-core'), $bad)
                            : __('All checks passed', 'cdg-core'),
                        CDG_Core_Admin::page_url('cdg-security-audit')
                    );
                } else {
                    $this->tile(
                        __('Security audit', 'cdg-core'),
                        __('Not run', 'cdg-core'),
                        0,
                        'neutral',
                        __('Results expire after an hour — run it now', 'cdg-core'),
                        CDG_Core_Admin::page_url('cdg-security-audit')
                    );
                }

                // Autoload
                $pct  = $autoload['threshold'] > 0 ? (int) round($autoload['bytes'] / $autoload['threshold'] * 100) : 0;
                $this->tile(
                    __('Autoloaded options', 'cdg-core'),
                    size_format($autoload['bytes'], 0),
                    min(100, $pct),
                    $pct >= 100 ? 'bad' : ($pct >= 75 ? 'warn' : 'ok'),
                    sprintf(
                        /* translators: 1: percent, 2: size limit */
                        __('%1$d%% of the %2$s WordPress warns at', 'cdg-core'),
                        $pct,
                        size_format($autoload['threshold'], 0)
                    ),
                    CDG_Core_Admin::page_url('cdg-autoload-options')
                );

                // Images
                $run    = $images['last_run'];
                $issues_n = is_array($run) ? count((array) ($run['issues'] ?? [])) : 0;
                $all    = $images['candidates'] + $images['webp'];
                if (!$images['enabled']) {
                    $this->tile(
                        __('Image optimization', 'cdg-core'),
                        __('Off', 'cdg-core'),
                        0,
                        'neutral',
                        __('Turn it on to convert uploads to WebP', 'cdg-core'),
                        CDG_Core_Admin::settings_url('media')
                    );
                } else {
                    $converted = is_array($run) ? (int) ($run['converted'] ?? 0) : 0;
                    $this->tile(
                        __('Images optimized', 'cdg-core'),
                        is_array($run) ? number_format_i18n($converted) : __('Not run', 'cdg-core'),
                        $all > 0 && is_array($run) ? min(100, (int) round($converted / max(1, $images['candidates']) * 100)) : 0,
                        $issues_n ? 'warn' : (is_array($run) ? 'ok' : 'neutral'),
                        $issues_n
                            ? sprintf(_n('%d image skipped or failed', '%d images skipped or failed', $issues_n, 'cdg-core'), $issues_n)
                            : (is_array($run)
                                ? sprintf(__('Last run %s ago', 'cdg-core'), human_time_diff((int) ($run['finished_at'] ?? time())))
                                : __('Existing images haven’t been optimized', 'cdg-core')),
                        CDG_Core_Admin::settings_url('media') . '#cdg-card-image-optimization'
                    );
                }

                // 404s
                $this->tile(
                    __('Broken URLs hit this week', 'cdg-core'),
                    number_format_i18n($notfound['hits']),
                    -1,
                    'neutral',
                    $notfound['top'] !== ''
                        ? sprintf(/* translators: 1: URL, 2: hits */ __('Most hit: %1$s (%2$s all time)', 'cdg-core'), $notfound['top'], number_format_i18n($notfound['top_hits']))
                        : __('No broken links logged', 'cdg-core'),
                    CDG_Core_Admin::page_url('cdg-redirects', ['view' => 'log'])
                );
                ?>
            </div>

            <div class="cdg-ov-split">
                <section class="cdg-card">
                    <div class="cdg-card-header">
                        <div class="cdg-card-title-row">
                            <h2 class="cdg-card-title"><?php esc_html_e('Needs attention', 'cdg-core'); ?></h2>
                            <span class="cdg-ov-count"><?php echo esc_html(sprintf(_n('%d item', '%d items', count($issues), 'cdg-core'), count($issues))); ?></span>
                        </div>
                    </div>
                    <?php if (empty($issues)): ?>
                        <div class="cdg-ov-empty">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                            <?php esc_html_e('Nothing needs attention right now.', 'cdg-core'); ?>
                        </div>
                    <?php else: ?>
                        <ul class="cdg-ov-issues">
                            <?php foreach ($issues as $i): ?>
                                <li>
                                    <span class="cdg-ov-dot cdg-ov-dot-<?php echo esc_attr($i['level']); ?>" aria-hidden="true"></span>
                                    <div class="cdg-ov-issue-text">
                                        <strong><?php echo esc_html($i['title']); ?></strong>
                                        <span><?php echo esc_html($i['desc']); ?></span>
                                    </div>
                                    <a href="<?php echo esc_url($i['url']); ?>"><?php echo esc_html($i['action']); ?></a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <section class="cdg-card">
                    <div class="cdg-card-header"><h2 class="cdg-card-title"><?php esc_html_e('Quick actions', 'cdg-core'); ?></h2></div>
                    <div class="cdg-ov-actions">
                        <?php
                        $actions = [
                            [__('Add a redirect', 'cdg-core'), CDG_Core_Admin::page_url('cdg-redirects')],
                            [__('Image tools', 'cdg-core'), CDG_Core_Admin::settings_url('media') . '#cdg-card-image-optimization'],
                            [__('Run the security audit', 'cdg-core'), CDG_Core_Admin::page_url('cdg-security-audit')],
                            [
                                empty($s['maintenance_enabled']) ? __('Turn on maintenance mode', 'cdg-core') : __('Turn off maintenance mode', 'cdg-core'),
                                CDG_Core_Admin::settings_url('site_access') . '#cdg-card-maintenance-mode',
                            ],
                        ];
                        if (!empty($s['enable_documentation']) && class_exists('CDG_Core_Documentation')) {
                            array_splice($actions, 1, 0, [[
                                __('New documentation article', 'cdg-core'),
                                admin_url('post-new.php?post_type=' . CDG_Core_Documentation::POST_TYPE),
                            ]]);
                        }
                        foreach ($actions as [$label, $url]): ?>
                            <a href="<?php echo esc_url($url); ?>">
                                <?php echo esc_html($label); ?>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </section>
            </div>
        </div>
        <?php
    }

    /**
     * @param array<string, mixed> $s
     */
    private function environment_card(array $s, string $env): void
    {
        $home = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $live = (string) wp_parse_url((string) ($s['live_site_url'] ?? ''), PHP_URL_HOST);

        if ($env === 'staging') {
            $title = __('This is a staging site', 'cdg-core');
            $desc = $live !== ''
                ? sprintf(/* translators: 1: this host, 2: live host */ __('You’re on %1$s. The live site is %2$s, so Core keeps this copy out of search engines.', 'cdg-core'), $home, $live)
                : sprintf(__('WordPress reports %s as a non-production environment.', 'cdg-core'), $home);
            $tone = 'staging';
        } elseif ($env === 'live') {
            $title = __('This is the live site', 'cdg-core');
            $desc = sprintf(__('%s matches the Live Site URL in Site Access.', 'cdg-core'), $home);
            $tone = 'live';
        } else {
            $title = __('Live or staging? Not set', 'cdg-core');
            $desc = __('Set the Live Site URL so Core can keep staging copies out of search engines.', 'cdg-core');
            $tone = 'unknown';
        }

        $hidden = $env === 'staging' && !empty($s['staging_noindex']);
        $pills = [
            $hidden || !get_option('blog_public') ? __('Hidden from search', 'cdg-core') : __('Visible to search', 'cdg-core'),
            !empty($s['site_password_enabled']) ? __('Password on', 'cdg-core') : __('Password off', 'cdg-core'),
            !empty($s['maintenance_enabled']) ? __('Maintenance on', 'cdg-core') : __('Maintenance off', 'cdg-core'),
        ];
        ?>
        <section class="cdg-card cdg-ov-env cdg-ov-env-<?php echo esc_attr($tone); ?>" aria-label="<?php esc_attr_e('Environment', 'cdg-core'); ?>">
            <span class="cdg-ov-env-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2 2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg></span>
            <div class="cdg-ov-env-text">
                <strong><?php echo esc_html($title); ?></strong>
                <span><?php echo esc_html($desc); ?></span>
            </div>
            <div class="cdg-ov-pills">
                <?php foreach ($pills as $p): ?><span><?php echo esc_html($p); ?></span><?php endforeach; ?>
            </div>
            <a href="<?php echo esc_url(CDG_Core_Admin::settings_url('site_access')); ?>"><?php esc_html_e('Site Access settings', 'cdg-core'); ?></a>
        </section>
        <?php
    }

    /**
     * @param string $tone ok|warn|bad|neutral
     */
    private function tile(string $label, string $value, int $pct, string $tone, string $note, string $url): void
    {
        ?>
        <a class="cdg-card cdg-ov-tile cdg-ov-<?php echo esc_attr($tone); ?>" href="<?php echo esc_url($url); ?>">
            <span class="cdg-ov-tile-label"><?php echo esc_html($label); ?></span>
            <span class="cdg-ov-tile-value"><?php echo esc_html($value); ?></span>
            <?php if ($pct >= 0): ?>
                <span class="cdg-ov-bar" aria-hidden="true"><span style="width:<?php echo (int) min(100, $pct); ?>%"></span></span>
            <?php endif; ?>
            <span class="cdg-ov-tile-note"><?php echo esc_html($note); ?></span>
        </a>
        <?php
    }

    /**
     * @param array<string, mixed>      $s
     * @param mixed                     $audit
     * @param array<string, int>        $autoload
     * @param array<string, mixed>      $images
     * @return array<int, array{level:string, title:string, desc:string, action:string, url:string}>
     */
    private function issues(array $s, string $env, $audit, array $autoload, array $images): array
    {
        $out = [];

        if ($env === 'unknown') {
            $out[] = [
                'level' => 'warn',
                'title' => __('The Live Site URL isn’t set', 'cdg-core'),
                'desc' => __('Without it, a staging copy of this site can be indexed by search engines.', 'cdg-core'),
                'action' => __('Set it', 'cdg-core'),
                'url' => CDG_Core_Admin::settings_url('site_access'),
            ];
        }
        if ($env === 'live' && !get_option('blog_public')) {
            $out[] = [
                'level' => 'bad',
                'title' => __('The live site is hidden from search engines', 'cdg-core'),
                'desc' => __('“Discourage search engines” is ticked under Settings › Reading.', 'cdg-core'),
                'action' => __('Open Reading settings', 'cdg-core'),
                'url' => admin_url('options-reading.php'),
            ];
        }
        if (!empty($s['maintenance_enabled'])) {
            $out[] = [
                'level' => 'warn',
                'title' => __('Maintenance mode is on', 'cdg-core'),
                'desc' => __('Visitors see the maintenance page instead of the site.', 'cdg-core'),
                'action' => __('Site Access', 'cdg-core'),
                'url' => CDG_Core_Admin::settings_url('site_access') . '#cdg-card-maintenance-mode',
            ];
        }

        if (is_array($audit) && !empty($audit['results'])) {
            foreach ((array) $audit['results'] as $c) {
                $status = (string) ($c['status'] ?? '');
                if ($status === 'pass') {
                    continue;
                }
                $out[] = [
                    'level' => $status === 'fail' ? 'bad' : 'warn',
                    'title' => (string) ($c['label'] ?? ''),
                    'desc' => wp_trim_words(html_entity_decode(wp_strip_all_tags((string) ($c['detail'] ?? '')), ENT_QUOTES), 24),
                    'action' => __('Open Security Audit', 'cdg-core'),
                    'url' => CDG_Core_Admin::page_url('cdg-security-audit'),
                ];
            }
        }

        if ($autoload['bytes'] > $autoload['threshold'] * 0.75) {
            $out[] = [
                'level' => $autoload['bytes'] > $autoload['threshold'] ? 'bad' : 'warn',
                'title' => sprintf(__('Autoloaded options are %s', 'cdg-core'), size_format($autoload['bytes'], 0)),
                'desc' => __('WordPress loads these on every request. Review the largest before disabling autoload.', 'cdg-core'),
                'action' => __('Open Autoloaded Options', 'cdg-core'),
                'url' => CDG_Core_Admin::page_url('cdg-autoload-options'),
            ];
        }

        $run = $images['last_run'];
        $n = is_array($run) ? count((array) ($run['issues'] ?? [])) : 0;
        if ($images['enabled'] && $n > 0) {
            $out[] = [
                'level' => 'neutral',
                'title' => sprintf(_n('%d image was skipped or failed', '%d images were skipped or failed', $n, 'cdg-core'), $n),
                'desc' => __('They stay as JPG/PNG. See which ones and why under Image Optimization.', 'cdg-core'),
                'action' => __('See which images', 'cdg-core'),
                'url' => CDG_Core_Admin::settings_url('media') . '#cdg-card-image-optimization',
            ];
        }

        return $out;
    }

    /**
     * @return array{hits:int, top:string, top_hits:int}
     */
    private function not_found_summary(): array
    {
        global $wpdb;
        $table = CDG_Core_Redirects::log_table();
        $since = gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS);

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is plugin-owned.
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) {
            return ['hits' => 0, 'top' => '', 'top_hits' => 0];
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $hits = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE last_seen >= %s", $since));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $top = $wpdb->get_row($wpdb->prepare("SELECT url, hits FROM $table WHERE last_seen >= %s ORDER BY hits DESC LIMIT 1", $since), ARRAY_A);

        return [
            'hits' => $hits,
            'top' => is_array($top) ? (string) wp_parse_url((string) $top['url'], PHP_URL_PATH) : '',
            'top_hits' => is_array($top) ? (int) $top['hits'] : 0,
        ];
    }
}
