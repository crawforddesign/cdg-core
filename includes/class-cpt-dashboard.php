<?php
/**
 * CPT Dashboard Class
 *
 * Adds quick-create dashboard widgets for custom post types. They share the
 * Site guide widget's look (CDG_Core_Site_Guide, admin/css/site-guide.css).
 *
 * @package CDG_Core
 * @since 1.0.0
 */

declare(strict_types=1);

class CDG_Core_CPT_Dashboard
{
    /**
     * Plugin instance
     *
     * @var CDG_Core
     */
    private CDG_Core $plugin;

    /**
     * Constructor
     *
     * @param CDG_Core $plugin Plugin instance
     */
    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;
        $this->setup_hooks();
    }

    /**
     * Setup hooks
     *
     * @return void
     */
    private function setup_hooks(): void
    {
        add_action('wp_dashboard_setup', [$this, 'add_dashboard_widgets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    /**
     * @param string $hook Current admin page
     * @return void
     */
    public function enqueue(string $hook): void
    {
        if ($hook === 'index.php') {
            CDG_Core_Site_Guide::enqueue_styles();
        }
    }

    /**
     * Selected post types the current user may add to.
     *
     * @return array<string, WP_Post_Type>
     */
    private function addable_types(): array
    {
        $out = [];
        foreach ((array) $this->plugin->get_setting('selected_cpts') as $post_type) {
            $pt = get_post_type_object((string) $post_type);
            if ($pt && current_user_can($pt->cap->edit_posts) && current_user_can($pt->cap->create_posts)) {
                $out[$pt->name] = $pt;
            }
        }
        return $out;
    }

    /**
     * Add dashboard widgets
     *
     * @return void
     */
    public function add_dashboard_widgets(): void
    {
        $types = $this->addable_types();
        if (!$types) {
            return;
        }

        if ($this->plugin->get_setting('cpt_module_style') === 'minimal') {
            wp_add_dashboard_widget(
                'cdg_cpt_quick_add',
                CDG_Core_Site_Guide::title_html(__('Quick add', 'cdg-core')),
                [$this, 'render_minimal_widget']
            );
            return;
        }

        // One widget per CPT
        foreach ($types as $post_type => $pt_object) {
            wp_add_dashboard_widget(
                'cdg_cpt_' . $post_type,
                CDG_Core_Site_Guide::title_html($pt_object->labels->name),
                [$this, 'render_informative_widget'],
                null,
                ['post_type' => $post_type]
            );
        }
    }

    /**
     * Render minimal dashboard widget: one tile per post type.
     *
     * @return void
     */
    public function render_minimal_widget(): void
    {
        ?>
        <div class="cdg-sg cdg-sg-add">
            <div class="cdg-sg-tiles">
                <?php foreach ($this->addable_types() as $post_type => $pt_object): ?>
                    <a class="cdg-sg-tile" href="<?php echo esc_url(admin_url('post-new.php?post_type=' . $post_type)); ?>">
                        <span class="cdg-sg-row-icon"><?php echo CDG_Core_Site_Guide::icon('plus', 16); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                        <span>
                            <span class="cdg-sg-doc-title"><?php echo esc_html($this->add_label($pt_object)); ?></span>
                            <span class="cdg-sg-tile-count"><?php echo esc_html($this->stats_line($post_type)); ?></span>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render informative dashboard widget: add button, recent entries and
     * a link to the full list.
     *
     * @param mixed $post Post object (unused)
     * @param array $args Widget arguments
     * @return void
     */
    public function render_informative_widget($post, array $args): void
    {
        $post_type = (string) ($args['args']['post_type'] ?? '');
        $pt_object = get_post_type_object($post_type);

        if (!$pt_object) {
            return;
        }
        ?>
        <div class="cdg-sg cdg-sg-add">
            <a class="cdg-sg-pinned" href="<?php echo esc_url(admin_url('post-new.php?post_type=' . $post_type)); ?>">
                <span class="cdg-sg-pinned-icon"><?php echo CDG_Core_Site_Guide::icon('plus', 20); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                <span class="cdg-sg-pinned-text">
                    <span class="cdg-sg-doc-title"><?php echo esc_html($this->add_label($pt_object)); ?></span>
                    <span class="cdg-sg-summary"><?php echo esc_html($this->stats_line($post_type)); ?></span>
                </span>
                <svg class="cdg-sg-chev" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
            </a>

            <?php
            if ($this->plugin->get_setting('show_recent_posts')) {
                $this->render_recent_posts($post_type);
            }
            ?>

            <div class="cdg-sg-footer">
                <a href="<?php echo esc_url(admin_url('edit.php?post_type=' . $post_type)); ?>">
                    <?php
                    /* translators: %s: plural post type name, e.g. "Events" */
                    echo esc_html(sprintf(__('Manage all %s', 'cdg-core'), $pt_object->labels->name));
                    ?>
                </a>
            </div>
        </div>
        <?php
    }

    /**
     * Render recent posts section
     *
     * @param string $post_type Post type
     * @return void
     */
    private function render_recent_posts(string $post_type): void
    {
        $recent = get_posts([
            'post_type' => $post_type,
            'post_status' => ['publish', 'draft', 'pending'],
            'numberposts' => max(1, min(10, (int) $this->plugin->get_setting('recent_posts_limit'))),
            'orderby' => 'modified',
            'order' => 'DESC',
        ]);

        // Leave out entries the user would only get an error for.
        $recent = array_filter($recent, static fn ($item) => current_user_can('edit_post', $item->ID));

        if (empty($recent)) {
            return;
        }
        ?>
        <div class="cdg-sg-list-head"><h3><?php esc_html_e('Recently updated', 'cdg-core'); ?></h3></div>
        <ul class="cdg-sg-list">
            <?php foreach ($recent as $item):
                $modified = (int) get_post_modified_time('U', true, $item);
                $status = get_post_status_object($item->post_status);
                ?>
                <li>
                    <a class="cdg-sg-row" href="<?php echo esc_url((string) get_edit_post_link($item->ID, 'raw')); ?>">
                        <span class="cdg-sg-row-icon"><?php echo CDG_Core_Site_Guide::icon('doc', 16); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                        <span class="cdg-sg-row-text">
                            <span class="cdg-sg-doc-title"><?php echo esc_html($item->post_title !== '' ? $item->post_title : __('(no title)', 'cdg-core')); ?></span>
                        </span>
                        <span class="cdg-sg-meta">
                            <?php if ($item->post_status !== 'publish' && $status): ?>
                                <span class="cdg-sg-status"><?php echo esc_html($status->label); ?></span>
                            <?php endif; ?>
                            <time datetime="<?php echo esc_attr(gmdate('c', $modified)); ?>"><?php
                                /* translators: %s: human-readable time difference, e.g. "3 days" */
                                echo esc_html(sprintf(__('%s ago', 'cdg-core'), human_time_diff($modified)));
                            ?></time>
                        </span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }

    /** "Add new Event" */
    private function add_label(WP_Post_Type $pt_object): string
    {
        /* translators: %s: singular post type name, e.g. "Event" */
        return sprintf(__('Add new %s', 'cdg-core'), $pt_object->labels->singular_name);
    }

    /** "12 published, 3 drafts" */
    private function stats_line(string $post_type): string
    {
        $stats = $this->get_post_type_stats($post_type);
        /* translators: %s: number of published entries */
        $line = sprintf(__('%s published', 'cdg-core'), number_format_i18n($stats['published']));
        if ($stats['draft'] > 0) {
            /* translators: %s: number of drafts */
            $line .= ', ' . sprintf(_n('%s draft', '%s drafts', $stats['draft'], 'cdg-core'), number_format_i18n($stats['draft']));
        }
        return $line;
    }

    /**
     * Get post type statistics
     *
     * @param string $post_type Post type
     * @return array
     */
    public function get_post_type_stats(string $post_type): array
    {
        $counts = wp_count_posts($post_type);
        
        return [
            'published' => (int) ($counts->publish ?? 0),
            'draft' => (int) ($counts->draft ?? 0),
            'pending' => (int) ($counts->pending ?? 0),
            'private' => (int) ($counts->private ?? 0),
            'total' => (int) ($counts->publish ?? 0) + (int) ($counts->draft ?? 0) + (int) ($counts->pending ?? 0),
        ];
    }

    /**
     * Get available post types for admin
     *
     * @return array
     */
    public static function get_available_post_types(): array
    {
        $post_types = get_post_types([
            'public' => true,
            '_builtin' => false,
        ], 'objects');

        // Filter out documentation CPT if it exists
        if (class_exists('CDG_Core_Documentation')) {
            unset($post_types[CDG_Core_Documentation::POST_TYPE]);
        }

        // Add support for checking capabilities
        $available = [];
        foreach ($post_types as $pt) {
            if (current_user_can($pt->cap->edit_posts)) {
                $available[] = $pt;
            }
        }

        return $available;
    }
}
