<?php
/**
 * Media Replace
 *
 * Replace a Media Library file in place: same attachment ID, same file
 * name, same URL. Every page, Divi module, ACF field, menu and outside link
 * that points at the file keeps working and now gets the new version. The
 * typical case is a client swapping this month's PDF menu or price list.
 *
 * Where: the attachment's Edit Media screen ("Replace File" box), reachable
 * from a "Replace file" link in the Media Library list view and in the
 * attachment details panel of the grid view.
 *
 * Rules:
 *  - The new file must be the same type as the old one (JPG for JPG, PDF
 *    for PDF…). One exception: on an image Core has already switched to
 *    WebP ("Replace originals"), a JPG or PNG is accepted and converted.
 *  - The upload goes through WordPress's normal upload handling first, so
 *    every upload check still applies: allowed types, Core's dangerous-file
 *    block and SVG sanitising, Core's upload-time resize.
 *  - The old image sizes (and their WebP copies) are deleted and rebuilt
 *    from the new file, which also rebuilds WebP copies and compression
 *    through Core's Image Optimization if it's on.
 *
 * Browsers that already cached the old file can keep showing it until their
 * cache expires; a hard refresh shows the new one.
 *
 * @package CDG_Core
 * @since 1.12.0
 */

declare(strict_types=1);

class CDG_Core_Media_Replace
{
    private const FIELD  = 'cdg_replace_file';
    private const NONCE  = 'cdg_replace_file_nonce';
    private const RESULT = 'cdg_media_replace_result_';

    private CDG_Core $plugin;

    /** Guards against edit_attachment re-firing while we update the post. */
    private static bool $busy = false;

    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;

        if (!is_admin()) {
            return;
        }

        add_action('add_meta_boxes_attachment', [$this, 'add_meta_box']);
        add_action('post_edit_form_tag', [$this, 'form_enctype']);
        add_action('edit_attachment', [$this, 'handle_replace']);
        add_action('admin_notices', [$this, 'render_result']);
        add_filter('media_row_actions', [$this, 'row_action'], 10, 2);
        add_filter('attachment_fields_to_edit', [$this, 'modal_link'], 10, 2);
    }

    // ─────────────────────────────────────────────────────────────────────
    // UI
    // ─────────────────────────────────────────────────────────────────────

    public function add_meta_box(WP_Post $post): void
    {
        if (!current_user_can('edit_post', $post->ID) || !current_user_can('upload_files')) {
            return;
        }
        add_meta_box('cdg-replace-file', __('Replace File', 'cdg-core'), [$this, 'render_meta_box'], 'attachment', 'side', 'low');
    }

    public function form_enctype(WP_Post $post): void
    {
        if ($post->post_type === 'attachment') {
            echo ' enctype="multipart/form-data"';
        }
    }

    public function render_meta_box(WP_Post $post): void
    {
        wp_nonce_field('cdg_replace_' . $post->ID, self::NONCE);
        $mime = (string) get_post_mime_type($post);
        $ext  = strtoupper((string) pathinfo((string) get_attached_file($post->ID), PATHINFO_EXTENSION));
        ?>
        <p style="margin-top:0">
            <?php
            printf(
                /* translators: %s: file extension, e.g. PDF */
                esc_html__('Upload a new %s to replace this file. The link stays the same, so everything that points to it shows the new version.', 'cdg-core'),
                '<strong>' . esc_html($ext) . '</strong>'
            );
            ?>
        </p>
        <?php if ($mime === 'image/webp'): ?>
            <p class="description"><?php esc_html_e('A JPG or PNG also works here: it is converted to WebP.', 'cdg-core'); ?></p>
        <?php endif; ?>
        <input type="file" name="<?php echo esc_attr(self::FIELD); ?>" id="cdg-replace-input" style="max-width:100%">
        <p class="description"><?php esc_html_e('Then click Update. Visitors who already loaded the old file may need to refresh to see the new one.', 'cdg-core'); ?></p>
        <?php
    }

    /**
     * @param string[] $actions
     */
    public function row_action(array $actions, WP_Post $post): array
    {
        if (current_user_can('edit_post', $post->ID) && current_user_can('upload_files')) {
            $actions['cdg_replace'] = '<a href="' . esc_url(get_edit_post_link($post->ID) . '#cdg-replace-file') . '">' . esc_html__('Replace file', 'cdg-core') . '</a>';
        }
        return $actions;
    }

    /**
     * Grid-view attachment details: link to the Replace File box.
     *
     * @param array   $fields
     * @param WP_Post $post
     */
    public function modal_link($fields, $post): array
    {
        $fields = is_array($fields) ? $fields : [];
        if ($post instanceof WP_Post && current_user_can('edit_post', $post->ID) && current_user_can('upload_files')) {
            $fields['cdg_replace'] = [
                'label' => __('Replace', 'cdg-core'),
                'input' => 'html',
                'html'  => '<a class="button button-small" href="' . esc_url(get_edit_post_link($post->ID) . '#cdg-replace-file') . '">' . esc_html__('Replace file', 'cdg-core') . '</a>',
            ];
        }
        return $fields;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Replace
    // ─────────────────────────────────────────────────────────────────────

    public function handle_replace(int $post_id): void
    {
        if (self::$busy || empty($_FILES[self::FIELD]['name'])) {
            return;
        }
        if (
            !isset($_POST[self::NONCE]) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE])), 'cdg_replace_' . $post_id)
        ) {
            return;
        }
        if (!current_user_can('edit_post', $post_id) || !current_user_can('upload_files')) {
            return;
        }

        self::$busy = true;
        $result = $this->replace($post_id, $_FILES[self::FIELD]); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- handled by wp_handle_upload()
        self::$busy = false;

        set_transient(self::RESULT . get_current_user_id(), $result, 120);
    }

    /**
     * @param array $upload One $_FILES entry
     * @return array{ok: bool, message: string}
     */
    private function replace(int $post_id, array $upload): array
    {
        $fail = static fn(string $m): array => ['ok' => false, 'message' => $m];

        if (!empty($upload['error']) && (int) $upload['error'] !== UPLOAD_ERR_OK) {
            return $fail(__('The upload failed. The file may be larger than the server allows.', 'cdg-core'));
        }

        $target = (string) get_attached_file($post_id);
        if ($target === '' || !file_exists($target)) {
            return $fail(__('The current file is missing from the server, so it can\'t be replaced in place.', 'cdg-core'));
        }

        $old_mime = (string) get_post_mime_type($post_id);

        // Normal upload handling first: allowed types, Core's upload checks
        // and SVG sanitising, Core's upload-time resize.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $handled = wp_handle_upload($upload, ['test_form' => false]);

        if (!empty($handled['error']) || empty($handled['file'])) {
            return $fail((string) ($handled['error'] ?? __('The upload failed.', 'cdg-core')));
        }

        $new_path = (string) $handled['file'];
        $new_mime = (string) $handled['type'];

        // Same type only (jpg/jpeg share a mime type, so they're fine).
        $webp_convert = $old_mime === 'image/webp' && in_array($new_mime, ['image/jpeg', 'image/png'], true);

        if ($new_mime !== $old_mime && !$webp_convert) {
            wp_delete_file($new_path);
            /* translators: 1: new file type, 2: required type, e.g. PDF, JPG */
            return $fail(sprintf(__('That file is a %1$s, but this one is a %2$s. Upload the same type of file, or add the new file to the Media Library separately.', 'cdg-core'), self::type_label($new_path), self::type_label($target)));
        }

        if ($webp_convert) {
            $webp = class_exists('CDG_Core_WebP_Support') ? CDG_Core_WebP_Support::get_instance() : null;
            $webp_path = $webp ? $webp->webp_path_for($new_path) : null;
            $converted = $webp && $webp_path && $webp->convert_file($new_path, $webp->get_quality()) && $webp->webp_exists($webp_path);
            wp_delete_file($new_path);
            if (!$converted) {
                if ($webp_path) {
                    wp_delete_file($webp_path);
                }
                return $fail(__('The image couldn\'t be converted to WebP on this server. Upload a WebP file instead.', 'cdg-core'));
            }
            $new_path = (string) $webp_path;
        }

        // Remove the old generated files: sizes, the pre-"scaled" original,
        // and Core's WebP copies of each. The main file is overwritten below.
        $this->delete_generated_files($post_id, $target);

        if (!@rename($new_path, $target)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
            if (!@copy($new_path, $target)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
                wp_delete_file($new_path);
                return $fail(__('The new file couldn\'t be written over the old one. Check the uploads folder permissions.', 'cdg-core'));
            }
            wp_delete_file($new_path);
        }
        clearstatcache(true, $target);

        // Rebuild sizes without WordPress renaming the file to "-scaled",
        // which would change the URL. Core's upload-time resize already
        // capped the dimensions if it's on.
        add_filter('big_image_size_threshold', '__return_false', 999);
        if (class_exists('CDG_Core_WebP_Support')) {
            // The new file hasn't been compressed yet.
            delete_post_meta($post_id, CDG_Core_WebP_Support::COMPRESSED_META);
        }
        $meta = wp_generate_attachment_metadata($post_id, $target);
        remove_filter('big_image_size_threshold', '__return_false', 999);

        if (is_array($meta)) {
            wp_update_attachment_metadata($post_id, $meta);
        }

        // Record the change (direct update: wp_update_post() would re-fire
        // edit_attachment and other save hooks).
        global $wpdb;
        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->posts,
            ['post_modified' => current_time('mysql'), 'post_modified_gmt' => current_time('mysql', true)],
            ['ID' => $post_id]
        );
        clean_post_cache($post_id);

        update_post_meta($post_id, '_cdg_replaced', [
            'time' => time(),
            'user' => get_current_user_id(),
            'name' => sanitize_file_name((string) ($upload['name'] ?? '')),
        ]);

        return ['ok' => true, 'message' => __('File replaced. Everything that links to it now shows the new version.', 'cdg-core')];
    }

    /**
     * Delete an attachment's generated files: intermediate sizes, the
     * original kept beside a "-scaled" image, image-editor backups' sizes
     * are left alone. For each, Core's .webp sibling goes too (and the main
     * file's own sibling, which would otherwise be served instead of the
     * new upload).
     */
    private function delete_generated_files(int $post_id, string $main): void
    {
        $meta = wp_get_attachment_metadata($post_id);
        $dir  = trailingslashit(dirname($main));
        $files = [];

        if (is_array($meta)) {
            foreach ((array) ($meta['sizes'] ?? []) as $size) {
                if (!empty($size['file'])) {
                    $files[] = $dir . wp_basename((string) $size['file']);
                }
            }
            if (!empty($meta['original_image'])) {
                $files[] = $dir . wp_basename((string) $meta['original_image']);
            }
        }

        $webp = class_exists('CDG_Core_WebP_Support') ? CDG_Core_WebP_Support::get_instance() : null;
        $with_siblings = [];
        foreach (array_merge($files, [$main]) as $f) {
            if ($f !== $main) {
                $with_siblings[] = $f;
            }
            if ($webp) {
                $sibling = $webp->webp_path_for($f);
                if ($sibling) {
                    $with_siblings[] = $sibling;
                }
            }
        }

        $uploads = wp_normalize_path(trailingslashit(wp_get_upload_dir()['basedir']));
        foreach (array_unique($with_siblings) as $f) {
            // Only ever delete inside uploads.
            if (strpos(wp_normalize_path($f), $uploads) === 0 && is_file($f)) {
                wp_delete_file($f);
            }
        }
    }

    /** "PDF", "JPG"… from a file name, for messages. */
    private static function type_label(string $path): string
    {
        $ext = strtoupper((string) pathinfo($path, PATHINFO_EXTENSION));
        return $ext === 'JPEG' ? 'JPG' : ($ext !== '' ? $ext : __('different type', 'cdg-core'));
    }

    public function render_result(): void
    {
        $key = self::RESULT . get_current_user_id();
        $result = get_transient($key);
        if (!is_array($result)) {
            return;
        }
        delete_transient($key);

        printf(
            '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
            $result['ok'] ? 'success' : 'error',
            esc_html((string) $result['message'])
        );
    }
}
