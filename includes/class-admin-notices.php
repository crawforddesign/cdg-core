<?php
/**
 * Admin Notices Panel
 *
 * Moves plugin and theme banners ("Rate us!", upsells, update nags) out of
 * the top of every admin screen and into a "Notices" panel opened from the
 * admin bar. Nothing is deleted: every notice is still there, one click
 * away, with a count on the admin bar button.
 *
 * Settings → CDG Core → Admin → Admin Notices.
 *
 * How it works: just before WordPress prints notices, every callback on the
 * notice hooks is wrapped so its output is captured instead of printed. The
 * captured HTML is printed once, inside the hidden panel. Notices a page
 * prints itself (e.g. "Post updated.", "Settings saved.") don't go through
 * these hooks and stay where they are.
 *
 * Always left in place:
 *   - CDG Core's own notices (they report on something the user just did);
 *   - WordPress's recovery-mode, paused-plugin/theme and deactivated-plugin
 *     notices, and the "confirm your new email" notice;
 *   - anything a developer adds via the cdg_core_keep_admin_notice filter.
 *
 * @package CDG_Core
 * @since 1.13.0
 */

declare(strict_types=1);

class CDG_Core_Admin_Notices
{
    private const HOOKS = ['network_admin_notices', 'user_admin_notices', 'admin_notices', 'all_admin_notices'];

    /** WordPress core callbacks that report a problem the admin must see. */
    private const KEEP_CORE = [
        'wp_recovery_mode_nag',
        'paused_plugins_notice',
        'paused_themes_notice',
        'deactivated_plugins_notice',
        'new_user_email_admin_notice',
    ];

    private CDG_Core $plugin;

    /** Captured notice HTML, in print order. */
    private string $captured = '';

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        if (!is_admin() || !$this->plugin->get_setting('hide_admin_notices')) {
            return;
        }

        // in_admin_header fires after every plugin has hooked its notices and
        // before admin-header.php fires the notice hooks.
        add_action('in_admin_header', [$this, 'wrap_callbacks'], PHP_INT_MAX);
        add_action('all_admin_notices', [$this, 'print_panel'], PHP_INT_MAX);
        add_action('admin_bar_menu', [$this, 'admin_bar_node'], 95);
        add_action('admin_head', [$this, 'styles']);
    }

    /**
     * Swap each notice callback for a wrapper that captures its output.
     * Array keys are left as they are, so a later remove_action() with the
     * original callback still finds and removes it.
     */
    public function wrap_callbacks(): void
    {
        global $wp_filter;

        foreach (self::HOOKS as $hook) {
            if (!isset($wp_filter[$hook]) || !($wp_filter[$hook] instanceof WP_Hook)) {
                continue;
            }

            foreach ($wp_filter[$hook]->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $id => $cb) {
                    if ($this->keep_visible($cb['function'], $hook)) {
                        continue;
                    }

                    $original = $cb['function'];
                    $accepted = (int) $cb['accepted_args'];

                    $wp_filter[$hook]->callbacks[$priority][$id]['function'] = function (...$args) use ($original, $accepted) {
                        ob_start();
                        try {
                            call_user_func_array($original, array_slice($args, 0, $accepted));
                        } finally {
                            $this->captured .= (string) ob_get_clean();
                        }
                    };
                }
            }
        }
    }

    /**
     * @param callable|mixed $callback
     */
    private function keep_visible($callback, string $hook): bool
    {
        // Our own panel printer.
        if (is_array($callback) && ($callback[0] ?? null) === $this) {
            return true;
        }

        $keep = false;

        if (is_string($callback)) {
            $keep = in_array($callback, self::KEEP_CORE, true) || strpos($callback, 'CDG_Core_') === 0;
        } elseif (is_array($callback) && isset($callback[0])) {
            $class = is_object($callback[0]) ? get_class($callback[0]) : (string) $callback[0];
            $keep  = strpos($class, 'CDG_Core_') === 0;
        }

        /**
         * Keep a notice callback printing in its normal place instead of
         * moving it into the Notices panel.
         *
         * @param bool            $keep     Whether to leave it in place.
         * @param callable|mixed  $callback The hooked callback.
         * @param string          $hook     admin_notices, all_admin_notices, ...
         */
        return (bool) apply_filters('cdg_core_keep_admin_notice', $keep, $callback, $hook);
    }

    /**
     * Print the captured notices inside the hidden panel, then mark them
     * "inline" straight away so WordPress's common.js (which runs on DOM
     * ready) doesn't move them back up under the page heading.
     */
    public function print_panel(): void
    {
        if (trim($this->captured) === '') {
            return;
        }
        ?>
        <div id="cdg-np" class="cdg-np" hidden role="dialog" aria-labelledby="cdg-np-title">
            <div class="cdg-np-head">
                <strong id="cdg-np-title"><?php esc_html_e('Notices', 'cdg-core'); ?></strong>
                <button type="button" class="cdg-np-close" aria-label="<?php esc_attr_e('Close', 'cdg-core'); ?>">&times;</button>
            </div>
            <div class="cdg-np-body"><?php echo $this->captured; // phpcs:ignore WordPress.Security.EscapeOutput -- other plugins' notice HTML, printed as they would have printed it ?></div>
        </div>
        <script>
        (function () {
            var panel = document.getElementById('cdg-np');
            if (!panel) { return; }
            var body = panel.querySelector('.cdg-np-body');
            var sel = 'div.notice, div.error, div.updated, div.update-nag';
            body.querySelectorAll(sel).forEach(function (n) { n.classList.add('inline'); });

            var node = document.getElementById('wp-admin-bar-cdg-notices');
            var link = node ? node.querySelector('a') : null;
            var count = node ? node.querySelector('.cdg-np-count') : null;

            // Visible text only: skips scripts, styles and dismissed notices.
            function text(root) {
                var t = '';
                root.childNodes.forEach(function (c) {
                    if (c.nodeType === 3) { t += c.nodeValue; }
                    else if (c.nodeType === 1 && !/^(SCRIPT|STYLE|TEMPLATE|NOSCRIPT)$/.test(c.tagName) && getComputedStyle(c).display !== 'none') { t += text(c); }
                });
                return t.trim();
            }
            // Outermost notices only (some plugins wrap theirs in another div).
            function visible() {
                var n = Array.prototype.filter.call(body.querySelectorAll(sel), function (el) {
                    var parent = el.parentElement.closest(sel);
                    return !(parent && body.contains(parent)) && getComputedStyle(el).display !== 'none' && text(el) !== '';
                }).length;
                // Something was printed but not in notice markup: still worth a look.
                return n === 0 && text(body) !== '' ? 1 : n;
            }
            function update() {
                var n = visible();
                if (count) { count.textContent = n; }
                if (node) { node.classList.toggle('cdg-np-has', n > 0); }
                if (n === 0) { close(); }
            }
            function open() {
                panel.hidden = false;
                if (link) { link.setAttribute('aria-expanded', 'true'); }
            }
            function close() {
                panel.hidden = true;
                if (link) { link.setAttribute('aria-expanded', 'false'); }
            }

            if (link) {
                link.setAttribute('role', 'button');
                link.setAttribute('aria-controls', 'cdg-np');
                link.setAttribute('aria-expanded', 'false');
                link.addEventListener('click', function (e) {
                    e.preventDefault();
                    panel.hidden ? open() : close();
                });
            }
            panel.querySelector('.cdg-np-close').addEventListener('click', close);
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !panel.hidden) { close(); if (link) { link.focus(); } }
            });
            document.addEventListener('click', function (e) {
                if (!panel.hidden && !panel.contains(e.target) && !(node && node.contains(e.target))) { close(); }
            });

            // Dismissing a notice removes it; keep the count in step.
            new MutationObserver(update).observe(body, { childList: true, subtree: true, attributes: true, attributeFilter: ['style'] });
            update();
        })();
        </script>
        <?php
    }

    /**
     * The admin bar button. Rendered before the notices are known, so it
     * starts hidden; the panel script shows it when there is something in
     * the panel.
     */
    public function admin_bar_node(WP_Admin_Bar $bar): void
    {
        if (!is_admin()) {
            return;
        }
        $bar->add_node([
            'id'     => 'cdg-notices',
            'parent' => 'top-secondary',
            'title'  => '<span class="ab-icon" aria-hidden="true"></span><span class="ab-label">' .
                esc_html__('Notices', 'cdg-core') . '</span> <span class="cdg-np-count">0</span>',
            'href'   => '#cdg-np',
        ]);
    }

    public function styles(): void
    {
        ?>
        <style id="cdg-admin-notices">
        #wpadminbar #wp-admin-bar-cdg-notices{display:none}
        #wpadminbar #wp-admin-bar-cdg-notices.cdg-np-has{display:block}
        #wpadminbar #wp-admin-bar-cdg-notices .ab-icon:before{content:"\f16d";top:2px}
        #wpadminbar #wp-admin-bar-cdg-notices .cdg-np-count{display:inline-block;min-width:18px;height:18px;padding:0 5px;margin-left:2px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;font-weight:600;line-height:18px;text-align:center;box-sizing:border-box;vertical-align:middle}
        .cdg-np{position:fixed;top:32px;right:12px;z-index:99990;width:min(560px,calc(100vw - 24px));max-height:calc(100vh - 56px);display:flex;flex-direction:column;background:#fff;border:1px solid #dcdcde;border-radius:8px;box-shadow:0 10px 30px rgba(0,0,0,.18)}
        .cdg-np[hidden]{display:none}
        .cdg-np-head{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-bottom:1px solid #f0f0f1;font-size:14px}
        .cdg-np-close{border:0;background:none;font-size:22px;line-height:1;cursor:pointer;color:#50575e;padding:0 4px}
        .cdg-np-close:hover{color:#1d2327}
        .cdg-np-body{overflow:auto;padding:4px 14px 12px}
        .cdg-np-body .notice,.cdg-np-body .error,.cdg-np-body .updated,.cdg-np-body .update-nag{margin:10px 0 0;box-shadow:none}
        .cdg-np-body .update-nag{display:block}
        @media screen and (max-width:782px){
            #wpadminbar #wp-admin-bar-cdg-notices.cdg-np-has{display:block;position:static}
            #wpadminbar #wp-admin-bar-cdg-notices .ab-label{display:none}
            #wpadminbar #wp-admin-bar-cdg-notices .ab-icon:before{font-size:26px;top:0}
            .cdg-np{top:46px;right:6px;width:calc(100vw - 12px)}
        }
        </style>
        <?php
    }
}
