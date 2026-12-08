<?php
/**
 * Site Access
 *
 * Staging protection and maintenance mode (Settings → CDG Core → Site Access).
 *
 * ── Environment ──────────────────────────────────────────────────────────
 * "Live Site URL" names the domain the site is (or will be) live on. On any
 * other domain — a SpinupWP staging site, a copy made from the template
 * site — the site counts as staging. With no Live Site URL set, a
 * WP_ENVIRONMENT_TYPE of staging/development/local counts as staging too.
 *
 * On staging, search engines are blocked with an X-Robots-Tag header, a
 * noindex robots meta tag, a "Disallow: /" robots.txt and no sitemaps. The
 * "Search engine visibility" option itself is never changed, so nothing
 * that gets pushed from staging to live carries a noindex with it.
 *
 * On the live domain, the admin bar and an admin notice warn when "Discourage
 * search engines" is still ticked under Settings → Reading — the classic
 * mistake after launching from a staging or template copy.
 *
 * ── Password protection ─────────────────────────────────────────────────
 * One shared password for the whole front end, on staging only or
 * everywhere. Logged-in users always get through. Unlocking sets a cookie
 * named wp-postpass_*, which SpinupWP's page cache already bypasses, so an
 * unlocked visitor is never served (or poisons) a cached page.
 *
 * ── Maintenance mode ────────────────────────────────────────────────────
 * Visitors get a 503 "Service Unavailable" page with Retry-After, which
 * tells search engines the outage is temporary. Users who can edit posts
 * see the normal site. The page is either a built-in simple message or any
 * page on the site (draft and private pages work, so it can be built in
 * Divi and kept out of normal navigation). The chosen page is loaded as the
 * main query, so Divi's Theme Builder templates apply to it like any other
 * page.
 *
 * ── Maintenance with password unlock ─────────────────────────────────────
 * Optional ("Let in visitors with the site password"). Visitors still get
 * the maintenance page on every URL, but anyone who enters the site
 * password sees the whole site, so a client can review it while the public
 * can't. The maintenance page shows a small "Have a password?" link (it can
 * be turned off), and any URL with ?cdg_unlock added asks for the password
 * first and then opens that page, which makes it the link to send a client.
 * It uses the same password and cookie as Password Protection, whether or
 * not that is switched on. Unlocked visitors carry the wp-postpass_* cookie,
 * so SpinupWP's page cache never stores or serves their pages to others.
 *
 * A valid public preview link (CDG_Core_Public_Preview) gets past both the
 * password and maintenance mode, for that one page only.
 *
 * Saving the Site Access tab purges the SpinupWP page cache (when the
 * SpinupWP plugin is present), so pages cached before the change aren't
 * served around the password or maintenance page.
 *
 * @package CDG_Core
 * @since 1.12.0
 */

declare(strict_types=1);

class CDG_Core_Site_Access
{
    /** Prefix matches SpinupWP's page-cache bypass rule for wp-postpass cookies. */
    public const COOKIE_NAME = 'wp-postpass_cdg_site';

    /** Add to any URL (?cdg_unlock) to get the password form during maintenance. */
    public const UNLOCK_VAR = 'cdg_unlock';

    private const COOKIE_DAYS = 30;
    private const FORM_FIELD  = 'cdg_site_password';

    private CDG_Core $plugin;

    /** True once the main query has been swapped to the maintenance page. */
    private bool $swapped = false;

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        // Staging: block search engines.
        if ($this->is_staging() && $this->plugin->get_setting('staging_noindex')) {
            add_action('send_headers', [$this, 'send_noindex_header']);
            add_filter('wp_robots', [$this, 'robots_noindex'], 999);
            add_filter('robots_txt', [$this, 'robots_txt_disallow'], 999);
            add_filter('wp_sitemaps_enabled', '__return_false');
        }

        // Password protection (and the password form for maintenance unlock).
        if ($this->password_active() || $this->maintenance_unlock_active()) {
            add_action('template_redirect', [$this, 'password_gate'], -100);
        }
        if ($this->password_active()) {
            add_filter('rest_authentication_errors', [$this, 'password_gate_rest'], 99);
        }

        // Maintenance mode.
        if ($this->plugin->get_setting('maintenance_enabled')) {
            add_filter('request', [$this, 'maintenance_swap_query'], 999);
            add_action('template_redirect', [$this, 'maintenance_gate'], -50);
        }

        // Status in the admin bar and admin notices.
        add_action('admin_bar_menu', [$this, 'admin_bar_status'], 100);
        add_action('admin_notices', [$this, 'live_noindex_notice']);
        add_action('wp_head', [$this, 'admin_bar_styles']);
        add_action('admin_head', [$this, 'admin_bar_styles']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Environment
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Host part of a URL, lowercased, without a leading "www.".
     */
    public static function normalize_host(string $url): string
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        return (string) preg_replace('/^www\./', '', $host);
    }

    /**
     * "live", "staging" or "unknown" (no Live Site URL and nothing else to
     * go on).
     */
    public function environment(): string
    {
        return self::detect_environment($this->plugin);
    }

    /**
     * Static form of environment(), for the settings screen.
     */
    public static function detect_environment(CDG_Core $plugin): string
    {
        $live = (string) $plugin->get_setting('live_site_url');

        if ($live !== '') {
            $live_host = self::normalize_host($live);
            if ($live_host !== '') {
                return $live_host === self::normalize_host(home_url()) ? 'live' : 'staging';
            }
        }

        if (in_array(wp_get_environment_type(), ['staging', 'development', 'local'], true)) {
            return 'staging';
        }

        return 'unknown';
    }

    public function is_staging(): bool
    {
        return $this->environment() === 'staging';
    }

    // ─────────────────────────────────────────────────────────────────────
    // Staging: search engines
    // ─────────────────────────────────────────────────────────────────────

    public function send_noindex_header(): void
    {
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    /**
     * @param array $robots
     */
    public function robots_noindex($robots): array
    {
        $robots = is_array($robots) ? $robots : [];
        unset($robots['index'], $robots['follow'], $robots['max-image-preview']);
        $robots['noindex']  = true;
        $robots['nofollow'] = true;
        return $robots;
    }

    /**
     * @param string $output
     */
    public function robots_txt_disallow($output): string
    {
        return "# Staging site: search engines blocked by CDG Core\nUser-agent: *\nDisallow: /\n";
    }

    // ─────────────────────────────────────────────────────────────────────
    // Password protection
    // ─────────────────────────────────────────────────────────────────────

    public function password_active(): bool
    {
        if (!$this->plugin->get_setting('site_password_enabled')) {
            return false;
        }
        if ((string) $this->plugin->get_setting('site_password') === '') {
            return false;
        }
        return $this->plugin->get_setting('site_password_scope') === 'always' || $this->is_staging();
    }

    /**
     * Cookie value for the current password. Changing the password (or the
     * site's auth salt) changes it, which locks out everyone unlocked before.
     */
    private function cookie_value(): string
    {
        return hash_hmac(
            'sha256',
            (string) $this->plugin->get_setting('site_password') . '|' . home_url(),
            wp_salt('auth')
        );
    }

    private function has_valid_cookie(): bool
    {
        $cookie = isset($_COOKIE[self::COOKIE_NAME]) ? (string) $_COOKIE[self::COOKIE_NAME] : '';
        return $cookie !== '' && hash_equals($this->cookie_value(), $cookie);
    }

    private function password_exempt(): bool
    {
        return is_user_logged_in() || $this->has_valid_cookie();
    }

    /**
     * A valid public preview link opens its one page past the password and
     * maintenance gates (see CDG_Core_Public_Preview).
     */
    private function is_public_preview(): bool
    {
        return CDG_Core_Public_Preview::is_preview_request();
    }

    /**
     * Maintenance mode with "Let in visitors with the site password" on,
     * and a password to check against.
     */
    public function maintenance_unlock_active(): bool
    {
        return (bool) $this->plugin->get_setting('maintenance_enabled')
            && (bool) $this->plugin->get_setting('maintenance_password_unlock')
            && (string) $this->plugin->get_setting('site_password') !== '';
    }

    /**
     * In unlock mode: did this request ask for the password form, or send it?
     */
    private function unlock_requested(): bool
    {
        return $this->maintenance_unlock_active()
            && (isset($_GET[self::UNLOCK_VAR]) || isset($_POST[self::FORM_FIELD]));
    }

    public function password_gate(): void
    {
        if ($this->is_public_preview()) {
            return;
        }

        $unlocking = $this->unlock_requested();

        // Already through. A logged-in user who asked for the unlock form
        // (say a subscriber held at the maintenance page) still gets it.
        if ($this->has_valid_cookie() || (!$unlocking && is_user_logged_in())) {
            if ($unlocking && isset($_GET[self::UNLOCK_VAR]) && !isset($_POST[self::FORM_FIELD])) {
                wp_safe_redirect($this->current_url(true), 302);
                exit();
            }
            return;
        }

        // Unlock mode: visitors see the maintenance page unless they asked
        // for the password form.
        if ($this->maintenance_unlock_active() && !$unlocking) {
            return;
        }

        $error = false;

        if (isset($_POST[self::FORM_FIELD])) {
            $submitted = (string) wp_unslash($_POST[self::FORM_FIELD]);
            $expected  = (string) $this->plugin->get_setting('site_password');

            if ($submitted !== '' && hash_equals($expected, $submitted)) {
                setcookie(self::COOKIE_NAME, $this->cookie_value(), [
                    'expires'  => time() + self::COOKIE_DAYS * DAY_IN_SECONDS,
                    'path'     => COOKIEPATH ?: '/',
                    'domain'   => COOKIE_DOMAIN ?: '',
                    'secure'   => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);

                // Back to the page they asked for, as a GET.
                wp_safe_redirect($this->current_url(true), 303);
                exit();
            }

            $error = true;
        }

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);
        status_header(401);

        $this->render_password_page($error);
        exit();
    }

    /**
     * Keep the REST API closed to visitors who haven't unlocked the site,
     * otherwise /wp-json/wp/v2/pages would list every page.
     *
     * @param WP_Error|null|true $result
     * @return WP_Error|null|true
     */
    public function password_gate_rest($result)
    {
        if (!empty($result) || $this->password_exempt()) {
            return $result;
        }
        return new WP_Error(
            'cdg_site_password',
            __('This site is password protected.', 'cdg-core'),
            ['status' => 401]
        );
    }

    /**
     * @param bool $strip_unlock Drop ?cdg_unlock, for the redirect after unlocking.
     */
    private function current_url(bool $strip_unlock = false): string
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/';
        $url = home_url($uri === '' ? '/' : $uri);
        return $strip_unlock ? remove_query_arg(self::UNLOCK_VAR, $url) : $url;
    }

    /**
     * The current URL with ?cdg_unlock added: opens the password form.
     */
    private function unlock_url(): string
    {
        return add_query_arg(self::UNLOCK_VAR, '1', $this->current_url(true));
    }

    private function show_unlock_link(): bool
    {
        return $this->maintenance_unlock_active()
            && (bool) $this->plugin->get_setting('maintenance_unlock_link');
    }

    /**
     * wp_footer on a Divi-built maintenance page: a small "Have a password?"
     * link in the corner.
     */
    public function render_unlock_link(): void
    {
        echo '<a href="' . esc_url($this->unlock_url()) . '" rel="nofollow" style="position:fixed;right:16px;bottom:16px;z-index:99999;padding:6px 12px;border-radius:999px;background:rgba(24,24,27,.75);color:#fff;font:500 13px/1.4 -apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;text-decoration:none">' .
            esc_html__('Have a password?', 'cdg-core') .
            '</a>';
    }

    private function render_password_page(bool $error): void
    {
        $name   = get_bloginfo('name');
        $accent = $this->plugin->resolve_accent_color() ?: '#18181b';
        $logo   = $this->logo_url();

        $this->page_open(__('Password required', 'cdg-core') . ' · ' . $name, $accent);
        ?>
        <main class="cdg-sa-card">
            <?php $this->brand($logo, $name); ?>
            <h1><?php esc_html_e('This site is password protected', 'cdg-core'); ?></h1>
            <p><?php esc_html_e('Enter the password to view it.', 'cdg-core'); ?></p>
            <form method="post" action="<?php echo esc_url($this->current_url()); ?>">
                <label for="cdg-sp" class="screen-reader-text"><?php esc_html_e('Password', 'cdg-core'); ?></label>
                <input id="cdg-sp" type="password" name="<?php echo esc_attr(self::FORM_FIELD); ?>" autocomplete="current-password" required autofocus placeholder="<?php esc_attr_e('Password', 'cdg-core'); ?>"<?php echo $error ? ' aria-invalid="true" aria-describedby="cdg-sp-err"' : ''; ?>>
                <?php if ($error): ?>
                    <p id="cdg-sp-err" class="cdg-sa-error" role="alert"><?php esc_html_e('That password is not correct.', 'cdg-core'); ?></p>
                <?php endif; ?>
                <button type="submit"><?php esc_html_e('View site', 'cdg-core'); ?></button>
            </form>
            <p class="cdg-sa-foot"><a href="<?php echo esc_url(wp_login_url($this->current_url())); ?>"><?php esc_html_e('Log in instead', 'cdg-core'); ?></a></p>
        </main>
        <?php
        $this->page_close();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Maintenance mode
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Who sees the normal site during maintenance: anyone who can edit
     * content (Agency, Administrator, Manager, Staff, Editor, Author…), and
     * in unlock mode anyone who has entered the site password.
     */
    private function maintenance_exempt(): bool
    {
        return current_user_can('edit_posts')
            || ($this->maintenance_unlock_active() && $this->has_valid_cookie());
    }

    /**
     * The chosen maintenance page, or null for the built-in page.
     */
    private function maintenance_page(): ?WP_Post
    {
        $id = absint($this->plugin->get_setting('maintenance_page_id'));
        if (!$id) {
            return null;
        }
        $post = get_post($id);
        if (!$post || $post->post_type !== 'page' || !in_array($post->post_status, ['publish', 'private', 'draft'], true)) {
            return null;
        }
        return $post;
    }

    /**
     * 'request' filter: point the main query at the maintenance page, so
     * the theme, Divi's Theme Builder, SEO plugins and everything else
     * render it exactly as if it had been requested.
     *
     * @param array $query_vars
     */
    public function maintenance_swap_query($query_vars): array
    {
        $query_vars = is_array($query_vars) ? $query_vars : [];

        if (is_admin() || $this->maintenance_exempt() || $this->is_public_preview()) {
            return $query_vars;
        }
        // Leave the REST API, robots.txt and the favicon alone.
        if (isset($query_vars['rest_route']) || isset($query_vars['robots']) || isset($query_vars['favicon'])) {
            return $query_vars;
        }

        $page = $this->maintenance_page();
        if (!$page) {
            return $query_vars; // Built-in page — handled in maintenance_gate().
        }

        $this->swapped = true;

        return [
            'page_id'     => $page->ID,
            'post_status' => ['publish', 'private', 'draft'],
        ];
    }

    public function maintenance_gate(): void
    {
        if ($this->maintenance_exempt() || $this->is_public_preview() || is_robots() || is_favicon()) {
            return;
        }

        status_header(503);
        header('Retry-After: 3600');
        nocache_headers();

        if ($this->swapped) {
            // The requested URL is now showing another page; don't let
            // WordPress "correct" it with a redirect to that page.
            remove_action('template_redirect', 'redirect_canonical');
            if ($this->show_unlock_link()) {
                add_action('wp_footer', [$this, 'render_unlock_link'], 999);
            }
            return; // Normal template loading renders the page.
        }

        $this->render_builtin_maintenance_page();
        exit();
    }

    private function render_builtin_maintenance_page(): void
    {
        $name    = get_bloginfo('name');
        $accent  = $this->plugin->resolve_accent_color() ?: '#18181b';
        $heading = (string) $this->plugin->get_setting('maintenance_heading');
        $message = (string) $this->plugin->get_setting('maintenance_message');

        $this->page_open($heading . ' · ' . $name, $accent);
        ?>
        <main class="cdg-sa-card">
            <?php $this->brand($this->logo_url(), $name); ?>
            <h1><?php echo esc_html($heading); ?></h1>
            <div class="cdg-sa-msg"><?php echo wp_kses_post(wpautop($message)); ?></div>
            <?php if ($this->show_unlock_link()): ?>
                <p class="cdg-sa-foot"><a href="<?php echo esc_url($this->unlock_url()); ?>" rel="nofollow"><?php esc_html_e('Have a password?', 'cdg-core'); ?></a></p>
            <?php endif; ?>
        </main>
        <?php
        $this->page_close();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Shared page shell for the password and built-in maintenance pages
    // ─────────────────────────────────────────────────────────────────────

    private function logo_url(): string
    {
        $id = absint($this->plugin->get_setting('login_logo_id')) ?: (int) get_theme_mod('custom_logo');
        if ($id) {
            $url = wp_get_attachment_image_url($id, 'medium');
            if ($url) {
                return $url;
            }
        }
        return (string) get_site_icon_url(128);
    }

    private function brand(string $logo, string $name): void
    {
        if ($logo !== '') {
            echo '<img class="cdg-sa-logo" src="' . esc_url($logo) . '" alt="' . esc_attr($name) . '">';
        } else {
            echo '<div class="cdg-sa-name">' . esc_html($name) . '</div>';
        }
    }

    private function page_open(string $title, string $accent): void
    {
        ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($title); ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#f4f4f5;color:#09090b;font:15px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
.cdg-sa-card{width:100%;max-width:420px;background:#fff;border:1px solid #e4e4e7;border-radius:12px;padding:36px 32px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.05)}
.cdg-sa-logo{display:block;max-width:180px;max-height:72px;margin:0 auto 24px;object-fit:contain}
.cdg-sa-name{font-weight:600;font-size:17px;margin-bottom:20px}
h1{font-size:21px;line-height:1.3;margin:0 0 8px}
p{margin:0 0 20px;color:#52525b}
.cdg-sa-msg p:last-child{margin-bottom:0}
input[type=password]{width:100%;height:42px;padding:0 12px;border:1px solid #d4d4d8;border-radius:8px;font:inherit}
input[type=password]:focus{outline:2px solid <?php echo esc_html($accent); ?>;outline-offset:1px;border-color:transparent}
input[aria-invalid=true]{border-color:#dc2626}
button{width:100%;height:42px;margin-top:12px;border:0;border-radius:8px;background:<?php echo esc_html($accent); ?>;color:#fff;font-family:inherit;font-size:15px;font-weight:600;cursor:pointer}
button:hover{filter:brightness(.92)}
.cdg-sa-error{color:#b91c1c;font-size:14px;margin:8px 0 0;text-align:left}
.cdg-sa-foot{margin:20px 0 0;font-size:13px}
.cdg-sa-foot a{color:#71717a}
.screen-reader-text{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
</style>
</head>
<body>
<?php
    }

    private function page_close(): void
    {
        echo "\n</body>\n</html>\n";
    }

    // ─────────────────────────────────────────────────────────────────────
    // Status: admin bar + notices
    // ─────────────────────────────────────────────────────────────────────

    /**
     * True when the live site has "Discourage search engines" ticked.
     */
    private function live_is_hidden(): bool
    {
        return $this->environment() !== 'staging' && (string) get_option('blog_public') === '0';
    }

    public function admin_bar_status(WP_Admin_Bar $bar): void
    {
        if (!current_user_can('edit_posts')) {
            return;
        }

        $settings_url = CDG_Core_Admin::settings_url('site_access');
        $can_manage   = current_user_can('manage_options');
        $nodes        = [];

        if ($this->plugin->get_setting('maintenance_enabled')) {
            $nodes[] = ['cdg-maintenance', __('Maintenance mode', 'cdg-core'), 'cdg-ab-red', $this->maintenance_unlock_active()
                ? __('Visitors see the maintenance page unless they enter the site password. You see the normal site because you are logged in.', 'cdg-core')
                : __('Visitors see the maintenance page. You see the normal site because you are logged in.', 'cdg-core')];
        }

        if ($this->is_staging()) {
            $nodes[] = ['cdg-env', __('Staging', 'cdg-core'), 'cdg-ab-amber', $this->plugin->get_setting('staging_noindex')
                ? __('Search engines are blocked on this staging site.', 'cdg-core')
                : __('This is a staging site, but search engines are not blocked.', 'cdg-core')];
        } elseif ($this->live_is_hidden()) {
            $nodes[] = ['cdg-env', __('Search engines blocked', 'cdg-core'), 'cdg-ab-red', __('"Discourage search engines" is ticked under Settings → Reading.', 'cdg-core')];
        }

        if ($this->password_active()) {
            $nodes[] = ['cdg-password', __('Password protected', 'cdg-core'), 'cdg-ab-grey', __('Visitors need the site password.', 'cdg-core')];
        }

        foreach ($nodes as [$id, $label, $class, $tip]) {
            $href = $id === 'cdg-env' && $this->live_is_hidden()
                ? admin_url('options-reading.php')
                : $settings_url;

            $bar->add_node([
                'id'     => $id,
                'parent' => 'top-secondary',
                'title'  => '<span class="cdg-ab-pill ' . esc_attr($class) . '">' . esc_html($label) . '</span>',
                'href'   => $can_manage ? $href : false,
                'meta'   => ['title' => $tip],
            ]);
        }
    }

    public function admin_bar_styles(): void
    {
        if (!is_admin_bar_showing() || !current_user_can('edit_posts')) {
            return;
        }
        echo '<style id="cdg-site-access-ab">#wpadminbar .cdg-ab-pill{display:inline-block;padding:0 8px;border-radius:4px;line-height:20px;font-size:12px;font-weight:600;color:#fff}#wpadminbar .cdg-ab-red{background:#dc2626}#wpadminbar .cdg-ab-amber{background:#d97706}#wpadminbar .cdg-ab-grey{background:#52525b}</style>';
    }

    public function live_noindex_notice(): void
    {
        // Only on a confirmed live site: the template site and pre-launch
        // builds tick "Discourage" on purpose, and get the admin bar pill.
        if (
            !current_user_can('manage_options') ||
            $this->environment() !== 'live' ||
            !$this->live_is_hidden()
        ) {
            return;
        }
        $msg = __('This is the live site, but search engines are blocked ("Discourage search engines from indexing this site" is ticked).', 'cdg-core');

        echo '<div class="notice notice-error"><p><strong>' . esc_html__('CDG Core:', 'cdg-core') . '</strong> ' .
            esc_html($msg) . ' <a href="' . esc_url(admin_url('options-reading.php')) . '">' .
            esc_html__('Open Reading settings', 'cdg-core') . '</a></p></div>';
    }

    /**
     * Purge SpinupWP's page cache, if its plugin is installed. Called after
     * Site Access settings change.
     */
    public static function purge_page_cache(): bool
    {
        if (function_exists('spinupwp_purge_site')) {
            spinupwp_purge_site();
            return true;
        }
        return false;
    }
}
