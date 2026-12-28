<?php
/**
 * Site guide dashboard widget
 *
 * One Dashboard widget for the documentation post type, replacing the old
 * one-widget-per-category layout. Two styles share the same data:
 *
 *  - "informative" (Full): search, category chips with counts, a pinned
 *    "Start here" article and a list of recently updated articles.
 *    Filtering and search run in the browser over every published article.
 *  - "minimal" (Compact): search plus a grid of category tiles.
 *
 * Empty categories are never shown. With no published articles the widget
 * is hidden from editors and shows a "write the first article" box to
 * anyone who can publish documentation.
 *
 * @package CDG_Core
 * @since 1.15.0
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class CDG_Core_Site_Guide
{
    public const WIDGET_ID = 'cdg_site_guide';

    /** Articles published or updated within this many days get a "New" badge. */
    private const NEW_DAYS = 14;

    /** Upper bound on articles sent to the browser for search. */
    private const MAX_ARTICLES = 200;

    private CDG_Core $plugin;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $articles = null;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $categories = null;

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    /**
     * Register the widget. Called from CDG_Core_Documentation on
     * wp_dashboard_setup once its own checks have passed.
     */
    public function register(): void
    {
        $has_articles = !empty($this->articles());
        if (!$has_articles && !current_user_can('publish_posts')) {
            return;
        }

        wp_add_dashboard_widget(
            self::WIDGET_ID,
            self::title_html(__('Site guide', 'cdg-core')),
            [$this, 'render'],
            null,
            null,
            'normal',
            'high'
        );
    }

    public function enqueue(string $hook): void
    {
        if ($hook !== 'index.php') {
            return;
        }
        self::enqueue_styles();
        $js  = CDG_CORE_DIR . 'admin/js/site-guide.js';
        if (is_readable($js)) {
            wp_register_script('cdg-site-guide', false, [], CDG_CORE_VERSION, true);
            wp_enqueue_script('cdg-site-guide');
            wp_add_inline_script('cdg-site-guide', (string) file_get_contents($js)); // phpcs:ignore WordPress.WP.AlternativeFunctions
        }
    }

    /**
     * Load the dashboard widget styles, shared with the quick-add widgets
     * (CDG_Core_CPT_Dashboard). Safe to call more than once.
     */
    public static function enqueue_styles(): void
    {
        $css = CDG_CORE_DIR . 'admin/css/site-guide.css';
        if (wp_style_is('cdg-site-guide', 'enqueued') || !is_readable($css)) {
            return;
        }
        wp_register_style('cdg-site-guide', false, [], CDG_CORE_VERSION);
        wp_enqueue_style('cdg-site-guide');
        wp_add_inline_style('cdg-site-guide', (string) file_get_contents($css)); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }

    /** Widget heading with the CDG logo, as HTML. */
    public static function title_html(string $title): string
    {
        return '<span class="cdg-sg-title">' . CDG_Core_Admin::logo_svg(16) . esc_html($title) . '</span>';
    }

    public function render(): void
    {
        $articles = $this->articles();
        echo '<div class="cdg-sg">';
        if (empty($articles)) {
            $this->render_empty();
        } elseif ($this->plugin->get_setting('documentation_module_style') === 'minimal') {
            $this->render_compact();
        } else {
            $this->render_full();
        }
        echo '</div>';
    }

    // ── Full style ─────────────────────────────────────────────────────

    private function render_full(): void
    {
        $articles   = $this->articles();
        $categories = $this->categories();
        $limit      = max(1, min(20, (int) $this->plugin->get_setting('documentation_widget_limit')));
        $pinned_id  = $this->pinned_id();
        $total      = count($articles);

        // Most recently updated first; the pinned article keeps its own slot.
        $list = array_values(array_filter($articles, static fn ($a) => $a['id'] !== $pinned_id));
        usort($list, static fn ($a, $b) => $b['modified'] <=> $a['modified']);
        ?>
        <div class="cdg-sg-full" data-cdg-sg data-limit="<?php echo esc_attr((string) $limit); ?>">
            <div class="cdg-sg-controls">
                <?php $this->search_box(); ?>
                <?php if (count($categories) > 1): ?>
                    <div class="cdg-sg-chips" role="group" aria-label="<?php esc_attr_e('Filter by category', 'cdg-core'); ?>">
                        <button type="button" class="cdg-sg-chip" aria-pressed="true" data-cat="">
                            <?php esc_html_e('All', 'cdg-core'); ?> <span><?php echo esc_html(number_format_i18n($total)); ?></span>
                        </button>
                        <?php foreach ($categories as $cat): ?>
                            <button type="button" class="cdg-sg-chip" aria-pressed="false" data-cat="<?php echo esc_attr($cat['slug']); ?>">
                                <?php echo esc_html($cat['name']); ?> <span><?php echo esc_html(number_format_i18n($cat['count'])); ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <label class="cdg-sg-select">
                        <span><?php esc_html_e('Category', 'cdg-core'); ?></span>
                        <select data-cat-select>
                            <option value=""><?php echo esc_html(sprintf(__('All articles (%s)', 'cdg-core'), number_format_i18n($total))); ?></option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo esc_attr($cat['slug']); ?>"><?php echo esc_html($cat['name'] . ' (' . number_format_i18n($cat['count']) . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
            </div>

            <?php if ($pinned_id): $p = $this->article($pinned_id); ?>
                <a class="cdg-sg-pinned" href="<?php echo esc_url($p['url']); ?>" data-pinned data-cats="<?php echo esc_attr(implode(' ', $p['cats'])); ?>">
                    <span class="cdg-sg-pinned-icon"><?php echo $this->icon('start', 20); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                    <span class="cdg-sg-pinned-text">
                        <span class="cdg-sg-eyebrow"><?php esc_html_e('Start here', 'cdg-core'); ?></span>
                        <span class="cdg-sg-doc-title"><?php echo esc_html($p['title']); ?></span>
                        <?php if ($p['summary'] !== ''): ?><span class="cdg-sg-summary"><?php echo esc_html($p['summary']); ?></span><?php endif; ?>
                    </span>
                    <svg class="cdg-sg-chev" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                </a>
            <?php endif; ?>

            <div class="cdg-sg-list-head">
                <h3 data-list-heading data-default="<?php esc_attr_e('Recently updated', 'cdg-core'); ?>" data-search="<?php esc_attr_e('Search results', 'cdg-core'); ?>"><?php esc_html_e('Recently updated', 'cdg-core'); ?></h3>
                <span class="cdg-sg-count" aria-live="polite" data-result-count data-one="<?php esc_attr_e('1 article', 'cdg-core'); ?>" data-many="<?php /* translators: %d: number of articles */ esc_attr_e('%d articles', 'cdg-core'); ?>"></span>
            </div>
            <ul class="cdg-sg-list">
                <?php foreach ($list as $i => $a): ?>
                    <li data-doc data-cats="<?php echo esc_attr(implode(' ', $a['cats'])); ?>" data-text="<?php echo esc_attr(strtolower($a['title'] . ' ' . $a['summary'])); ?>"<?php echo $i >= $limit ? ' hidden' : ''; ?>>
                        <a href="<?php echo esc_url($a['url']); ?>" class="cdg-sg-row">
                            <span class="cdg-sg-row-icon"><?php echo $this->icon($a['icon'], 16); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                            <span class="cdg-sg-row-text">
                                <span class="cdg-sg-doc-title"><?php echo esc_html($a['title']); ?></span>
                                <?php if ($a['summary'] !== ''): ?><span class="cdg-sg-summary"><?php echo esc_html($a['summary']); ?></span><?php endif; ?>
                            </span>
                            <span class="cdg-sg-meta">
                                <?php if ($a['is_new']): ?><span class="cdg-sg-new"><?php esc_html_e('New', 'cdg-core'); ?></span><?php endif; ?>
                                <time datetime="<?php echo esc_attr(gmdate('c', $a['modified'])); ?>"><?php echo esc_html($a['when']); ?></time>
                            </span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="cdg-sg-empty" data-no-results hidden>
                <strong data-no-results-title data-template="<?php /* translators: %s: search text */ esc_attr_e('Nothing matches “%s”', 'cdg-core'); ?>"></strong>
                <span><?php esc_html_e('Try a shorter word, or', 'cdg-core'); ?> <button type="button" class="cdg-sg-linkbtn" data-reset><?php esc_html_e('show every article', 'cdg-core'); ?></button>.</span>
            </div>
            <?php $this->footer($total); ?>
        </div>
        <?php
    }

    // ── Compact style ──────────────────────────────────────────────────

    private function render_compact(): void
    {
        $categories = $this->categories();
        $total      = count($this->articles());
        ?>
        <div class="cdg-sg-compact" data-cdg-sg data-limit="8">
            <div class="cdg-sg-controls"><?php $this->search_box(); ?></div>
            <div class="cdg-sg-tiles" data-tiles>
                <?php foreach ($categories as $cat): ?>
                    <a class="cdg-sg-tile" href="<?php echo esc_url($this->category_url($cat['slug'])); ?>">
                        <span class="cdg-sg-row-icon"><?php echo $this->icon($cat['icon'], 16); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                        <span>
                            <span class="cdg-sg-doc-title"><?php echo esc_html($cat['name']); ?></span>
                            <span class="cdg-sg-tile-count"><?php echo esc_html(sprintf(_n('%s article', '%s articles', $cat['count'], 'cdg-core'), number_format_i18n($cat['count']))); ?></span>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php // Search results replace the tiles while a search is typed. ?>
            <ul class="cdg-sg-list" data-search-only hidden>
                <?php foreach ($this->articles() as $a): ?>
                    <li data-doc data-cats="<?php echo esc_attr(implode(' ', $a['cats'])); ?>" data-text="<?php echo esc_attr(strtolower($a['title'] . ' ' . $a['summary'])); ?>" hidden>
                        <a href="<?php echo esc_url($a['url']); ?>" class="cdg-sg-row">
                            <span class="cdg-sg-row-icon"><?php echo $this->icon($a['icon'], 16); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
                            <span class="cdg-sg-row-text"><span class="cdg-sg-doc-title"><?php echo esc_html($a['title']); ?></span></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="cdg-sg-empty" data-no-results hidden>
                <strong data-no-results-title data-template="<?php esc_attr_e('Nothing matches “%s”', 'cdg-core'); ?>"></strong>
                <span><?php esc_html_e('Try a shorter word, or', 'cdg-core'); ?> <button type="button" class="cdg-sg-linkbtn" data-reset><?php esc_html_e('clear the search', 'cdg-core'); ?></button>.</span>
            </div>
            <?php $this->footer($total); ?>
        </div>
        <?php
    }

    // ── Empty state ────────────────────────────────────────────────────

    private function render_empty(): void
    {
        ?>
        <div class="cdg-sg-blank">
            <span class="cdg-sg-blank-icon"><?php echo $this->icon('book', 22); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
            <strong><?php esc_html_e('The guide is empty', 'cdg-core'); ?></strong>
            <p><?php esc_html_e('Write how-to articles for the people who edit this site. Editors won’t see this box until there’s at least one published article.', 'cdg-core'); ?></p>
            <a class="cdg-sg-btn" href="<?php echo esc_url(admin_url('post-new.php?post_type=' . CDG_Core_Documentation::POST_TYPE)); ?>"><?php esc_html_e('Write the first article', 'cdg-core'); ?></a>
        </div>
        <?php
    }

    // ── Shared pieces ──────────────────────────────────────────────────

    private function search_box(): void
    {
        ?>
        <label class="cdg-sg-search">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" data-search placeholder="<?php esc_attr_e('Search the guide', 'cdg-core'); ?>" aria-label="<?php esc_attr_e('Search the site guide', 'cdg-core'); ?>" autocomplete="off">
        </label>
        <?php
    }

    private function footer(int $total): void
    {
        $email = (string) $this->plugin->get_setting('agency_email');
        if (!is_email($email)) {
            $email = CDG_Core_Roles::DEFAULT_AGENCY_EMAIL;
        }
        ?>
        <div class="cdg-sg-footer">
            <a href="<?php echo esc_url(self::index_url()); ?>"><?php echo esc_html(sprintf(_n('Browse all %s article', 'Browse all %s articles', $total, 'cdg-core'), number_format_i18n($total))); ?></a>
            <span><?php esc_html_e('Stuck?', 'cdg-core'); ?> <a href="<?php echo esc_url('mailto:' . $email); ?>"><?php esc_html_e('Email Crawford Design Group', 'cdg-core'); ?></a></span>
        </div>
        <?php
    }

    public static function index_url(): string
    {
        return add_query_arg(['page' => 'cdg-view-doc'], admin_url('tools.php'));
    }

    public static function article_url(int $id): string
    {
        return add_query_arg(['page' => 'cdg-view-doc', 'post_id' => $id], admin_url('tools.php'));
    }

    private function category_url(string $slug): string
    {
        return add_query_arg(['page' => 'cdg-doc-category', 'category' => $slug], admin_url('admin.php'));
    }

    /**
     * The "Start here" article: the first article (by menu order, then
     * title) in a category whose slug starts with "getting-started" or
     * "start-here". Filter `cdg_core_site_guide_pinned` to choose another
     * article ID, or return 0 to hide the slot.
     */
    private function pinned_id(): int
    {
        $id = 0;
        foreach ($this->articles() as $a) {
            foreach ($a['cats'] as $slug) {
                if (strpos($slug, 'getting-started') === 0 || strpos($slug, 'start-here') === 0) {
                    $id = $a['id'];
                    break 2;
                }
            }
        }
        $id = (int) apply_filters('cdg_core_site_guide_pinned', $id);
        return $id && $this->article($id) ? $id : 0;
    }

    /** @return array<string, mixed>|null */
    private function article(int $id): ?array
    {
        foreach ($this->articles() as $a) {
            if ($a['id'] === $id) {
                return $a;
            }
        }
        return null;
    }

    /**
     * Every published article, ordered by menu order then title.
     *
     * @return array<int, array<string, mixed>>
     */
    private function articles(): array
    {
        if ($this->articles !== null) {
            return $this->articles;
        }
        $posts = get_posts([
            'post_type'        => CDG_Core_Documentation::POST_TYPE,
            'post_status'      => 'publish',
            'numberposts'      => self::MAX_ARTICLES,
            'orderby'          => ['menu_order' => 'ASC', 'title' => 'ASC'],
            'suppress_filters' => false,
        ]);
        $icons = $this->category_icons();
        $now   = time();
        $out   = [];
        foreach ($posts as $post) {
            $terms = get_the_terms($post, CDG_Core_Documentation::TAXONOMY);
            $cats  = is_array($terms) ? array_values(array_map(static fn ($t) => $t->slug, $terms)) : [];
            $mod   = (int) get_post_modified_time('U', true, $post);
            $pub   = (int) get_post_time('U', true, $post);
            $out[] = [
                'id'       => $post->ID,
                'title'    => get_the_title($post),
                'summary'  => $this->summary($post),
                'url'      => self::article_url($post->ID),
                'cats'     => $cats,
                'icon'     => $icons[$cats[0] ?? ''] ?? 'doc',
                'modified' => $mod,
                /* translators: %s: human time difference, e.g. "2 days" */
                'when'     => sprintf(__('%s ago', 'cdg-core'), human_time_diff($mod, $now)),
                'is_new'   => max($mod, $pub) >= $now - self::NEW_DAYS * DAY_IN_SECONDS,
            ];
        }
        return $this->articles = $out;
    }

    /**
     * Categories that have at least one published article, in term order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function categories(): array
    {
        if ($this->categories !== null) {
            return $this->categories;
        }
        $counts = [];
        foreach ($this->articles() as $a) {
            foreach ($a['cats'] as $slug) {
                $counts[$slug] = ($counts[$slug] ?? 0) + 1;
            }
        }
        $terms = get_terms(['taxonomy' => CDG_Core_Documentation::TAXONOMY, 'hide_empty' => false]);
        $icons = $this->category_icons();
        $out   = [];
        if (!is_wp_error($terms)) {
            foreach ($terms as $t) {
                if (empty($counts[$t->slug])) {
                    continue;
                }
                $out[] = ['slug' => $t->slug, 'name' => $t->name, 'count' => $counts[$t->slug], 'icon' => $icons[$t->slug] ?? 'doc'];
            }
        }
        // "Getting started" / "Start here" first, the rest alphabetically.
        usort($out, static function ($a, $b) {
            $sa = (int) !(strpos($a['slug'], 'getting-started') === 0 || strpos($a['slug'], 'start-here') === 0);
            $sb = (int) !(strpos($b['slug'], 'getting-started') === 0 || strpos($b['slug'], 'start-here') === 0);
            return [$sa, $a['name']] <=> [$sb, $b['name']];
        });
        return $this->categories = $out;
    }

    /** @return array<string, string> */
    private function category_icons(): array
    {
        return (array) apply_filters('cdg_core_site_guide_category_icons', [
            'getting-started' => 'start',
            'start-here'      => 'start',
            'advanced'        => 'sliders',
            'troubleshooting' => 'help',
            'events'          => 'calendar',
            'forms'           => 'form',
        ]);
    }

    /**
     * The excerpt if there is one, otherwise the first sentence of the
     * content with shortcodes (including Divi's) and tags removed.
     */
    private function summary(WP_Post $post): string
    {
        $text = trim((string) $post->post_excerpt);
        if ($text === '') {
            $raw  = preg_replace('/\[\/?[a-z0-9_\-]+[^\]]*\]/i', ' ', (string) $post->post_content) ?? '';
            $text = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($raw)));
            if (preg_match('/^(.{20,}?[.!?])(\s|$)/u', $text, $m)) {
                $text = $m[1];
            }
        }
        return wp_trim_words($text, 18, '…');
    }

    public static function icon(string $name, int $size): string
    {
        $paths = [
            'start'    => 'M12 2 2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5',
            'calendar' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z',
            'form'     => 'M9 11l3 3 8-8M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9',
            'help'     => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01',
            'sliders'  => 'M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6',
            'book'     => 'M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2zM22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z',
            'plus'     => 'M12 5v14M5 12h14',
            'doc'      => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h5',
        ];
        $d = $paths[$name] ?? $paths['doc'];
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="' . esc_attr($d) . '"/></svg>';
    }
}
