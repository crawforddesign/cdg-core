<?php
/**
 * Redirects
 *
 * Tools → Redirects: a redirect manager and a 404 log. It sits under Tools
 * rather than Core so clients can use it where the Core menu is hidden.
 *
 * ── Redirects ───────────────────────────────────────────────────────────
 * Stored in {prefix}cdg_redirects. Three match types:
 *   - Exact     /old-page          (case-insensitive, trailing slash ignored;
 *                                   add ?a=b to match one query string only)
 *   - Wildcard  /old-blog/*        (* matches anything; a * in the target is
 *                                   replaced with what it matched)
 *   - Regex     ^/news/(\d+)/?$    (PHP regex on the path, no delimiters;
 *                                   $1, $2… in the target)
 * Status 301, 302, 307, or 410 Gone (no target; shows the theme's 404 page,
 * including a Divi Theme Builder 404 template, with a 410 status).
 *
 * The visitor's query string is carried over to the target unless the rule
 * itself matched on a query string or the target already has one.
 *
 * Runtime cost: every enabled rule is compiled into one option whenever
 * rules change, so a page load does an array lookup (plus one regex per
 * wildcard/regex rule). Up to AUTOLOAD_MAX rules the option is autoloaded,
 * so it arrives with WordPress's other settings and costs no extra query;
 * past that it's loaded on its own rather than weighing down every
 * request's settings load. Matching runs on
 * template_redirect, after Site Access's password/maintenance gates and
 * before WordPress's own canonical redirect.
 *
 * Limitation: on SpinupWP, requests for files that end in .php (and other
 * static file types nginx serves directly) never reach WordPress, so they
 * can't be redirected from here.
 *
 * ── 404 log ─────────────────────────────────────────────────────────────
 * {prefix}cdg_404_log keeps one row per URL with a hit count, first/last
 * seen and the last referrer. Capped at LOG_CAP rows by a daily prune.
 *
 * @package CDG_Core
 * @since 1.12.0
 */

declare(strict_types=1);

class CDG_Core_Redirects
{
    public const DB_VERSION        = '1';
    public const DB_VERSION_OPTION = 'cdg_core_redirects_db';
    public const RULES_OPTION      = 'cdg_core_redirect_rules';   // compiled; autoloaded up to AUTOLOAD_MAX rules
    private const AUTOLOAD_MAX     = 300;
    public const LOG_404_OPTION    = 'cdg_core_log_404';          // '1' | '0'
    public const PRUNE_HOOK        = 'cdg_core_prune_404_log';

    private const PAGE_SLUG = 'cdg-redirects';
    private const LOG_CAP   = 2000;
    private const PER_PAGE  = 50;
    private const STATUSES  = [301, 302, 307, 410];
    private const TYPES     = ['exact', 'wildcard', 'regex'];

    private CDG_Core $plugin;

    /** Set when this request was answered with 410 Gone, so it isn't logged as a 404. */
    private bool $served_gone = false;

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        add_action('template_redirect', [$this, 'maybe_redirect'], 1);
        add_action('template_redirect', [$this, 'maybe_log_404'], 99);
        add_action(self::PRUNE_HOOK, [$this, 'prune_log']);

        if (is_admin()) {
            add_action('admin_init', [$this, 'maybe_install']);
            add_action('admin_menu', [$this, 'register_menu'], 10);
            foreach (['save', 'delete', 'toggle', 'bulk', 'import', 'export', 'clear_log', 'delete_log', 'log_setting'] as $a) {
                add_action('admin_post_cdg_redirects_' . $a, [$this, 'handle_' . $a]);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Install
    // ─────────────────────────────────────────────────────────────────────

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cdg_redirects';
    }

    public static function log_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cdg_404_log';
    }

    private static function installed(): bool
    {
        return get_option(self::DB_VERSION_OPTION) === self::DB_VERSION;
    }

    /**
     * Who can use the Redirects screen. Filter `cdg_core_redirects_capability`
     * to open it to other roles, e.g. return 'edit_pages' for Editors.
     */
    private static function capability(): string
    {
        return (string) apply_filters('cdg_core_redirects_capability', 'manage_options');
    }

    public function maybe_install(): void
    {
        // Checked every time: deactivating the plugin clears this event, and
        // the tables are already installed when it's activated again.
        if (!wp_next_scheduled(self::PRUNE_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK);
        }

        if (self::installed()) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        dbDelta('CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(2000) NOT NULL DEFAULT '',
  match_type varchar(10) NOT NULL DEFAULT 'exact',
  target varchar(2000) NOT NULL DEFAULT '',
  status smallint(3) unsigned NOT NULL DEFAULT 301,
  enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
  note varchar(255) NOT NULL DEFAULT '',
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_hit datetime DEFAULT NULL,
  created datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY enabled (enabled)
) $charset;");

        dbDelta('CREATE TABLE ' . self::log_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL,
  url varchar(2000) NOT NULL DEFAULT '',
  referrer varchar(500) NOT NULL DEFAULT '',
  hits bigint(20) unsigned NOT NULL DEFAULT 1,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY last_seen (last_seen)
) $charset;");

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, true);
        add_option(self::LOG_404_OPTION, '1', '', true);

        // Create the (empty) rules option now, so front-end requests find
        // it with the autoloaded settings instead of querying for it.
        self::compile();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Normalisation & matching
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Turn whatever the admin typed (a path or a full URL on this site) into
     * a source path: leading slash, decoded, lowercase, no trailing slash,
     * query string kept (lowercased keys/values aren't — only the path).
     */
    public static function normalize_source(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $input)) {
            $path  = (string) wp_parse_url($input, PHP_URL_PATH);
            $query = (string) wp_parse_url($input, PHP_URL_QUERY);
        } else {
            $parts = explode('?', $input, 2);
            $path  = $parts[0];
            $query = $parts[1] ?? '';
        }

        return self::normalize_path($path) . ($query !== '' ? '?' . $query : '');
    }

    public static function normalize_path(string $path): string
    {
        $path = rawurldecode($path);
        $path = '/' . ltrim($path, '/');
        $path = strtolower($path);
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path;
    }

    /**
     * Compile enabled rules into the runtime option. Called after every
     * change.
     */
    public static function compile(): void
    {
        global $wpdb;
        $rows = self::installed()
            ? $wpdb->get_results('SELECT id, source, match_type, target, status FROM ' . self::table() . ' WHERE enabled = 1 ORDER BY id ASC', ARRAY_A) // phpcs:ignore WordPress.DB.PreparedSQL
            : [];

        $exact    = [];
        $patterns = [];

        foreach ((array) $rows as $r) {
            $rule = [
                'id'     => (int) $r['id'],
                'target' => (string) $r['target'],
                'status' => (int) $r['status'],
            ];

            if ($r['match_type'] === 'exact') {
                // Lowercase the whole key so query matching is case-insensitive too.
                $key = strtolower((string) $r['source']);
                if (!isset($exact[$key])) {   // first (oldest) rule wins
                    $exact[$key] = $rule;
                }
                continue;
            }

            $regex = $r['match_type'] === 'wildcard'
                ? self::wildcard_regex((string) $r['source'])
                : self::user_regex((string) $r['source']);

            if ($regex !== '' && @preg_match($regex, '') !== false) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
                $rule['regex'] = $regex;
                $rule['type']  = (string) $r['match_type'];
                $patterns[]    = $rule;
            }
        }

        $autoload = count($exact) + count($patterns) <= self::AUTOLOAD_MAX;
        update_option(self::RULES_OPTION, ['exact' => $exact, 'patterns' => $patterns], $autoload);
        // update_option() only applies $autoload when the value changed.
        if (function_exists('wp_set_option_autoload')) {
            wp_set_option_autoload(self::RULES_OPTION, $autoload);
        }
    }

    private static function wildcard_regex(string $source): string
    {
        $path = explode('?', $source, 2)[0];
        $quoted = preg_quote($path, '#');
        return '#^' . str_replace('\*', '(.*)', $quoted) . '/?$#i';
    }

    private static function user_regex(string $pattern): string
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return '';
        }
        return '#' . str_replace('#', '\#', $pattern) . '#i';
    }

    /**
     * Find the rule for a path (+ optional query string).
     *
     * @return array{rule: array, target: string, query_matched: bool}|null
     */
    public static function match(string $path, string $query = ''): ?array
    {
        $rules = get_option(self::RULES_OPTION);
        if (!is_array($rules) || (empty($rules['exact']) && empty($rules['patterns']))) {
            return null;
        }

        $path = self::normalize_path($path);

        if ($query !== '') {
            $key = strtolower($path . '?' . $query);
            if (isset($rules['exact'][$key])) {
                return ['rule' => $rules['exact'][$key], 'target' => $rules['exact'][$key]['target'], 'query_matched' => true];
            }
        }
        if (isset($rules['exact'][$path])) {
            return ['rule' => $rules['exact'][$path], 'target' => $rules['exact'][$path]['target'], 'query_matched' => false];
        }

        foreach ((array) ($rules['patterns'] ?? []) as $rule) {
            if (!preg_match($rule['regex'], $path, $m)) {
                continue;
            }

            $target = (string) $rule['target'];
            if (($rule['type'] ?? '') === 'wildcard') {
                // Each * in the target takes the next captured segment.
                $captures = array_slice($m, 1);
                $target = (string) preg_replace_callback('/\*/', function () use (&$captures) {
                    return (string) array_shift($captures);
                }, $target);
            } else {
                $target = (string) preg_replace_callback('/\$(\d+)/', function ($ref) use ($m) {
                    return (string) ($m[(int) $ref[1]] ?? '');
                }, $target);
            }

            return ['rule' => $rule, 'target' => $target, 'query_matched' => false];
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Front end
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Request path and query string, as the visitor sent them.
     *
     * @return array{0: string, 1: string}
     */
    private static function request_parts(): array
    {
        $uri   = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/';
        $path  = (string) wp_parse_url($uri, PHP_URL_PATH);
        $query = (string) wp_parse_url($uri, PHP_URL_QUERY);
        return [$path === '' ? '/' : $path, $query];
    }

    public function maybe_redirect(): void
    {
        if (is_admin() || wp_doing_ajax() || is_robots() || is_favicon()) {
            return;
        }

        [$path, $query] = self::request_parts();
        $found = self::match($path, $query);
        if (!$found) {
            return;
        }

        $rule   = $found['rule'];
        $status = (int) $rule['status'];

        self::record_hit((int) $rule['id']);

        if ($status === 410) {
            global $wp_query;
            $wp_query->set_404();
            status_header(410);
            $this->served_gone = true;
            nocache_headers();
            return; // The theme's 404 template renders, with a 410 status.
        }

        $target = trim($found['target']);
        if ($target === '') {
            return;
        }

        // Relative targets are relative to the site root.
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $target)) {
            $target = home_url('/' . ltrim($target, '/'));
        }

        // Carry the visitor's query string over (UTM tags etc.).
        if ($query !== '' && !$found['query_matched'] && strpos($target, '?') === false) {
            $target .= '?' . $query;
        }

        // Never redirect a URL to itself.
        $target_host = strtolower((string) wp_parse_url($target, PHP_URL_HOST));
        $home_host   = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if (
            $target_host === $home_host &&
            self::normalize_path((string) wp_parse_url($target, PHP_URL_PATH)) === self::normalize_path($path) &&
            (string) wp_parse_url($target, PHP_URL_QUERY) === $query
        ) {
            return;
        }

        // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admin-defined targets may be external.
        wp_redirect($target, in_array($status, [301, 302, 307], true) ? $status : 301, 'CDG Core');
        exit();
    }

    private static function record_hit(int $id): void
    {
        global $wpdb;
        if (!self::installed()) {
            return;
        }
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'UPDATE ' . self::table() . ' SET hits = hits + 1, last_hit = %s WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL
            current_time('mysql'),
            $id
        ));
    }

    public function maybe_log_404(): void
    {
        if ($this->served_gone || !is_404() || get_option(self::LOG_404_OPTION, '1') !== '1' || !self::installed()) {
            return;
        }

        [$path, $query] = self::request_parts();
        $url = substr($path . ($query !== '' ? '?' . $query : ''), 0, 2000);
        $ref = isset($_SERVER['HTTP_REFERER']) ? substr(esc_url_raw(wp_unslash((string) $_SERVER['HTTP_REFERER'])), 0, 500) : '';
        $now = current_time('mysql');

        global $wpdb;
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'INSERT INTO ' . self::log_table() . ' (url_hash, url, referrer, hits, first_seen, last_seen) VALUES (%s, %s, %s, 1, %s, %s)
             ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = VALUES(last_seen), referrer = IF(VALUES(referrer) = \'\', referrer, VALUES(referrer))', // phpcs:ignore WordPress.DB.PreparedSQL
            md5($url),
            $url,
            $ref,
            $now,
            $now
        ));
    }

    /**
     * Daily: keep the LOG_CAP most recently seen URLs.
     */
    public function prune_log(): void
    {
        global $wpdb;
        if (!self::installed()) {
            return;
        }
        $table = self::log_table();
        $cutoff = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT last_seen FROM $table ORDER BY last_seen DESC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL
            self::LOG_CAP
        ));
        if ($cutoff) {
            $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE last_seen <= %s", $cutoff)); // phpcs:ignore WordPress.DB
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Validation
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Validate and normalise one rule. Returns the clean row or an error
     * message.
     *
     * @param array $in  source, match_type, target, status, note, enabled
     * @return array|string
     */
    public static function validate(array $in, int $ignore_id = 0)
    {
        $type   = in_array($in['match_type'] ?? '', self::TYPES, true) ? (string) $in['match_type'] : 'exact';
        $status = (int) ($in['status'] ?? 301);
        if (!in_array($status, self::STATUSES, true)) {
            $status = 301;
        }

        $raw_source = trim((string) ($in['source'] ?? ''));
        if ($raw_source === '') {
            return __('Enter the old URL (source).', 'cdg-core');
        }

        if ($type === 'regex') {
            $source = $raw_source;
            if (@preg_match(self::user_regex($source), '') === false) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
                return __('The regular expression is not valid.', 'cdg-core');
            }
        } else {
            $source = self::normalize_source($raw_source);
            if ($type === 'exact' && strpos($source, '*') !== false) {
                $type = 'wildcard'; // a * only makes sense as a wildcard
            }
        }

        $target = trim((string) ($in['target'] ?? ''));
        if ($status === 410) {
            $target = '';
        } elseif ($target === '') {
            return __('Enter the new URL (target), or choose 410 Gone.', 'cdg-core');
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*://#i', $target)) {
            $clean = esc_url_raw($target, ['http', 'https']);
            if ($clean === '') {
                return __('The target URL is not valid.', 'cdg-core');
            }
            // esc_url_raw encodes $ and *; keep them usable as placeholders.
            $target = str_replace(['%24', '%2A'], ['$', '*'], $clean);
        } else {
            // Not sanitize_text_field(): it strips %20-style encoding.
            $target = '/' . ltrim((string) preg_replace('/[\s<>"\'\\\\]/', '', wp_strip_all_tags($target)), '/');
        }

        // Loop check: an exact rule pointing at itself.
        if ($type === 'exact' && $target !== '') {
            $t_host = strtolower((string) wp_parse_url($target, PHP_URL_HOST));
            $home   = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
            if ($t_host === '' || $t_host === $home) {
                $t_path  = self::normalize_path((string) wp_parse_url($target, PHP_URL_PATH));
                $t_query = (string) wp_parse_url($target, PHP_URL_QUERY);
                if ($t_path . ($t_query !== '' ? '?' . $t_query : '') === strtolower($source)) {
                    return __('The target is the same as the source, which would loop.', 'cdg-core');
                }
            }
        }

        // Duplicate exact source.
        if ($type === 'exact' && self::installed()) {
            global $wpdb;
            $dupe = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                'SELECT id FROM ' . self::table() . " WHERE match_type = 'exact' AND LOWER(source) = %s AND id <> %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL
                strtolower($source),
                $ignore_id
            ));
            if ($dupe) {
                /* translators: %s: source path */
                return sprintf(__('A redirect for %s already exists.', 'cdg-core'), $source);
            }
        }

        return [
            'source'     => substr($source, 0, 2000),
            'match_type' => $type,
            'target'     => substr($target, 0, 2000),
            'status'     => $status,
            'note'       => substr(sanitize_text_field((string) ($in['note'] ?? '')), 0, 255),
            'enabled'    => !empty($in['enabled']) ? 1 : 0,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Admin: handlers
    // ─────────────────────────────────────────────────────────────────────

    private function guard(string $action): void
    {
        check_admin_referer('cdg_redirects_' . $action);
        if (!current_user_can(self::capability())) {
            wp_die(esc_html__('Permission denied.', 'cdg-core'));
        }
        $this->maybe_install();
    }

    private function back(string $view, array $args = []): void
    {
        wp_safe_redirect($this->url(array_merge(['view' => $view], $args)));
        exit();
    }

    public function handle_save(): void
    {
        $this->guard('save');
        global $wpdb;

        $id    = absint($_POST['id'] ?? 0);
        $input = wp_unslash($_POST); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below
        $row   = self::validate(is_array($input) ? $input : [], $id);

        if (is_string($row)) {
            // Keep what they typed so they can fix it.
            set_transient('cdg_redirect_form_' . get_current_user_id(), [
                'id'         => $id,
                'source'     => sanitize_text_field((string) ($input['source'] ?? '')),
                'match_type' => sanitize_key((string) ($input['match_type'] ?? 'exact')),
                'target'     => sanitize_text_field((string) ($input['target'] ?? '')),
                'status'     => absint($input['status'] ?? 301),
                'note'       => sanitize_text_field((string) ($input['note'] ?? '')),
                'enabled'    => !empty($input['enabled']),
            ], 300);
            $this->back('redirects', ['cdg_error' => rawurlencode($row), 'edit' => $id ?: 'new']);
        }

        if ($id) {
            $wpdb->update(self::table(), $row, ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $msg = 'updated';
        } else {
            $row['created'] = current_time('mysql');
            $wpdb->insert(self::table(), $row); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $msg = 'added';
        }

        self::compile();
        CDG_Core_Site_Access::purge_page_cache();
        $this->back('redirects', ['cdg_msg' => $msg]);
    }

    public function handle_delete(): void
    {
        $this->guard('delete');
        global $wpdb;
        $wpdb->delete(self::table(), ['id' => absint($_GET['id'] ?? 0)]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        self::compile();
        CDG_Core_Site_Access::purge_page_cache();
        $this->back('redirects', ['cdg_msg' => 'deleted']);
    }

    public function handle_toggle(): void
    {
        $this->guard('toggle');
        global $wpdb;
        $id = absint($_GET['id'] ?? 0);
        $wpdb->query($wpdb->prepare('UPDATE ' . self::table() . ' SET enabled = 1 - enabled WHERE id = %d', $id)); // phpcs:ignore WordPress.DB
        self::compile();
        CDG_Core_Site_Access::purge_page_cache();
        $this->back('redirects', ['cdg_msg' => 'updated']);
    }

    public function handle_bulk(): void
    {
        $this->guard('bulk');
        global $wpdb;
        $ids = array_filter(array_map('absint', (array) ($_POST['ids'] ?? [])));
        $op  = sanitize_key((string) ($_POST['bulk_op'] ?? ''));

        if ($ids && in_array($op, ['delete', 'enable', 'disable'], true)) {
            $in = implode(',', $ids); // absint'd above
            if ($op === 'delete') {
                $wpdb->query('DELETE FROM ' . self::table() . " WHERE id IN ($in)"); // phpcs:ignore WordPress.DB
            } else {
                $wpdb->query('UPDATE ' . self::table() . ' SET enabled = ' . ($op === 'enable' ? 1 : 0) . " WHERE id IN ($in)"); // phpcs:ignore WordPress.DB
            }
            self::compile();
            CDG_Core_Site_Access::purge_page_cache();
        }
        $this->back('redirects', ['cdg_msg' => 'updated']);
    }

    public function handle_import(): void
    {
        $this->guard('import');
        global $wpdb;

        $csv = '';
        if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            $csv = (string) file_get_contents($_FILES['csv_file']['tmp_name']); // phpcs:ignore WordPress.WP.AlternativeFunctions
        } elseif (!empty($_POST['csv_text'])) {
            $csv = (string) wp_unslash($_POST['csv_text']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field validated below
        }

        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv); // Excel BOM
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];

        $added = 0;
        $errors = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            // Drop the quote handle_export() puts before =, +, - and @.
            $cols = array_map(
                fn($v) => (string) preg_replace('/^\'(?=[=+\-@])/', '', trim((string) $v)),
                str_getcsv($line, ',', '"', '\\')
            );
            // Skip a header row.
            if ($n === 0 && in_array(strtolower($cols[0] ?? ''), ['source', 'from', 'old', 'old url'], true)) {
                continue;
            }

            $status = (int) ($cols[2] ?? 301) ?: 301;
            $type   = strtolower($cols[3] ?? '') ?: 'exact';

            $row = self::validate([
                'source'     => $cols[0] ?? '',
                'target'     => $cols[1] ?? '',
                'status'     => $status,
                'match_type' => $type,
                'note'       => $cols[4] ?? __('Imported', 'cdg-core'),
                'enabled'    => 1,
            ]);

            if (is_string($row)) {
                /* translators: 1: line number, 2: error */
                $errors[] = sprintf(__('Line %1$d: %2$s', 'cdg-core'), $n + 1, $row);
                continue;
            }

            $row['created'] = current_time('mysql');
            $wpdb->insert(self::table(), $row); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $added++;
        }

        self::compile();
        CDG_Core_Site_Access::purge_page_cache();
        set_transient('cdg_redirect_import_errors_' . get_current_user_id(), array_slice($errors, 0, 50), 300);
        $this->back('import', ['cdg_msg' => 'imported', 'count' => $added, 'failed' => count($errors)]);
    }

    public function handle_export(): void
    {
        $this->guard('export');
        global $wpdb;
        $rows = $wpdb->get_results('SELECT source, target, status, match_type, note FROM ' . self::table() . ' ORDER BY id ASC', ARRAY_N); // phpcs:ignore WordPress.DB

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="redirects-' . sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST)) . '-' . gmdate('Y-m-d') . '.csv"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['source', 'target', 'status', 'match_type', 'note'], ',', '"', '\\');
        foreach ((array) $rows as $r) {
            // Guard against spreadsheet formula injection.
            fputcsv($out, array_map(function ($v) {
                $v = (string) $v;
                return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;
            }, $r), ',', '"', '\\');
        }
        fclose($out);
        exit();
    }

    public function handle_clear_log(): void
    {
        $this->guard('clear_log');
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE ' . self::log_table()); // phpcs:ignore WordPress.DB
        $this->back('log', ['cdg_msg' => 'cleared']);
    }

    public function handle_delete_log(): void
    {
        $this->guard('delete_log');
        global $wpdb;
        $wpdb->delete(self::log_table(), ['id' => absint($_GET['id'] ?? 0)]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $this->back('log');
    }

    public function handle_log_setting(): void
    {
        $this->guard('log_setting');
        update_option(self::LOG_404_OPTION, !empty($_POST['log_404']) ? '1' : '0', true);
        $this->back('log', ['cdg_msg' => 'saved']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Admin: page
    // ─────────────────────────────────────────────────────────────────────

    public function register_menu(): void
    {
        add_submenu_page(
            'tools.php',
            __('Redirects', 'cdg-core'),
            __('Redirects', 'cdg-core'),
            self::capability(),
            self::PAGE_SLUG,
            [$this, 'render_page']
        );
    }

    private function url(array $args = []): string
    {
        return CDG_Core_Admin::page_url(self::PAGE_SLUG, $args);
    }

    private function action_url(string $action, array $args = []): string
    {
        return wp_nonce_url(
            add_query_arg(array_merge(['action' => 'cdg_redirects_' . $action], $args), admin_url('admin-post.php')),
            'cdg_redirects_' . $action
        );
    }

    public function render_page(): void
    {
        if (!current_user_can(self::capability())) {
            return;
        }
        $this->maybe_install();

        $view = sanitize_key((string) ($_GET['view'] ?? 'redirects'));
        if (!in_array($view, ['redirects', 'log', 'import'], true)) {
            $view = 'redirects';
        }

        $tabs = [
            'redirects' => __('Redirects', 'cdg-core'),
            'log'       => __('404 Log', 'cdg-core'),
            'import'    => __('Import / Export', 'cdg-core'),
        ];
        global $wpdb;
        // phpcs:disable WordPress.DB
        $tab_counts = [
            'redirects' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table()),
            'log'       => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::log_table() . ' WHERE last_seen >= %s', gmdate('Y-m-d H:i:s', time() - WEEK_IN_SECONDS))),
        ];
        // phpcs:enable
        ?>
        <style>
        .cdg-rd-tabs{display:flex;gap:4px;margin:0 0 20px;border-bottom:1px solid var(--cdg-border,#e4e4e7)}
        .cdg-rd-tabs a{padding:10px 14px;font-size:14px;font-weight:500;color:#3f3f46;text-decoration:none;border-bottom:2px solid transparent;margin-bottom:-1px}
        .cdg-rd-tabs a.cdg-active{color:var(--cdg-fg,#09090b);border-bottom-color:var(--cdg-fg,#09090b)}
        .cdg-rd-table{width:100%;border-collapse:collapse;font-size:13px}
        .cdg-rd-table th{text-align:left;font-size:11.5px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--cdg-muted-fg,#71717a);padding:10px 12px;border-bottom:1px solid var(--cdg-border,#e4e4e7);white-space:nowrap}
        .cdg-rd-table td{padding:10px 12px;border-bottom:1px solid var(--cdg-border,#e4e4e7);vertical-align:top}
        .cdg-rd-table tr:last-child td{border-bottom:0}
        .cdg-rd-table tr.cdg-rd-off td{opacity:.5}
        .cdg-rd-table code{font-size:12px;word-break:break-all}
        .cdg-rd-table .cdg-rd-num{text-align:right;white-space:nowrap}
        .cdg-rd-tabs a{display:inline-flex;align-items:center;gap:6px}
        .cdg-rd-count{font-size:12px;font-weight:500;color:#52525b}
        .cdg-rd-count.is-alert{font-size:11px;font-weight:700;background:#c43d1b;color:#fff;border-radius:99px;padding:1px 7px}
        .cdg-rd-type{display:inline-block;font-size:12px;font-weight:600;padding:2px 8px;border-radius:99px;background:#f4f4f5;color:#3f3f46}
        .cdg-rd-type-301{background:#dcfce7;color:#166534}
        .cdg-rd-type-302,.cdg-rd-type-307{background:#dbeafe;color:#1e40af}
        .cdg-rd-actions{white-space:nowrap}
        .cdg-rd-actions a{margin-right:10px;font-size:12.5px}
        .cdg-rd-actions a.cdg-rd-danger{color:#b91c1c}
        .cdg-rd-sub{color:var(--cdg-muted-fg,#71717a);font-size:12px;margin-top:3px}
        .cdg-rd-form{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px 16px}
        .cdg-rd-form .cdg-rd-half{grid-column:span 2}
        .cdg-rd-page .cdg-card + .cdg-card{margin-top:24px}
        @media (max-width:782px){.cdg-rd-form{grid-template-columns:1fr}.cdg-rd-form .cdg-rd-half{grid-column:auto}}
        .cdg-rd-form label{display:block;font-size:12.5px;font-weight:500;margin-bottom:4px}
        .cdg-rd-form .cdg-rd-full{grid-column:1/-1}
        .cdg-rd-form .cdg-input,.cdg-rd-form .cdg-select{width:100%}
        .cdg-rd-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin-bottom:12px}
        .cdg-rd-pages{display:flex;gap:6px;align-items:center;justify-content:flex-end;margin-top:12px;font-size:12.5px}
        .cdg-rd-pill{display:inline-block;padding:1px 7px;border-radius:100px;font-size:11.5px;font-weight:600;background:#f4f4f5;border:1px solid #e4e4e7}
        .cdg-rd-pill-ok{background:#f0fdf4;border-color:#bbf7d0;color:#15803d}
        </style>
        <div class="wrap cdg-v2 cdg-rd-page">
            <?php CDG_Core_Admin::page_header(__('Redirects', 'cdg-core')); ?>

            <nav class="cdg-rd-tabs" aria-label="<?php esc_attr_e('Redirect views', 'cdg-core'); ?>">
                <?php foreach ($tabs as $id => $label): ?>
                    <a href="<?php echo esc_url($this->url(['view' => $id])); ?>" class="<?php echo $view === $id ? 'cdg-active' : ''; ?>"<?php echo $view === $id ? ' aria-current="page"' : ''; ?>>
                        <?php echo esc_html($label); ?>
                        <?php if (isset($tab_counts[$id]) && $tab_counts[$id] > 0): ?>
                            <span class="cdg-rd-count<?php echo $id === 'log' ? ' is-alert' : ''; ?>"><?php echo esc_html(number_format_i18n($tab_counts[$id])); ?><?php echo $id === 'log' ? ' ' . esc_html__('this week', 'cdg-core') : ''; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php
            $this->render_messages();

            if ($view === 'log') {
                $this->render_log();
            } elseif ($view === 'import') {
                $this->render_import();
            } else {
                $this->render_redirects();
            }
            ?>
        </div>
        <?php
    }

    private function render_messages(): void
    {
        $messages = [
            'added'    => __('Redirect added.', 'cdg-core'),
            'updated'  => __('Redirects updated.', 'cdg-core'),
            'deleted'  => __('Redirect deleted.', 'cdg-core'),
            'cleared'  => __('404 log cleared.', 'cdg-core'),
            'saved'    => __('Setting saved.', 'cdg-core'),
        ];
        $msg = sanitize_key((string) ($_GET['cdg_msg'] ?? ''));

        if ($msg === 'imported') {
            $count  = absint($_GET['count'] ?? 0);
            $failed = absint($_GET['failed'] ?? 0);
            /* translators: 1: imported count, 2: failed count */
            $text = sprintf(__('Imported %1$d redirect(s). %2$d line(s) skipped.', 'cdg-core'), $count, $failed);
            echo '<div class="cdg-notice cdg-notice-info"><div>' . esc_html($text) . '</div></div>';
            $errors = get_transient('cdg_redirect_import_errors_' . get_current_user_id());
            delete_transient('cdg_redirect_import_errors_' . get_current_user_id());
            if (is_array($errors) && $errors) {
                echo '<div class="cdg-notice cdg-notice-warn"><div>' . implode('<br>', array_map('esc_html', $errors)) . '</div></div>';
            }
        } elseif (isset($messages[$msg])) {
            echo '<div class="cdg-success-notice" style="margin-bottom:16px">' . esc_html($messages[$msg]) . '</div>';
        }

        if (!empty($_GET['cdg_error'])) {
            echo '<div class="cdg-notice cdg-notice-warn"><div>' . esc_html(sanitize_text_field(wp_unslash((string) $_GET['cdg_error']))) . '</div></div>';
        }
    }

    private function status_label(int $status): string
    {
        $labels = [301 => '301 Permanent', 302 => '302 Temporary', 307 => '307 Temporary', 410 => '410 Gone'];
        return $labels[$status] ?? (string) $status;
    }

    private function render_redirects(): void
    {
        global $wpdb;
        $table = self::table();

        // ── Form (add or edit) ─────────────────────────────────────
        $edit_id = isset($_GET['edit']) ? absint($_GET['edit']) : 0;
        $form = ['id' => 0, 'source' => '', 'match_type' => 'exact', 'target' => '', 'status' => 301, 'note' => '', 'enabled' => true];

        if ($edit_id) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $edit_id), ARRAY_A); // phpcs:ignore WordPress.DB
            if ($row) {
                $form = array_merge($form, $row, ['enabled' => (bool) $row['enabled']]);
            }
        }
        if (!empty($_GET['source'])) { // "Redirect" from the 404 log
            $form['source'] = sanitize_text_field(wp_unslash((string) $_GET['source']));
        }
        $kept = get_transient('cdg_redirect_form_' . get_current_user_id());
        if (is_array($kept) && !empty($_GET['cdg_error'])) {
            $form = array_merge($form, $kept);
        }
        delete_transient('cdg_redirect_form_' . get_current_user_id());

        $is_edit = (int) $form['id'] > 0;
        ?>
        <div class="cdg-card">
            <div class="cdg-card-header">
                <div class="cdg-card-title"><?php echo $is_edit ? esc_html__('Edit redirect', 'cdg-core') : esc_html__('Add redirect', 'cdg-core'); ?></div>
                <p class="cdg-card-desc"><?php echo wp_kses_post(__('Old URLs can be a path (<code>/old-page</code>) or a full URL on this site. <strong>Exact</strong> ignores case and trailing slashes. <strong>Wildcard</strong>: <code>/old-blog/*</code> → <code>/news/*</code>. <strong>Regex</strong>: <code>^/events/(\d+)/?$</code> → <code>/calendar/$1</code>. The visitor\'s query string is passed along to the new URL.', 'cdg-core')); ?></p>
            </div>
            <div class="cdg-card-body" style="padding:20px">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="cdg-rd-form">
                    <?php wp_nonce_field('cdg_redirects_save'); ?>
                    <input type="hidden" name="action" value="cdg_redirects_save">
                    <input type="hidden" name="id" value="<?php echo esc_attr((string) (int) $form['id']); ?>">
                    <div class="cdg-rd-half">
                        <label for="cdg-rd-source"><?php esc_html_e('Old URL (source)', 'cdg-core'); ?></label>
                        <input id="cdg-rd-source" type="text" name="source" class="cdg-input" required placeholder="/old-page" value="<?php echo esc_attr((string) $form['source']); ?>">
                    </div>
                    <div class="cdg-rd-half">
                        <label for="cdg-rd-target"><?php esc_html_e('New URL (target)', 'cdg-core'); ?></label>
                        <input id="cdg-rd-target" type="text" name="target" class="cdg-input" placeholder="/new-page" value="<?php echo esc_attr((string) $form['target']); ?>">
                    </div>
                    <div>
                        <label for="cdg-rd-type"><?php esc_html_e('Match', 'cdg-core'); ?></label>
                        <select id="cdg-rd-type" name="match_type" class="cdg-select">
                            <?php foreach (['exact' => __('Exact', 'cdg-core'), 'wildcard' => __('Wildcard (*)', 'cdg-core'), 'regex' => __('Regex', 'cdg-core')] as $v => $l): ?>
                                <option value="<?php echo esc_attr($v); ?>" <?php selected($form['match_type'], $v); ?>><?php echo esc_html($l); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="cdg-rd-status"><?php esc_html_e('Type', 'cdg-core'); ?></label>
                        <select id="cdg-rd-status" name="status" class="cdg-select">
                            <?php foreach (self::STATUSES as $code): ?>
                                <option value="<?php echo esc_attr((string) $code); ?>" <?php selected((int) $form['status'], $code); ?>><?php echo esc_html($this->status_label($code)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cdg-rd-half">
                        <label for="cdg-rd-note"><?php esc_html_e('Note (optional)', 'cdg-core'); ?></label>
                        <input id="cdg-rd-note" type="text" name="note" class="cdg-input" maxlength="255" value="<?php echo esc_attr((string) $form['note']); ?>">
                    </div>
                    <div class="cdg-rd-full" style="display:flex;gap:12px;align-items:center;justify-content:space-between">
                        <label style="display:flex;gap:8px;align-items:center;margin:0;font-weight:400">
                            <input type="checkbox" name="enabled" value="1" <?php checked((bool) $form['enabled']); ?>>
                            <?php esc_html_e('Enabled', 'cdg-core'); ?>
                        </label>
                        <span>
                            <?php if ($is_edit): ?>
                                <a class="cdg-btn cdg-btn-ghost" href="<?php echo esc_url($this->url()); ?>"><?php esc_html_e('Cancel', 'cdg-core'); ?></a>
                            <?php endif; ?>
                            <button type="submit" class="cdg-btn cdg-btn-primary"><?php echo $is_edit ? esc_html__('Save redirect', 'cdg-core') : esc_html__('Add redirect', 'cdg-core'); ?></button>
                        </span>
                    </div>
                </form>
            </div>
        </div>
        <?php

        // ── List ───────────────────────────────────────────────────
        $search = sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? '')));
        $paged  = max(1, absint($_GET['paged'] ?? 1));
        $where  = '';
        $params = [];
        if ($search !== '') {
            $like   = '%' . $wpdb->esc_like($search) . '%';
            $where  = 'WHERE source LIKE %s OR target LIKE %s OR note LIKE %s';
            $params = [$like, $like, $like];
        }

        $total = (int) ($params
            ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table $where", $params)) // phpcs:ignore WordPress.DB
            : $wpdb->get_var("SELECT COUNT(*) FROM $table")); // phpcs:ignore WordPress.DB

        $offset = ($paged - 1) * self::PER_PAGE;
        $sql    = "SELECT * FROM $table $where ORDER BY id DESC LIMIT %d OFFSET %d";
        $rows   = $wpdb->get_results($wpdb->prepare($sql, array_merge($params, [self::PER_PAGE, $offset])), ARRAY_A); // phpcs:ignore WordPress.DB
        ?>
        <div class="cdg-card">
            <div class="cdg-card-header">
                <div class="cdg-card-title">
                    <?php
                    /* translators: %d: number of redirects */
                    echo esc_html(sprintf(_n('%d redirect', '%d redirects', $total, 'cdg-core'), $total));
                    ?>
                </div>
            </div>
            <div class="cdg-card-body" style="padding:16px 20px">
                <form method="get" class="cdg-rd-bar">
                    <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>">
                    <input type="search" name="s" class="cdg-input" style="max-width:280px" placeholder="<?php esc_attr_e('Search redirects', 'cdg-core'); ?>" value="<?php echo esc_attr($search); ?>">
                </form>

                <?php if (!$rows): ?>
                    <div class="cdg-snippets-empty"><?php echo $search !== '' ? esc_html__('No redirects match.', 'cdg-core') : esc_html__('No redirects yet.', 'cdg-core'); ?></div>
                <?php else: ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('cdg_redirects_bulk'); ?>
                    <input type="hidden" name="action" value="cdg_redirects_bulk">
                    <table class="cdg-rd-table">
                        <thead><tr>
                            <th style="width:24px"><input type="checkbox" onclick="document.querySelectorAll('.cdg-rd-cb').forEach(c=>c.checked=this.checked)" aria-label="<?php esc_attr_e('Select all', 'cdg-core'); ?>"></th>
                            <th><?php esc_html_e('Old URL', 'cdg-core'); ?></th>
                            <th><?php esc_html_e('New URL', 'cdg-core'); ?></th>
                            <th><?php esc_html_e('Type', 'cdg-core'); ?></th>
                            <th class="cdg-rd-num"><?php esc_html_e('Hits', 'cdg-core'); ?></th>
                            <th></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $r):
                            $rid = (int) $r['id']; ?>
                            <tr class="<?php echo $r['enabled'] ? '' : 'cdg-rd-off'; ?>">
                                <td><input type="checkbox" class="cdg-rd-cb" name="ids[]" value="<?php echo esc_attr((string) $rid); ?>"></td>
                                <td>
                                    <code><?php echo esc_html((string) $r['source']); ?></code>
                                    <?php if ($r['match_type'] !== 'exact'): ?> <span class="cdg-rd-pill"><?php echo esc_html(ucfirst((string) $r['match_type'])); ?></span><?php endif; ?>
                                    <?php if ($r['note'] !== ''): ?><div class="cdg-rd-sub"><?php echo esc_html((string) $r['note']); ?></div><?php endif; ?>
                                </td>
                                <td><?php echo $r['target'] !== '' ? '<code>' . esc_html((string) $r['target']) . '</code>' : '<span class="cdg-rd-sub">—</span>'; ?></td>
                                <td style="white-space:nowrap"><span class="cdg-rd-type cdg-rd-type-<?php echo esc_attr((string) (int) $r['status']); ?>"><?php echo esc_html($this->status_label((int) $r['status'])); ?></span><?php if (!$r['enabled']): ?><div class="cdg-rd-sub"><?php esc_html_e('Disabled', 'cdg-core'); ?></div><?php endif; ?></td>
                                <td class="cdg-rd-num">
                                    <?php echo esc_html(number_format_i18n((int) $r['hits'])); ?>
                                    <?php if ($r['last_hit']): ?><div class="cdg-rd-sub" title="<?php echo esc_attr((string) $r['last_hit']); ?>"><?php echo esc_html(mysql2date(get_option('date_format'), (string) $r['last_hit'])); ?></div><?php endif; ?>
                                </td>
                                <td class="cdg-rd-actions">
                                    <a href="<?php echo esc_url($this->url(['edit' => $rid])); ?>"><?php esc_html_e('Edit', 'cdg-core'); ?></a>
                                    <a href="<?php echo esc_url($this->action_url('toggle', ['id' => $rid])); ?>"><?php echo $r['enabled'] ? esc_html__('Disable', 'cdg-core') : esc_html__('Enable', 'cdg-core'); ?></a>
                                    <a class="cdg-rd-danger" href="<?php echo esc_url($this->action_url('delete', ['id' => $rid])); ?>" onclick="return confirm('<?php echo esc_js(__('Delete this redirect?', 'cdg-core')); ?>')"><?php esc_html_e('Delete', 'cdg-core'); ?></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="cdg-rd-bar" style="margin:12px 0 0">
                        <span>
                            <select name="bulk_op" class="cdg-select" style="width:auto">
                                <option value=""><?php esc_html_e('Bulk actions', 'cdg-core'); ?></option>
                                <option value="enable"><?php esc_html_e('Enable', 'cdg-core'); ?></option>
                                <option value="disable"><?php esc_html_e('Disable', 'cdg-core'); ?></option>
                                <option value="delete"><?php esc_html_e('Delete', 'cdg-core'); ?></option>
                            </select>
                            <button type="submit" class="cdg-btn cdg-btn-secondary" onclick="var s=this.form.bulk_op.value;return s!=='delete'||confirm('<?php echo esc_js(__('Delete the selected redirects?', 'cdg-core')); ?>')"><?php esc_html_e('Apply', 'cdg-core'); ?></button>
                        </span>
                    </div>
                </form>
                <?php $this->pagination($total, $paged, ['s' => $search]); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private function pagination(int $total, int $paged, array $args): void
    {
        $pages = (int) ceil($total / self::PER_PAGE);
        if ($pages <= 1) {
            return;
        }
        $args = array_filter($args, fn($v) => $v !== '' && $v !== null);
        echo '<div class="cdg-rd-pages">';
        if ($paged > 1) {
            echo '<a class="cdg-btn cdg-btn-ghost cdg-btn-sm" href="' . esc_url($this->url(array_merge($args, ['paged' => $paged - 1]))) . '">&larr;</a>';
        }
        /* translators: 1: current page, 2: total pages */
        echo '<span>' . esc_html(sprintf(__('Page %1$d of %2$d', 'cdg-core'), $paged, $pages)) . '</span>';
        if ($paged < $pages) {
            echo '<a class="cdg-btn cdg-btn-ghost cdg-btn-sm" href="' . esc_url($this->url(array_merge($args, ['paged' => $paged + 1]))) . '">&rarr;</a>';
        }
        echo '</div>';
    }

    private function render_log(): void
    {
        global $wpdb;
        $table   = self::log_table();
        $enabled = get_option(self::LOG_404_OPTION, '1') === '1';
        $paged   = max(1, absint($_GET['paged'] ?? 1));
        $order   = sanitize_key((string) ($_GET['orderby'] ?? 'hits')) === 'recent' ? 'last_seen DESC' : 'hits DESC, last_seen DESC';
        $total   = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table"); // phpcs:ignore WordPress.DB
        $rows    = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table ORDER BY $order LIMIT %d OFFSET %d", self::PER_PAGE, ($paged - 1) * self::PER_PAGE), ARRAY_A); // phpcs:ignore WordPress.DB
        $orderby = $order === 'last_seen DESC' ? 'recent' : 'hits';
        ?>
        <div class="cdg-card">
            <div class="cdg-card-header">
                <div class="cdg-card-title"><?php esc_html_e('404 Log', 'cdg-core'); ?></div>
                <p class="cdg-card-desc">
                    <?php
                    /* translators: %s: maximum rows */
                    echo esc_html(sprintf(__('Pages visitors asked for that don\'t exist, with how often. One row per URL; the %s most recently seen are kept. Use “Redirect” to send a URL somewhere useful.', 'cdg-core'), number_format_i18n(self::LOG_CAP)));
                    ?>
                </p>
            </div>
            <div class="cdg-card-body" style="padding:16px 20px">
                <div class="cdg-rd-bar">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:10px;align-items:center">
                        <?php wp_nonce_field('cdg_redirects_log_setting'); ?>
                        <input type="hidden" name="action" value="cdg_redirects_log_setting">
                        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="log_404" value="1" <?php checked($enabled); ?>> <?php esc_html_e('Log 404 errors', 'cdg-core'); ?></label>
                        <button type="submit" class="cdg-btn cdg-btn-secondary cdg-btn-sm"><?php esc_html_e('Save', 'cdg-core'); ?></button>
                    </form>
                    <span>
                        <a class="cdg-btn cdg-btn-ghost cdg-btn-sm" href="<?php echo esc_url($this->url(['view' => 'log', 'orderby' => $orderby === 'hits' ? 'recent' : 'hits'])); ?>">
                            <?php echo $orderby === 'hits' ? esc_html__('Sort by most recent', 'cdg-core') : esc_html__('Sort by most hits', 'cdg-core'); ?>
                        </a>
                        <?php if ($total): ?>
                            <a class="cdg-btn cdg-btn-ghost cdg-btn-sm" href="<?php echo esc_url($this->action_url('clear_log')); ?>" onclick="return confirm('<?php echo esc_js(__('Clear the whole 404 log?', 'cdg-core')); ?>')"><?php esc_html_e('Clear log', 'cdg-core'); ?></a>
                        <?php endif; ?>
                    </span>
                </div>

                <?php if (!$rows): ?>
                    <div class="cdg-snippets-empty"><?php echo $enabled ? esc_html__('No 404s logged yet.', 'cdg-core') : esc_html__('404 logging is off.', 'cdg-core'); ?></div>
                <?php else: ?>
                <table class="cdg-rd-table">
                    <thead><tr>
                        <th><?php esc_html_e('URL', 'cdg-core'); ?></th>
                        <th class="cdg-rd-num"><?php esc_html_e('Hits', 'cdg-core'); ?></th>
                        <th><?php esc_html_e('Last seen', 'cdg-core'); ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        $url_parts = explode('?', (string) $r['url'], 2);
                        $has_rule  = self::match($url_parts[0], $url_parts[1] ?? '') !== null; ?>
                        <tr>
                            <td>
                                <code><?php echo esc_html((string) $r['url']); ?></code>
                                <?php if ($has_rule): ?> <span class="cdg-rd-pill cdg-rd-pill-ok"><?php esc_html_e('Redirected', 'cdg-core'); ?></span><?php endif; ?>
                                <?php if ($r['referrer'] !== ''): ?><div class="cdg-rd-sub"><?php esc_html_e('From:', 'cdg-core'); ?> <?php echo esc_html((string) $r['referrer']); ?></div><?php endif; ?>
                            </td>
                            <td class="cdg-rd-num"><?php echo esc_html(number_format_i18n((int) $r['hits'])); ?></td>
                            <td style="white-space:nowrap" title="<?php echo esc_attr((string) $r['last_seen']); ?>"><?php echo esc_html(mysql2date(get_option('date_format'), (string) $r['last_seen'])); ?></td>
                            <td class="cdg-rd-actions">
                                <?php if (!$has_rule): ?>
                                    <a href="<?php echo esc_url($this->url(['view' => 'redirects', 'source' => (string) $r['url']])); ?>"><?php esc_html_e('Redirect', 'cdg-core'); ?></a>
                                <?php endif; ?>
                                <a class="cdg-rd-danger" href="<?php echo esc_url($this->action_url('delete_log', ['id' => (int) $r['id']])); ?>"><?php esc_html_e('Delete', 'cdg-core'); ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $this->pagination($total, $paged, ['view' => 'log', 'orderby' => $orderby]); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private function render_import(): void
    {
        ?>
        <div class="cdg-card">
            <div class="cdg-card-header">
                <div class="cdg-card-title"><?php esc_html_e('Import redirects', 'cdg-core'); ?></div>
                <p class="cdg-card-desc"><?php echo wp_kses_post(__('Upload a CSV or paste lines in the form <code>old URL, new URL, status, match, note</code>. Only the first two columns are required: status defaults to 301 and match to exact. A header row is skipped. Use this for the redirect map when relaunching a site.', 'cdg-core')); ?></p>
            </div>
            <div class="cdg-card-body" style="padding:20px">
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="cdg-rd-form">
                    <?php wp_nonce_field('cdg_redirects_import'); ?>
                    <input type="hidden" name="action" value="cdg_redirects_import">
                    <div class="cdg-rd-full">
                        <label for="cdg-rd-csv"><?php esc_html_e('CSV file', 'cdg-core'); ?></label>
                        <input id="cdg-rd-csv" type="file" name="csv_file" accept=".csv,text/csv">
                    </div>
                    <div class="cdg-rd-full">
                        <label for="cdg-rd-csv-text"><?php esc_html_e('…or paste', 'cdg-core'); ?></label>
                        <textarea id="cdg-rd-csv-text" name="csv_text" rows="8" class="cdg-input cdg-input-mono" placeholder="/old-about-us,/about&#10;/services/old,/services,301&#10;/blog/*,/news/*,301,wildcard"></textarea>
                    </div>
                    <div class="cdg-rd-full"><button type="submit" class="cdg-btn cdg-btn-primary"><?php esc_html_e('Import', 'cdg-core'); ?></button></div>
                </form>
            </div>
        </div>

        <div class="cdg-card">
            <div class="cdg-card-header">
                <div class="cdg-card-title"><?php esc_html_e('Export redirects', 'cdg-core'); ?></div>
                <p class="cdg-card-desc"><?php esc_html_e('Download every redirect as a CSV in the same format the importer reads.', 'cdg-core'); ?></p>
            </div>
            <div class="cdg-card-body" style="padding:20px">
                <a class="cdg-btn cdg-btn-secondary" href="<?php echo esc_url($this->action_url('export')); ?>"><?php esc_html_e('Download CSV', 'cdg-core'); ?></a>
            </div>
        </div>
        <?php
    }
}
