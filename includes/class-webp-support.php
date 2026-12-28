<?php
/**
 * WebP Support Class
 *
 * Optimizes uploaded PNG/JPG images. Three modes (setting `webp_mode`):
 *   - convert:  write a .webp sibling and serve it on the front end
 *   - compress: re-encode the original in place at the chosen quality
 *   - both:     write the .webp first, then compress the original
 * Independently of mode, oversized uploads can be proportionally resized
 * down to a max width (upload-time only).
 *
 * Originals are never deleted by this class — the destructive "replace
 * originals" step lives in CDG_Core_WebP_Bulk and is gated by a backup zip
 * created by CDG_Core_WebP_Backup.
 *
 * Every path is derived from the uploads base directory plus the path
 * stored in attachment metadata, so everything works the same whether or
 * not "Organize my uploads into month- and year-based folders" is on (and
 * for libraries that mix both layouts).
 *
 * @package CDG_Core
 * @since 1.10.0
 */

declare(strict_types=1);

class CDG_Core_WebP_Support
{
    /**
     * Post meta flag marking an attachment as already compressed. The
     * value is when it was compressed (Unix time; 1 on older sites), so
     * Restore can tell which flags its backup predates.
     */
    public const COMPRESSED_META = "_cdg_img_compressed";

    /**
     * Plugin instance
     *
     * @var CDG_Core
     */
    private CDG_Core $plugin;

    /**
     * Singleton — there is only ever one WebP support class.
     *
     * @var CDG_Core_WebP_Support|null
     */
    private static ?CDG_Core_WebP_Support $instance = null;

    /**
     * Per-request cache of file_exists() results, keyed by absolute path.
     *
     * @var array<string, bool>
     */
    private array $exists_cache = [];

    /**
     * Compiled uploads-URL patterns, keyed by extension group.
     *
     * @var array<string, string>
     */
    private array $url_patterns = [];

    /**
     * Extensions that get a .webp copy. Both cases: most servers treat
     * photo.JPG and photo.jpg as different files.
     */
    private const RASTER_EXTENSIONS = ["jpg", "jpeg", "png", "JPG", "JPEG", "PNG"];

    /**
     * Originals resized (and so already re-encoded at our quality) during
     * this request, keyed by normalized absolute path.
     *
     * @var array<string, bool>
     */
    private array $resized_paths = [];

    /**
     * Uploads-relative paths of WebP files that are Media Library items in
     * their own right (not copies of a JPG/PNG). Null until first needed.
     *
     * @var array<string, bool>|null
     */
    private ?array $webp_attachments = null;

    /**
     * Constructor
     *
     * @param CDG_Core $plugin Plugin instance
     */
    public function __construct(CDG_Core $plugin)
    {
        $this->plugin = $plugin;
        self::$instance = $this;

        if ($this->plugin->get_setting("enable_webp")) {
            $this->setup_hooks();
        }
    }

    /**
     * Get the singleton instance.
     *
     * @return CDG_Core_WebP_Support|null
     */
    public static function get_instance(): ?CDG_Core_WebP_Support
    {
        return self::$instance;
    }

    /**
     * Setup hooks
     *
     * @return void
     */
    private function setup_hooks(): void
    {
        // Upload-time resize (full-size original only). Sideloads cover
        // importers and plugins that call media_handle_sideload().
        add_filter("wp_handle_upload", [$this, "handle_uploaded_image"], 10, 2);
        add_filter("wp_handle_sideload", [$this, "handle_uploaded_image"], 10, 2);

        // WordPress's own 2560px "-scaled" copy would leave the huge
        // original on disk beside ours, so step aside when resizing is on.
        if ($this->resize_enabled()) {
            add_filter("big_image_size_threshold", "__return_false");
        }

        // Generate size variants at our quality instead of re-compressing
        // them afterwards (a second lossy pass for almost no size gain).
        // Progressive JPEGs are 3-15% smaller than baseline at the same
        // quality and render sooner on slow connections.
        if ($this->mode_compresses()) {
            add_filter("wp_editor_set_quality", [$this, "filter_editor_quality"], 10, 2);
            add_filter("image_save_progressive", [$this, "filter_progressive"], 10, 2);
        }

        // Once every size variant exists: WebP first, then compress.
        add_filter(
            "wp_generate_attachment_metadata",
            [$this, "process_generated_sizes"],
            10,
            2,
        );

        if ($this->mode_converts()) {
            // photo.jpg and photo.png would both want photo.webp.
            add_filter("wp_unique_filename", [$this, "avoid_name_clash"], 10, 3);

            // Front-end output: swap image URLs to .webp when a sibling
            // exists. The output is WebP-only (no <picture> fallback), per
            // the 1.10.0 design decision.
            add_filter("wp_get_attachment_image_src", [$this, "swap_to_webp_src"], 10, 4);
            add_filter("wp_calculate_image_srcset_meta", [$this, "filter_srcset_meta"], 10, 4);
            add_filter("wp_calculate_image_srcset", [$this, "swap_srcset_to_webp"], 10, 5);
            add_filter("the_content", [$this, "swap_content_to_webp"], 99);
            add_filter("post_thumbnail_html", [$this, "swap_content_to_webp"], 99);
            add_filter("get_avatar", [$this, "swap_content_to_webp"], 99);

            // Catch everything the filters can't (widgets, theme output,
            // Divi inline CSS, hard-coded URLs) with one pass over the page.
            add_action("template_redirect", [$this, "maybe_start_buffer"], 0);
        }

        // Admin notice if the server can't actually generate WebP.
        add_action("admin_notices", [$this, "maybe_show_converter_missing_notice"]);
    }

    // ─────────────────────────────────────────────────────────────
    // Settings
    // ─────────────────────────────────────────────────────────────

    /**
     * Configured mode: "convert", "compress" or "both".
     *
     * @return string
     */
    public function get_mode(): string
    {
        $mode = (string) $this->plugin->get_setting("webp_mode", "convert");
        return in_array($mode, ["convert", "compress", "both"], true)
            ? $mode
            : "convert";
    }

    public function mode_converts(): bool
    {
        return $this->get_mode() !== "compress";
    }

    public function mode_compresses(): bool
    {
        return $this->get_mode() !== "convert";
    }

    public function resize_enabled(): bool
    {
        return (bool) $this->plugin->get_setting("webp_resize", false);
    }

    /**
     * Max width in px for upload-time resizing, clamped to 320-10000.
     *
     * @return int
     */
    public function get_max_width(): int
    {
        $w = (int) $this->plugin->get_setting("webp_max_width", 2400);
        return max(320, min(10000, $w));
    }

    /**
     * Get the configured quality (1-100), clamped.
     *
     * @return int
     */
    public function get_quality(): int
    {
        $q = (int) $this->plugin->get_setting("webp_quality", 80);
        return max(1, min(100, $q));
    }

    /**
     * Apply our quality to JPEG size variants WordPress generates.
     *
     * @param int $quality Quality WordPress would use
     * @param string $mime_type Image mime type
     * @return int
     */
    public function filter_editor_quality($quality, $mime_type)
    {
        return $mime_type === "image/jpeg" ? $this->get_quality() : $quality;
    }

    /**
     * Save JPEGs as progressive.
     *
     * @param bool $interlace Whether WordPress would interlace
     * @param string $mime_type Mime type being saved
     * @return bool
     */
    public function filter_progressive($interlace, $mime_type)
    {
        return $mime_type === "image/jpeg" ? true : (bool) $interlace;
    }

    // ─────────────────────────────────────────────────────────────
    // Upload pipeline
    // ─────────────────────────────────────────────────────────────

    /**
     * Resize the just-uploaded original if it exceeds the max width.
     *
     * Runs on `wp_handle_upload` / `wp_handle_sideload` — the file is
     * already validated and on disk. Returns $file unchanged (path and
     * mime stay the same because the resize overwrites in place), so
     * WordPress records accurate metadata, including the new dimensions.
     *
     * @param array<string, mixed> $file Uploaded file data
     * @param string $context 'upload' or 'sideload'
     * @return array<string, mixed>
     */
    public function handle_uploaded_image(array $file, string $context): array
    {
        if (!isset($file["file"]) || !is_string($file["file"])) {
            return $file;
        }

        if (
            $this->resize_enabled() &&
            $this->should_convert($file["file"]) &&
            $this->resize_file($file["file"], $this->get_max_width())
        ) {
            $this->resized_paths[wp_normalize_path($file["file"])] = true;
        }

        return $file;
    }

    /**
     * Process the full-size file and every size variant WordPress just
     * generated. The full-size file gets a WebP sibling first (so it is
     * encoded from the pristine file, not a recompressed one) and is then
     * compressed in place. Size variants only get a WebP sibling — they
     * were already generated at our quality.
     *
     * Paths come from the attachment metadata relative to the uploads
     * base directory, so flat and year/month layouts both work.
     *
     * @param array<string, mixed> $metadata Attachment metadata
     * @param int $attachment_id Attachment ID
     * @return array<string, mixed>
     */
    public function process_generated_sizes(array $metadata, int $attachment_id): array
    {
        if (empty($metadata["file"])) {
            return $metadata;
        }

        $upload_dir = wp_get_upload_dir();
        $base_dir = trailingslashit($upload_dir["basedir"]);
        $base_file = trailingslashit(dirname($base_dir . $metadata["file"]));

        // Compressing twice degrades JPEGs, so each attachment is only
        // compressed once (thumbnail regeneration re-fires this filter).
        $compress =
            $this->mode_compresses() &&
            !($attachment_id && get_post_meta($attachment_id, self::COMPRESSED_META, true));

        // An original resized at upload was just re-encoded at our quality;
        // a second lossy pass would only cost quality, so count it as done.
        $full_path = $base_dir . $metadata["file"];
        $just_resized = isset($this->resized_paths[wp_normalize_path($full_path)]);

        $full_ok = $this->process_file($full_path, $compress && !$just_resized);

        foreach ((array) ($metadata["sizes"] ?? []) as $size) {
            if (!empty($size["file"])) {
                $this->process_file($base_file . $size["file"], false);
            }
        }

        if ($compress && $full_ok && $attachment_id) {
            update_post_meta($attachment_id, self::COMPRESSED_META, time());
        }

        return $metadata;
    }

    /**
     * Run the configured mode on a single file: WebP sibling, then
     * in-place compression.
     *
     * @param string $path Absolute path to a PNG/JPG
     * @param bool $compress Whether to compress the original in place
     * @return bool True if every requested step succeeded
     */
    public function process_file(string $path, bool $compress = true): bool
    {
        if (!$this->should_convert($path)) {
            return false;
        }

        $ok = true;
        $quality = $this->get_quality();

        if ($this->mode_converts()) {
            $ok = $this->convert_file($path, $quality);
        }
        if ($compress && $this->mode_compresses()) {
            $ok = $this->compress_file($path, $quality) && $ok;
        }

        return $ok;
    }

    // ─────────────────────────────────────────────────────────────
    // Front-end URL swapping
    // ─────────────────────────────────────────────────────────────

    /**
     * Should front-end URLs be swapped right now?
     *
     * Never in the admin, REST (the block editor would otherwise save
     * .webp URLs into post content permanently), the Customizer preview
     * or the Divi Visual Builder / builder previews.
     *
     * @return bool
     */
    private function should_swap(): bool
    {
        if (is_admin()) {
            return false;
        }
        if (defined("REST_REQUEST") && REST_REQUEST) {
            return false;
        }
        if (function_exists("is_customize_preview") && is_customize_preview()) {
            return false;
        }
        // Divi 4 and Divi 5 visual builder (and builder previews).
        if (function_exists("et_core_is_fb_enabled") && et_core_is_fb_enabled()) {
            return false;
        }
        if (function_exists("et_builder_is_frontend_editor") && et_builder_is_frontend_editor()) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET["et_fb"]) || isset($_GET["et_pb_preview"])) {
            return false;
        }
        return true;
    }

    /**
     * Swap a single image-src return to the .webp sibling if it exists.
     *
     * @param array<int, mixed>|false $image {url, width, height, is_intermediate}
     * @param int $attachment_id Attachment ID
     * @param string|int[] $size Requested size
     * @param bool $icon Whether to return the icon
     * @return array<int, mixed>|false
     */
    public function swap_to_webp_src($image, $attachment_id, $size, $icon)
    {
        if (!is_array($image) || empty($image[0]) || !$this->should_swap()) {
            return $image;
        }

        $image[0] = $this->swap_url_to_webp((string) $image[0]);

        return $image;
    }

    /**
     * Keep WordPress's srcset builder working when the src is a .webp.
     *
     * wp_calculate_image_srcset() bails out (no srcset at all) unless the
     * src contains one of the size filenames from attachment metadata,
     * which still say .jpg/.png. When the src we were handed is a .webp,
     * point the metadata filenames at their .webp siblings too so the
     * match succeeds and the srcset is built from the WebP files.
     *
     * @param array<string, mixed> $image_meta Attachment metadata
     * @param int[] $size_array Requested width/height
     * @param string $image_src The image src
     * @param int $attachment_id Attachment ID
     * @return array<string, mixed>
     */
    public function filter_srcset_meta($image_meta, $size_array, $image_src, $attachment_id)
    {
        if (
            !is_array($image_meta) ||
            empty($image_meta["file"]) ||
            !is_string($image_src) ||
            !preg_match('/\.webp([?#].*)?$/i', $image_src) ||
            !$this->should_swap()
        ) {
            return $image_meta;
        }

        $upload_dir = wp_get_upload_dir();
        $dir = trailingslashit(
            dirname(trailingslashit($upload_dir["basedir"]) . $image_meta["file"]),
        );

        $to_webp = function (string $name) use ($dir): string {
            $webp = $this->existing_webp_for($dir . $name);
            return $webp !== null ? wp_basename($webp) : $name;
        };

        $image_meta["file"] = dirname($image_meta["file"]) === "."
            ? $to_webp($image_meta["file"])
            : dirname($image_meta["file"]) . "/" . $to_webp(wp_basename($image_meta["file"]));

        foreach ((array) ($image_meta["sizes"] ?? []) as $key => $size) {
            if (!empty($size["file"])) {
                $image_meta["sizes"][$key]["file"] = $to_webp((string) $size["file"]);
            }
        }

        return $image_meta;
    }

    /**
     * Swap every entry in a srcset array to its .webp sibling.
     *
     * @param array<int, array<string, mixed>>|false $sources Srcset sources
     * @return array<int, array<string, mixed>>|false
     */
    public function swap_srcset_to_webp($sources)
    {
        if (!is_array($sources) || !$this->should_swap()) {
            return $sources;
        }

        foreach ($sources as $key => $source) {
            if (!is_array($source) || empty($source["url"])) {
                continue;
            }
            $sources[$key]["url"] = $this->swap_url_to_webp((string) $source["url"]);
        }

        return $sources;
    }

    /**
     * Filter callback for rendered content blobs (the_content,
     * post_thumbnail_html, get_avatar).
     *
     * @param string $content HTML content
     * @return string
     */
    public function swap_content_to_webp($content)
    {
        if (!is_string($content) || $content === "" || !$this->should_swap()) {
            return $content;
        }

        return $this->swap_html($content);
    }

    /**
     * Rewrite uploads image URLs in an HTML string to their .webp
     * siblings, wherever the sibling exists on disk.
     *
     * Touches image-bearing attributes (src, srcset, poster and every
     * data-*) and CSS url(...) values. It deliberately leaves hrefs
     * alone, so "click for the original" links still go to the original.
     * Unchanged text is returned byte-for-byte — no re-escaping.
     *
     * @param string $html HTML
     * @return string
     */
    public function swap_html(string $html): string
    {
        if (stripos($html, "uploads") === false) {
            return $html;
        }

        $out = preg_replace_callback(
            '/(?<![\w-])((?:data-[\w-]+|src|srcset|poster))(\s*=\s*)("|\')(.*?)\3/is',
            function ($m) {
                $new = $this->rewrite_urls($m[4]);
                return $new === $m[4] ? $m[0] : $m[1] . $m[2] . $m[3] . $new . $m[3];
            },
            $html,
        );
        if (!is_string($out)) {
            return $html;
        }

        $out2 = preg_replace_callback(
            '/url\(\s*(["\']?)([^)"\']+)\1\s*\)/i',
            function ($m) {
                $new = $this->rewrite_urls($m[2]);
                return $new === $m[2] ? $m[0] : "url(" . $m[1] . $new . $m[1] . ")";
            },
            $out,
        );

        return is_string($out2) ? $out2 : $out;
    }

    /**
     * Start output buffering on front-end HTML pages so every remaining
     * uploads image URL can be swapped in one pass.
     *
     * @return void
     */
    public function maybe_start_buffer(): void
    {
        if (
            !$this->should_swap() ||
            wp_doing_ajax() ||
            is_feed() ||
            is_robots() ||
            !apply_filters("cdg_webp_buffer_enabled", true)
        ) {
            return;
        }

        ob_start([$this, "filter_buffer"]);
    }

    /**
     * Output-buffer callback. Fails open: on any problem the original
     * HTML is sent untouched.
     *
     * @param string $html Buffered page
     * @return string
     */
    public function filter_buffer($html)
    {
        if (!is_string($html) || stripos($html, "<html") === false) {
            return $html;
        }

        try {
            // Social/SEO tags and JSON-LD keep their original image URLs —
            // not every crawler accepts WebP.
            $stash = [];
            $protected = preg_replace_callback(
                '/<meta\b[^>]*>|<script\b[^>]*application\/ld\+json[^>]*>.*?<\/script>/is',
                function ($m) use (&$stash) {
                    $key = "<!--cdgwebp" . count($stash) . "-->";
                    $stash[$key] = $m[0];
                    return $key;
                },
                $html,
            );
            if (!is_string($protected)) {
                return $html;
            }

            $swapped = $this->swap_html($protected);

            return $stash ? strtr($swapped, $stash) : $swapped;
        } catch (\Throwable $e) {
            return $html;
        }
    }

    /**
     * Convert a given URL to its .webp sibling if one exists on disk.
     *
     * Pure URL transform — does no DB work. Used by the srcset and
     * attachment-src filters.
     *
     * @param string $url Original image URL
     * @return string WebP URL if a sibling exists, otherwise the original URL
     */
    public function swap_url_to_webp(string $url): string
    {
        if ($url === "" || strpos($url, ".webp") !== false) {
            return $url;
        }

        return $this->rewrite_urls($url);
    }

    /**
     * Rewrite every uploads image URL found in $text.
     *
     * Forward (default): .jpg/.jpeg/.png -> .webp when the .webp sibling
     * exists. Reverse: .webp -> .jpg/.jpeg/.png when that original exists.
     *
     * Matches absolute, protocol-relative and root-relative URLs, plus the
     * JSON-escaped form (https:\/\/...) found in block comments and Divi 5
     * data. File checks use the uploads base directory plus the URL path
     * after it, so it makes no difference how uploads are organized into
     * folders. Query strings and fragments are preserved.
     *
     * @param string $text Text containing URLs
     * @param bool $reverse Map .webp back to the original format
     * @return string
     */
    public function rewrite_urls(string $text, bool $reverse = false): string
    {
        $pattern = $this->get_url_pattern($reverse);
        if ($pattern === "") {
            return $text;
        }

        $upload_dir = wp_get_upload_dir();
        $basedir = rtrim($upload_dir["basedir"], "/\\");

        $out = preg_replace_callback(
            $pattern,
            function ($m) use ($basedir, $reverse) {
                $rel = rawurldecode(str_replace("\\/", "/", $m[1]));
                if (strpos($rel, "..") !== false) {
                    return $m[0];
                }
                $stem = $basedir . "/" . ltrim(substr($rel, 0, -strlen($m[2])), "/");
                $base = substr($m[0], 0, -strlen($m[2]));

                if (!$reverse) {
                    $webp = $this->existing_webp_for($stem . $m[2]);
                    if ($webp === null) {
                        return $m[0];
                    }
                    return $webp === $stem . "webp" ? $base . "webp" : $m[0] . ".webp";
                }
                // photo.png.webp (see webp_path_for()) -> photo.png
                if (
                    preg_match('/\.(jpe?g|png)\.$/i', $stem) &&
                    $this->path_exists(substr($stem, 0, -1))
                ) {
                    return substr($base, 0, -1);
                }
                foreach (self::RASTER_EXTENSIONS as $candidate) {
                    if ($this->path_exists($stem . $candidate)) {
                        return $base . $candidate;
                    }
                }
                return $m[0];
            },
            $text,
        );

        return is_string($out) ? $out : $text;
    }

    /**
     * Build (and cache) the regex that finds uploads image URLs.
     *
     * @param bool $reverse Match .webp instead of .jpg/.jpeg/.png
     * @return string Regex, or "" if the uploads URL can't be parsed
     */
    private function get_url_pattern(bool $reverse): string
    {
        $key = $reverse ? "webp" : "raster";
        if (isset($this->url_patterns[$key])) {
            return $this->url_patterns[$key];
        }

        $upload_dir = wp_get_upload_dir();
        $parts = wp_parse_url($upload_dir["baseurl"]);
        if (empty($parts["host"]) || !isset($parts["path"])) {
            return $this->url_patterns[$key] = "";
        }

        // Allow an escaped slash (\/) anywhere a slash can appear.
        $slash = static function (string $s): string {
            return str_replace("/", "\\\\?/", preg_quote($s, "#"));
        };

        $host = $parts["host"] . (isset($parts["port"]) ? ":" . $parts["port"] : "");
        $prefix =
            "(?:(?:https?:)?\\\\?/\\\\?/" . preg_quote($host, "#") . ")?" .
            $slash(rtrim($parts["path"], "/"));

        $ext = $reverse ? "webp" : "jpe?g|png";

        // (?<![\w.-]) stops a root-relative path from matching the tail of
        // somebody else's host. The URL body excludes whitespace, quotes,
        // brackets, commas and bare backslashes.
        return $this->url_patterns[$key] =
            "#(?<![\\w.\\-])" . $prefix .
            "((?:[^\\s\"'<>()\\\\,]|\\\\/)+?\\.(" . $ext . "))" .
            "(?=\$|[\\s\"'<>()\\\\,?\\#&])#i";
    }

    /**
     * Cached file_exists().
     *
     * @param string $path Absolute path
     * @return bool
     */
    private function path_exists(string $path): bool
    {
        if (!isset($this->exists_cache[$path])) {
            // A 0-byte file (a failed write) must never count as existing.
            $this->exists_cache[$path] = is_file($path) && filesize($path) > 0;
        }
        return $this->exists_cache[$path];
    }

    // ─────────────────────────────────────────────────────────────
    // File operations
    // ─────────────────────────────────────────────────────────────

    /**
     * Absolute path of the .webp sibling for a PNG/JPG path.
     *
     * Normally photo.jpg -> photo.webp. When that name can't be this file's
     * alone (there is also a photo.png, or photo.webp is an image somebody
     * uploaded), the full name is kept: photo.jpg -> photo.jpg.webp. Once
     * that file exists it stays the answer, even after the other image is
     * gone, because photo.webp may still hold the other image's picture.
     *
     * @param string $path Absolute path to a PNG/JPG
     * @return string|null Null when $path isn't a PNG/JPG
     */
    public function webp_path_for(string $path): ?string
    {
        $short = preg_replace('/\.(jpe?g|png)$/i', ".webp", $path);
        if (!is_string($short) || $short === $path) {
            return null;
        }
        $full = $path . ".webp";
        if (
            $this->webp_exists($full) ||
            $this->has_name_clash($path) ||
            $this->is_webp_attachment($short)
        ) {
            return $full;
        }
        return $short;
    }

    /**
     * The .webp file to serve for a PNG/JPG, or null if there is none.
     * File checks only (no database), so it is safe to run for every image
     * on a page.
     *
     * @param string $path Absolute path to a PNG/JPG
     * @return string|null
     */
    private function existing_webp_for(string $path): ?string
    {
        $short = preg_replace('/\.(jpe?g|png)$/i', ".webp", $path);
        if (!is_string($short) || $short === $path) {
            return null;
        }
        if ($this->path_exists($path . ".webp")) {
            return $path . ".webp";
        }
        // On a clash, photo.webp could hold either picture: serve the
        // original until this file has a WebP copy of its own.
        return $this->path_exists($short) && !$this->has_name_clash($path) ? $short : null;
    }

    /**
     * Is there another PNG/JPG with the same name but a different extension
     * next to this one? False when $path itself is gone.
     *
     * @param string $path Absolute path to a PNG/JPG
     * @return bool
     */
    private function has_name_clash(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $stem = substr($path, 0, -strlen($ext));
        foreach (self::RASTER_EXTENSIONS as $other) {
            if ($other === $ext || !is_file($stem . $other)) {
                continue;
            }
            // Where file names ignore case, photo.JPG is photo.jpg itself.
            if (
                strcasecmp($other, $ext) === 0 &&
                fileinode($stem . $other) === fileinode($path)
            ) {
                continue;
            }
            return true;
        }
        return false;
    }

    /**
     * Does this .webp belong to a WebP image in the Media Library (the file
     * itself, or one of its sizes)?
     *
     * @param string $webp Absolute path to a .webp
     * @return bool
     */
    private function is_webp_attachment(string $webp): bool
    {
        $basedir = trailingslashit(wp_get_upload_dir()["basedir"]);
        if (strpos($webp, $basedir) !== 0) {
            return false;
        }

        if ($this->webp_attachments === null) {
            global $wpdb;
            $files = $wpdb->get_col(
                "SELECT meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wp_attached_file' AND meta_value LIKE '%.webp'",
            );
            $this->webp_attachments = array_fill_keys((array) $files, true);
        }

        $rel = substr($webp, strlen($basedir));
        if (isset($this->webp_attachments[$rel])) {
            return true;
        }
        $parent = preg_replace('/-\d+x\d+\.webp$/', "", $rel);
        if ($parent === $rel) {
            return false;
        }
        foreach ([".webp", "-scaled.webp", "-rotated.webp"] as $suffix) {
            if (isset($this->webp_attachments[$parent . $suffix])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Record that an attachment now uses a .webp as its own file, so later
     * images in the same request don't treat that file as theirs.
     *
     * @param string $rel Path relative to uploads
     * @return void
     */
    public function add_webp_attachment(string $rel): void
    {
        if ($this->webp_attachments !== null) {
            $this->webp_attachments[$rel] = true;
        }
    }

    /**
     * Give an upload a different name when an image with the same name but
     * another extension is already there: photo.png becomes photo-1.png if
     * the folder has a photo.jpg.
     *
     * @param string $filename Name WordPress picked
     * @param string $ext Extension with its dot
     * @param string $dir Upload folder
     * @return string
     */
    public function avoid_name_clash($filename, $ext, $dir)
    {
        if (
            !is_string($filename) ||
            !preg_match('/^(.+)\.(jpe?g|png|webp)$/i', $filename, $m)
        ) {
            return $filename;
        }

        $dir = trailingslashit((string) $dir);
        $stem = $m[1];
        for ($n = 1; $this->image_name_taken($dir . $stem, $m[2]); $n++) {
            $stem = $m[1] . "-" . $n;
        }
        return $stem . "." . $m[2];
    }

    /**
     * @param string $stem Absolute path without the extension
     * @param string $ext Extension of the new file
     * @return bool
     */
    private function image_name_taken(string $stem, string $ext): bool
    {
        if (file_exists($stem . "." . $ext)) {
            return true;
        }
        foreach (self::RASTER_EXTENSIONS as $other) {
            if (file_exists($stem . "." . $other)) {
                return true;
            }
        }
        // A leftover .webp copy of a deleted image doesn't count.
        return $this->is_webp_attachment($stem . ".webp");
    }

    /**
     * Is there a usable (non-empty) file at $path?
     *
     * @param string $path Absolute path, typically a .webp
     * @return bool
     */
    public function webp_exists(string $path): bool
    {
        return is_file($path) && filesize($path) > 0;
    }

    /**
     * Proportionally shrink an image in place if it is wider than $max.
     * Never upscales. Applies the EXIF orientation first so phone photos
     * don't end up sideways once the metadata is dropped.
     *
     * @param string $path Absolute path to a PNG/JPG
     * @param int $max Max width in px
     * @return bool True if the file was resized
     */
    public function resize_file(string $path, int $max): bool
    {
        $info = @getimagesize($path);
        if (!$info || (int) $info[0] <= $max) {
            return false;
        }

        // A PNG that is only a little too wide can come out larger after
        // scaling (smooth, mostly-transparent images compress very well at
        // full size). In that case keep the original — a slightly large
        // file beats a bigger one. Genuinely oversized images are always
        // resized.
        $is_png = (bool) preg_match('/\.png$/i', $path);
        $guard = $is_png && (int) $info[0] <= (int) ceil($max * 1.5);

        if ($this->needs_own_gd_png($path)) {
            return $this->rewrite_png_with_gd($path, $max, $guard);
        }

        $editor = wp_get_image_editor($path);
        if (is_wp_error($editor)) {
            error_log("[CDG Core WebP] Resize failed for $path: " . $editor->get_error_message());
            return false;
        }

        if (method_exists($editor, "maybe_exif_rotate")) {
            $editor->maybe_exif_rotate();
        }
        $editor->set_quality($this->get_quality());

        // Height is null so the editor scales proportionally.
        $resized = $editor->resize($max, null, false);
        if (is_wp_error($resized)) {
            error_log("[CDG Core WebP] Resize failed for $path: " . $resized->get_error_message());
            return false;
        }

        return $this->save_editor($editor, $path, $guard);
    }

    /**
     * Re-encode an image in place at the given quality. The original is
     * only replaced when the result is actually smaller, so PNGs that
     * can't shrink are left untouched.
     *
     * Note: re-encoding drops embedded metadata (EXIF, camera data) from
     * the file. Whether an embedded colour profile survives depends on
     * the image library in use, so photos with unusual profiles can shift
     * colour slightly.
     *
     * @param string $path Absolute path to a PNG/JPG
     * @param int $quality 1-100
     * @return bool True on success (including "nothing to gain")
     */
    public function compress_file(string $path, int $quality): bool
    {
        if ($this->needs_own_gd_png($path)) {
            $ok = $this->rewrite_png_with_gd($path, 0, true);
        } else {
            $editor = wp_get_image_editor($path);
            if (is_wp_error($editor)) {
                error_log("[CDG Core WebP] Compress failed for $path: " . $editor->get_error_message());
                return false;
            }

            $editor->set_quality($quality);
            $ok = $this->save_editor($editor, $path, true);
        }

        // Keep the WebP sibling's mtime in step so a later bulk run does
        // not regenerate it from the already-compressed original.
        $webp = $this->webp_path_for($path);
        if ($ok && $webp !== null && $this->webp_exists($webp)) {
            @touch($webp, (int) filemtime($path));
        }

        return $ok;
    }

    /**
     * Save an editor's image over $path via a temp file.
     *
     * @param WP_Image_Editor $editor Loaded editor
     * @param string $path Destination (also the source)
     * @param bool $only_if_smaller Discard the result if it isn't smaller
     * @return bool
     */
    private function save_editor($editor, string $path, bool $only_if_smaller): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $tmp = dirname($path) . "/" . wp_basename($path, ".$ext") . "-cdgtmp." . $ext;

        $saved = $editor->save($tmp);
        if (is_wp_error($saved) || empty($saved["path"]) || !file_exists($saved["path"])) {
            error_log("[CDG Core WebP] Could not write temp file for $path");
            return false;
        }

        return $this->replace_with_temp($saved["path"], $path, $only_if_smaller);
    }

    /**
     * Swap a freshly written temp file in over $path, unless it is not
     * smaller (when asked) or it lost the original's transparency. In
     * both of those cases the original is kept and the temp file removed.
     *
     * @param string $tmp_path Temp file written next to $path
     * @param string $path Destination (also the source)
     * @param bool $only_if_smaller Discard the result if it isn't smaller
     * @return bool True if $path is now in a good state
     */
    private function replace_with_temp(string $tmp_path, string $path, bool $only_if_smaller): bool
    {
        clearstatcache(true, $tmp_path);
        if ($only_if_smaller && filesize($tmp_path) >= filesize($path)) {
            @unlink($tmp_path);
            return true;
        }

        // Never let a re-encode turn a transparent PNG opaque: that would
        // overwrite the only copy of the image with a broken one.
        if (
            $this->png_transparency($path) !== null &&
            $this->png_transparency($tmp_path) === null
        ) {
            @unlink($tmp_path);
            error_log("[CDG Core WebP] Kept original $path: re-encoding dropped its transparency");
            return true;
        }

        if (!@rename($tmp_path, $path)) {
            @unlink($tmp_path);
            return false;
        }
        clearstatcache(true, $path);
        unset($this->exists_cache[$path]);
        return true;
    }

    /**
     * Resize and/or re-save a PNG in place with GD directly, keeping its
     * transparency. Used instead of WordPress's GD editor for colour-key
     * PNGs, whose transparency that editor silently drops.
     *
     * @param string $path Absolute path to a PNG
     * @param int $max Max width in px; 0 to keep the size
     * @param bool $only_if_smaller Discard the result if it isn't smaller
     * @return bool True if $path is now in a good state
     */
    private function rewrite_png_with_gd(string $path, int $max, bool $only_if_smaller): bool
    {
        $img = $this->gd_load_png($path);
        if ($img === null) {
            error_log("[CDG Core WebP] Could not load $path with GD");
            return false;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if ($max > 0 && $w > $max) {
            $nh = max(1, (int) round($h * $max / $w));
            $dst = wp_imagecreatetruecolor($max, $nh);
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $max, $nh, $w, $h);
            $img = $dst;
        }

        $tmp = dirname($path) . "/" . wp_basename($path, "." . pathinfo($path, PATHINFO_EXTENSION)) . "-cdgtmp.png";
        if (!@imagepng($img, $tmp, 9) || !$this->webp_exists($tmp)) {
            @unlink($tmp);
            error_log("[CDG Core WebP] Could not write temp file for $path");
            return false;
        }

        return $this->replace_with_temp($tmp, $path, $only_if_smaller);
    }

    /**
     * Convert a file on disk to WebP, writing a sibling.
     *
     * If the input is `photo.jpg`, writes `photo.webp` next to it (or
     * `photo.jpg.webp` on a name clash, see webp_path_for()). Original
     * is never touched. If conversion fails for any reason, the original
     * is left intact and an error is logged — this code path must not be
     * destructive.
     *
     * Uses WordPress's own image editor (so EXIF orientation, alpha and
     * the Imagick-vs-GD choice behave exactly like core), with a direct GD
     * fallback for the cases the GD editor can't handle (palette and
     * colour-key PNGs).
     *
     * PNGs whose lossy WebP comes out no smaller than the PNG itself
     * (logos, icons, flat graphics on a transparent background) are also
     * encoded losslessly, and the smaller WebP wins. Lossless also avoids
     * the colour fringing lossy WebP puts around hard transparent edges.
     *
     * @param string $path Absolute filesystem path to a PNG/JPG file
     * @param int $quality 1-100
     * @return bool True if a WebP file now exists for this image
     */
    public function convert_file(string $path, int $quality): bool
    {
        if (!file_exists($path) || !$this->should_convert($path)) {
            return false;
        }

        $webp_path = $this->webp_path_for($path);
        if ($webp_path === null) {
            return false;
        }

        // Don't reconvert a newer-or-equal WebP that already exists.
        if (
            $this->webp_exists($webp_path) &&
            filemtime($webp_path) >= filemtime($path)
        ) {
            return true;
        }

        if (self::detect_engine() === null) {
            return false;
        }

        $tmp = dirname($webp_path) . "/" . wp_basename($webp_path, ".webp") . "-cdgtmp.webp";
        // WordPress's GD editor "succeeds" on palette PNGs while writing a
        // 0-byte file, and turns colour-key transparency opaque, so send
        // those straight to our own GD routine.
        $ok = false;
        if (!$this->needs_own_gd_png($path)) {
            $ok = $this->convert_with_editor($path, $tmp, $quality);
        }
        if (!$ok && function_exists("imagewebp")) {
            @unlink($tmp);
            $ok = $this->convert_with_gd($path, $tmp, $quality);
        }

        if ($ok) {
            $this->maybe_use_lossless($path, $tmp);
        }

        if ($ok && $this->webp_exists($tmp) && @rename($tmp, $webp_path)) {
            clearstatcache(true, $webp_path);
            unset($this->exists_cache[$webp_path]);
            return true;
        }

        @unlink($tmp);
        error_log("[CDG Core WebP] Failed to convert $path");
        return false;
    }

    /**
     * Convert with the WordPress image editor.
     *
     * @param string $src Source file path
     * @param string $dst Destination file path (.webp)
     * @param int $quality 1-100
     * @return bool
     */
    private function convert_with_editor(string $src, string $dst, int $quality): bool
    {
        $editor = wp_get_image_editor($src);
        if (is_wp_error($editor)) {
            return false;
        }
        if (method_exists($editor, "maybe_exif_rotate")) {
            $editor->maybe_exif_rotate();
        }
        $editor->set_quality($quality);

        // Changing format makes WordPress reset the editor's quality to the
        // `wp_editor_set_quality` default (see WP_Image_Editor::
        // get_output_format()), discarding set_quality() above. Pin the
        // WebP quality to ours for the duration of this save.
        $pin = static function ($q, $mime) use ($quality) {
            return $mime === "image/webp" ? $quality : $q;
        };
        add_filter("wp_editor_set_quality", $pin, PHP_INT_MAX, 2);
        try {
            $saved = @$editor->save($dst, "image/webp");
        } finally {
            remove_filter("wp_editor_set_quality", $pin, PHP_INT_MAX);
        }

        return !is_wp_error($saved) && !empty($saved["path"]) &&
            $this->webp_exists($saved["path"]) &&
            ($saved["path"] === $dst || @rename($saved["path"], $dst));
    }

    /**
     * How a PNG declares transparency, read from its header chunks.
     *
     * - "alpha":   an alpha channel (RGBA or grey + alpha)
     * - "palette": an indexed PNG with a tRNS chunk
     * - "key":     an RGB or grey PNG whose tRNS chunk marks one colour as
     *              transparent (common output of PNG optimisers)
     *
     * @param string $path Absolute path
     * @return string|null Null for non-PNGs and opaque PNGs
     */
    private function png_transparency(string $path): ?string
    {
        if (!preg_match('/\.png$/i', $path)) {
            return null;
        }
        $fh = @fopen($path, "rb");
        if (!$fh) {
            return null;
        }
        $type = null;
        if (fread($fh, 8) === "\x89PNG\r\n\x1a\n") {
            $color = -1;
            // tRNS must come before the first IDAT, so stop there.
            while (($head = fread($fh, 8)) !== false && strlen($head) === 8) {
                $len = unpack("N", substr($head, 0, 4))[1];
                $name = substr($head, 4, 4);
                if ($name === "IHDR") {
                    $ihdr = fread($fh, $len);
                    $color = strlen((string) $ihdr) >= 10 ? ord($ihdr[9]) : -1;
                    if ($color === 4 || $color === 6) {
                        $type = "alpha";
                        break;
                    }
                    fseek($fh, 4, SEEK_CUR);
                    continue;
                }
                if ($name === "tRNS") {
                    $type = $color === 3 ? "palette" : ($color === 0 || $color === 2 ? "key" : null);
                    break;
                }
                if ($name === "IDAT" || $name === "IEND" || $len > 0x7fffffff) {
                    break;
                }
                fseek($fh, $len + 4, SEEK_CUR);
            }
        }
        fclose($fh);
        return $type;
    }

    /**
     * Should this PNG bypass WordPress's image editor for our own GD code?
     *
     * Only on GD servers, and only for PNGs the GD editor mishandles:
     * palette PNGs (it writes a 0-byte WebP) and colour-key PNGs (it reads
     * the transparent colour as a flag that imagewebp() and its own PNG
     * re-save both ignore, so the hidden colour shows up). Imagick reads
     * both correctly.
     *
     * @param string $path Absolute path
     * @return bool
     */
    private function needs_own_gd_png(string $path): bool
    {
        if (self::detect_engine() !== "gd" || !function_exists("imagecreatefromstring")) {
            return false;
        }
        if ($this->png_transparency($path) === "key") {
            return true;
        }
        $h = @file_get_contents($path, false, null, 0, 26);
        return is_string($h) && strlen($h) === 26 &&
            strncmp($h, "\x89PNG", 4) === 0 && ord($h[25]) === 3;
    }

    /**
     * Load a PNG with GD as a true-colour image with real per-pixel alpha.
     *
     * GD keeps palette and colour-key transparency as a "transparent
     * colour" flag that imagewebp(), imagepng() of a true-colour image
     * and imagecopyresampled() all ignore. This turns it into alpha.
     *
     * @param string $path Absolute path to a PNG
     * @return \GdImage|resource|null
     */
    private function gd_load_png(string $path)
    {
        $bytes = @file_get_contents($path);
        $img = $bytes === false ? false : @imagecreatefromstring($bytes);
        if ($img === false) {
            return null;
        }

        // Palette -> true colour carries the transparent index over as alpha.
        if (!imageistruecolor($img) && function_exists("imagepalettetotruecolor")) {
            imagepalettetotruecolor($img);
        }

        // True colour with a colour key: imagecopy() skips pixels of the
        // source's transparent colour, so copying onto a fully transparent
        // canvas leaves exactly those pixels clear.
        if (imageistruecolor($img) && imagecolortransparent($img) >= 0) {
            $w = imagesx($img);
            $h = imagesy($img);
            $canvas = imagecreatetruecolor($w, $h);
            imagealphablending($canvas, false);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
            $img = $canvas;
        }

        imagealphablending($img, false);
        imagesavealpha($img, true);
        return $img;
    }

    /**
     * For a PNG whose lossy WebP is no smaller than the PNG, try a
     * lossless WebP and keep it in $tmp if it is smaller than the lossy
     * one. Needs GD with lossless WebP (PHP 8.1+); otherwise a no-op.
     *
     * @param string $src Source PNG path
     * @param string $tmp The lossy WebP just written; may be replaced
     * @return void
     */
    private function maybe_use_lossless(string $src, string $tmp): void
    {
        if (
            !preg_match('/\.png$/i', $src) ||
            !defined("IMG_WEBP_LOSSLESS") ||
            !function_exists("imagewebp")
        ) {
            return;
        }
        clearstatcache(true, $tmp);
        $lossy = (int) filesize($tmp);
        if ($lossy < (int) filesize($src)) {
            return;
        }

        $alt = substr($tmp, 0, -5) . "-ll.webp";
        if (
            $this->convert_with_gd($src, $alt, IMG_WEBP_LOSSLESS) &&
            (int) filesize($alt) < $lossy &&
            @rename($alt, $tmp)
        ) {
            clearstatcache(true, $tmp);
            return;
        }
        @unlink($alt);
    }

    /**
     * Convert with GD directly.
     *
     * @param string $src Source file path
     * @param string $dst Destination file path
     * @param int $quality Quality 1-100, or IMG_WEBP_LOSSLESS
     * @return bool
     */
    private function convert_with_gd(string $src, string $dst, int $quality): bool
    {
        if (!function_exists("imagecreatefromstring")) {
            return false;
        }

        if (preg_match('/\.png$/i', $src)) {
            $img = $this->gd_load_png($src);
            if ($img === null) {
                return false;
            }
        } else {
            $bytes = @file_get_contents($src);
            $img = $bytes === false ? false : @imagecreatefromstring($bytes);
            if ($img === false) {
                return false;
            }
            if (!imageistruecolor($img) && function_exists("imagepalettetotruecolor")) {
                imagepalettetotruecolor($img);
            }

            // Apply EXIF orientation, which WebP can't carry.
            if (function_exists("exif_read_data")) {
                $exif = @exif_read_data($src);
                $orientation = (int) ($exif["Orientation"] ?? 1);
                $angles = [3 => 180, 6 => -90, 8 => 90];
                if (isset($angles[$orientation])) {
                    $rotated = imagerotate($img, $angles[$orientation], 0);
                    if ($rotated !== false) {
                        $img = $rotated;
                    }
                }
            }
            // Flatten onto white (JPEGs have no alpha, but be safe).
            $w = imagesx($img);
            $h = imagesy($img);
            $canvas = imagecreatetruecolor($w, $h);
            imagefilledrectangle($canvas, 0, 0, $w, $h, imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
            $img = $canvas;
        }

        $ok = @imagewebp($img, $dst, $quality);
        clearstatcache(true, $dst);

        return (bool) $ok && $this->webp_exists($dst);
    }

    /**
     * Check whether a path is a candidate for conversion.
     *
     * @param string $path Absolute path
     * @return bool
     */
    public function should_convert(string $path): bool
    {
        if (empty($path) || !file_exists($path)) {
            return false;
        }

        return (bool) preg_match('/\.(jpe?g|png)$/i', $path);
    }

    // ─────────────────────────────────────────────────────────────
    // Capability detection
    // ─────────────────────────────────────────────────────────────

    /**
     * Which engine WordPress will use to write WebP.
     *
     * Asks WordPress itself, which only picks Imagick if it really has
     * the WebP delegate (the bare Imagick class is not proof of that) and
     * otherwise falls back to GD's imagewebp().
     *
     * @return string|null "imagick", "gd", or null if neither can write WebP
     */
    private static function detect_engine(): ?string
    {
        if (!function_exists("_wp_image_editor_choose")) {
            return function_exists("imagewebp") ? "gd" : null;
        }
        $class = _wp_image_editor_choose(["mime_type" => "image/webp"]);
        if (!$class) {
            return null;
        }
        return stripos((string) $class, "imagick") !== false ? "imagick" : "gd";
    }

    /**
     * Pick the best available converter.
     *
     * @return string|null "imagick", "gd", or null if neither is usable
     */
    public function get_converter(): ?string
    {
        return self::detect_engine();
    }

    /**
     * Is WebP conversion supported on this server?
     *
     * @return bool
     */
    public static function is_supported(): bool
    {
        return self::detect_engine() !== null;
    }

    /**
     * Show an admin notice if the server can't convert images.
     *
     * @return void
     */
    public function maybe_show_converter_missing_notice(): void
    {
        if (!$this->mode_converts() || $this->get_converter() !== null) {
            return;
        }
        if (!current_user_can("manage_options")) {
            return;
        }
        $user_id = get_current_user_id();
        if (get_user_meta($user_id, "cdg_webp_converter_notice_dismissed", true)) {
            return;
        }
        echo '<div class="notice notice-error is-dismissible cdg-webp-converter-notice">';
        echo "<p>";
        echo wp_kses(
            __(
                "<strong>CDG Core &mdash; WebP conversion is enabled</strong> but this server has neither Imagick (with WebP support) nor the GD <code>imagewebp()</code> function. Install one of them, or disable the WebP feature.",
                "cdg-core",
            ),
            ["strong" => [], "code" => []],
        );
        echo "</p></div>";
    }
}
