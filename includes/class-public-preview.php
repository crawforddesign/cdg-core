<?php
/**
 * Public Preview Links
 *
 * Share an unpublished post or page with someone who has no login: a
 * client's colleague, a proofreader, a stakeholder. The editor gets a
 * "Public Preview" box with a Create link button; the link shows the saved
 * draft to anyone who has it.
 *
 * Settings → CDG Core → Site Access → Public Preview Links.
 *
 * ── Rules ────────────────────────────────────────────────────────────────
 * - Drafts, pending and scheduled posts of any public post type.
 * - Each link has its own random key. Turning the link off, publishing the
 *   post, or the link reaching its expiry (Site Access setting) ends it.
 *   Turning it back on makes a new key, so an old link never comes back.
 * - Once the post is published, an old link redirects to the live post.
 * - The page is noindex and sent with no-cache headers.
 * - A valid link also gets past the site password and maintenance mode
 *   (Site Access), but only for that one page.
 *
 * The link looks like https://example.com/?cdg_preview=123.k3y. It loads
 * the post as the main query (so Divi and its Theme Builder templates apply
 * as normal) and lets WordPress treat it as published for that request.
 *
 * @package CDG_Core
 * @since 1.13.0
 */

declare(strict_types=1);

class CDG_Core_Public_Preview
{
    public const QUERY_VAR = 'cdg_preview';
    public const META_KEY  = '_cdg_public_preview';   // ['key' => string, 'created' => int]

    private const AJAX_ACTION = 'cdg_public_preview';
    private const STATUSES    = ['draft', 'pending', 'future'];

    private CDG_Core $plugin;

    /** Result of validating this request's link: null = not checked yet. */
    private static ?WP_Post $preview_post = null;
    private static bool $checked = false;

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        // Always: published posts lose their link, whatever the setting.
        add_action('transition_post_status', [$this, 'end_on_publish'], 10, 3);

        if (!$this->plugin->get_setting('public_preview_enabled')) {
            return;
        }

        add_filter('request', [$this, 'swap_query'], 998);
        add_action('template_redirect', [$this, 'handle_invalid'], -200);

        if (is_admin()) {
            add_action('add_meta_boxes', [$this, 'add_meta_box'], 10, 2);
            add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'ajax']);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Link checks
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The raw ?cdg_preview= value, split into post ID and key.
     *
     * @return array{0: int, 1: string}|null
     */
    private static function requested(): ?array
    {
        if (!isset($_GET[self::QUERY_VAR]) || is_admin()) {
            return null;
        }
        $raw = (string) wp_unslash($_GET[self::QUERY_VAR]);
        if (!preg_match('/^(\d+)\.([A-Za-z0-9]{16,64})$/', $raw, $m)) {
            return null;
        }
        return [(int) $m[1], $m[2]];
    }

    /**
     * The post this request's link previews, or null if there's no valid
     * link. Site Access calls this to let a preview past its gates.
     */
    public static function current_post(): ?WP_Post
    {
        if (self::$checked) {
            return self::$preview_post;
        }
        self::$checked = true;

        $req = self::requested();
        if (!$req || !function_exists('cdg_core') || !cdg_core()->get_setting('public_preview_enabled')) {
            return null;
        }
        [$id, $key] = $req;

        $post = get_post($id);
        if (!$post || !self::eligible($post)) {
            return null;
        }

        $data = self::link_data($post->ID);
        if (!$data || !hash_equals($data['key'], $key) || self::expired($data)) {
            return null;
        }

        self::$preview_post = $post;
        return $post;
    }

    public static function is_preview_request(): bool
    {
        return self::current_post() !== null;
    }

    private static function eligible(WP_Post $post): bool
    {
        return in_array($post->post_status, self::STATUSES, true)
            && $post->post_type !== 'attachment'
            && is_post_type_viewable($post->post_type);
    }

    /**
     * @return array{key: string, created: int}|null
     */
    private static function link_data(int $post_id): ?array
    {
        $data = get_post_meta($post_id, self::META_KEY, true);
        if (!is_array($data) || empty($data['key']) || !is_string($data['key'])) {
            return null;
        }
        return ['key' => $data['key'], 'created' => (int) ($data['created'] ?? 0)];
    }

    private static function days(): int
    {
        return absint(cdg_core()->get_setting('public_preview_days'));
    }

    /**
     * Expiry is worked out from the current setting, so shortening it also
     * shortens links that already exist.
     *
     * @param array{key: string, created: int} $data
     */
    private static function expired(array $data): bool
    {
        $days = self::days();
        return $days > 0 && time() > $data['created'] + $days * DAY_IN_SECONDS;
    }

    private static function url(WP_Post $post, string $key): string
    {
        return add_query_arg(self::QUERY_VAR, $post->ID . '.' . $key, home_url('/'));
    }

    // ─────────────────────────────────────────────────────────────────────
    // Front end
    // ─────────────────────────────────────────────────────────────────────

    /**
     * 'request' filter: load the previewed post as the main query.
     *
     * @param array $query_vars
     */
    public function swap_query($query_vars): array
    {
        $query_vars = is_array($query_vars) ? $query_vars : [];
        $post = self::current_post();
        if (!$post) {
            return $query_vars;
        }

        add_filter('posts_results', [$this, 'show_as_published'], 10, 2);
        add_filter('wp_robots', 'wp_robots_no_robots');
        add_action('send_headers', [$this, 'send_headers']);
        // The URL isn't the post's permalink; don't let WordPress "fix" it.
        remove_action('template_redirect', 'redirect_canonical');

        return $post->post_type === 'page'
            ? ['page_id' => $post->ID]
            : ['p' => $post->ID, 'post_type' => $post->post_type];
    }

    /**
     * WordPress hides unpublished posts from visitors after the query runs,
     * by checking the post's status. Report it as published, in memory and
     * for this request's main query only.
     *
     * @param WP_Post[] $posts
     * @return WP_Post[]
     */
    public function show_as_published($posts, WP_Query $query): array
    {
        $posts = is_array($posts) ? $posts : [];
        $preview = self::current_post();

        if ($preview && $query->is_main_query() && count($posts) === 1 && (int) $posts[0]->ID === $preview->ID) {
            $posts[0]->post_status = 'publish';
            remove_filter('posts_results', [$this, 'show_as_published'], 10);
        }
        return $posts;
    }

    public function send_headers(): void
    {
        nocache_headers();
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    /**
     * A ?cdg_preview= link that doesn't check out: send published posts to
     * their permalink, and tell everyone else the link has ended instead of
     * showing the home page.
     */
    public function handle_invalid(): void
    {
        $req = self::requested();
        if (!$req || self::is_preview_request()) {
            return;
        }

        $post = get_post($req[0]);
        if ($post && $post->post_status === 'publish' && is_post_type_viewable($post->post_type)) {
            wp_safe_redirect(get_permalink($post), 301);
            exit();
        }

        // Logged-in editors who can see the draft get the normal preview.
        if ($post && current_user_can('edit_post', $post->ID)) {
            wp_safe_redirect(get_preview_post_link($post), 302);
            exit();
        }

        nocache_headers();
        wp_die(
            esc_html__('This preview link has expired or been turned off. Ask the person who sent it for a new one.', 'cdg-core'),
            esc_html__('Preview link expired', 'cdg-core'),
            ['response' => 404]
        );
    }

    /**
     * Links end when the post goes live (the old link then redirects to it).
     */
    public function end_on_publish(string $new_status, string $old_status, $post): void
    {
        if ($new_status === 'publish' && $post instanceof WP_Post) {
            delete_post_meta($post->ID, self::META_KEY);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Editor box
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param string       $post_type
     * @param WP_Post|null $post
     */
    public function add_meta_box($post_type, $post = null): void
    {
        if (!$post instanceof WP_Post || $post_type === 'attachment' || !is_post_type_viewable($post_type)) {
            return;
        }
        if ($post->post_status === 'publish' || $post->post_status === 'private' || $post->post_status === 'trash') {
            return;
        }
        if (!current_user_can('edit_post', $post->ID)) {
            return;
        }

        add_meta_box(
            'cdg-public-preview',
            __('Public Preview', 'cdg-core'),
            [$this, 'render_meta_box'],
            $post_type,
            'side',
            'low'
        );
    }

    public function render_meta_box(WP_Post $post): void
    {
        $data  = self::link_data($post->ID);
        $live  = $data && !self::expired($data);
        $url   = $live ? self::url($post, $data['key']) : '';
        $nonce = wp_create_nonce(self::AJAX_ACTION . '_' . $post->ID);
        ?>
        <div id="cdg-pp" data-post="<?php echo esc_attr((string) $post->ID); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
            <p class="cdg-pp-off"<?php echo $live ? ' hidden' : ''; ?>><?php esc_html_e('Let someone without a login see this draft.', 'cdg-core'); ?></p>
            <div class="cdg-pp-on"<?php echo $live ? '' : ' hidden'; ?>>
                <label for="cdg-pp-url" class="screen-reader-text"><?php esc_html_e('Preview link', 'cdg-core'); ?></label>
                <input id="cdg-pp-url" type="text" readonly class="widefat" value="<?php echo esc_attr($url); ?>" onfocus="this.select()">
                <p class="description cdg-pp-expiry"><?php echo esc_html($live ? $this->expiry_text($data) : ''); ?></p>
            </div>
            <p class="cdg-pp-actions">
                <button type="button" class="button cdg-pp-create"<?php echo $live ? ' hidden' : ''; ?>><?php esc_html_e('Create link', 'cdg-core'); ?></button>
                <button type="button" class="button cdg-pp-copy"<?php echo $live ? '' : ' hidden'; ?>><?php esc_html_e('Copy link', 'cdg-core'); ?></button>
                <button type="button" class="button-link button-link-delete cdg-pp-remove"<?php echo $live ? '' : ' hidden'; ?>><?php esc_html_e('Turn off', 'cdg-core'); ?></button>
            </p>
            <p class="cdg-pp-msg" role="status" aria-live="polite"></p>
        </div>
        <style>#cdg-pp .cdg-pp-actions{display:flex;align-items:center;gap:10px;margin:8px 0 0}#cdg-pp [hidden]{display:none!important}#cdg-pp .cdg-pp-msg:empty{display:none}#cdg-pp .cdg-pp-msg{margin:8px 0 0}#cdg-pp .cdg-pp-err{color:#b32d2e}</style>
        <script>
        (function () {
            var box = document.getElementById('cdg-pp');
            if (!box) { return; }
            var $ = function (s) { return box.querySelector(s); };
            var msg = $('.cdg-pp-msg');

            function show(on) {
                $('.cdg-pp-off').hidden = on;
                $('.cdg-pp-on').hidden = !on;
                $('.cdg-pp-create').hidden = on;
                $('.cdg-pp-copy').hidden = !on;
                $('.cdg-pp-remove').hidden = !on;
            }
            function say(text, error) {
                msg.textContent = text;
                msg.classList.toggle('cdg-pp-err', !!error);
            }
            function send(op, button) {
                button.disabled = true;
                say('');
                var body = new FormData();
                body.append('action', '<?php echo esc_js(self::AJAX_ACTION); ?>');
                body.append('op', op);
                body.append('post_id', box.dataset.post);
                body.append('_ajax_nonce', box.dataset.nonce);
                fetch(box.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (!res || !res.success) {
                            say((res && res.data && res.data.message) || '<?php echo esc_js(__('Something went wrong. Try again.', 'cdg-core')); ?>', true);
                            return;
                        }
                        $('#cdg-pp-url').value = res.data.url || '';
                        $('.cdg-pp-expiry').textContent = res.data.expiry || '';
                        show(op === 'create');
                        say(res.data.message || '');
                    })
                    .catch(function () { say('<?php echo esc_js(__('Something went wrong. Try again.', 'cdg-core')); ?>', true); })
                    .finally(function () { button.disabled = false; });
            }

            $('.cdg-pp-create').addEventListener('click', function () { send('create', this); });
            $('.cdg-pp-remove').addEventListener('click', function () { send('remove', this); });
            $('.cdg-pp-copy').addEventListener('click', function () {
                var input = $('#cdg-pp-url');
                var done = function () { say('<?php echo esc_js(__('Link copied.', 'cdg-core')); ?>'); };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(done, function () { input.select(); });
                } else {
                    input.select();
                    try { document.execCommand('copy'); done(); } catch (e) {}
                }
            });
        })();
        </script>
        <?php
    }

    /**
     * @param array{key: string, created: int} $data
     */
    private function expiry_text(array $data): string
    {
        $days = self::days();
        if ($days === 0) {
            return __('Works until the post is published or you turn it off.', 'cdg-core');
        }
        $ends = $data['created'] + $days * DAY_IN_SECONDS;
        return sprintf(
            /* translators: %s: date */
            __('Works until %s, or until the post is published.', 'cdg-core'),
            wp_date(get_option('date_format'), $ends)
        );
    }

    public function ajax(): void
    {
        $post_id = absint($_POST['post_id'] ?? 0);
        $op      = sanitize_key((string) ($_POST['op'] ?? ''));

        if (!$post_id || !check_ajax_referer(self::AJAX_ACTION . '_' . $post_id, false, false)) {
            wp_send_json_error(['message' => __('Your session expired. Reload the page and try again.', 'cdg-core')], 403);
        }
        if (!current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => __('You can\'t edit this post.', 'cdg-core')], 403);
        }

        $post = get_post($post_id);
        if (!$post) {
            wp_send_json_error(['message' => __('Post not found.', 'cdg-core')], 404);
        }

        if ($op === 'remove') {
            delete_post_meta($post_id, self::META_KEY);
            wp_send_json_success(['message' => __('Link turned off. Anyone who has it will see an "expired" message.', 'cdg-core')]);
        }

        if ($op !== 'create') {
            wp_send_json_error(['message' => __('Unknown action.', 'cdg-core')], 400);
        }

        if ($post->post_status === 'auto-draft') {
            wp_send_json_error(['message' => __('Save the draft first, then create the link.', 'cdg-core')]);
        }
        if (!self::eligible($post)) {
            wp_send_json_error(['message' => __('Only drafts, pending and scheduled posts can have a preview link.', 'cdg-core')]);
        }

        $data = ['key' => wp_generate_password(24, false, false), 'created' => time()];
        update_post_meta($post_id, self::META_KEY, $data);

        wp_send_json_success([
            'url'     => self::url($post, $data['key']),
            'expiry'  => $this->expiry_text($data),
            'message' => __('Link created. Anyone with it can see this draft as it was last saved.', 'cdg-core'),
        ]);
    }
}
