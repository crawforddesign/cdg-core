<?php
/**
 * Autoload Audit
 *
 * Registers a Core -> Autoloaded Options page that lists the site's
 * autoloaded wp_options rows by size (mirroring the Site Health "Autoloaded
 * options could affect performance" check) and lets an admin flip autoload
 * off/on per option.
 *
 * Safety model:
 *   - Only the `autoload` column is ever touched. The option's stored value
 *     is never read back or rewritten, so there is no risk of corrupting or
 *     re-serializing data.
 *   - A hard-coded list of WordPress-core and CDG Core options can never be
 *     disabled through this screen, even via a crafted request.
 *   - Every change is appended to a small log (itself not autoloaded) with a
 *     one-click "Undo" link, so a change that turns out to break something
 *     can be reverted without touching phpMyAdmin.
 *
 * @package CDG_Core
 * @since 1.9.11
 */

declare(strict_types=1);

class CDG_Core_Autoload_Audit
{
    private const MENU_SLUG    = 'cdg-autoload-options';
    private const NONCE_ACTION = 'cdg_autoload_change';
    private const POST_ACTION  = 'cdg_autoload_change';
    private const BULK_NONCE   = 'cdg_autoload_bulk';
    private const BULK_ACTION  = 'cdg_autoload_bulk';
    private const LOG_OPTION   = 'cdg_autoload_change_log';
    private const LOG_MAX      = 200;
    private const LOG_DISPLAY  = 25;
    private const DISPLAY_LIMIT = 150;

    /**
     * WordPress's own Site Health threshold (introduced in WP 6.6) for the
     * "Autoloaded options could affect performance" warning.
     */
    public const WARN_THRESHOLD_BYTES = 800 * 1024;

    /**
     * Totals for the Core Overview screen.
     *
     * @return array{count:int, bytes:int, threshold:int, saved_bytes:int, saved_count:int}
     */
    public static function summary(): array
    {
        $log = get_option(self::LOG_OPTION, []);
        $totals = self::get_totals();
        $saved = self::get_disabled_totals(is_array($log) ? $log : []);
        return [
            'count' => $totals['count'],
            'bytes' => $totals['bytes'],
            'threshold' => self::WARN_THRESHOLD_BYTES,
            'saved_bytes' => $saved['bytes'],
            'saved_count' => $saved['count'],
        ];
    }

    /**
     * Autoload column values that mean "does NOT autoload" across both the
     * legacy yes/no scheme and the yes/no/on/off/auto-* scheme WP 6.6 added.
     */
    private const NOT_AUTOLOADED_VALUES = ['no', 'off', 'auto-off'];

    /**
     * Options that can never be disabled from this screen. WordPress core
     * (and CDG Core itself) reads these on effectively every request, so
     * disabling autoload here would trade a large payload for an N+1 query
     * problem instead of fixing anything.
     */
    private const PROTECTED_OPTIONS = [
        'siteurl', 'home', 'blogname', 'blogdescription', 'admin_email', 'blog_charset',
        'template', 'stylesheet', 'current_theme', 'stylesheet_root', 'template_root',
        'active_plugins', 'active_sitewide_plugins', 'sidebars_widgets', 'cron',
        'db_version', 'initial_db_version', 'db_upgraded', 'WPLANG',
        'permalink_structure', 'rewrite_rules', 'category_base', 'tag_base',
        'default_role', 'users_can_register', 'timezone_string', 'gmt_offset',
        'date_format', 'time_format', 'start_of_week',
        'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'posts_per_rss',
        'wp_page_for_privacy_policy', 'site_icon', 'fresh_site',
        'finished_splitting_shared_terms', 'auto_update_core_dev',
        'auto_update_core_minor', 'auto_update_core_major', 'wp_force_deactivated_plugins',
        'recovery_keys', 'https_detection_errors', 'can_compress_scripts',
        'new_admin_email', 'secret', 'auth_key', 'auth_salt', 'secure_auth_key',
        'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt',
        'uninstall_plugins', 'widget_categories', 'widget_text', 'widget_rss',
        'default_comment_status', 'default_ping_status', 'blog_public',
        'medium_size_w', 'medium_size_h', 'large_size_w', 'large_size_h',
        'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop',
        'medium_large_size_w', 'medium_large_size_h',
        // CDG Core's own state — read on nearly every front-end and admin request.
        'cdg_core_settings', 'cdg_core_version',
    ];

    /**
     * Prefix-based protection for option families rather than exact names.
     */
    private const PROTECTED_PREFIXES = [
        'theme_mods_',
        'widget_',
        'auto_update_',
        '_site_transient_timeout_',
        '_transient_timeout_',
        'cdg_core_',
    ];

    /**
     * Option name substrings (case-insensitive) that get an informational
     * "page builder" badge in the table. Not protected — just a heads-up,
     * since Divi/Elementor often need some of their settings on every render.
     */
    private const BUILDER_HINTS = [
        'elementor' => 'Elementor',
        'et_'       => 'Divi',
        'et-'       => 'Divi',
        'divi'      => 'Divi',
    ];

    /**
     * @var CDG_Core
     */
    private CDG_Core $plugin;

    /**
     * @param CDG_Core $plugin
     */
    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        add_action('admin_menu', [$this, 'register_menu'], 11); // Core submenu order: Redirects, Autoload, Security Audit
        add_action('admin_post_' . self::POST_ACTION, [$this, 'handle_change']);
        add_action('admin_post_' . self::BULK_ACTION, [$this, 'handle_bulk_change']);
    }

    // -------------------------------------------------------------------------
    // Hooks
    // -------------------------------------------------------------------------

    /**
     * Register the Core -> Autoloaded Options submenu page.
     */
    public function register_menu(): void
    {
        add_submenu_page(
            CDG_Core_Admin::MENU_SLUG,
            __('Autoloaded Options', 'cdg-core'),
            __('Autoloaded Options', 'cdg-core'),
            'manage_options',
            self::MENU_SLUG,
            [$this, 'render_page']
        );
    }

    /**
     * Handle a disable/enable request from the table or the change log.
     */
    public function handle_change(): void
    {
        $option_name = sanitize_text_field(wp_unslash($_POST['option_name'] ?? ''));

        check_admin_referer(self::NONCE_ACTION . '_' . $option_name);

        if (!current_user_can('manage_options')) {
            wp_die(__('Permission denied.', 'cdg-core'));
        }

        $direction = sanitize_text_field(wp_unslash($_POST['direction'] ?? ''));

        if ($option_name === '' || !in_array($direction, ['disable', 'enable'], true)) {
            $this->redirect(['cdg-autoload-error' => 'invalid']);
        }

        if ($direction === 'disable' && $this->is_protected($option_name)) {
            $this->redirect(['cdg-autoload-error' => 'protected']);
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->options is a WP-owned identifier, not user input.
        $current_autoload = $wpdb->get_var(
            $wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option_name)
        );

        if (null === $current_autoload) {
            $this->redirect(['cdg-autoload-error' => 'missing']);
        }

        $success = $this->set_autoload($option_name, $direction === 'enable');

        if (!$success) {
            $this->redirect(['cdg-autoload-error' => 'failed']);
        }

        $this->log_change($option_name, (string) $current_autoload, $direction === 'enable' ? 'yes' : 'no');
        $this->redirect(['cdg-autoload-updated' => $direction]);
    }

    /**
     * Handle a bulk disable/enable request (checkbox selection on either table).
     * Protected and missing options are skipped; each change is logged
     * individually so it can still be undone one at a time.
     */
    public function handle_bulk_change(): void
    {
        check_admin_referer(self::BULK_NONCE);

        if (!current_user_can('manage_options')) {
            wp_die(__('Permission denied.', 'cdg-core'));
        }

        $direction = sanitize_text_field(wp_unslash($_POST['direction'] ?? ''));
        $names     = isset($_POST['option_names']) && is_array($_POST['option_names'])
            ? array_unique(array_filter(array_map(
                static fn($n) => sanitize_text_field(wp_unslash((string) $n)),
                $_POST['option_names']
            )))
            : [];

        if (!in_array($direction, ['disable', 'enable'], true)) {
            $this->redirect(['cdg-autoload-error' => 'invalid']);
        }

        if (empty($names)) {
            $this->redirect(['cdg-autoload-error' => 'none-selected']);
        }

        global $wpdb;

        $changed = 0;
        $skipped = 0;

        foreach ($names as $option_name) {
            if ($direction === 'disable' && $this->is_protected($option_name)) {
                $skipped++;
                continue;
            }

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->options is a WP-owned identifier, not user input.
            $current_autoload = $wpdb->get_var(
                $wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option_name)
            );

            if (null === $current_autoload || !$this->set_autoload($option_name, $direction === 'enable')) {
                $skipped++;
                continue;
            }

            $this->log_change($option_name, (string) $current_autoload, $direction === 'enable' ? 'yes' : 'no');
            $changed++;
        }

        $this->redirect([
            'cdg-autoload-updated' => $direction,
            'cdg-autoload-count'   => (string) $changed,
            'cdg-autoload-skipped' => (string) $skipped,
        ]);
    }

    /**
     * Read the live autoload state for an option straight from the options
     * table. Returns false for a missing option.
     */
    private function is_autoloaded(string $option_name): bool
    {
        global $wpdb;

        $autoload = $wpdb->get_var(
            $wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option_name)
        );

        if (null === $autoload) {
            return false;
        }

        return !in_array((string) $autoload, self::NOT_AUTOLOADED_VALUES, true);
    }

    /**
     * @param array<string, string> $args Extra query args for the Tools page redirect.
     */
    private function redirect(array $args): void
    {
        $args['page'] = self::MENU_SLUG;
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    // -------------------------------------------------------------------------
    // Autoload mutation
    // -------------------------------------------------------------------------

    /**
     * Flip the autoload column only — the option's stored value is never
     * touched. Prefers wp_set_option_autoload() (WP 6.6+); falls back to a
     * direct column update with manual cache-busting on older WP.
     */
    private function set_autoload(string $option_name, bool $autoload): bool
    {
        if (function_exists('wp_set_option_autoload')) {
            if (wp_set_option_autoload($option_name, $autoload)) {
                return true;
            }

            // Core returns false when nothing was written, which includes the
            // case where the column already holds the requested value. That's
            // the desired end state, not a failure, so re-read and confirm
            // rather than reporting an error the admin can't act on.
            return $this->is_autoloaded($option_name) === $autoload;
        }

        global $wpdb;

        $updated = $wpdb->update(
            $wpdb->options,
            ['autoload' => $autoload ? 'yes' : 'no'],
            ['option_name' => $option_name]
        );

        if (false === $updated) {
            return false;
        }

        wp_cache_delete($option_name, 'options');
        wp_cache_delete('alloptions', 'options');

        return true;
    }

    /**
     * Prepend a change to the log (kept short, newest first).
     */
    private function log_change(string $option_name, string $from, string $to): void
    {
        $log = get_option(self::LOG_OPTION, []);
        if (!is_array($log)) {
            $log = [];
        }

        array_unshift($log, [
            'option' => $option_name,
            'from'   => $from,
            'to'     => $to,
            'time'   => time(),
            'user'   => wp_get_current_user()->user_login,
        ]);

        update_option(self::LOG_OPTION, array_slice($log, 0, self::LOG_MAX), false);
    }

    // -------------------------------------------------------------------------
    // Protection rules
    // -------------------------------------------------------------------------

    private function is_protected(string $option_name): bool
    {
        if (in_array($option_name, self::PROTECTED_OPTIONS, true)) {
            return true;
        }

        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($option_name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function builder_hint(string $option_name): ?string
    {
        $lower = strtolower($option_name);
        foreach (self::BUILDER_HINTS as $needle => $label) {
            if (str_contains($lower, $needle)) {
                return $label;
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Data
    // -------------------------------------------------------------------------

    /**
     * @return array{count:int, bytes:int}
     */
    private static function get_totals(): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count(self::NOT_AUTOLOADED_VALUES), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->options is a WP-owned identifier, not user input.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(option_value)), 0) AS total_bytes
                 FROM {$wpdb->options} WHERE autoload NOT IN ($placeholders)",
                self::NOT_AUTOLOADED_VALUES
            ),
            ARRAY_A
        );

        return [
            'count' => (int) ($row['cnt'] ?? 0),
            'bytes' => (int) ($row['total_bytes'] ?? 0),
        ];
    }

    /**
     * Options this screen has disabled that are still not autoloading, with
     * the bytes that no longer load on every request.
     *
     * @param array<int, array<string, mixed>> $log
     * @return array{count:int, bytes:int}
     */
    private static function get_disabled_totals(array $log): array
    {
        $latest = [];
        foreach ($log as $entry) {
            $name = (string) ($entry['option'] ?? '');
            if ($name !== '' && !isset($latest[$name])) {
                $latest[$name] = (string) ($entry['to'] ?? '');
            }
        }

        $names = array_keys(array_filter(
            $latest,
            static fn($to) => in_array($to, self::NOT_AUTOLOADED_VALUES, true)
        ));

        if (empty($names)) {
            return ['count' => 0, 'bytes' => 0];
        }

        global $wpdb;

        $name_ph = implode(',', array_fill(0, count($names), '%s'));
        $val_ph  = implode(',', array_fill(0, count(self::NOT_AUTOLOADED_VALUES), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->options is a WP-owned identifier, not user input.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(LENGTH(option_value)), 0) AS total_bytes
                 FROM {$wpdb->options}
                 WHERE option_name IN ($name_ph) AND autoload IN ($val_ph)",
                array_merge($names, self::NOT_AUTOLOADED_VALUES)
            ),
            ARRAY_A
        );

        return [
            'count' => (int) ($row['cnt'] ?? 0),
            'bytes' => (int) ($row['total_bytes'] ?? 0),
        ];
    }

    /**
     * @return array<int, array{option_name:string, autoload:string, size_bytes:int}>
     */
    private function get_top_autoloaded(): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count(self::NOT_AUTOLOADED_VALUES), '%s'));
        $params       = array_merge(self::NOT_AUTOLOADED_VALUES, [self::DISPLAY_LIMIT]);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $wpdb->options is a WP-owned identifier, not user input.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, autoload, LENGTH(option_value) AS size_bytes
                 FROM {$wpdb->options}
                 WHERE autoload NOT IN ($placeholders)
                 ORDER BY size_bytes DESC
                 LIMIT %d",
                $params
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    // -------------------------------------------------------------------------
    // Page render
    // -------------------------------------------------------------------------

    public function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $totals = self::get_totals();
        $rows   = $this->get_top_autoloaded();
        $log    = get_option(self::LOG_OPTION, []);
        if (!is_array($log)) {
            $log = [];
        }

        $over_threshold  = $totals['bytes'] > self::WARN_THRESHOLD_BYTES;
        $disabled_totals = self::get_disabled_totals($log);
        $bulk_count      = (int) ($_GET['cdg-autoload-count'] ?? -1);
        $bulk_skipped    = (int) ($_GET['cdg-autoload-skipped'] ?? 0);

        $updated_direction = sanitize_text_field(wp_unslash($_GET['cdg-autoload-updated'] ?? ''));
        $error              = sanitize_text_field(wp_unslash($_GET['cdg-autoload-error'] ?? ''));

        ?>
        <style>
        .cdg-ao { max-width: 1180px; }
        .cdg-ao-intro { margin: -8px 0 20px; color: #52525b; max-width: 720px; line-height: 1.5; }
        .cdg-ao-meter-card { padding: 20px; display: flex; flex-direction: column; gap: 14px; margin-bottom: 20px; }
        .cdg-ao-meter-top { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; flex-wrap: wrap; }
        .cdg-ao-meter-top strong { font-size: 28px; font-weight: 600; letter-spacing: -0.5px; }
        .cdg-ao-meter-top span { color: #52525b; }
        .cdg-ao-meter { position: relative; height: 10px; border-radius: 99px; background: #f4f4f5; }
        .cdg-ao-meter > span { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 99px; background: #16a34a; }
        .cdg-ao-meter.is-warn > span { background: #d97706; }
        .cdg-ao-meter.is-over > span { background: #dc2626; }
        .cdg-ao-meter i { position: absolute; top: -4px; bottom: -4px; width: 2px; background: #18181b; }
        .cdg-ao-facts { display: flex; gap: 28px; font-size: 13px; color: #3f3f46; flex-wrap: wrap; }
        .cdg-ao-facts .is-saved { color: #166534; }
        .cdg-ao-status { font-size: 12px; font-weight: 600; padding: 3px 10px; border-radius: 99px; background: #dcfce7; color: #166534; }
        .cdg-ao-status.is-over { background: #fef3c7; color: #92400e; }
        .cdg-ao-toolbar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid #e4e4e7; }
        .cdg-ao-toolbar .cdg-search-input { max-width: 280px; height: 34px; padding: 0 10px; }
        .cdg-ao-chip { height: 34px; padding: 0 12px; border-radius: 99px; border: 1px solid #d4d4d8; background: #fff; font: inherit; font-size: 13px; cursor: pointer; color: #18181b; }
        .cdg-ao-chip[aria-pressed="true"] { background: #18181b; border-color: #18181b; color: #fff; }
        .cdg-ao-lock { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: #52525b; }
        .cdg-ao-summary { display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap; }
        .cdg-ao-pill { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 100px; font-size: 12.5px; font-weight: 500; border: 1px solid; }
        .cdg-ao-pill-pass { background: #f0fdf4; border-color: #bbf7d0; color: #15803d; }
        .cdg-ao-pill-warn { background: #fffbeb; border-color: #fde68a; color: #92400e; }
        .cdg-ao-pill-neutral { background: #f4f4f5; border-color: #e4e4e7; color: #3f3f46; }

        .cdg-ao-notice { display: flex; align-items: center; gap: 8px; padding: 10px 14px; border-radius: 8px; font-size: 13px; margin-bottom: 18px; border: 1px solid; }
        .cdg-ao-notice-success { background: #f0fdf4; border-color: #bbf7d0; color: #15803d; }
        .cdg-ao-notice-error { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }

        .cdg-ao-card { background: #fff; border: 1px solid #e4e4e7; border-radius: 10px; margin-bottom: 20px; overflow: hidden; }
        .cdg-ao-card-header { padding: 14px 16px; border-bottom: 1px solid #e4e4e7; background: #fff; font-size: 15px; font-weight: 600; color: #18181b; }

        .cdg-ao table { width: 100%; border-collapse: collapse; }
        .cdg-ao th { padding: 10px 16px; text-align: left; font-size: 12px; font-weight: 600; color: #52525b; background: #fafafa; border-bottom: 1px solid #e4e4e7; }
        .cdg-ao td { padding: 12px 16px; border-bottom: 1px solid #f4f4f5; vertical-align: middle; font-size: 13px; }
        .cdg-ao tr:last-child td { border-bottom: none; }
        .cdg-ao tr:hover td { background: #fafafa; }
        .cdg-ao-name { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12.5px; word-break: break-all; }
        .cdg-ao-size { white-space: nowrap; font-variant-numeric: tabular-nums; }

        .cdg-ao-badge { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 100px; font-size: 11px; font-weight: 600; border: 1px solid; white-space: nowrap; }
        .cdg-ao-badge-protected { background: #f4f4f5; color: #52525b; border-color: #e4e4e7; }
        .cdg-ao-badge-builder { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; margin-left: 6px; }

        .cdg-ao-btn { display: inline-flex; align-items: center; gap: 5px; height: 32px; padding: 0 10px; border-radius: 6px; font-size: 12.5px; font-weight: 500; font-family: inherit; cursor: pointer; border: 1px solid #e4e4e7; background: #fff; color: #09090b; text-decoration: none; line-height: 1; }
        .cdg-ao-btn:hover { background: #f4f4f5; color: #09090b; }
        .cdg-ao-btn-danger { border-color: #fecaca; color: #b91c1c; }
        .cdg-ao-btn-danger:hover { background: #fef2f2; color: #b91c1c; }

                .cdg-ao-check { width: 36px; padding-right: 0 !important; }
        .cdg-ao-check input { margin: 0; }
        .cdg-ao-bulkbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .cdg-ao-bulkbar-actions { display: flex; align-items: center; gap: 10px; font-weight: 400; }
        .cdg-ao-selected { font-size: 13px; color: #3f3f46; font-weight: 500; }
        .cdg-ao-btn:disabled { opacity: .5; cursor: not-allowed; }
        .cdg-ao-btn:disabled:hover { background: #fff; }
        .cdg-ao-empty { padding: 24px 16px; text-align: center; color: #71717a; font-size: 13px; }
        .cdg-ao-footnote { margin-top: 16px; font-size: 13px; color: #52525b; line-height: 1.6; }
        </style>

        <div class="wrap cdg-v2 cdg-ao">

            <?php CDG_Core_Admin::page_header(__('Autoloaded Options', 'cdg-core')); ?>
            <p class="cdg-ao-intro"><?php esc_html_e('Options WordPress loads on every request. Turning autoload off doesn’t delete anything — the option still loads when a plugin asks for it.', 'cdg-core'); ?></p>

            <?php if ($updated_direction !== '' && $bulk_count >= 0): ?>
                <div class="cdg-ao-notice cdg-ao-notice-success">
                    <?php
                    printf(
                        /* translators: 1: number of options, 2: disabled/re-enabled */
                        esc_html(_n('Autoload %2$s for %1$d option.', 'Autoload %2$s for %1$d options.', $bulk_count, 'cdg-core')),
                        (int) $bulk_count,
                        $updated_direction === 'disable' ? esc_html__('disabled', 'cdg-core') : esc_html__('re-enabled', 'cdg-core')
                    );
                    if ($bulk_skipped > 0) {
                        echo ' ';
                        printf(
                            /* translators: %d: number of options skipped */
                            esc_html(_n('%d skipped (protected or no longer exists).', '%d skipped (protected or no longer exists).', $bulk_skipped, 'cdg-core')),
                            (int) $bulk_skipped
                        );
                    }
                    if ($updated_direction === 'disable') {
                        echo ' ';
                        esc_html_e('If something breaks, use Undo in Recent Changes below.', 'cdg-core');
                    }
                    ?>
                </div>
            <?php elseif ($updated_direction === 'disable'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-success">
                    <?php esc_html_e('Autoload disabled for that option. If something on the site breaks, use the Undo link in Recent Changes below.', 'cdg-core'); ?>
                </div>
            <?php elseif ($updated_direction === 'enable'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-success">
                    <?php esc_html_e('Autoload re-enabled for that option.', 'cdg-core'); ?>
                </div>
            <?php elseif ($error === 'protected'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-error">
                    <?php esc_html_e('That option is protected and cannot be disabled from this screen — WordPress core (or CDG Core) reads it on nearly every request.', 'cdg-core'); ?>
                </div>
            <?php elseif ($error === 'missing'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-error">
                    <?php esc_html_e('That option no longer exists — nothing changed.', 'cdg-core'); ?>
                </div>
            <?php elseif ($error === 'failed'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-error">
                    <?php esc_html_e('The update failed. Nothing was changed.', 'cdg-core'); ?>
                </div>
            <?php elseif ($error === 'none-selected'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-error">
                    <?php esc_html_e('No options were selected. Nothing was changed.', 'cdg-core'); ?>
                </div>
            <?php elseif ($error === 'invalid'): ?>
                <div class="cdg-ao-notice cdg-ao-notice-error">
                    <?php esc_html_e('Invalid request. Nothing was changed.', 'cdg-core'); ?>
                </div>
            <?php endif; ?>

            <?php
            $pct = (int) round($totals['bytes'] / self::WARN_THRESHOLD_BYTES * 100);
            // The bar's full width is 125% of the threshold, so the marker sits at 80%.
            $bar = min(100, $pct * 0.8);
            $meter_cls = $over_threshold ? 'is-over' : ($pct >= 75 ? 'is-warn' : '');
            ?>
            <section class="cdg-card cdg-ao-meter-card" aria-label="<?php esc_attr_e('Autoload size', 'cdg-core'); ?>">
                <div class="cdg-ao-meter-top">
                    <div>
                        <strong><?php echo esc_html(size_format($totals['bytes'], 0)); ?></strong>
                        <span><?php printf(/* translators: %s: size */ esc_html__('still autoloading, of the %s WordPress warns at', 'cdg-core'), esc_html(size_format(self::WARN_THRESHOLD_BYTES))); ?></span>
                    </div>
                    <span class="cdg-ao-status <?php echo $over_threshold ? 'is-over' : ''; ?>">
                        <?php echo $over_threshold ? esc_html__('Over the limit', 'cdg-core') : esc_html__('Under the limit', 'cdg-core'); ?>
                    </span>
                </div>
                <div class="cdg-ao-meter <?php echo esc_attr($meter_cls); ?>" role="img" aria-label="<?php echo esc_attr(sprintf(__('%d%% of the limit', 'cdg-core'), $pct)); ?>">
                    <span style="width: <?php echo esc_attr((string) $bar); ?>%"></span>
                    <i style="left: 80%"></i>
                </div>
                <div class="cdg-ao-facts">
                    <span><strong><?php echo esc_html(number_format_i18n($totals['count'])); ?></strong> <?php esc_html_e('autoloaded options', 'cdg-core'); ?></span>
                    <span><strong><?php echo esc_html(size_format($totals['bytes'] + $disabled_totals['bytes'], 0)); ?></strong> <?php esc_html_e('total including options disabled here', 'cdg-core'); ?></span>
                    <?php if ($disabled_totals['count'] > 0): ?>
                        <span class="is-saved"><strong><?php echo esc_html(size_format($disabled_totals['bytes'], 0)); ?></strong> <?php printf(esc_html(_n('saved by %d option disabled here', 'saved by %d options disabled here', $disabled_totals['count'], 'cdg-core')), (int) $disabled_totals['count']); ?></span>
                    <?php endif; ?>
                </div>
            </section>

            <?php if (!empty($log)): ?>
            <?php echo $this->bulk_form('cdg-ao-bulk-enable', 'enable'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
            <div class="cdg-ao-card" data-cdg-ao-bulk="cdg-ao-bulk-enable">
                <div class="cdg-ao-card-header cdg-ao-bulkbar">
                    <span><?php esc_html_e('Recent Changes (this screen only)', 'cdg-core'); ?></span>
                    <span class="cdg-ao-bulkbar-actions">
                        <span class="cdg-ao-selected" data-cdg-ao-selected></span>
                        <button type="submit" form="cdg-ao-bulk-enable" class="cdg-ao-btn" data-cdg-ao-submit disabled>
                            <?php esc_html_e('Re-enable Selected', 'cdg-core'); ?>
                        </button>
                    </span>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th class="cdg-ao-check"><input type="checkbox" data-cdg-ao-all aria-label="<?php esc_attr_e('Select all re-enableable options', 'cdg-core'); ?>"></th>
                            <th><?php esc_html_e('Option', 'cdg-core'); ?></th>
                            <th><?php esc_html_e('Change', 'cdg-core'); ?></th>
                            <th><?php esc_html_e('When', 'cdg-core'); ?></th>
                            <th><?php esc_html_e('By', 'cdg-core'); ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $seen = [];
                        foreach (array_slice($log, 0, self::LOG_DISPLAY) as $entry):
                            $name = (string) ($entry['option'] ?? '');
                            $to   = (string) ($entry['to'] ?? '');
                            $now_disabled = in_array($to, self::NOT_AUTOLOADED_VALUES, true);
                            $revert_direction = $now_disabled ? 'enable' : 'disable';
                            // Only the newest entry per option is selectable for bulk re-enable.
                            $selectable = $now_disabled && !isset($seen[$name]);
                            $seen[$name] = true;
                        ?>
                        <tr>
                            <td class="cdg-ao-check">
                                <?php if ($selectable): ?>
                                    <input type="checkbox" form="cdg-ao-bulk-enable" name="option_names[]" value="<?php echo esc_attr($name); ?>" data-cdg-ao-item aria-label="<?php echo esc_attr($name); ?>">
                                <?php endif; ?>
                            </td>
                            <td class="cdg-ao-name"><?php echo esc_html($name); ?></td>
                            <td>
                                <?php echo $now_disabled
                                    ? esc_html__('Disabled', 'cdg-core')
                                    : esc_html__('Enabled', 'cdg-core'); ?>
                            </td>
                            <td><?php echo esc_html(human_time_diff((int) ($entry['time'] ?? time())) . ' ' . __('ago', 'cdg-core')); ?></td>
                            <td><?php echo esc_html((string) ($entry['user'] ?? '')); ?></td>
                            <td><?php echo $this->action_link($name, $revert_direction, __('Undo', 'cdg-core')); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <?php echo $this->bulk_form('cdg-ao-bulk-disable', 'disable'); // phpcs:ignore WordPress.Security.EscapeOutput ?>
            <div class="cdg-ao-card" data-cdg-ao-bulk="cdg-ao-bulk-disable">
                <div class="cdg-ao-card-header cdg-ao-bulkbar">
                    <span>
                    <?php
                    printf(
                        /* translators: %d: number of rows shown */
                        esc_html__('Largest Autoloaded Options (top %d)', 'cdg-core'),
                        self::DISPLAY_LIMIT
                    );
                    ?>
                    </span>
                    <?php if (!empty($rows)): ?>
                    <span class="cdg-ao-bulkbar-actions">
                        <span class="cdg-ao-selected" data-cdg-ao-selected></span>
                        <button type="submit" form="cdg-ao-bulk-disable" class="cdg-ao-btn cdg-ao-btn-danger" data-cdg-ao-submit data-cdg-ao-confirm disabled>
                            <?php esc_html_e('Disable Selected', 'cdg-core'); ?>
                        </button>
                    </span>
                    <?php endif; ?>
                </div>
                <?php if (empty($rows)): ?>
                    <div class="cdg-ao-empty"><?php esc_html_e('No autoloaded options found.', 'cdg-core'); ?></div>
                <?php else: ?>
                <div class="cdg-ao-toolbar" data-cdg-ao-filter>
                    <label class="cdg-search-input">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                        <input type="search" placeholder="<?php esc_attr_e('Filter by option name', 'cdg-core'); ?>" aria-label="<?php esc_attr_e('Filter by option name', 'cdg-core'); ?>" data-filter-text>
                    </label>
                    <button type="button" class="cdg-ao-chip" aria-pressed="false" data-filter="builder"><?php esc_html_e('Page builder only', 'cdg-core'); ?></button>
                    <button type="button" class="cdg-ao-chip" aria-pressed="false" data-filter="hide-protected"><?php esc_html_e('Hide protected', 'cdg-core'); ?></button>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th class="cdg-ao-check"><input type="checkbox" data-cdg-ao-all aria-label="<?php esc_attr_e('Select all options that can be disabled', 'cdg-core'); ?>"></th>
                            <th><?php esc_html_e('Option', 'cdg-core'); ?></th>
                            <th><?php esc_html_e('Size', 'cdg-core'); ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row):
                            $name      = (string) $row['option_name'];
                            $size      = (int) $row['size_bytes'];
                            $protected = $this->is_protected($name);
                            $builder   = $this->builder_hint($name);
                        ?>
                        <tr data-name="<?php echo esc_attr(strtolower($name)); ?>" data-builder="<?php echo $builder ? '1' : '0'; ?>" data-protected="<?php echo $protected ? '1' : '0'; ?>">
                            <td class="cdg-ao-check">
                                <?php if (!$protected): ?>
                                    <input type="checkbox" form="cdg-ao-bulk-disable" name="option_names[]" value="<?php echo esc_attr($name); ?>" data-size="<?php echo esc_attr((string) $size); ?>" data-cdg-ao-item aria-label="<?php echo esc_attr($name); ?>">
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="cdg-ao-name"><?php echo esc_html($name); ?></span>
                                <?php if ($builder): ?>
                                    <span class="cdg-ao-badge cdg-ao-badge-builder" title="<?php esc_attr_e('Informational only — not blocked. Verify before disabling.', 'cdg-core'); ?>">
                                        <?php echo esc_html($builder); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="cdg-ao-size"><?php echo esc_html(size_format($size, 1)); ?></td>
                            <td>
                                <?php if ($protected): ?>
                                    <span class="cdg-ao-lock">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                                        <?php esc_html_e('Protected — WordPress reads it on every page', 'cdg-core'); ?>
                                    </span>
                                <?php else: ?>
                                    <?php echo $this->action_link($name, 'disable', __('Disable Autoload', 'cdg-core'), true); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>

            <p class="cdg-ao-footnote">
                <?php esc_html_e('Disabling autoload only stops an option from loading on every request — it does not delete or modify the stored value, and the option is still available normally via get_option(). If disabling one breaks something, use the Undo link above to restore it instantly.', 'cdg-core'); ?>
                <br>
                <?php esc_html_e('Options marked "Protected" are known to be read by WordPress core or CDG Core on nearly every page load and cannot be toggled from this screen.', 'cdg-core'); ?>
            </p>

        </div>

        <script>
        (function () {
            var bar = document.querySelector('[data-cdg-ao-filter]');
            if (bar) {
                var text = bar.querySelector('[data-filter-text]');
                var chips = bar.querySelectorAll('[data-filter]');
                var rows = document.querySelectorAll('tr[data-name]');
                var apply = function () {
                    var q = text.value.trim().toLowerCase();
                    var builder = bar.querySelector('[data-filter="builder"]').getAttribute('aria-pressed') === 'true';
                    var hideProt = bar.querySelector('[data-filter="hide-protected"]').getAttribute('aria-pressed') === 'true';
                    rows.forEach(function (tr) {
                        var show = (!q || tr.dataset.name.indexOf(q) !== -1)
                            && (!builder || tr.dataset.builder === '1')
                            && (!hideProt || tr.dataset.protected !== '1');
                        tr.hidden = !show;
                        // A hidden row must not stay selected for a bulk action.
                        var cb = tr.querySelector('input[type="checkbox"]');
                        if (!show && cb && cb.checked) { cb.checked = false; cb.dispatchEvent(new Event('change')); }
                    });
                };
                text.addEventListener('input', apply);
                chips.forEach(function (c) {
                    c.addEventListener('click', function () {
                        c.setAttribute('aria-pressed', c.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
                        apply();
                    });
                });
            }

            var formatBytes = function (b) {
                if (b < 1024) { return b + ' B'; }
                if (b < 1048576) { return (b / 1024).toFixed(1) + ' KB'; }
                return (b / 1048576).toFixed(1) + ' MB';
            };
            document.querySelectorAll('[data-cdg-ao-bulk]').forEach(function (card) {
                var items  = card.querySelectorAll('[data-cdg-ao-item]');
                var all    = card.querySelector('[data-cdg-ao-all]');
                var submit = card.querySelector('[data-cdg-ao-submit]');
                var label  = card.querySelector('[data-cdg-ao-selected]');
                var form   = document.getElementById(card.getAttribute('data-cdg-ao-bulk'));
                if (!items.length) { if (all) { all.disabled = true; } return; }

                var refresh = function () {
                    var n = 0, bytes = 0, hasSize = false;
                    items.forEach(function (cb) {
                        if (cb.checked) {
                            n++;
                            if (cb.dataset.size) { hasSize = true; bytes += parseInt(cb.dataset.size, 10) || 0; }
                        }
                    });
                    if (submit) { submit.disabled = n === 0; }
                    if (all) {
                        all.checked = n === items.length;
                        all.indeterminate = n > 0 && n < items.length;
                    }
                    if (label) {
                        label.textContent = n ? (n + ' selected' + (hasSize ? ' \u00b7 ' + formatBytes(bytes) : '')) : '';
                    }
                    return { n: n, bytes: bytes, hasSize: hasSize };
                };

                items.forEach(function (cb) { cb.addEventListener('change', refresh); });
                if (all) {
                    all.addEventListener('change', function () {
                        items.forEach(function (cb) { cb.checked = all.checked; });
                        refresh();
                    });
                }
                if (form && submit && submit.hasAttribute('data-cdg-ao-confirm')) {
                    form.addEventListener('submit', function (e) {
                        var st = refresh();
                        var msg = 'Disable autoload for ' + st.n + ' option' + (st.n === 1 ? '' : 's') +
                            (st.hasSize ? ' (' + formatBytes(st.bytes) + ')' : '') +
                            '? You can undo this from the Recent Changes list.';
                        if (!window.confirm(msg)) { e.preventDefault(); }
                    });
                }
                refresh();
            });
        })();
        </script>
        <?php
    }

    /**
     * Empty bulk-action form. Checkboxes in the tables attach to it via the
     * HTML `form` attribute, which avoids nesting it around the per-row
     * single-action forms.
     */
    private function bulk_form(string $id, string $direction): string
    {
        ob_start();
        ?>
        <form id="<?php echo esc_attr($id); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;">
            <?php wp_nonce_field(self::BULK_NONCE, '_wpnonce', true, true); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::BULK_ACTION); ?>">
            <input type="hidden" name="direction" value="<?php echo esc_attr($direction); ?>">
        </form>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Render a small POST form + submit button styled as a link/button, used
     * for both the "Disable Autoload" table action and the "Undo" log action.
     */
    private function action_link(string $option_name, string $direction, string $label, bool $confirm = false): string
    {
        $confirm_msg = sprintf(
            /* translators: %s: option name */
            __('Disable autoload for "%s"? You can undo this from the Recent Changes list.', 'cdg-core'),
            $option_name
        );

        $onclick = $confirm
            ? " onclick=\"return confirm('" . esc_js($confirm_msg) . "');\""
            : '';

        $btn_class = $direction === 'disable' ? 'cdg-ao-btn cdg-ao-btn-danger' : 'cdg-ao-btn';

        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
            <?php wp_nonce_field(self::NONCE_ACTION . '_' . $option_name); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::POST_ACTION); ?>">
            <input type="hidden" name="option_name" value="<?php echo esc_attr($option_name); ?>">
            <input type="hidden" name="direction" value="<?php echo esc_attr($direction); ?>">
            <button type="submit" class="<?php echo esc_attr($btn_class); ?>"<?php echo $onclick; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
                <?php echo esc_html($label); ?>
            </button>
        </form>
        <?php
        return (string) ob_get_clean();
    }
}
