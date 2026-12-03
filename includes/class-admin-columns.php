<?php
/**
 * Admin Columns
 *
 * Adds ACF field values (and optionally the featured image) as columns on
 * post-type list screens, chosen per post type on Settings → CDG Core →
 * Admin Columns. Simple field types are sortable by clicking the column
 * header. Columns can still be hidden per user from Screen Options.
 *
 * Settings shape: admin_columns => [post_type => ['thumb' => bool,
 * 'fields' => [acf_field_key, ...]]]. Field keys (not names) are stored so
 * renaming a field in ACF doesn't break the column.
 *
 * @package CDG_Core
 * @since 1.12.0
 */

declare(strict_types=1);

class CDG_Core_Admin_Columns
{
    private const PREFIX = 'cdg_acf_';
    private const THUMB  = 'cdg_thumb';

    /** Field types that can be shown. Layout/container types are left out. */
    public const SUPPORTED_TYPES = [
        'text', 'textarea', 'wysiwyg', 'number', 'range', 'email', 'url', 'password',
        'select', 'checkbox', 'radio', 'button_group', 'true_false',
        'date_picker', 'date_time_picker', 'time_picker', 'color_picker',
        'image', 'file', 'gallery', 'link', 'oembed',
        'post_object', 'page_link', 'relationship', 'taxonomy', 'user',
    ];

    /** Sortable types => numeric sort? */
    private const SORTABLE = [
        'text' => false, 'email' => false, 'url' => false,
        'select' => false, 'radio' => false, 'button_group' => false,
        'date_picker' => false, 'date_time_picker' => false, 'time_picker' => false,
        'number' => true, 'range' => true, 'true_false' => true,
    ];

    private CDG_Core $plugin;

    /** @var array<string, array> Resolved ACF fields, keyed by field key. */
    private array $fields = [];

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        if (!is_admin()) {
            return;
        }

        add_action('admin_init', [$this, 'register']);
        add_action('pre_get_posts', [$this, 'sort']);
        add_action('admin_head-edit.php', [$this, 'styles']);
    }

    public static function acf_active(): bool
    {
        return function_exists('acf_get_field') && function_exists('acf_get_field_groups');
    }

    /**
     * Top-level ACF fields that can be shown for a post type.
     *
     * @return array<string, array> field key => field
     */
    public static function available_fields(string $post_type): array
    {
        if (!self::acf_active()) {
            return [];
        }

        $out = [];
        foreach ((array) acf_get_field_groups(['post_type' => $post_type]) as $group) {
            foreach ((array) acf_get_fields($group) as $field) {
                if (!empty($field['key']) && in_array($field['type'] ?? '', self::SUPPORTED_TYPES, true)) {
                    $out[(string) $field['key']] = $field;
                }
            }
        }
        return $out;
    }

    private function config(): array
    {
        $config = $this->plugin->get_setting('admin_columns');
        return is_array($config) ? $config : [];
    }

    private function field(string $key): ?array
    {
        if (!array_key_exists($key, $this->fields)) {
            $f = self::acf_active() ? acf_get_field($key) : null;
            $this->fields[$key] = is_array($f) ? $f : null;
        }
        return $this->fields[$key];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Register columns
    // ─────────────────────────────────────────────────────────────────────

    public function register(): void
    {
        foreach ($this->config() as $post_type => $cfg) {
            $post_type = (string) $post_type;
            if (!post_type_exists($post_type) || !is_array($cfg)) {
                continue;
            }
            if (empty($cfg['thumb']) && empty($cfg['fields'])) {
                continue;
            }

            add_filter("manage_{$post_type}_posts_columns", function ($columns) use ($cfg) {
                return $this->add_columns((array) $columns, $cfg);
            }, 20);

            add_action("manage_{$post_type}_posts_custom_column", function ($column, $post_id) {
                $this->render((string) $column, (int) $post_id);
            }, 10, 2);

            add_filter("manage_edit-{$post_type}_sortable_columns", function ($sortable) use ($cfg) {
                return $this->sortable((array) $sortable, $cfg);
            });
        }
    }

    private function add_columns(array $columns, array $cfg): array
    {
        $new = [];
        if (!empty($cfg['thumb'])) {
            $new[self::THUMB] = '<span class="screen-reader-text">' . esc_html__('Featured image', 'cdg-core') . '</span><span class="dashicons dashicons-format-image" aria-hidden="true"></span>';
        }
        foreach ((array) ($cfg['fields'] ?? []) as $key) {
            $field = self::acf_active() ? $this->field((string) $key) : null;
            if ($field) {
                $new[self::PREFIX . $field['key']] = esc_html((string) ($field['label'] ?: $field['name']));
            }
        }

        if (!$new) {
            return $columns;
        }

        // Thumbnail before the title; field columns right after it.
        $out = [];
        foreach ($columns as $id => $label) {
            if ($id === 'title' && isset($new[self::THUMB])) {
                $out[self::THUMB] = $new[self::THUMB];
            }
            $out[$id] = $label;
            if ($id === 'title') {
                foreach ($new as $nid => $nlabel) {
                    if ($nid !== self::THUMB) {
                        $out[$nid] = $nlabel;
                    }
                }
            }
        }
        // No title column? Append.
        foreach ($new as $nid => $nlabel) {
            if (!isset($out[$nid])) {
                $out[$nid] = $nlabel;
            }
        }
        return $out;
    }

    private function sortable(array $sortable, array $cfg): array
    {
        foreach ((array) ($cfg['fields'] ?? []) as $key) {
            $field = $this->field((string) $key);
            if ($field && array_key_exists((string) $field['type'], self::SORTABLE)) {
                $sortable[self::PREFIX . $field['key']] = self::PREFIX . $field['key'];
            }
        }
        return $sortable;
    }

    /**
     * Sort by an ACF column without dropping posts that have no value
     * (they sort as empty).
     */
    public function sort(WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }
        $orderby = $query->get('orderby');
        if (!is_string($orderby) || strpos($orderby, self::PREFIX) !== 0) {
            return;
        }

        $field = $this->field(substr($orderby, strlen(self::PREFIX)));
        if (!$field || !array_key_exists((string) $field['type'], self::SORTABLE)) {
            return;
        }

        $meta_query   = is_array($query->get('meta_query')) ? $query->get('meta_query') : [];
        $meta_query[] = [
            'relation'          => 'OR',
            'cdg_column_clause' => [
                'key'     => (string) $field['name'],
                'compare' => 'EXISTS',
                'type'    => self::SORTABLE[$field['type']] ? 'NUMERIC' : 'CHAR',
            ],
            ['key' => (string) $field['name'], 'compare' => 'NOT EXISTS'],
        ];
        $query->set('meta_query', $meta_query);
        $query->set('orderby', 'cdg_column_clause');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Render
    // ─────────────────────────────────────────────────────────────────────

    private function render(string $column, int $post_id): void
    {
        if ($column === self::THUMB) {
            $thumb = get_the_post_thumbnail($post_id, [48, 48]);
            echo $thumb !== '' ? $thumb : '<span class="cdg-col-empty">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
            return;
        }

        if (strpos($column, self::PREFIX) !== 0 || !self::acf_active()) {
            return;
        }

        $field = $this->field(substr($column, strlen(self::PREFIX)));
        if (!$field) {
            return;
        }

        $html = $this->format($field, get_field((string) $field['name'], $post_id, false));
        echo $html !== '' ? $html : '<span class="cdg-col-empty">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
    }

    /**
     * Escaped HTML for a raw (unformatted) ACF value.
     *
     * @param mixed $raw
     */
    private function format(array $field, $raw): string
    {
        $type = (string) $field['type'];

        if ($raw === null || $raw === '' || $raw === false || $raw === []) {
            return $type === 'true_false' ? '<span class="cdg-col-empty">' . esc_html__('No', 'cdg-core') . '</span>' : '';
        }

        switch ($type) {
            case 'true_false':
                return $raw ? esc_html__('Yes', 'cdg-core') : '<span class="cdg-col-empty">' . esc_html__('No', 'cdg-core') . '</span>';

            case 'number':
            case 'range':
                // Thousands separators for whole numbers; decimals as entered.
                if (is_numeric($raw) && (string) (int) $raw === (string) $raw) {
                    return esc_html(number_format_i18n((int) $raw));
                }
                return esc_html(is_scalar($raw) ? (string) $raw : '');

            case 'email':
                return '<a href="mailto:' . esc_attr((string) $raw) . '">' . esc_html((string) $raw) . '</a>';

            case 'url':
            case 'oembed':
                $host = (string) wp_parse_url((string) $raw, PHP_URL_HOST);
                return '<a href="' . esc_url((string) $raw) . '" target="_blank" rel="noopener">' . esc_html($host !== '' ? $host : (string) $raw) . '</a>';

            case 'password':
                return '••••••';

            case 'select':
            case 'checkbox':
            case 'radio':
            case 'button_group':
                $choices = (array) ($field['choices'] ?? []);
                $labels = array_map(function ($v) use ($choices) {
                    $v = is_scalar($v) ? (string) $v : '';
                    return (string) ($choices[$v] ?? $v);
                }, (array) $raw);
                return esc_html(implode(', ', array_filter($labels, 'strlen')));

            case 'date_picker':
                $d = DateTime::createFromFormat('Ymd', (string) $raw, wp_timezone());
                return esc_html($d ? wp_date(get_option('date_format'), $d->getTimestamp()) : (string) $raw);

            case 'date_time_picker':
                $t = strtotime((string) $raw . ' ' . wp_timezone_string());
                return esc_html($t ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $t) : (string) $raw);

            case 'color_picker':
                $c = is_string($raw) ? $raw : '';
                return '<span class="cdg-col-swatch" style="background:' . esc_attr($c) . '"></span>' . esc_html($c);

            case 'image':
                if (is_numeric($raw)) {
                    $img = wp_get_attachment_image((int) $raw, [48, 48]);
                    return $img !== '' ? $img : '';
                }
                return is_string($raw) ? '<img src="' . esc_url($raw) . '" width="48" height="48" alt="" style="object-fit:cover">' : '';

            case 'file':
                if (is_numeric($raw)) {
                    $url = wp_get_attachment_url((int) $raw);
                    return $url ? '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html(wp_basename($url)) . '</a>' : '';
                }
                return '';

            case 'gallery':
                $n = count((array) $raw);
                /* translators: %d: number of images */
                return esc_html(sprintf(_n('%d image', '%d images', $n, 'cdg-core'), $n));

            case 'link':
                if (is_array($raw) && !empty($raw['url'])) {
                    return '<a href="' . esc_url((string) $raw['url']) . '" target="_blank" rel="noopener">' . esc_html((string) ($raw['title'] ?: $raw['url'])) . '</a>';
                }
                return '';

            case 'post_object':
            case 'relationship':
            case 'page_link':
                return $this->list_links(array_map(function ($id) {
                    if (!is_numeric($id) || !($p = get_post((int) $id))) {
                        return is_string($id) ? esc_html($id) : '';
                    }
                    $title = get_the_title($p) ?: '#' . $p->ID;
                    $link  = current_user_can('edit_post', $p->ID) ? get_edit_post_link($p->ID) : '';
                    return $link ? '<a href="' . esc_url($link) . '">' . esc_html($title) . '</a>' : esc_html($title);
                }, (array) $raw));

            case 'taxonomy':
                return $this->list_links(array_map(function ($id) {
                    $t = is_numeric($id) ? get_term((int) $id) : null;
                    return $t instanceof WP_Term ? esc_html($t->name) : '';
                }, (array) $raw));

            case 'user':
                return $this->list_links(array_map(function ($id) {
                    $u = is_numeric($id) ? get_userdata((int) $id) : null;
                    return $u ? esc_html($u->display_name) : '';
                }, (array) $raw));

            case 'text':
            case 'textarea':
            case 'wysiwyg':
            case 'time_picker':
            default:
                if (!is_scalar($raw)) {
                    return '';
                }
                return esc_html(wp_trim_words(wp_strip_all_tags((string) $raw), 12, '…'));
        }
    }

    /**
     * Join already-escaped items, showing at most three.
     *
     * @param string[] $items
     */
    private function list_links(array $items): string
    {
        $items = array_values(array_filter($items, 'strlen'));
        $more  = count($items) - 3;
        $html  = implode(', ', array_slice($items, 0, 3));
        if ($more > 0) {
            /* translators: %d: number of further items */
            $html .= ' ' . esc_html(sprintf(__('+%d more', 'cdg-core'), $more));
        }
        return $html;
    }

    public function styles(): void
    {
        echo '<style>.column-cdg_thumb{width:56px}.column-cdg_thumb img{width:48px;height:48px;object-fit:cover;border-radius:4px}th.column-cdg_thumb .dashicons{color:#787c82}[class*="column-cdg_acf_"] img{width:48px;height:48px;object-fit:cover;border-radius:4px}.cdg-col-empty{color:#a7aaad}.cdg-col-swatch{display:inline-block;width:12px;height:12px;border-radius:3px;margin-right:6px;vertical-align:-1px;box-shadow:inset 0 0 0 1px rgba(0,0,0,.15)}</style>';
    }
}
