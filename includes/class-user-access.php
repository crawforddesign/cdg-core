<?php
/**
 * User Access
 *
 * Two additions to Users → All Users:
 *
 * 1. Last Login column — sortable. Reads the cdg_last_login meta that
 *    CDG_Core_Security_Audit has recorded on every login since 1.6.5, so
 *    accounts that haven't logged in since then show "No login recorded".
 *
 * 2. Disable / Enable account — locks a user out without deleting them or
 *    reassigning their content. A disabled account:
 *      - can't log in (checked after WordPress and Wordfence have verified
 *        the password, so the order of security checks is unchanged),
 *      - is logged out everywhere the moment it's disabled,
 *      - can't request a password reset,
 *      - can't use application passwords.
 *    Available as a row action, a bulk action, and a checkbox on the user's
 *    profile. Nobody can disable their own account, and only the Agency
 *    account can disable the Agency account.
 *
 * @package CDG_Core
 * @since 1.12.0
 */

declare(strict_types=1);

class CDG_Core_User_Access
{
    /** Same key CDG_Core_Security_Audit writes on wp_login. */
    public const LOGIN_META_KEY = 'cdg_last_login';

    /** Unix time the account was disabled; absent when the account is active. */
    public const DISABLED_META_KEY = 'cdg_account_disabled';

    private const COLUMN       = 'cdg_last_login';
    private const SORT_CLAUSE  = 'cdg_last_login_clause';
    private const TOGGLE_ACTION = 'cdg_toggle_user_access';
    private const BULK_DISABLE = 'cdg_disable_accounts';
    private const BULK_ENABLE  = 'cdg_enable_accounts';

    private CDG_Core $plugin;

    /**
     * Set when this request refused a disabled account, so the login page's
     * generic-error rewrite (CDG_Core_Login) lets the real reason through.
     * Only someone who already passed the password check ever sees it.
     */
    private static bool $blocked = false;

    public static function blocked_this_request(): bool
    {
        return self::$blocked;
    }

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        // Enforcement — must run on the login page, REST and XML-RPC too.
        add_filter('authenticate', [$this, 'block_disabled_login'], 100, 1);
        add_filter('allow_password_reset', [$this, 'block_password_reset'], 10, 2);
        add_filter('wp_is_application_passwords_available_for_user', [$this, 'block_application_passwords'], 10, 2);

        if (!is_admin()) {
            return;
        }

        // Users list
        add_filter('manage_users_columns', [$this, 'add_column']);
        add_filter('manage_users_custom_column', [$this, 'render_column'], 10, 3);
        add_filter('manage_users_sortable_columns', [$this, 'sortable_column']);
        add_action('pre_get_users', [$this, 'sort_by_last_login']);
        add_filter('user_row_actions', [$this, 'row_actions'], 10, 2);
        add_filter('bulk_actions-users', [$this, 'register_bulk_actions']);
        add_filter('handle_bulk_actions-users', [$this, 'handle_bulk_actions'], 10, 3);
        add_action('admin_post_' . self::TOGGLE_ACTION, [$this, 'handle_toggle']);
        add_action('admin_notices', [$this, 'render_result_notice']);
        add_action('admin_head-users.php', [$this, 'print_styles']);

        // Profile screen (someone else's profile only — you can't disable yourself)
        add_action('edit_user_profile', [$this, 'render_profile_field']);
        add_action('edit_user_profile_update', [$this, 'save_profile_field']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // State
    // ─────────────────────────────────────────────────────────────────────

    public static function is_disabled(int $user_id): bool
    {
        return (bool) get_user_meta($user_id, self::DISABLED_META_KEY, true);
    }

    /**
     * Whether the current user may disable/enable the target account.
     */
    private function can_toggle(int $target_id): bool
    {
        if ($target_id <= 0 || $target_id === get_current_user_id()) {
            return false;
        }
        if (!current_user_can('edit_user', $target_id)) {
            return false;
        }

        $target = get_userdata($target_id);
        if (!$target) {
            return false;
        }

        // Clients can't lock CDG out of their own site.
        if (CDG_Core_Roles::is_agency_user($target, $this->plugin)) {
            $me = wp_get_current_user();
            return $me->exists() && CDG_Core_Roles::is_agency_user($me, $this->plugin);
        }

        return true;
    }

    private function set_disabled(int $user_id, bool $disabled): void
    {
        if ($disabled) {
            update_user_meta($user_id, self::DISABLED_META_KEY, time());
            // Log out every session (cookies stop validating without their
            // session token).
            WP_Session_Tokens::get_instance($user_id)->destroy_all();
        } else {
            delete_user_meta($user_id, self::DISABLED_META_KEY);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Enforcement
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Runs after WordPress (priority 20) and security plugins have checked
     * the password, so a wrong password still gets the normal error and a
     * disabled account is only revealed to someone who knows the password.
     *
     * @param WP_User|WP_Error|null $user
     * @return WP_User|WP_Error|null
     */
    public function block_disabled_login($user)
    {
        if ($user instanceof WP_User && self::is_disabled((int) $user->ID)) {
            self::$blocked = true;
            return new WP_Error(
                'cdg_account_disabled',
                __('<strong>Error:</strong> This account has been disabled. Contact the site administrator.', 'cdg-core')
            );
        }
        return $user;
    }

    /**
     * @param bool|WP_Error $allow
     * @param int           $user_id
     * @return bool|WP_Error
     */
    public function block_password_reset($allow, $user_id)
    {
        if (self::is_disabled((int) $user_id)) {
            self::$blocked = true;
            return new WP_Error(
                'cdg_account_disabled',
                __('<strong>Error:</strong> This account has been disabled. Contact the site administrator.', 'cdg-core')
            );
        }
        return $allow;
    }

    /**
     * @param bool    $available
     * @param WP_User $user
     */
    public function block_application_passwords($available, $user): bool
    {
        if ($user instanceof WP_User && self::is_disabled((int) $user->ID)) {
            return false;
        }
        return (bool) $available;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Users list: Last Login column
    // ─────────────────────────────────────────────────────────────────────

    public function add_column(array $columns): array
    {
        $columns[self::COLUMN] = __('Last Login', 'cdg-core');
        return $columns;
    }

    /**
     * @param string $output
     * @param string $column
     * @param int    $user_id
     */
    public function render_column($output, $column, $user_id): string
    {
        if ($column !== self::COLUMN) {
            return (string) $output;
        }

        $user_id = (int) $user_id;
        $html    = '';

        if (self::is_disabled($user_id)) {
            $html .= '<span class="cdg-account-disabled">' . esc_html__('Disabled', 'cdg-core') . '</span><br>';
        }

        $last = (string) get_user_meta($user_id, self::LOGIN_META_KEY, true);
        // Stored as current_time('mysql'), i.e. site-local time.
        $time = $last !== '' ? strtotime($last . ' ' . wp_timezone_string()) : false;

        if (!$time) {
            return $html . '<span class="cdg-last-login-none">' . esc_html__('No login recorded', 'cdg-core') . '</span>';
        }

        $full = wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);

        if (time() - $time < 30 * DAY_IN_SECONDS) {
            /* translators: %s: human-readable time difference, e.g. "3 days" */
            $label = sprintf(__('%s ago', 'cdg-core'), human_time_diff($time));
        } else {
            $label = wp_date(get_option('date_format'), $time);
        }

        return $html . '<span title="' . esc_attr((string) $full) . '">' . esc_html((string) $label) . '</span>';
    }

    public function sortable_column(array $columns): array
    {
        // First click sorts most recent first.
        $columns[self::COLUMN] = [self::COLUMN, true];
        return $columns;
    }

    /**
     * Sort by last login without dropping users who have never logged in
     * (a plain meta_key sort would exclude them). The NOT EXISTS clause turns
     * every join into a LEFT JOIN; users with no record sort as oldest.
     */
    public function sort_by_last_login(WP_User_Query $query): void
    {
        if ($query->get('orderby') !== self::COLUMN) {
            return;
        }

        // (array) '' would be [''], so check rather than cast.
        $meta_query   = is_array($query->get('meta_query')) ? $query->get('meta_query') : [];
        $meta_query[] = [
            'relation'        => 'OR',
            self::SORT_CLAUSE => ['key' => self::LOGIN_META_KEY, 'compare' => 'EXISTS', 'type' => 'DATETIME'],
            ['key' => self::LOGIN_META_KEY, 'compare' => 'NOT EXISTS'],
        ];

        $query->set('meta_query', $meta_query);
        $query->set('orderby', self::SORT_CLAUSE);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Users list: actions
    // ─────────────────────────────────────────────────────────────────────

    public function row_actions(array $actions, WP_User $user): array
    {
        $id = (int) $user->ID;
        if (!$this->can_toggle($id)) {
            return $actions;
        }

        $disabled = self::is_disabled($id);
        $url = wp_nonce_url(
            add_query_arg(
                ['action' => self::TOGGLE_ACTION, 'user_id' => $id, 'state' => $disabled ? 'enable' : 'disable'],
                admin_url('admin-post.php')
            ),
            self::TOGGLE_ACTION . '_' . $id
        );

        $actions['cdg_access'] = $disabled
            ? '<a href="' . esc_url($url) . '">' . esc_html__('Enable account', 'cdg-core') . '</a>'
            : '<a href="' . esc_url($url) . '" class="cdg-disable-link" onclick="return confirm(\'' .
                esc_js(__('Disable this account? The user is logged out and can no longer log in. Their content is kept.', 'cdg-core')) .
                '\');">' . esc_html__('Disable account', 'cdg-core') . '</a>';

        return $actions;
    }

    public function handle_toggle(): void
    {
        $user_id = isset($_GET['user_id']) ? absint($_GET['user_id']) : 0;
        check_admin_referer(self::TOGGLE_ACTION . '_' . $user_id);

        if (!$this->can_toggle($user_id)) {
            wp_die(esc_html__('You are not allowed to change this account.', 'cdg-core'));
        }

        $disable = sanitize_key((string) ($_GET['state'] ?? '')) === 'disable';
        $this->set_disabled($user_id, $disable);

        $back = wp_get_referer() ?: admin_url('users.php');
        $back = remove_query_arg(['cdg_disabled', 'cdg_enabled', 'cdg_skipped'], $back);
        wp_safe_redirect(add_query_arg($disable ? 'cdg_disabled' : 'cdg_enabled', 1, $back));
        exit();
    }

    public function register_bulk_actions(array $actions): array
    {
        if (current_user_can('edit_users')) {
            $actions[self::BULK_DISABLE] = __('Disable accounts', 'cdg-core');
            $actions[self::BULK_ENABLE]  = __('Enable accounts', 'cdg-core');
        }
        return $actions;
    }

    /**
     * wp-admin/users.php does NOT verify the bulk-users nonce before firing
     * this filter for custom actions, so it's checked here.
     *
     * @param string $redirect
     * @param string $action
     * @param int[]  $user_ids
     */
    public function handle_bulk_actions($redirect, $action, $user_ids): string
    {
        if ($action !== self::BULK_DISABLE && $action !== self::BULK_ENABLE) {
            return (string) $redirect;
        }

        check_admin_referer('bulk-users');

        $disable = $action === self::BULK_DISABLE;
        $done = 0;
        $skipped = 0;

        foreach ((array) $user_ids as $id) {
            $id = (int) $id;
            if ($this->can_toggle($id)) {
                $this->set_disabled($id, $disable);
                $done++;
            } else {
                $skipped++;
            }
        }

        $redirect = remove_query_arg(['cdg_disabled', 'cdg_enabled', 'cdg_skipped'], (string) $redirect);
        $redirect = add_query_arg($disable ? 'cdg_disabled' : 'cdg_enabled', $done, $redirect);
        if ($skipped > 0) {
            $redirect = add_query_arg('cdg_skipped', $skipped, $redirect);
        }
        return $redirect;
    }

    public function render_result_notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'users') {
            return;
        }

        $disabled = isset($_GET['cdg_disabled']) ? absint($_GET['cdg_disabled']) : null;
        $enabled  = isset($_GET['cdg_enabled']) ? absint($_GET['cdg_enabled']) : null;
        $skipped  = isset($_GET['cdg_skipped']) ? absint($_GET['cdg_skipped']) : 0;

        if ($disabled !== null) {
            /* translators: %d: number of accounts */
            $msg = sprintf(_n('%d account disabled.', '%d accounts disabled.', $disabled, 'cdg-core'), $disabled);
        } elseif ($enabled !== null) {
            /* translators: %d: number of accounts */
            $msg = sprintf(_n('%d account enabled.', '%d accounts enabled.', $enabled, 'cdg-core'), $enabled);
        } else {
            return;
        }

        if ($skipped > 0) {
            /* translators: %d: number of accounts */
            $msg .= ' ' . sprintf(_n('%d skipped (your own account, or one you can\'t edit).', '%d skipped (your own account, or ones you can\'t edit).', $skipped, 'cdg-core'), $skipped);
        }

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }

    public function print_styles(): void
    {
        echo '<style>.column-cdg_last_login{width:11em}.cdg-account-disabled{display:inline-block;padding:1px 8px;border-radius:100px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:12px;font-weight:600}.cdg-last-login-none{color:#a1a1aa}.cdg-disable-link{color:#b32d2e}</style>';
    }

    // ─────────────────────────────────────────────────────────────────────
    // Profile screen
    // ─────────────────────────────────────────────────────────────────────

    public function render_profile_field(WP_User $user): void
    {
        $id = (int) $user->ID;
        if (!$this->can_toggle($id)) {
            return;
        }

        wp_nonce_field('cdg_user_access_' . $id, 'cdg_user_access_nonce');
        $disabled = self::is_disabled($id);
        ?>
        <h2><?php esc_html_e('Account Access', 'cdg-core'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Disable account', 'cdg-core'); ?></th>
                <td>
                    <label for="cdg_account_disabled">
                        <input type="checkbox" name="cdg_account_disabled" id="cdg_account_disabled" value="1" <?php checked($disabled); ?>>
                        <?php esc_html_e('Block this user from logging in', 'cdg-core'); ?>
                    </label>
                    <p class="description"><?php esc_html_e('The user is logged out everywhere and can\'t log in, reset their password, or use application passwords. Their posts, pages and other content are kept.', 'cdg-core'); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    public function save_profile_field(int $user_id): void
    {
        if (
            !isset($_POST['cdg_user_access_nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['cdg_user_access_nonce'])), 'cdg_user_access_' . $user_id)
        ) {
            return;
        }
        if (!$this->can_toggle($user_id)) {
            return;
        }

        $want = !empty($_POST['cdg_account_disabled']);
        if ($want !== self::is_disabled($user_id)) {
            $this->set_disabled($user_id, $want);
        }
    }
}
