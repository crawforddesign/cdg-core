<?php
/**
 * Admin Class
 *
 * Handles the settings page and admin functionality.
 *
 * @package CDG_Core
 * @since 1.0.0
 */

declare(strict_types=1);

class CDG_Core_Admin
{
  private CDG_Core $plugin;

  public function __construct(CDG_Core $plugin)
  {
    $this->plugin = $plugin;
    add_action("admin_menu", [$this, "redirect_legacy_urls"], 1);
    add_action("admin_menu", [$this, "add_admin_menu"], 9);
    add_action("admin_enqueue_scripts", [$this, "enqueue_assets"]);
    add_action("wp_ajax_cdg_core_settings_index", [$this, "ajax_settings_index"]);

    $this->overview = new CDG_Core_Overview($plugin);
    add_action("admin_init", [$this, "handle_form_submission"]);
    add_action("wp_ajax_cdg_core_user_search", [$this, "ajax_user_search"]);
  }

  /**
   * Endpoint for the Visibility Rules user picker. Returns up to 10 users
   * whose display_name or user_email matches the query, as {id, label} rows.
   * Manage-options-only, nonce-protected.
   */
  public function ajax_user_search(): void
  {
    check_ajax_referer("cdg_core_user_search", "nonce");

    if (!current_user_can("manage_options")) {
      wp_send_json_error("permission_denied", 403);
    }

    $q = sanitize_text_field(wp_unslash((string) ($_GET["q"] ?? "")));
    if (strlen($q) < 2) {
      wp_send_json_success([]);
    }

    $users = get_users([
      "search"         => "*" . $q . "*",
      "search_columns" => ["user_login", "user_email", "display_name"],
      "number"         => 10,
      "orderby"        => "display_name",
      "fields"         => ["ID", "display_name", "user_email"],
    ]);

    $rows = [];
    foreach ($users as $u) {
      $rows[] = [
        "id"    => (int) $u->ID,
        "label" => sprintf("%s (%s)", $u->display_name, $u->user_email),
      ];
    }
    wp_send_json_success($rows);
  }

  public const MENU_SLUG = "cdg-core";
  public const SETTINGS_SLUG = "cdg-core-settings";

  /**
   * Every Core admin screen (all under the top-level Core menu). They all
   * get the shared design system.
   */
  public const CORE_PAGES = [
    "cdg-core",
    "cdg-core-settings",
    "cdg-redirects",
    "cdg-autoload-options",
    "cdg-security-audit",
  ];

  /** Core screens that sit under Tools, so they stay reachable when the Core menu is hidden. */
  private const TOOLS_PAGES = ["cdg-redirects"];

  /**
   * Settings sections, in nav order, grouped. `parts` are the save groups
   * a section owns (see sanitize_group()); saving a section only touches
   * those fields, so a setting is never reset by saving another section.
   */
  private const SECTIONS = [
    "site_access"   => ["label" => "Site Access", "group" => "Site", "parts" => ["site_access"]],
    "content"       => ["label" => "Content Types", "group" => "Site", "parts" => ["content_types"]],
    "documentation" => ["label" => "Documentation", "group" => "Site", "parts" => ["documentation"]],
    "speed"         => ["label" => "Speed & Database", "group" => "Performance", "parts" => ["speed", "head_cleanup"]],
    "media"         => ["label" => "Images", "group" => "Performance", "parts" => ["images"]],
    "security"      => ["label" => "Hardening", "group" => "Security", "parts" => ["hardening", "uploads"]],
    "roles"         => ["label" => "Roles & Access", "group" => "Security", "parts" => ["roles"]],
    "branding"      => ["label" => "Branding & Login", "group" => "Admin", "parts" => ["login", "branding"]],
    "dashboard"     => ["label" => "Dashboard", "group" => "Admin", "parts" => ["cpt_widgets", "dashboard_widgets"]],
    "sidebar"       => ["label" => "Admin Menu", "group" => "Admin", "parts" => ["sidebar"]],
    "columns"       => ["label" => "List Columns", "group" => "Admin", "parts" => ["columns"]],
    "notices"       => ["label" => "Notices", "group" => "Admin", "parts" => ["notices"]],
    "snippets"      => ["label" => "Code Snippets", "group" => "Developer", "parts" => ["snippets"]],
    "guide"         => ["label" => "Guide & Help", "group" => "", "parts" => []],
  ];

  /**
   * Sections that need more than manage_options. The Manager role has
   * manage_options, and either of these would let it make itself an
   * Administrator (set the Agency Email, or run PHP).
   */
  private const SECTION_CAPS = [
    "roles"    => "promote_users",
    "snippets" => "activate_plugins",
  ];

  private static function can_edit_section(string $section): bool
  {
    return current_user_can("manage_options") &&
      current_user_can(self::SECTION_CAPS[$section] ?? "manage_options");
  }

  /** Old ?tab= values (bookmarks, links in notices) => new section. */
  private const LEGACY_TABS = [
    "features"    => "dashboard",
    "cleanup"     => "content",
    "performance" => "speed",
    "admin"       => "branding",
  ];

  private CDG_Core_Overview $overview;

  public static function resolve_section(string $id): string
  {
    $id = sanitize_key($id);
    $id = self::LEGACY_TABS[$id] ?? $id;
    return isset(self::SECTIONS[$id]) ? $id : "site_access";
  }

  /**
   * URL of a Core admin page: tools.php for TOOLS_PAGES, admin.php for the rest.
   *
   * @param array<string, string|int> $args
   */
  public static function page_url(string $page, array $args = []): string
  {
    $base = in_array($page, self::TOOLS_PAGES, true) ? "tools.php" : "admin.php";
    return add_query_arg(array_merge(["page" => $page], $args), admin_url($base));
  }

  /**
   * @param array<string, string|int> $args
   */
  public static function settings_url(string $section = "", array $args = []): string
  {
    if ($section !== "") {
      $args = array_merge(["section" => self::resolve_section($section)], $args);
    }
    return self::page_url(self::SETTINGS_SLUG, $args);
  }

  /**
   * The shared page header used by every Core screen: logo, title and an
   * optional right-hand slot (trusted HTML).
   */
  public static function page_header(string $title, string $right = "", string $badge = ""): void
  {
    echo '<div class="cdg-page-header"><div class="cdg-page-title">';
    echo self::logo_svg(26); // phpcs:ignore WordPress.Security.EscapeOutput
    echo "<h1>" . esc_html($title) . "</h1>";
    if ($badge !== "") {
      echo '<span class="cdg-badge">' . esc_html($badge) . "</span>";
    }
    echo "</div>";
    if ($right !== "") {
      echo '<div class="cdg-page-actions">' . $right . "</div>"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
    echo '</div><hr class="wp-header-end" style="display:none">';
  }

  public static function logo_svg(int $size = 26, string $fill = "#f34f27"): string
  {
    $f = esc_attr($fill);
    $out = '<svg height="' . $size . '" width="' . $size . '" viewBox="0 0 609.72 609.72" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false" style="flex-shrink:0;display:block;">';
    foreach (self::LOGO_PATHS as $d) {
      $out .= '<path fill="' . $f . '" d="' . $d . '"/>';
    }
    return $out . "</svg>";
  }

  private const LOGO_PATHS = [
    "M305.06,379.87c-2.37,0-4.37-1.71-4.94-4.01-1.84-7.32-5.32-15.1-10.49-23.34-6.12-9.9-14.84-19.08-26.18-27.54-9.85-7.45-19.71-12.53-29.55-15.24-2.35-.64-4.05-2.71-4.05-5.13s1.65-4.42,3.94-5.07c9.66-2.76,18.95-7.24,27.91-13.44,10.3-7.16,18.89-15.76,25.79-25.79,6.12-8.93,10.3-17.77,12.59-26.5.59-2.29,2.61-3.97,4.96-3.97s4.43,1.72,5.02,4.04c1.31,5.24,3.37,10.6,6.15,16.08,3.52,6.77,8.01,13.28,13.48,19.53,5.6,6.12,11.85,11.66,18.76,16.61,9.01,6.39,18.18,10.89,27.51,13.48,2.29.63,3.94,2.67,3.94,5.04s-1.7,4.46-4.03,5.1c-5.91,1.62-11.98,4.23-18.23,7.83-7.55,4.43-14.6,9.7-21.11,15.82-6.51,5.99-11.85,12.31-16.02,18.95-5.17,8.26-8.67,16.1-10.49,23.52-.57,2.3-2.57,4.02-4.94,4.02Z",
    "M134.8,65.81l56.7,56.7c3.11,3.11,7.91,3.73,11.75,1.56,30.68-17.31,65.44-26.52,101.62-26.52,55.37,0,107.44,21.56,146.59,60.72,39.16,39.16,60.72,91.22,60.72,146.59,0,36.18-9.22,70.94-26.52,101.62-2.16,3.84-1.55,8.63,1.56,11.75l56.7,56.7c4.35,4.35,11.61,3.64,15.02-1.48,78.75-118.41,65.93-279.73-38.49-384.15C416.01-15.14,254.69-27.96,136.28,50.79c-5.13,3.41-5.83,10.67-1.48,15.02Z",
    "M418.22,487.21c-3.11-3.11-7.91-3.73-11.75-1.56-30.68,17.31-65.44,26.52-101.62,26.52-55.37,0-107.44-21.56-146.59-60.72-39.16-39.16-60.72-91.22-60.72-146.59,0-36.18,9.22-70.94,26.52-101.62,2.16-3.84,1.55-8.63-1.56-11.75l-56.7-56.7c-4.35-4.35-11.61-3.64-15.02,1.48C-27.96,254.69-15.14,416.01,89.28,520.43c104.42,104.42,265.74,117.24,384.15,38.49,5.13-3.41,5.83-10.67,1.48-15.02l-56.7-56.7Z",
  ];

  /**
   * Core used to live under Settings and Tools, and Redirects under Core.
   * Send old bookmarks and links to the current URLs. Runs on admin_menu (priority 1),
   * which fires before WordPress refuses an unregistered parent/page pair.
   */
  public function redirect_legacy_urls(): void
  {
    global $pagenow;
    if (empty($_GET["page"])) {
      return;
    }
    $page = sanitize_key(wp_unslash((string) $_GET["page"]));
    if (!in_array($page, self::CORE_PAGES, true)) {
      return;
    }
    $old_parents = in_array($page, self::TOOLS_PAGES, true)
      ? ["options-general.php", "admin.php"]
      : ["options-general.php", "tools.php"];
    if (!in_array($pagenow, $old_parents, true)) {
      return;
    }
    $args = [];
    foreach ($_GET as $k => $v) {
      if (is_string($v) && $k !== "page") {
        $args[sanitize_key((string) $k)] = sanitize_text_field(wp_unslash($v));
      }
    }
    if ($page === self::SETTINGS_SLUG && isset($args["tab"])) {
      $args["section"] = self::resolve_section($args["tab"]);
      unset($args["tab"]);
    }
    wp_safe_redirect(self::page_url($page, $args));
    exit();
  }

  public function add_admin_menu(): void
  {
    $icon = "data:image/svg+xml;base64," . base64_encode(self::logo_svg(20, "black")); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

    add_menu_page(
      __("Core", "cdg-core"),
      __("Core", "cdg-core"),
      "manage_options",
      self::MENU_SLUG,
      [$this->overview, "render_page"],
      $icon,
      81
    );
    add_submenu_page(
      self::MENU_SLUG,
      __("Core Overview", "cdg-core"),
      __("Overview", "cdg-core"),
      "manage_options",
      self::MENU_SLUG,
      [$this->overview, "render_page"],
      0
    );
    add_submenu_page(
      self::MENU_SLUG,
      __("Core Settings", "cdg-core"),
      __("Settings", "cdg-core"),
      "manage_options",
      self::SETTINGS_SLUG,
      [$this, "render_settings_page"],
      1
    );
  }

  /**
   * Screens that get the CDG Core design system. The settings page needs the
   * full bundle; the Documentation viewer and category archive are read-only
   * screens that use the same CSS but none of the settings-form JS, so they
   * take the stylesheet alone.
   */
  private const STYLED_HOOKS = [
    "tools_page_cdg-view-doc",
    "admin_page_cdg-doc-category",
  ];

  public function enqueue_assets(string $hook): void
  {
    $page = isset($_GET["page"]) ? sanitize_key(wp_unslash((string) $_GET["page"])) : "";
    if (!in_array($hook, self::STYLED_HOOKS, true) && !in_array($page, self::CORE_PAGES, true)) {
      return;
    }

    $is_settings_page = $page === self::SETTINGS_SLUG;

    $css_path = CDG_CORE_DIR . "admin/css/admin-style.css";
    $js_path = CDG_CORE_DIR . "admin/js/admin-script.js";

    if ($is_settings_page) {
      wp_enqueue_media();
    }

    if (file_exists($css_path)) {
      // Register with src=false so WP outputs only the inline <style>, no <link>.
      wp_register_style("cdg-core-admin", false);
      wp_enqueue_style("cdg-core-admin");
      wp_add_inline_style("cdg-core-admin", file_get_contents($css_path)); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }

    if ($is_settings_page && file_exists($js_path)) {
      // Same pattern for JS: register with src=false, then inject inline.
      wp_register_script("cdg-core-admin", false, [], false, true);
      wp_enqueue_script("cdg-core-admin");
      wp_add_inline_script("cdg-core-admin", file_get_contents($js_path)); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }
  }

  public function handle_form_submission(): void
  {
    if (isset($_POST["cdg_core_rebuild_roles"])) {
      $this->handle_rebuild_roles();
      return;
    }

    if (!isset($_POST["cdg_core_save_settings"])) {
      return;
    }

    if (
      !isset($_POST["cdg_core_nonce"]) ||
      !wp_verify_nonce($_POST["cdg_core_nonce"], "cdg_core_settings")
    ) {
      wp_die(__("Security check failed.", "cdg-core"));
    }

    if (!current_user_can("manage_options")) {
      wp_die(__("Permission denied.", "cdg-core"));
    }

    $tab = self::resolve_section((string) ($_POST["cdg_core_tab"] ?? ""));

    if (!self::can_edit_section($tab)) {
      wp_die(__("Permission denied.", "cdg-core"));
    }

    $settings = $this->sanitize_settings($_POST);
    $this->plugin->update_settings($settings);

    // Saving the snippets tab is the admin acting on any safe-mode event, so
    // the notice has done its job.
    if ($tab === "snippets") {
      delete_option(CDG_Core_Code_Snippets::NOTICE_OPTION);
    }

    // Pages cached before a password or maintenance change would otherwise
    // keep being served around it.
    if ($tab === "site_access") {
      CDG_Core_Site_Access::purge_page_cache();
    }

    $tabs_needing_flush = ["dashboard", "content"];
    if (in_array($tab, $tabs_needing_flush, true)) {
      flush_rewrite_rules();
    }

    $redirect_url = self::settings_url($tab, ["settings-updated" => "true"]);

    wp_safe_redirect($redirect_url);
    exit();
  }

  /**
   * Force Agency/Manager/Staff to be rebuilt from the current live
   * Administrator/Editor capability sets. Unlike the self-healing check on
   * `init` (which only fires if a role is missing entirely), this always
   * re-clones — so it picks up capabilities other plugins (e.g. Gravity
   * Forms) have added to Administrator since the roles were first created.
   *
   * @return void
   */
  private function handle_rebuild_roles(): void
  {
    if (
      !isset($_POST["cdg_core_nonce"]) ||
      !wp_verify_nonce($_POST["cdg_core_nonce"], "cdg_core_settings")
    ) {
      wp_die(__("Security check failed.", "cdg-core"));
    }

    if (!self::can_edit_section("roles")) {
      wp_die(__("Permission denied.", "cdg-core"));
    }

    CDG_Core_Roles::register_roles();

    $redirect_url = self::settings_url("roles", ["roles-rebuilt" => "true"]);

    wp_safe_redirect($redirect_url);
    exit();
  }

  private function sanitize_settings(array $input): array
  {
    $s = $this->plugin->get_settings();
    $section = self::resolve_section((string) ($input["cdg_core_tab"] ?? ""));

    foreach (self::SECTIONS[$section]["parts"] as $group) {
      $s = $this->sanitize_group($group, $input, $s);
    }

    return $s;
  }

  /**
   * Sanitize one save group's fields into $s. Checkboxes that are absent
   * mean "off", so a group must only ever be run when its section's form
   * was the one submitted.
   *
   * @param array<string, mixed> $input
   * @param array<string, mixed> $s
   * @return array<string, mixed>
   */
  private function sanitize_group(string $group, array $input, array $s): array
  {
    switch ($group) {
      case "cpt_widgets":
        $s["enable_cpt_widgets"] = !empty($input["enable_cpt_widgets"]);
        $s["cpt_module_style"] = sanitize_text_field(
          $input["cpt_module_style"] ?? "informative"
        );
        $s["selected_cpts"] = array_map(
          "sanitize_text_field",
          (array) ($input["selected_cpts"] ?? [])
        );
        $s["show_recent_posts"] = !empty($input["show_recent_posts"]);
        $s["recent_posts_limit"] = absint($input["recent_posts_limit"] ?? 3);
        break;

      case "documentation":
        $s["enable_documentation"] = !empty($input["enable_documentation"]);
        $s["show_documentation_widgets"] = !empty(
          $input["show_documentation_widgets"]
        );
        $s["documentation_module_style"] = sanitize_text_field(
          $input["documentation_module_style"] ?? "informative"
        );
        $s["documentation_widget_limit"] = absint(
          $input["documentation_widget_limit"] ?? 5
        );
        break;

      case "content_types":
        $s["disable_comments"] = !empty($input["disable_comments"]);
        $s["hide_divi_projects"] = !empty($input["hide_divi_projects"]);
        $s["hide_default_posts"] = !empty($input["hide_default_posts"]);

        $s["enable_post_rename"] = !empty($input["enable_post_rename"]);
        $s["post_rename_singular"] = sanitize_text_field(
          wp_unslash((string) ($input["post_rename_singular"] ?? "Post"))
        );
        $s["post_rename_plural"] = sanitize_text_field(
          wp_unslash((string) ($input["post_rename_plural"] ?? "Posts"))
        );
        $s["post_rename_icon"] = sanitize_html_class(
          preg_replace(
            "/^dashicons-/",
            "",
            (string) ($input["post_rename_icon"] ?? "admin-post")
          )
        );
        break;

      case "head_cleanup":
        $s["remove_wp_version"] = !empty($input["remove_wp_version"]);
        $s["remove_shortlink"] = !empty($input["remove_shortlink"]);
        $s["remove_adjacent_posts"] = !empty($input["remove_adjacent_posts"]);
        $s["remove_oembed_links"] = !empty($input["remove_oembed_links"]);
        $s["remove_rest_api_link"] = !empty($input["remove_rest_api_link"]);
        $s["disable_emojis"] = !empty($input["disable_emojis"]);
        break;

      case "dashboard_widgets":
        $s["remove_quick_draft"] = !empty($input["remove_quick_draft"]);
        $s["remove_wp_news"] = !empty($input["remove_wp_news"]);
        $s["remove_php_nag"] = !empty($input["remove_php_nag"]);
        $s["remove_browser_nag"] = !empty($input["remove_browser_nag"]);
        $s["remove_site_health"] = !empty($input["remove_site_health"]);
        $s["remove_welcome_panel"] = !empty($input["remove_welcome_panel"]);
        $s["remove_activity"] = !empty($input["remove_activity"]);
        $s["remove_at_a_glance"] = !empty($input["remove_at_a_glance"]);
        $s["hidden_dashboard_widgets"] = array_map(
          "sanitize_text_field",
          (array) ($input["hidden_dashboard_widgets"] ?? [])
        );
        break;

      case "hardening":
        $s["disable_xmlrpc"] = !empty($input["disable_xmlrpc"]);
        $s["block_dangerous_uploads"] = !empty(
          $input["block_dangerous_uploads"]
        );
        $s["remove_powered_by"] = !empty($input["remove_powered_by"]);
        $s["disable_code_editor"] = !empty($input["disable_code_editor"]);
        break;

      case "speed":
        $s["gutenberg_mode"] = sanitize_text_field(
          $input["gutenberg_mode"] ?? "optimize"
        );
        $s["optimize_search"] = !empty($input["optimize_search"]);
        $s["optimize_archives"] = !empty($input["optimize_archives"]);
        $s["post_revisions_mode"] = sanitize_text_field(
          $input["post_revisions_mode"] ?? "limited"
        );
        $s["post_revisions_limit"] = absint(
          $input["post_revisions_limit"] ?? 5
        );
        $s["cleanup_expired_transients"] = !empty(
          $input["cleanup_expired_transients"]
        );
        $s["remove_dns_prefetch"] = !empty($input["remove_dns_prefetch"]);
        $s["heartbeat_admin"] = sanitize_text_field(
          $input["heartbeat_admin"] ?? "default"
        );
        $s["heartbeat_frontend"] = sanitize_text_field(
          $input["heartbeat_frontend"] ?? "disable"
        );
        $s["heartbeat_exception_builder"] = !empty(
          $input["heartbeat_exception_builder"]
        );
        break;

      case "uploads":
        $s["enable_svg_uploads"] = !empty($input["enable_svg_uploads"]);
        $s["svg_admin_only"] = !empty($input["svg_admin_only"]);
        $s["enable_font_uploads"] = !empty($input["enable_font_uploads"]);
        $s["font_admin_only"] = !empty($input["font_admin_only"]);
        $s["enable_lottie_uploads"] = !empty($input["enable_lottie_uploads"]);
        $s["lottie_admin_only"] = !empty($input["lottie_admin_only"]);
        break;

      case "images":
        $s["enable_lazy_loading"] = !empty($input["enable_lazy_loading"]);
        $s["disabled_image_sizes"] = array_map(
          "sanitize_text_field",
          (array) ($input["disabled_image_sizes"] ?? [])
        );
        $s["remove_medium_large"] = !empty($input["remove_medium_large"]);
        $s["enable_webp"] = !empty($input["enable_webp"]);
        $mode = sanitize_text_field($input["webp_mode"] ?? "convert");
        $s["webp_mode"] = in_array($mode, ["convert", "compress", "both"], true)
          ? $mode
          : "convert";
        $s["webp_quality"] = max(1, min(100, absint($input["webp_quality"] ?? 80)));
        $s["webp_resize"] = !empty($input["webp_resize"]);
        $s["webp_max_width"] = max(320, min(10000, absint($input["webp_max_width"] ?? 2400)));
        $s["webp_backup_retention_days"] = max(7, min(90, absint($input["webp_backup_retention_days"] ?? 30)));
        break;

      case "site_access":
        // Live Site URL: keep scheme + host only.
        $live = esc_url_raw(trim(wp_unslash((string) ($input["live_site_url"] ?? ""))));
        $live_host = $live !== "" ? (string) wp_parse_url($live, PHP_URL_HOST) : "";
        $live_scheme = $live !== "" ? (string) wp_parse_url($live, PHP_URL_SCHEME) : "";
        $s["live_site_url"] = $live_host !== ""
          ? ($live_scheme === "http" ? "http" : "https") . "://" . strtolower($live_host)
          : "";
        $s["staging_noindex"] = !empty($input["staging_noindex"]);

        $s["site_password"] = sanitize_text_field(
          wp_unslash((string) ($input["site_password"] ?? ""))
        );
        // No password means nothing to check against — keep it off.
        $s["site_password_enabled"] =
          !empty($input["site_password_enabled"]) && $s["site_password"] !== "";
        $s["site_password_scope"] =
          ($input["site_password_scope"] ?? "staging") === "always" ? "always" : "staging";

        $s["maintenance_enabled"] = !empty($input["maintenance_enabled"]);
        $s["maintenance_password_unlock"] = !empty($input["maintenance_password_unlock"]);
        $s["maintenance_unlock_link"] = !empty($input["maintenance_unlock_link"]);
        $page_id = absint($input["maintenance_page_id"] ?? 0);
        $s["maintenance_page_id"] =
          $page_id && get_post_type($page_id) === "page" ? $page_id : 0;
        $heading = sanitize_text_field(
          wp_unslash((string) ($input["maintenance_heading"] ?? ""))
        );
        $s["maintenance_heading"] = $heading !== ""
          ? $heading
          : $this->plugin->get_defaults()["maintenance_heading"];
        $s["maintenance_message"] = wp_kses_post(
          wp_unslash((string) ($input["maintenance_message"] ?? ""))
        );

        $s["public_preview_enabled"] = !empty($input["public_preview_enabled"]);
        $days = absint($input["public_preview_days"] ?? 14);
        $s["public_preview_days"] = in_array($days, [0, 1, 3, 7, 14, 30, 90], true) ? $days : 14;
        break;

      case "roles":
        $s["enable_custom_roles"] = !empty($input["enable_custom_roles"]);
        $s["hide_native_roles"]   = !empty($input["hide_native_roles"]);

        // Keep the prior value if the submitted address isn't a valid email.
        $agency_email = sanitize_email(wp_unslash((string) ($input["agency_email"] ?? "")));
        if (is_email($agency_email)) {
          $s["agency_email"] = $agency_email;
        }
        break;

      case "sidebar":
        // ── Visibility Rules — sanitize FIRST so every hide field below
        //    validates against the freshly saved set of rule IDs. Any rule
        //    the admin removed on this submission drops out of the hide
        //    fields automatically, which is what you want.
        $s["visibility_rules"] = CDG_Core_Visibility_Rules::sanitize(
          $input["visibility_rules"] ?? []
        );
        $valid_rule_ids = array_column($s["visibility_rules"], "id");

        // Pre-fetch captured menu slugs once.
        $captured_items = CDG_Core_Plugin_Visibility::get_captured_menu_items();
        $captured_slugs = array_keys($captured_items);

        // ── Sidebar entry renames: slug => display_name ──────────────────
        $entry_names = [];
        foreach ((array) ($input["sidebar_entry_names"] ?? []) as $slug => $name) {
          $slug = sanitize_text_field($slug);
          $name = sanitize_text_field(wp_unslash((string) $name));
          if ($name !== "" && in_array($slug, $captured_slugs, true)) {
            $entry_names[$slug] = $name;
          }
        }
        $s["sidebar_entry_names"] = $entry_names;

        // ── Sidebar entry hiding: slug => [rule_id, ...] ─────────────────
        $entry_hidden = [];
        foreach ((array) ($input["sidebar_entry_hidden"] ?? []) as $slug => $rule_ids) {
          $slug = sanitize_text_field($slug);
          if (!in_array($slug, $captured_slugs, true)) {
            continue;
          }
          $validated = CDG_Core_Visibility_Rules::filter_rule_ids($rule_ids, $valid_rule_ids);
          if (!empty($validated)) {
            $entry_hidden[$slug] = $validated;
          }
        }
        $s["sidebar_entry_hidden"] = $entry_hidden;

        // ── Submenu renames: parent_slug => [submenu_slug => display_name] ──
        $submenu_names = [];
        foreach ((array) ($input["sidebar_submenu_names"] ?? []) as $parent => $subs) {
          $parent = sanitize_text_field($parent);
          if (!in_array($parent, $captured_slugs, true)) {
            continue;
          }
          $valid_sub_slugs = array_keys($captured_items[$parent]["submenu"] ?? []);
          foreach ((array) $subs as $sub_slug => $name) {
            $sub_slug = sanitize_text_field($sub_slug);
            $name     = sanitize_text_field(wp_unslash((string) $name));
            if ($name !== "" && in_array($sub_slug, $valid_sub_slugs, true)) {
              $submenu_names[$parent][$sub_slug] = $name;
            }
          }
        }
        $s["sidebar_submenu_names"] = $submenu_names;

        // ── Submenu hiding: parent_slug => [submenu_slug => [rule_id,...]] ──
        $submenu_hidden = [];
        foreach ((array) ($input["sidebar_submenu_hidden"] ?? []) as $parent => $subs) {
          $parent = sanitize_text_field($parent);
          if (!in_array($parent, $captured_slugs, true)) {
            continue;
          }
          $valid_sub_slugs = array_keys($captured_items[$parent]["submenu"] ?? []);
          foreach ((array) $subs as $sub_slug => $rule_ids) {
            $sub_slug = sanitize_text_field($sub_slug);
            if (!in_array($sub_slug, $valid_sub_slugs, true)) {
              continue;
            }
            $validated = CDG_Core_Visibility_Rules::filter_rule_ids($rule_ids, $valid_rule_ids);
            if (!empty($validated)) {
              $submenu_hidden[$parent][$sub_slug] = $validated;
            }
          }
        }
        $s["sidebar_submenu_hidden"] = $submenu_hidden;

        // ── Custom menu links ────────────────────────────────────────────
        $custom_links = [];
        foreach ((array) ($input["custom_menu_links"] ?? []) as $item) {
          if (!is_array($item)) {
            continue;
          }
          $title = sanitize_text_field(wp_unslash((string) ($item["title"] ?? "")));
          if ($title === "") {
            continue;
          }
          // Preserve existing ID or mint a new one.
          $raw_id = preg_replace('/[^a-z0-9]/', '', strtolower($item["id"] ?? ""));
          $id     = strlen($raw_id) === 8 ? $raw_id : substr(bin2hex(random_bytes(4)), 0, 8);

          $target = ($item["target"] ?? "_self") === "_blank" ? "_blank" : "_self";

          $hidden_for = CDG_Core_Visibility_Rules::filter_rule_ids(
            $item["hidden_for"] ?? [],
            $valid_rule_ids
          );

          $custom_links[] = [
            "id"         => $id,
            "title"      => $title,
            "icon"       => sanitize_text_field($item["icon"] ?? "admin-generic"),
            "link"       => esc_url_raw($item["link"] ?? ""),
            "target"     => $target,
            "hidden_for" => $hidden_for,
          ];
        }
        $s["custom_menu_links"] = $custom_links;

        // ── Plugin visibility: plugin_file => [rule_id, ...] ─────────────
        $all_plugin_files = array_keys(CDG_Core_Plugin_Visibility::get_all_plugins());

        $hidden_plugins = [];
        foreach ((array) ($input["hidden_plugins"] ?? []) as $plugin_file => $rule_ids) {
          $plugin_file = sanitize_text_field(wp_unslash((string) $plugin_file));
          if (!in_array($plugin_file, $all_plugin_files, true)) {
            continue;
          }
          $validated = CDG_Core_Visibility_Rules::filter_rule_ids($rule_ids, $valid_rule_ids);
          if (!empty($validated)) {
            $hidden_plugins[$plugin_file] = $validated;
          }
        }
        $s["hidden_plugins"] = $hidden_plugins;

        break;

      case "columns":
        $columns = [];
        foreach ((array) ($input["admin_columns"] ?? []) as $pt => $cfg) {
          $pt = sanitize_key((string) $pt);
          if (!post_type_exists($pt) || !is_array($cfg)) {
            continue;
          }
          $fields = array_values(array_filter(
            array_map(
              fn($k) => sanitize_text_field((string) $k),
              (array) ($cfg["fields"] ?? [])
            ),
            fn($k) => (bool) preg_match('/^field_[A-Za-z0-9_]+$/', $k)
          ));
          $thumb = !empty($cfg["thumb"]);
          if ($thumb || $fields) {
            $columns[$pt] = ["thumb" => $thumb, "fields" => $fields];
          }
        }
        $s["admin_columns"] = $columns;
        break;

      case "snippets":
        $snippets = [];
        foreach ((array) ($input["code_snippets"] ?? []) as $item) {
          if (!is_array($item)) {
            continue;
          }
          $type = sanitize_text_field($item["type"] ?? "css");
          if (!in_array($type, ["css", "js", "html", "php"], true)) {
            $type = "css";
          }
          $location = sanitize_text_field($item["location"] ?? "head");
          if (!in_array($location, ["head", "footer"], true)) {
            $location = "head";
          }
          $snippets[] = [
            "title"       => sanitize_text_field(wp_unslash((string) ($item["title"] ?? ""))),
            "description" => sanitize_text_field(wp_unslash((string) ($item["description"] ?? ""))),
            // wp_unslash() is correct here: WordPress applies add_magic_quotes()
            // to $_POST in wp-settings.php, so every backslash in the textarea
            // arrives doubled. wp_unslash() strips the extra layer before storage.
            // If you ever call sanitize_settings() programmatically with raw
            // (non-magic-quoted) data, skip this or apply addslashes() first.
            "code"        => wp_unslash((string) ($item["code"] ?? "")),
            "type"        => $type,
            "location"    => $location,
            "active"      => !empty($item["active"]),
          ];
        }
        $s["code_snippets"] = $snippets;
        break;

      case "login":
        $s["login_logo_id"] = absint($input["login_logo_id"] ?? 0);
        $s["enable_custom_login"] = !empty($input["enable_custom_login"]);
        $s["login_generic_errors"] = !empty($input["login_generic_errors"]);
        $s["login_hide_backtoblog"] = !empty($input["login_hide_backtoblog"]);
        $s["login_hide_register_link"] = !empty(
          $input["login_hide_register_link"]
        );
        $s["login_hide_language_switcher"] = !empty(
          $input["login_hide_language_switcher"]
        );
        break;

      case "branding":
        $s["enable_admin_branding"] = !empty($input["enable_admin_branding"]);
        $s["admin_footer_text"] = wp_kses_post(
          wp_unslash((string) ($input["admin_footer_text"] ?? ""))
        );
        $s["custom_admin_css"] = wp_strip_all_tags(
          wp_unslash((string) ($input["custom_admin_css"] ?? ""))
        );

        $s["theme_color_mode"] = in_array(
          $input["theme_color_mode"] ?? "auto",
          ["auto", "custom", "disabled"],
          true
        )
          ? sanitize_text_field($input["theme_color_mode"])
          : "auto";

        $hex = sanitize_text_field($input["theme_color_hex"] ?? "#ffffff");
        $s["theme_color_hex"] = preg_match(
          '/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/',
          $hex
        )
          ? $hex
          : "#ffffff";
        break;

      case "notices":
        $s["hide_admin_notices"] = !empty($input["hide_admin_notices"]);
        break;
    }

    return $s;
  }

  /* ═══════════════════════════════════════════════════════════
   * RENDER — main page
   * ═══════════════════════════════════════════════════════════ */

  public function render_settings_page(): void
  {
    if (!current_user_can("manage_options")) {
      return;
    }

    $settings = $this->plugin->get_settings();
    $section = self::resolve_section(
      (string) ($_GET["section"] ?? ($_GET["tab"] ?? "site_access"))
    );
    $saved =
      isset($_GET["settings-updated"]) && $_GET["settings-updated"] === "true";
    $roles_rebuilt =
      isset($_GET["roles-rebuilt"]) && $_GET["roles-rebuilt"] === "true";
    $has_form = $section !== "guide" && self::can_edit_section($section);

    $search = '<div class="cdg-settings-search" data-index-url="' .
      esc_url(admin_url("admin-ajax.php?action=cdg_core_settings_index&nonce=" . wp_create_nonce("cdg_core_settings_index"))) . '">' .
      '<label class="cdg-search-input"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>' .
      '<input type="search" placeholder="' . esc_attr__("Search all settings", "cdg-core") . '" aria-label="' . esc_attr__("Search all settings", "cdg-core") . '" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="cdg-search-results"></label>' .
      '<div class="cdg-search-results" id="cdg-search-results" role="listbox" hidden></div></div>';
    ?>
    <div class="wrap cdg-v2" data-tab="<?php echo esc_attr($section); ?>">

      <?php self::page_header(__("Core settings", "cdg-core"), $search, "v" . CDG_CORE_VERSION); ?>

      <?php if ($roles_rebuilt): ?>
        <div class="cdg-success-notice" style="margin-bottom:16px">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
          <?php esc_html_e("Roles rebuilt from the current Administrator/Editor capabilities.", "cdg-core"); ?>
        </div>
      <?php endif; ?>

      <form method="post" action="<?php echo esc_url(self::settings_url($section)); ?>" id="cdg-settings-form">
        <?php wp_nonce_field("cdg_core_settings", "cdg_core_nonce"); ?>
        <input type="hidden" name="cdg_core_tab" value="<?php echo esc_attr($section); ?>">

        <div class="cdg-body-layout">

          <nav class="cdg-sidebar" aria-label="<?php esc_attr_e("Core settings sections", "cdg-core"); ?>">
            <label class="cdg-section-select">
              <span><?php esc_html_e("Section", "cdg-core"); ?></span>
              <select class="cdg-select" data-section-select>
                <?php foreach (self::SECTIONS as $id => $def):
                  if (!self::can_edit_section($id)) {
                    continue;
                  } ?>
                  <option value="<?php echo esc_url(self::settings_url($id)); ?>" <?php selected($section, $id); ?>>
                    <?php echo esc_html(($def["group"] !== "" ? $def["group"] . " › " : "") . $def["label"]); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </label>

            <div class="cdg-nav-group">
              <div class="cdg-sidebar-label"><?php esc_html_e("Site", "cdg-core"); ?></div>
              <a class="cdg-nav-item" href="<?php echo esc_url(self::page_url(self::MENU_SLUG)); ?>">
                <?php echo $this->nav_icon("overview"); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                <?php esc_html_e("Overview", "cdg-core"); ?>
              </a>
            <?php
            $current_group = "Site";
            foreach (self::SECTIONS as $id => $def):
              if ($def["group"] === "" || !self::can_edit_section($id)) {
                continue;
              }
              if ($def["group"] !== $current_group):
                $current_group = $def["group"]; ?>
            </div>
            <div class="cdg-nav-group">
              <div class="cdg-sidebar-label"><?php echo esc_html($def["group"]); ?></div>
              <?php endif; ?>
              <a href="<?php echo esc_url(self::settings_url($id)); ?>"
                 class="cdg-nav-item<?php echo $section === $id ? " cdg-active" : ""; ?>"
                 <?php echo $section === $id ? 'aria-current="page"' : ""; ?>>
                <?php echo $this->nav_icon($id); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                <?php echo esc_html($def["label"]); ?>
              </a>
            <?php endforeach; ?>
            </div>

            <a href="<?php echo esc_url(self::settings_url("guide")); ?>"
               class="cdg-nav-help<?php echo $section === "guide" ? " cdg-active" : ""; ?>"
               <?php echo $section === "guide" ? 'aria-current="page"' : ""; ?>>
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01"/></svg>
              <?php esc_html_e("Guide & help", "cdg-core"); ?>
            </a>
          </nav>

          <main class="cdg-content">
            <div class="cdg-section-head">
              <h2><?php echo esc_html(self::SECTIONS[$section]["label"]); ?></h2>
            </div>
            <?php $this->render_section($section, $settings); ?>
          </main>

        </div>

        <?php if ($has_form): ?>
        <div class="cdg-savebar" data-state="<?php echo $saved ? "saved" : "clean"; ?>" aria-live="polite">
          <span class="cdg-savebar-status">
            <span class="cdg-savebar-dirty"><span class="cdg-savebar-dot" aria-hidden="true"></span><span data-savebar-text><?php esc_html_e("Unsaved changes", "cdg-core"); ?></span></span>
            <span class="cdg-savebar-saved"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><?php esc_html_e("Settings saved", "cdg-core"); ?></span>
          </span>
          <button type="button" class="cdg-btn cdg-btn-secondary" data-savebar-discard><?php esc_html_e("Discard", "cdg-core"); ?></button>
          <button type="submit" name="cdg_core_save_settings" value="1" class="cdg-btn cdg-btn-primary"><?php esc_html_e("Save changes", "cdg-core"); ?></button>
        </div>
        <?php endif; ?>

      </form>
    </div>
    <?php
  }

  /**
   * Render one settings section. Sections reuse the original tab
   * renderers, asking each for only the cards that belong here.
   *
   * @param array<string, mixed> $s
   */
  private function render_section(string $section, array $s): void
  {
    if (!self::can_edit_section($section)) {
      echo '<div class="cdg-notice cdg-notice-warn"><div>' .
        esc_html__("Only administrators can change these settings.", "cdg-core") .
        "</div></div>";
      return;
    }

    switch ($section) {
      case "site_access":
        $this->tab_site_access($s);
        break;
      case "content":
        $this->tab_cleanup($s, ["comments", "projects", "posts", "post_rename"]);
        break;
      case "documentation":
        $this->tab_documentation($s);
        break;
      case "speed":
        $this->tab_performance($s, ["gutenberg", "query", "revisions", "dbcleanup", "heartbeat"]);
        $this->tab_cleanup($s, ["head"]);
        break;
      case "media":
        $this->tab_performance($s, ["images", "webp"]);
        break;
      case "security":
        $this->tab_security($s);
        $this->tab_performance($s, ["uploads"]);
        break;
      case "roles":
        $this->tab_roles($s);
        break;
      case "branding":
        $this->tab_admin($s, ["login", "branding", "theme_color", "admin_css"]);
        break;
      case "dashboard":
        $this->tab_features($s);
        $this->tab_cleanup($s, ["dash_widgets"]);
        break;
      case "sidebar":
        $this->tab_sidebar($s);
        break;
      case "columns":
        $this->tab_columns($s);
        break;
      case "notices":
        $this->tab_admin($s, ["notices"]);
        break;
      case "snippets":
        $this->tab_snippets($s);
        break;
      case "guide":
        $this->tab_guide();
        break;
    }
  }

  /**
   * AJAX: a search index of every settings section — card titles and
   * setting labels, each with the section and card it lives in. Built by
   * rendering each section into a buffer, so it can never drift from the
   * real screens. Cached per version.
   */
  public function ajax_settings_index(): void
  {
    check_ajax_referer("cdg_core_settings_index", "nonce");
    if (!current_user_can("manage_options")) {
      wp_send_json_error("permission_denied", 403);
    }

    $sections = array_filter(
      self::SECTIONS,
      static fn($id) => $id !== "guide" && self::can_edit_section($id),
      ARRAY_FILTER_USE_KEY
    );
    // One cached index per set of sections the user can open.
    $key = "cdg_core_settings_index_" . CDG_CORE_VERSION . "_" . substr(md5(implode(",", array_keys($sections))), 0, 8);
    $index = get_transient($key);
    if (!is_array($index)) {
      $index = [];
      $s = $this->plugin->get_settings();
      foreach ($sections as $id => $def) {
        ob_start();
        $this->render_section($id, $s);
        $html = (string) ob_get_clean();

        preg_match_all(
          '#<div id="(cdg-card-[^"]+)" class="cdg-card|<div class="cdg-card-title">(.*?)</div>|class="cdg-setting-label"[^>]*>(.*?)</(?:label|div)>#s',
          $html,
          $m,
          PREG_SET_ORDER
        );
        $card_id = "";
        $card_title = "";
        foreach ($m as $hit) {
          if (!empty($hit[1])) {
            $card_id = $hit[1];
            continue;
          }
          $text = trim(html_entity_decode(wp_strip_all_tags($hit[3] ?? $hit[2] ?? ""), ENT_QUOTES));
          if (!empty($hit[2])) {
            $card_title = trim(html_entity_decode(wp_strip_all_tags($hit[2]), ENT_QUOTES));
            $text = $card_title;
          }
          if ($text === "") {
            continue;
          }
          $index[] = [
            "label"   => $text,
            "card"    => !empty($hit[2]) ? "" : $card_title,
            "section" => ($def["group"] !== "" ? $def["group"] . " › " : "") . $def["label"],
            "url"     => self::settings_url($id) . ($card_id !== "" ? "#" . $card_id : ""),
          ];
        }
      }
      set_transient($key, $index, DAY_IN_SECONDS);
    }

    wp_send_json_success($index);
  }

  /* ═══════════════════════════════════════════════════════════
   * HELPERS
   * ═══════════════════════════════════════════════════════════ */

  /**
   * @param string[] $only
   */
  private function want(array $only, string $key): bool
  {
    return $only === [] || in_array($key, $only, true);
  }

  /**
   * @param string $extra_class  Additional classes on the card wrapper (e.g. 'cdg-card-warn')
   * @param string $icon         Trusted raw SVG shown before the title
   * @param string $badge        Trusted raw HTML (e.g. a status pill) shown at the right of the title row
   */
  private function card(
    string $title,
    string $desc,
    callable $body,
    string $extra_class = "",
    string $icon = "",
    string $badge = ""
  ): void {
    $classes = "cdg-card" . ($extra_class !== "" ? " " . $extra_class : "");
    $card_id = "cdg-card-" . sanitize_title(wp_strip_all_tags($title));
    echo '<div id="' . esc_attr($card_id) . '" class="' . esc_attr($classes) . '">';
    echo '<div class="cdg-card-header">';
    echo '<div class="cdg-card-title-row">';
    echo '<div class="cdg-card-title-wrap">';
    if ($icon !== "") {
      echo $icon; // phpcs:ignore WordPress.Security.EscapeOutput -- static trusted SVG
    }
    echo '<div class="cdg-card-title">' . esc_html($title) . "</div>";
    echo "</div>";
    if ($badge !== "") {
      echo $badge; // phpcs:ignore WordPress.Security.EscapeOutput -- built from trusted static strings
    }
    echo "</div>";
    if ($desc !== "") {
      echo '<p class="cdg-card-desc">' . wp_kses_post($desc) . "</p>";
    }
    echo "</div>";
    echo '<div class="cdg-card-body">';
    $body();
    echo "</div>";
    echo "</div>";
  }

  /**
   * @param string $extra_class  Additional classes (e.g. 'cdg-disabled')
   * @param string $id           HTML id attribute for JS targeting
   */
  private function row(
    string $label,
    string $hint,
    string $control,
    bool $indented = false,
    string $id = "",
    string $extra_class = ""
  ): void {
    $classes = "cdg-setting-row";
    if ($indented) {
      $classes .= " cdg-indented";
    }
    if ($extra_class) {
      $classes .= " " . $extra_class;
    }

    $id_attr = $id !== "" ? ' id="' . esc_attr($id) . '"' : "";

    // A row whose control is a single switch: tie the label and hint to
    // the input so screen readers announce "Label, switch, on" and a click
    // on the label toggles it.
    static $n = 0;
    $uid = "cdg-f" . (++$n);
    $is_switch = substr_count($control, 'class="cdg-switch"') === 1;
    if ($is_switch) {
      $control = preg_replace(
        '/<input type="checkbox"/',
        '<input type="checkbox" id="' . $uid . '"' . ($hint !== "" ? ' aria-describedby="' . $uid . '-h"' : ""),
        $control,
        1
      );
    }

    echo '<div class="' . esc_attr($classes) . '"' . $id_attr . ">";
    echo '<div class="cdg-setting-info">';
    echo $is_switch
      ? '<label class="cdg-setting-label" for="' . $uid . '">' . esc_html($label) . "</label>"
      : '<div class="cdg-setting-label">' . esc_html($label) . "</div>";
    if ($hint !== "") {
      echo '<div class="cdg-setting-hint" id="' . $uid . '-h">' . wp_kses_post($hint) . "</div>";
    }
    echo "</div>";
    echo '<div class="cdg-setting-control">' . $control . "</div>"; // phpcs:ignore WordPress.Security.EscapeOutput
    echo "</div>";
  }

  private function sw(string $name, bool $checked): string
  {
    return '<label class="cdg-switch">' .
      '<input type="checkbox" role="switch" name="' .
      esc_attr($name) .
      '" value="1"' .
      ($checked ? " checked" : "") .
      ">" .
      '<span class="cdg-switch-slider"></span>' .
      "</label>";
  }

  /**
   * @param array $options  ['value' => 'Label'] or ['value' => ['Label', 'Hint']]
   */
  private function radio_group(
    string $name,
    array $options,
    string $current
  ): string {
    $out = '<div class="cdg-radio-group">';
    foreach ($options as $value => $info) {
      $label = is_array($info) ? $info[0] : $info;
      $hint = is_array($info) && isset($info[1]) ? $info[1] : "";
      $checked = (string) $value === $current ? " checked" : "";

      $out .=
        '<label class="cdg-radio-card">' .
        '<input type="radio" name="' .
        esc_attr($name) .
        '" value="' .
        esc_attr((string) $value) .
        '"' .
        $checked .
        ">" .
        '<span class="cdg-radio-dot"></span>' .
        '<span class="cdg-radio-text"><strong>' .
        esc_html($label) .
        "</strong>";

      if ($hint !== "") {
        $out .= "<span>" . esc_html($hint) . "</span>";
      }

      $out .= "</span></label>";
    }
    $out .= "</div>";
    return $out;
  }

  private function check_item(
    string $name,
    bool $checked,
    string $label,
    string $value = "1"
  ): string {
    return '<label class="cdg-check-item">' .
      '<input type="checkbox" name="' .
      esc_attr($name) .
      '" value="' .
      esc_attr($value) .
      '"' .
      ($checked ? " checked" : "") .
      ">" .
      '<span class="cdg-check-box"></span>' .
      "<span>" .
      esc_html($label) .
      "</span>" .
      "</label>";
  }

  /**
   * Markup for the bulk tools: optimize existing images, back up, replace
   * originals, restore. All behavior lives in admin-script.js, which talks
   * to the CDG_Core_WebP_Bulk / _Backup AJAX endpoints.
   *
   * These are type="button" controls inside the settings <form> — they run
   * jobs immediately and never submit it. Jobs use the SAVED settings.
   */
  private function webp_tools_markup(): void
  {
    $info = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>';
    ?>
    <div id="cdg-webp-tools" class="cdg-webp-tools"
         data-ajax="<?php echo esc_url(admin_url("admin-ajax.php")); ?>"
         data-nonce="<?php echo esc_attr(wp_create_nonce("cdg_webp")); ?>">

      <div class="cdg-notice cdg-notice-info">
        <?php echo $info; // phpcs:ignore WordPress.Security.EscapeOutput ?>
        <span>These tools act on images already in your Media Library and use your <strong>saved</strong> settings &mdash; save your changes first if you just edited them.</span>
      </div>

      <div id="cdg-webp-unsupported" class="cdg-notice cdg-notice-warn" hidden>
        <?php echo $info; // phpcs:ignore WordPress.Security.EscapeOutput ?>
        <span>This server can&#8217;t write WebP files (neither Imagick with WebP nor GD <code>imagewebp()</code> is available). Conversion will not work here.</span>
      </div>

      <ol class="cdg-stepper">
      <li class="cdg-webp-block cdg-step" data-step="convert">
        <span class="cdg-step-num" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
        <div class="cdg-webp-title">Optimize existing images <span class="cdg-step-state" data-step-state></span></div>
        <p class="cdg-webp-desc" id="cdg-webp-summary">Loading&hellip;</p>
        <div class="cdg-webp-actions">
          <button type="button" class="cdg-btn cdg-btn-secondary" data-act="bulk" id="cdg-webp-bulk-btn">Convert existing images</button>
          <button type="button" class="cdg-btn cdg-btn-ghost" data-act="preview-convert" title="Counts what this step would do. Changes nothing.">Preview (dry run)</button>
          <button type="button" class="cdg-btn cdg-btn-link" data-act="cancel" hidden>Cancel</button>
        </div>
        <div class="cdg-progress" data-progress="bulk" hidden><div class="cdg-progress-bar"></div></div>
        <div class="cdg-webp-msg" data-msg="bulk" aria-live="polite"></div>
        <div class="cdg-webp-review" data-review="bulk" hidden></div>
      </li>

      <li class="cdg-webp-block cdg-step" data-step="backup">
        <span class="cdg-step-num" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
        <div class="cdg-webp-title">Back up originals <span class="cdg-step-state" data-step-state></span></div>
        <p class="cdg-webp-desc">Saves a zip of every JPG and PNG in your uploads folder. Required before you replace originals or compress existing images. It must be under 24 hours old and newer than your latest upload, so make a new one if you add images.</p>
        <div class="cdg-webp-actions">
          <button type="button" class="cdg-btn cdg-btn-secondary" data-act="backup">Create backup</button>
        </div>
        <div class="cdg-progress" data-progress="backup" hidden><div class="cdg-progress-bar"></div></div>
        <div class="cdg-webp-msg" data-msg="backup" aria-live="polite"></div>
      </li>

      <li class="cdg-webp-block cdg-webp-block-danger cdg-step" data-step="replace" id="cdg-webp-replace-block">
        <span class="cdg-step-num" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
        <div class="cdg-webp-title">Replace originals with WebP <span class="cdg-webp-tag">Permanent</span> <span class="cdg-step-state" data-step-state></span></div>
        <p class="cdg-webp-desc">Rewrites image links in every post, page, template and block, switches each image in the Media Library to its WebP version, and <strong>deletes the original JPG/PNG files</strong>. Optimize your images and make a backup first. You can undo it with Restore for as long as the backup exists.</p>
        <div class="cdg-webp-actions">
          <button type="button" class="cdg-btn cdg-btn-warn" data-act="replace">Replace originals</button>
          <button type="button" class="cdg-btn cdg-btn-ghost" data-act="preview-replace" title="Counts what this step would change. Changes nothing.">Preview (dry run)</button>
          <button type="button" class="cdg-btn cdg-btn-secondary" data-act="restore">Restore from backup</button>
        </div>
        <div class="cdg-progress" data-progress="replace" hidden><div class="cdg-progress-bar"></div></div>
        <div class="cdg-webp-msg" data-msg="replace" aria-live="polite"></div>
        <div class="cdg-webp-review" data-review="replace" hidden></div>
      </li>

      <li class="cdg-webp-block cdg-step" data-step="cleanup">
        <span class="cdg-step-num" aria-hidden="true"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
        <div class="cdg-webp-title">Free up space <span class="cdg-webp-tag cdg-webp-tag-soft">Optional</span> <span class="cdg-step-state" data-step-state></span></div>
        <p class="cdg-webp-desc">When WordPress shrinks or rotates a very large upload, it keeps the untouched original next to the resized copy. Nothing on your site normally uses those leftover originals. This deletes the ones that are safe to remove. Any original that a page, layout, setting or saved revision still links to is kept. They&#8217;re included in your backup, so Restore brings them back. Needs a current backup.</p>
        <div class="cdg-webp-actions">
          <button type="button" class="cdg-btn cdg-btn-secondary" data-act="cleanup">Delete leftover originals</button>
          <button type="button" class="cdg-btn cdg-btn-ghost" data-act="preview-cleanup" title="Counts what this step would delete. Changes nothing.">Preview (dry run)</button>
        </div>
        <div class="cdg-progress" data-progress="cleanup" hidden><div class="cdg-progress-bar"></div></div>
        <div class="cdg-webp-msg" data-msg="cleanup" aria-live="polite"></div>
      </li>
      </ol>
    </div>
    <?php
  }

  private function section_label(string $text, string $suffix = ""): void
  {
    echo '<div class="cdg-sub-section">' . esc_html($text);
    if ($suffix !== "") {
      echo " <span>" . esc_html($suffix) . "</span>";
    }
    echo "</div>";
  }

  private function nav_icon(string $tab): string
  {
    // width/height attributes are required — without them SVGs render at
    // intrinsic/full size when the stylesheet hasn't loaded yet.
    $icons = [
      "features" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg>',
      "documentation" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>',
      "cleanup" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6M9 6V4h6v2"/></svg>',
      "security" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
      "site_access" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>',
      "performance" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>',
      "admin" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
      "roles" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>',
      "sidebar" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18"/></svg>',
      "columns" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18M15 3v18"/></svg>',
      "snippets" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>',
      "guide" =>
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>',
    ];

    $alias = [
      "content" => "cleanup",
      "speed" => "performance",
      "branding" => "admin",
      "dashboard" => "features",
    ];
    $extra = [
      "overview" => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg>',
      "media" => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/></svg>',
      "notices" => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>',
    ];
    $svg = $extra[$tab] ?? ($icons[$alias[$tab] ?? $tab] ?? "");
    return $svg === "" ? "" : str_replace("<svg ", '<svg aria-hidden="true" focusable="false" ', $svg);
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: FEATURES
   * ═══════════════════════════════════════════════════════════ */

  private function tab_features(array $s): void
  {
    // CPT Widgets
    $this->card(
      "CPT Dashboard Widgets",
      "Quick-access dashboard widgets for custom post types.",
      function () use ($s) {
        $this->row(
          "Enable CPT Widgets",
          "Show custom post type widgets on the WordPress dashboard.",
          $this->sw("enable_cpt_widgets", $s["enable_cpt_widgets"])
        );

        $sub_class = !$s["enable_cpt_widgets"] ? "cdg-disabled" : "";
        echo '<div id="cdg-cpt-sub-settings" class="' .
          esc_attr($sub_class) .
          '">';

        $this->row(
          "Widget Style",
          "",
          $this->radio_group(
            "cpt_module_style",
            [
              "informative" => [
                "Informative",
                "Per post type with stats and recent entries",
              ],
              "minimal" => ["Minimal", "Single quick-add widget"],
            ],
            $s["cpt_module_style"]
          ),
          true
        );

        // CPT checkboxes
        $available_cpts = CDG_Core_CPT_Dashboard::get_available_post_types();
        $selected = $s["selected_cpts"] ?? [];

        if (!empty($available_cpts)) {
          $cpt_checks = "";
          foreach ($available_cpts as $pt) {
            $cpt_checks .= $this->check_item(
              "selected_cpts[]",
              in_array($pt->name, $selected, true),
              $pt->labels->name,
              $pt->name
            );
          }
          $this->row(
            "Post Types to Show",
            "Select which CPTs appear in dashboard widgets.",
            '<div class="cdg-check-list">' . $cpt_checks . "</div>",
            true
          );
        } else {
          $this->row(
            "Post Types to Show",
            "No custom post types registered yet.",
            "",
            true
          );
        }

        $this->row(
          "Show Recent Posts in Widgets",
          "",
          $this->sw("show_recent_posts", $s["show_recent_posts"]),
          true
        );

        $this->row(
          "Recent Posts to Show",
          "Per widget (1–10).",
          '<input type="number" name="recent_posts_limit" value="' .
            esc_attr($s["recent_posts_limit"]) .
            '" min="1" max="10" class="cdg-input cdg-input-sm">',
          true
        );

        echo "</div>";
      }
    );
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: DOCUMENTATION
   * ═══════════════════════════════════════════════════════════ */

  private function tab_documentation(array $s): void
  {
    // Settings for the post type and its dashboard widgets. Moved here from
    // the Features tab — note sanitize_settings() has a matching
    // "documentation" case, since it only ever writes the keys belonging to
    // the submitted tab.
    $this->card(
      "Documentation System",
      "How-to articles for the people who edit this site, shown in a Site guide widget on the Dashboard.",
      function () use ($s) {
        $this->row(
          "Enable Documentation",
          "Registers the <code>cdg_documentation</code> post type and taxonomies.",
          $this->sw("enable_documentation", $s["enable_documentation"])
        );

        $sub_class = !$s["enable_documentation"] ? "cdg-disabled" : "";
        echo '<div id="cdg-doc-sub-settings" class="' .
          esc_attr($sub_class) .
          '">';

        $this->row(
          "Show Site Guide Widget",
          "Adds one Site guide widget to the Dashboard with search, categories and recently updated articles. Hidden from editors until an article is published.",
          $this->sw(
            "show_documentation_widgets",
            $s["show_documentation_widgets"]
          ),
          true
        );

        $this->row(
          "Widget Style",
          "",
          $this->radio_group(
            "documentation_module_style",
            [
              "informative" => [
                "Full",
                "Search, category filters, a Start here article and recent articles",
              ],
              "minimal" => ["Compact", "Search and a tile for each category"],
            ],
            $s["documentation_module_style"]
          ),
          true
        );

        $this->row(
          "Articles in the List",
          "How many recently updated articles the Full widget lists before you search or pick a category (1–20).",
          '<input type="number" name="documentation_widget_limit" value="' .
            esc_attr($s["documentation_widget_limit"]) .
            '" min="1" max="20" class="cdg-input cdg-input-sm">',
          true
        );

        echo "</div>";
      }
    );


    // Everything below manages the content itself. It only makes sense once
    // the post type is actually registered, so it's skipped entirely when
    // the feature is off rather than rendering links to 404s.
    if (!$s["enable_documentation"]) {
      return;
    }

    $this->doc_articles_card();
    $this->doc_categories_card();
  }

  /**
   * List every documentation article with edit/view links, plus an Add New
   * button. Replaces the Tools > Documentation list screen, which no longer
   * has a menu entry of its own.
   */
  private function doc_articles_card(): void
  {
    $post_type = CDG_Core_Documentation::POST_TYPE;
    $add_new   = admin_url("post-new.php?post_type=" . $post_type);
    $all_url   = admin_url("edit.php?post_type=" . $post_type);

    $docs = get_posts([
      "post_type"        => $post_type,
      "post_status"      => ["publish", "draft", "pending", "private"],
      "numberposts"      => 50,
      "orderby"          => "modified",
      "order"            => "DESC",
      "suppress_filters" => false,
    ]);

    $badge =
      '<a href="' .
      esc_url($add_new) .
      '" class="cdg-btn cdg-btn-primary cdg-btn-sm">' .
      esc_html__("Add New", "cdg-core") .
      "</a>";

    $this->card(
      "Articles",
      "Documentation articles on this site, most recently edited first.",
      function () use ($docs, $post_type, $all_url) {
        if (empty($docs)) {
          echo '<div class="cdg-snippets-empty">' .
            esc_html__(
              "No documentation articles yet.",
              "cdg-core"
            ) .
            "</div>";
          return;
        }

        echo '<div class="cdg-doc-table">';
        foreach ($docs as $doc) {
          $terms = get_the_terms($doc->ID, CDG_Core_Documentation::TAXONOMY);
          $cats  = [];
          if (is_array($terms)) {
            foreach ($terms as $term) {
              $cats[] = $term->name;
            }
          }

          echo '<div class="cdg-doc-row">';

          echo '<div class="cdg-doc-main">';
          echo '<div class="cdg-doc-title">' .
            esc_html(
              $doc->post_title !== ""
                ? $doc->post_title
                : __("(no title)", "cdg-core")
            ) .
            "</div>";
          echo '<div class="cdg-doc-meta">';
          if ($doc->post_status !== "publish") {
            echo '<span class="cdg-doc-status">' .
              esc_html(get_post_status_object($doc->post_status)->label ?? $doc->post_status) .
              "</span>";
          }
          if (!empty($cats)) {
            echo "<span>" . esc_html(implode(", ", $cats)) . "</span>";
          }
          echo "<span>" .
            esc_html(
              sprintf(
                /* translators: %s: human-readable date */
                __("Updated %s", "cdg-core"),
                get_the_modified_date(get_option("date_format"), $doc)
              )
            ) .
            "</span>";
          echo "</div>";
          echo "</div>";

          echo '<div class="cdg-doc-actions">';
          echo '<a class="cdg-btn cdg-btn-secondary cdg-btn-sm" href="' .
            esc_url(
              add_query_arg(
                ["page" => "cdg-view-doc", "post_id" => $doc->ID],
                admin_url("tools.php")
              )
            ) .
            '">' .
            esc_html__("View", "cdg-core") .
            "</a>";
          echo '<a class="cdg-btn cdg-btn-secondary cdg-btn-sm" href="' .
            esc_url((string) get_edit_post_link($doc->ID, "raw")) .
            '">' .
            esc_html__("Edit", "cdg-core") .
            "</a>";
          echo "</div>";

          echo "</div>";
        }
        echo "</div>";

        if (count($docs) >= 50) {
          echo '<div class="cdg-setting-hint" style="margin-top:12px;">' .
            '<a href="' .
            esc_url($all_url) .
            '">' .
            esc_html__(
              "Showing the 50 most recently edited — open the full list screen.",
              "cdg-core"
            ) .
            "</a></div>";
        }
      },
      "",
      "",
      $badge
    );
  }

  /**
   * Category management, replacing the Tools > Categories submenu. Adding and
   * renaming still happens on WordPress's own edit-tags.php screen — there is
   * no value in reimplementing term editing here — so this lists the terms
   * with their counts and links out.
   */
  private function doc_categories_card(): void
  {
    $taxonomy  = CDG_Core_Documentation::TAXONOMY;
    $post_type = CDG_Core_Documentation::POST_TYPE;
    $terms_url = admin_url(
      "edit-tags.php?taxonomy=" . $taxonomy . "&post_type=" . $post_type
    );

    $terms = get_terms(["taxonomy" => $taxonomy, "hide_empty" => false]);
    if (is_wp_error($terms)) {
      $terms = [];
    }

    $badge =
      '<a href="' .
      esc_url($terms_url) .
      '" class="cdg-btn cdg-btn-secondary cdg-btn-sm">' .
      esc_html__("Manage", "cdg-core") .
      "</a>";

    $this->card(
      "Categories",
      "Each category gets its own dashboard widget when Widget Style is set to Informative.",
      function () use ($terms, $post_type) {
        if (empty($terms)) {
          echo '<div class="cdg-snippets-empty">' .
            esc_html__("No categories yet.", "cdg-core") .
            "</div>";
          return;
        }

        echo '<div class="cdg-doc-table">';
        foreach ($terms as $term) {
          echo '<div class="cdg-doc-row">';
          echo '<div class="cdg-doc-main">';
          echo '<div class="cdg-doc-title">' . esc_html($term->name) . "</div>";
          echo '<div class="cdg-doc-meta"><span>' .
            esc_html(
              sprintf(
                /* translators: %d: number of articles */
                _n("%d article", "%d articles", (int) $term->count, "cdg-core"),
                (int) $term->count
              )
            ) .
            "</span></div>";
          echo "</div>";
          echo '<div class="cdg-doc-actions">';
          echo '<a class="cdg-btn cdg-btn-secondary cdg-btn-sm" href="' .
            esc_url(
              add_query_arg(
                ["post_type" => $post_type, $term->taxonomy => $term->slug],
                admin_url("edit.php")
              )
            ) .
            '">' .
            esc_html__("View Articles", "cdg-core") .
            "</a>";
          echo "</div>";
          echo "</div>";
        }
        echo "</div>";
      },
      "",
      "",
      $badge
    );
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: CLEANUP
   * ═══════════════════════════════════════════════════════════ */

  /**
   * @param string[] $only Card keys to render; empty renders all.
   */
  private function tab_cleanup(array $s, array $only = []): void
  {
    if ($this->want($only, "comments")) {
      $this->card(
        "WordPress Comments",
        "Completely disable the WordPress commenting system site-wide.",
        function () use ($s) {
          $this->row(
            "Disable Comments",
            "Removes all comment functionality: hides the Comments menu, disables Discussion settings, and blocks comment-related admin pages.",
            $this->sw("disable_comments", $s["disable_comments"])
          );
        }
      );
    }

    if ($this->want($only, "projects")) {
      $this->card(
        "Divi Projects",
        "Control Divi&#8217;s built-in Projects post type.",
        function () use ($s) {
          $this->row(
            "Hide Divi Projects",
            "Unregisters the Divi Projects post type and its Project Categories / Tags taxonomies.",
            $this->sw("hide_divi_projects", $s["hide_divi_projects"])
          );
        }
      );
    }

    if ($this->want($only, "posts")) {
      $this->card(
        "WordPress Posts",
        "Control the built-in Post type for sites that don&#8217;t use a blog.",
        function () use ($s) {
          $this->row(
            "Hide Posts",
            "Removes Posts, Categories, and Tags from wp-admin and returns a 404 for post pages and their archives. Existing posts are kept and come back if you turn this off. Overrides Rename &#8220;Posts&#8221; below.",
            $this->sw("hide_default_posts", $s["hide_default_posts"])
          );
        }
      );
    }

    if ($this->want($only, "post_rename")) {
      $this->card(
        'Rename &#8220;Posts&#8221;',
        "Rebrand the built-in Post type across wp-admin &#8212; labels, sidebar menu, and icon. Doesn&#8217;t touch the URL, slug, or permalinks.",
        function () use ($s) {
          $this->row(
            "Enable Post Rename",
            "Applies the labels and icon below everywhere WordPress shows &#8220;Post&#8221; / &#8220;Posts&#8221; in wp-admin.",
            $this->sw("enable_post_rename", $s["enable_post_rename"])
          );

          $sub_class = !$s["enable_post_rename"] ? "cdg-disabled" : "";
          echo '<div id="cdg-post-rename-sub-settings" class="' .
            esc_attr($sub_class) .
            '">';

          $this->row(
            "Singular Label",
            'e.g. &#8220;Article&#8221; &#8212; used for &#8220;Add New Article,&#8221; &#8220;Edit Article,&#8221; and similar.',
            '<input type="text" name="post_rename_singular" value="' .
              esc_attr($s["post_rename_singular"]) .
              '" placeholder="Post" class="cdg-input">',
            true
          );

          $this->row(
            "Plural Label",
            'e.g. &#8220;Articles&#8221; &#8212; used for the sidebar menu, &#8220;All Articles,&#8221; and similar.',
            '<input type="text" name="post_rename_plural" value="' .
              esc_attr($s["post_rename_plural"]) .
              '" placeholder="Posts" class="cdg-input">',
            true
          );

          $icon = preg_replace(
            "/^dashicons-/",
            "",
            (string) ($s["post_rename_icon"] ?: "admin-post")
          );
          $icon_picker =
            '<div class="cdg-icon-field">' .
            '<button type="button" class="cdg-icon-picker-btn" title="' .
            esc_attr__("Choose icon", "cdg-core") .
            '"><span class="dashicons dashicons-' .
            esc_attr($icon) .
            '" data-icon="' .
            esc_attr($icon) .
            '"></span></button>' .
            '<input type="hidden" name="post_rename_icon" class="cdg-icon-value" value="' .
            esc_attr($icon) .
            '"></div>';

          $this->row(
            "Menu Icon",
            "Replaces the default icon in the sidebar.",
            $icon_picker,
            true
          );

          echo "</div>";
        }
      );
    }

    // Head cleanup
    if ($this->want($only, "head")) {
      $this->card(
        "WordPress Head Cleanup",
        "Remove unnecessary tags and scripts from the <code>&lt;head&gt;</code> for cleaner output and reduced fingerprinting.",
        function () use ($s) {
          $items = [
            "remove_wp_version" => "WordPress version",
            "remove_shortlink" => "Shortlink",
            "remove_adjacent_posts" => "Adjacent posts",
            "remove_oembed_links" => "oEmbed links",
            "remove_rest_api_link" => "REST API link",
            "disable_emojis" => "WordPress emojis",
          ];

          echo '<div class="cdg-check-grid">';
          foreach ($items as $key => $label) {
            echo $this->check_item($key, (bool) $s[$key], $label); // phpcs:ignore WordPress.Security.EscapeOutput
          }
          echo "</div>";
        }
      );
    }

    // Dashboard widgets
    if ($this->want($only, "dash_widgets")) {
      $this->card(
        "Dashboard Widgets",
        "Hide WordPress core and plugin widgets from the admin dashboard.",
        function () use ($s) {
          $this->section_label("WordPress Core");

          $core_items = [
            "remove_welcome_panel" => "Welcome Panel",
            "remove_at_a_glance" => "At a Glance",
            "remove_activity" => "Activity",
            "remove_quick_draft" => "Quick Draft",
            "remove_wp_news" => "Events & News",
            "remove_site_health" => "Site Health Status",
            "remove_php_nag" => "PHP Update Nag",
            "remove_browser_nag" => "Browser Nag",
          ];

          echo '<div class="cdg-check-grid">';
          foreach ($core_items as $key => $label) {
            echo $this->check_item($key, (bool) $s[$key], $label); // phpcs:ignore WordPress.Security.EscapeOutput
          }
          echo "</div>";

          // Plugin widgets
          $this->section_label("Plugin Widgets");

          // Belt-and-suspenders: the capture already excludes these IDs, but
          // filter defensively here too in case the transient pre-dates this fix.
          $plugin_widgets = array_filter(
            CDG_Core_Cleanup::get_available_widgets(),
            fn($w) => !in_array($w["id"], CDG_Core_Cleanup::CORE_WIDGET_IDS, true)
          );

          $hidden = $s["hidden_dashboard_widgets"] ?? [];

          if (empty($plugin_widgets)) {
            echo '<div class="cdg-empty">' .
              esc_html__(
                "No plugin widgets detected yet. Visit the Dashboard once to populate this list.",
                "cdg-core"
              ) .
              "</div>";
          } else {
            echo '<div class="cdg-check-grid">';
            foreach ($plugin_widgets as $widget) {
              echo '<label class="cdg-check-item">' .
                '<input type="checkbox" name="hidden_dashboard_widgets[]" value="' .
                esc_attr($widget["id"]) .
                '"' .
                (in_array($widget["id"], $hidden, true) ? " checked" : "") .
                ">" .
                '<span class="cdg-check-box"></span>' .
                "<span>" .
                esc_html($widget["title"]) .
                ' <span class="cdg-widget-id">' .
                esc_html($widget["id"]) .
                "</span></span>" .
                "</label>";
            }
            echo "</div>";
          }
        }
      );
    }

  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: SECURITY
   * ═══════════════════════════════════════════════════════════ */

  private function tab_security(array $s): void
  {
    echo '<div class="cdg-notice cdg-notice-info">' .
      '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>' .
      "<div>" .
      esc_html__(
        "Security headers (X-Frame-Options, HSTS, X-XSS-Protection, X-Content-Type-Options) are handled by SpinupWP at the Nginx level. These settings complement Wordfence.",
        "cdg-core"
      ) .
      "</div>" .
      "</div>";

    $this->card(
      "Security Hardening",
      "Core WordPress security improvements.",
      function () use ($s) {
        $items = [
          "disable_xmlrpc" => [
            "Disable XML-RPC",
            "Common attack vector used for brute-force attacks.",
          ],
          "block_dangerous_uploads" => [
            "Block Dangerous Uploads",
            "Prevents .exe, .php, .js and other executable files from being uploaded.",
          ],
          "remove_powered_by" => [
            "Remove X-Powered-By Header",
            "Hides PHP and server information from HTTP responses.",
          ],
          "disable_code_editor" => [
            "Disable Code Editor",
            "Blocks the Theme Editor and Plugin Editor screens entirely (all roles), and hides the raw code view in the classic editor for non-administrators.",
          ],
        ];

        foreach ($items as $key => [$label, $hint]) {
          $this->row($label, $hint, $this->sw($key, (bool) $s[$key]));
        }
      }
    );

  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: SITE ACCESS
   * ═══════════════════════════════════════════════════════════ */

  private function tab_site_access(array $s): void
  {
    $env = CDG_Core_Site_Access::detect_environment($this->plugin);
    $home_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    $info_icon = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>';

    if (
      !function_exists("spinupwp_purge_site") &&
      ($s["site_password_enabled"] || $s["maintenance_enabled"])
    ) {
      echo '<div class="cdg-notice cdg-notice-warn">' . $info_icon . // phpcs:ignore WordPress.Security.EscapeOutput
        "<div>" .
        esc_html__("The SpinupWP plugin isn't active, so Core can't clear the page cache when you save. If this site has page caching, purge it after turning password protection or maintenance mode on, or visitors may still be served cached pages.", "cdg-core") .
        "</div></div>";
    }

    // ── Environment ────────────────────────────────────────────
    $env_badges = [
      "live" => '<span class="cdg-status-pill cdg-status-on"><i></i>Live</span>',
      "staging" => '<span class="cdg-status-pill cdg-status-always"><i></i>Staging</span>',
      "unknown" => '<span class="cdg-status-pill cdg-status-off"><i></i>Not set</span>',
    ];

    $this->card(
      "Staging Protection",
      "Tell Core which domain is the live site. On any other domain (a SpinupWP staging site, or a new site copied from the template) Core treats the site as staging and keeps it out of search engines.",
      function () use ($s, $env, $home_host, $env_badges) {
        $this->row(
          "Live Site URL",
          sprintf(
            /* translators: %s: current site host */
            __("The domain this site is live on, e.g. <code>https://example.com</code>. This site is currently on <code>%s</code>. Leave empty on the template site so copies made from it don't inherit a URL.", "cdg-core"),
            esc_html($home_host)
          ),
          '<input type="url" name="live_site_url" class="cdg-input" placeholder="https://example.com" value="' .
            esc_attr((string) $s["live_site_url"]) .
            '">'
        );

        if ($env === "staging") {
          $why = (string) $s["live_site_url"] !== ""
            ? sprintf(
              /* translators: 1: current host, 2: live URL */
              __("This site (<code>%1\$s</code>) doesn't match the Live Site URL (<code>%2\$s</code>), so it's treated as staging. If this <em>is</em> the live site, update the Live Site URL.", "cdg-core"),
              esc_html($home_host),
              esc_html((string) $s["live_site_url"])
            )
            : sprintf(
              /* translators: %s: environment type */
              __("No Live Site URL is set, but <code>WP_ENVIRONMENT_TYPE</code> is <code>%s</code>, so the site is treated as staging.", "cdg-core"),
              esc_html(wp_get_environment_type())
            );
        } elseif ($env === "live") {
          $why = __("This site is on the live domain. Staging protection is not applied here.", "cdg-core");
        } else {
          $why = __("Set a Live Site URL to turn staging protection on.", "cdg-core");
        }

        $this->row("Detected Environment", $why, $env_badges[$env] ?? "");

        $this->row(
          "Block Search Engines on Staging",
          "Sends <code>noindex</code> headers and meta tags, serves a <code>Disallow: /</code> robots.txt and turns off sitemaps, but only on staging. The <em>Discourage search engines</em> setting under Settings &rsaquo; Reading is never changed, so it can't be pushed to live by accident. On the live site the admin bar warns you if that setting is still ticked.",
          $this->sw("staging_noindex", (bool) $s["staging_noindex"])
        );
      }
    );

    // ── Password protection ────────────────────────────────────
    $this->card(
      "Password Protection",
      "Ask visitors for one shared password before they can see the front end. Anyone logged in gets through without it. Visitors who enter it stay unlocked for 30 days; changing the password locks everyone out again.",
      function () use ($s, $env) {
        $this->row(
          "Enable Password Protection",
          $env !== "staging" && $s["site_password_scope"] !== "always" && $s["site_password_enabled"]
            ? "<strong>Not active right now:</strong> it's set to staging only and this site isn't detected as staging."
            : "",
          $this->sw("site_password_enabled", (bool) $s["site_password_enabled"])
        );

        // Outside the dimmed sub-settings: maintenance mode's password
        // unlock uses this password even when protection is off.
        $this->row(
          "Password",
          "Shown here so you can share it with the client. It's a simple shared password, not a login, so don't reuse a real one. Maintenance mode can also use it to let the client in (see below).",
          '<input type="text" name="site_password" class="cdg-input" autocomplete="off" spellcheck="false" value="' .
            esc_attr((string) $s["site_password"]) .
            '">',
          true
        );

        echo '<div id="cdg-site-password-sub" class="' . ($s["site_password_enabled"] ? "" : "cdg-disabled") . '">';

        $this->row(
          "Where",
          "",
          $this->radio_group(
            "site_password_scope",
            [
              "staging" => ["Staging only", "Only when the site is detected as staging (see above)"],
              "always" => ["Everywhere", "Including the live domain, e.g. before launch"],
            ],
            (string) $s["site_password_scope"]
          ),
          true
        );

        echo "</div>";
      }
    );

    // ── Maintenance mode ───────────────────────────────────────
    $this->card(
      "Maintenance Mode",
      "Show visitors a maintenance page while you work. Anyone logged in who can edit content sees the normal site. Visitors get a <code>503 Service Unavailable</code> status, which tells search engines the outage is temporary.",
      function () use ($s) {
        $this->row(
          "Enable Maintenance Mode",
          "",
          $this->sw("maintenance_enabled", (bool) $s["maintenance_enabled"])
        );

        echo '<div id="cdg-maintenance-sub">';

        $unlock_hint = "Visitors still see the maintenance page on every URL, but anyone who enters the site password (set under <em>Password Protection</em> above) sees the whole site for 30 days. This works whether or not Password Protection is switched on. To send the client a page, add <code>?" . CDG_Core_Site_Access::UNLOCK_VAR . "</code> to its URL, e.g. <code>" . esc_html(home_url("/about/?" . CDG_Core_Site_Access::UNLOCK_VAR)) . "</code>: they get the password box first, then that page.";
        if ((string) $s["site_password"] === "") {
          $unlock_hint = "<strong>Set a password under Password Protection first.</strong> " . $unlock_hint;
        }
        $this->row(
          "Let In Visitors With the Site Password",
          $unlock_hint,
          $this->sw("maintenance_password_unlock", (bool) $s["maintenance_password_unlock"]),
          true
        );

        echo '<div id="cdg-maintenance-unlock-sub" class="' . ($s["maintenance_password_unlock"] ? "" : "cdg-disabled") . '">';
        $this->row(
          "Show a \"Have a password?\" Link",
          "A small link on the maintenance page that opens the password box. Turn it off to keep the page clean; the <code>?" . CDG_Core_Site_Access::UNLOCK_VAR . "</code> link still works.",
          $this->sw("maintenance_unlock_link", (bool) $s["maintenance_unlock_link"]),
          true
        );
        echo "</div>";

        $pages = get_pages([
          "post_status" => "publish,private,draft",
          "sort_column" => "post_title",
        ]);
        $options = '<option value="0">' . esc_html__("Built-in maintenance page", "cdg-core") . "</option>";
        foreach ((array) $pages as $page) {
          $status = $page->post_status === "publish" ? "" : " (" . $page->post_status . ")";
          $options .= '<option value="' . esc_attr((string) $page->ID) . '"' .
            selected((int) $s["maintenance_page_id"], (int) $page->ID, false) . ">" .
            esc_html(($page->post_title !== "" ? $page->post_title : "#" . $page->ID) . $status) .
            "</option>";
        }

        $edit_link = "";
        if ((int) $s["maintenance_page_id"] > 0 && get_post((int) $s["maintenance_page_id"])) {
          $edit_link = ' <a class="cdg-guide-link" href="' . esc_url((string) get_edit_post_link((int) $s["maintenance_page_id"])) . '">' . esc_html__("Edit page", "cdg-core") . "</a>";
        }

        $this->row(
          "Maintenance Page",
          "Build the page in Divi like any other page. Draft and private pages work, so it stays out of your navigation. Divi Theme Builder templates apply to it as normal: to hide the site header and footer, add a Theme Builder template with no header or footer and assign it to this page under <em>Use On &rsaquo; Pages &rsaquo; Specific Pages</em>." . $edit_link,
          '<select name="maintenance_page_id" class="cdg-select" id="cdg-maintenance-page">' . $options . "</select>",
          true
        );

        echo '<div id="cdg-maintenance-builtin" class="' . ((int) $s["maintenance_page_id"] > 0 ? "cdg-disabled" : "") . '">';
        $this->row(
          "Heading",
          "Used by the built-in page.",
          '<input type="text" name="maintenance_heading" class="cdg-input" value="' . esc_attr((string) $s["maintenance_heading"]) . '">',
          true
        );
        $this->row(
          "Message",
          "Used by the built-in page. Basic HTML such as links is allowed.",
          '<textarea name="maintenance_message" rows="3" class="cdg-input">' . esc_textarea((string) $s["maintenance_message"]) . "</textarea>",
          true
        );
        echo "</div>";

        echo "</div>";
      }
    );

    // ── Public preview links ───────────────────────────────────
    $this->card(
      "Public Preview Links",
      "Share a draft with someone who doesn't have a login. Drafts, pending and scheduled posts and pages get a <strong>Public Preview</strong> box in the editor with a <em>Create link</em> button. Publishing the post ends the link, and the old link then goes to the live page.",
      function () use ($s) {
        $this->row(
          "Enable Public Preview Links",
          "A preview link also gets past the site password and maintenance mode, but only for that one page. Preview pages are never indexed or cached.",
          $this->sw("public_preview_enabled", (bool) $s["public_preview_enabled"])
        );

        $options = "";
        foreach ([1 => "1 day", 3 => "3 days", 7 => "7 days", 14 => "14 days", 30 => "30 days", 90 => "90 days", 0 => "Never (until published or turned off)"] as $days => $label) {
          $options .= '<option value="' . esc_attr((string) $days) . '"' . selected((int) $s["public_preview_days"], $days, false) . ">" . esc_html($label) . "</option>";
        }

        echo '<div id="cdg-preview-sub" class="' . ($s["public_preview_enabled"] ? "" : "cdg-disabled") . '">';
        $this->row(
          "Links Expire After",
          "Counted from when each link was created. Changing this also applies to links that already exist.",
          '<select name="public_preview_days" class="cdg-select">' . $options . "</select>",
          true
        );
        echo "</div>";
      }
    );
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: PERFORMANCE
   * ═══════════════════════════════════════════════════════════ */

  /**
   * @param string[] $only Card keys to render; empty renders all.
   */
  private function tab_performance(array $s, array $only = []): void
  {
    if ($this->want($only, "gutenberg")) {
      $this->card(
        "Block Editor (Gutenberg)",
        "Control how Gutenberg CSS/JS are loaded across the site.",
        function () use ($s) {
          $this->row(
            "Mode",
            "",
            $this->radio_group(
              "gutenberg_mode",
              [
                "default" => ["Default", "WordPress default Gutenberg behavior"],
                "optimize" => [
                  "Optimize",
                  "Remove CSS/JS on non-block pages (recommended)",
                ],
                "disable" => [
                  "Disable",
                  "Disable block editor entirely — use Classic Editor",
                ],
              ],
              $s["gutenberg_mode"]
            )
          );
        }
      );
    }

    if ($this->want($only, "query")) {
      $this->card("Query Optimizations", "", function () use ($s) {
        $this->row(
          "Optimize Search Queries",
          "Adds post type limits to search queries to reduce database load.",
          $this->sw("optimize_search", $s["optimize_search"])
        );
        $this->row(
          "Optimize Archive Queries",
          "Limits fields returned for archive page listings.",
          $this->sw("optimize_archives", $s["optimize_archives"])
        );
        $this->row(
          "Remove s.w.org DNS Prefetch",
          "Removes the WordPress.org DNS prefetch hint from the document head.",
          $this->sw("remove_dns_prefetch", $s["remove_dns_prefetch"])
        );
      });
    }

    if ($this->want($only, "images")) {
      $this->card("Images", "", function () use ($s) {
        $this->row(
          "Native Lazy Loading",
          'Adds <code>loading="lazy"</code> and aspect-ratio CSS to images to reduce Cumulative Layout Shift.',
          $this->sw("enable_lazy_loading", $s["enable_lazy_loading"])
        );

        $this->row(
          "Always Remove medium_large",
          "Prevents WordPress from generating the 768px intermediate image size on upload.",
          $this->sw("remove_medium_large", $s["remove_medium_large"])
        );

        // Disable additional image sizes
        $sizes = CDG_Core_Performance::get_available_image_sizes_static();
        $disabled = $s["disabled_image_sizes"] ?? [];

        if (!empty($sizes)) {
          $size_checks = "";
          foreach ($sizes as $name => $data) {
            $size_checks .= $this->check_item(
              "disabled_image_sizes[]",
              in_array($name, $disabled, true),
              "{$name} ({$data["width"]}×{$data["height"]})",
              $name
            );
          }
          $this->row(
            "Disable Image Sizes",
            "Stop WordPress from generating specific sizes on upload.",
            '<div class="cdg-check-list">' . $size_checks . "</div>"
          );
        }

      });
    }

    if ($this->want($only, "revisions")) {
      $this->card(
        "Post Revisions",
        "Limit how many revisions WordPress keeps per post to reduce database bloat.",
        function () use ($s) {
          $mode = $s["post_revisions_mode"];
          $limit = absint($s["post_revisions_limit"]);

          $limited_label =
            "Limited &mdash; keep " .
            '<input type="number" name="post_revisions_limit" value="' .
            esc_attr($limit) .
            '" min="1" max="100" class="cdg-input-inline"' .
            ($mode !== "limited" ? " disabled" : "") .
            ">" .
            " revisions per post";

          $this->row(
            "Revision Policy",
            "",
            $this->radio_group_raw(
              "post_revisions_mode",
              [
                "unlimited" => [
                  "Unlimited",
                  "WordPress default — keep all revisions",
                ],
                "limited" => [$limited_label, ""],
                "disabled" => ["Disabled", "Never save post revisions"],
              ],
              $mode
            )
          );
        }
      );
    }

    if ($this->want($only, "dbcleanup")) {
      $this->card(
        "Database Cleanup",
        "Reduce database bloat without touching anything still in use.",
        function () use ($s) {
          $this->row(
            "Clean Up Expired Transients",
            "Daily cron removes transients whose expiration has already passed. Only ever touches rows WordPress itself already considers dead &#8212; safe alongside Divi&#8217;s own caching.",
            $this->sw(
              "cleanup_expired_transients",
              $s["cleanup_expired_transients"]
            )
          );
        }
      );
    }

    if ($this->want($only, "heartbeat")) {
      $this->card(
        "WordPress Heartbeat",
        "Control how often WordPress polls the server to maintain sessions and enable autosave.",
        function () use ($s) {
          $this->row(
            "Admin Heartbeat",
            "",
            '<select name="heartbeat_admin" class="cdg-select">' .
              $this->select_options(
                [
                  "default" => "WordPress Default",
                  "60" => "60 seconds (recommended)",
                  "120" => "120 seconds",
                  "disable" => "Disabled",
                ],
                $s["heartbeat_admin"]
              ) .
              "</select>"
          );

          $this->row(
            "Frontend Heartbeat",
            "",
            '<select name="heartbeat_frontend" class="cdg-select">' .
              $this->select_options(
                [
                  "default" => "WordPress Default",
                  "120" => "120 seconds",
                  "disable" => "Disabled (recommended)",
                ],
                $s["heartbeat_frontend"]
              ) .
              "</select>"
          );

          $this->row(
            "Exception: Divi Visual Builder",
            "Keep heartbeat active while the Divi builder is open, even if disabled above.",
            $this->sw(
              "heartbeat_exception_builder",
              $s["heartbeat_exception_builder"]
            )
          );
        }
      );
    }

    if ($this->want($only, "uploads")) {
      $this->card(
        "Media &amp; Uploads",
        "Allow additional file types in the Media Library. Enable only what&#8217;s needed; restrict to admins where possible.",
        function () use ($s) {
          // SVG
          $this->section_label("SVG Files");
          $this->row(
            "Allow SVG Uploads",
            "SVGs can contain malicious code &#8212; restrict to admins when possible.",
            $this->sw("enable_svg_uploads", $s["enable_svg_uploads"])
          );
          $this->row(
            "Restrict to Administrators",
            "Only users with <code>manage_options</code> can upload SVGs.",
            $this->sw("svg_admin_only", $s["svg_admin_only"]),
            true,
            "cdg-svg-admin-row",
            !$s["enable_svg_uploads"] ? "cdg-disabled" : ""
          );

          // Fonts
          $this->section_label("Font Files", "OTF, TTF, WOFF, WOFF2");
          $this->row(
            "Allow Font Uploads",
            "Enables custom font files for use with Divi or custom CSS.",
            $this->sw("enable_font_uploads", $s["enable_font_uploads"])
          );
          $this->row(
            "Restrict to Administrators",
            "Only users with <code>manage_options</code> can upload font files.",
            $this->sw("font_admin_only", $s["font_admin_only"]),
            true,
            "cdg-font-admin-row",
            !$s["enable_font_uploads"] ? "cdg-disabled" : ""
          );

          // Lottie
          $this->section_label("Lottie Animations", ".json, .lottie");
          $this->row(
            "Allow Lottie Uploads",
            "Enables .json and .lottie files for animation libraries.",
            $this->sw("enable_lottie_uploads", $s["enable_lottie_uploads"])
          );
          $this->row(
            "Restrict to Administrators",
            "Only users with <code>manage_options</code> can upload Lottie files.",
            $this->sw("lottie_admin_only", $s["lottie_admin_only"]),
            true,
            "cdg-lottie-admin-row",
            !$s["enable_lottie_uploads"] ? "cdg-disabled" : ""
          );
        }
      );
    }

    if ($this->want($only, "webp")) {
      $this->card(
        "Image Optimization",
        "Optimize images as they are uploaded. WebP files are served on the front end; originals are kept unless you compress them.",
        function () use ($s) {
          $this->row(
            "Optimize Images on Upload",
            "Applies to JPG and PNG uploads, including every generated size.",
            $this->sw("enable_webp", !empty($s["enable_webp"]))
          );

          echo '<div id="cdg-webp-sub-settings" class="' .
            (empty($s["enable_webp"]) ? "cdg-disabled" : "") .
            '">';

          $this->row(
            "Mode",
            "",
            $this->radio_group(
              "webp_mode",
              [
                "convert"  => ["Convert only", "Writes a WebP copy next to each image. Originals are untouched."],
                "compress" => ["Compress only", "Re-encodes the original JPG/PNG in place at the level below."],
                "both"     => ["Convert + Compress", "Makes the WebP first, then compresses the original."],
              ],
              (string) ($s["webp_mode"] ?? "convert")
            ),
            true,
            "",
            "cdg-row-stack"
          );

          $this->row(
            "Compression Level",
            "Quality from 1 to 100. Around 80 is a good balance of size and sharpness; lower is smaller.",
            '<input type="number" name="webp_quality" value="' .
              esc_attr((int) ($s["webp_quality"] ?? 80)) .
              '" min="1" max="100" class="cdg-input-inline">',
            true
          );

          $this->row(
            "Resize Large Uploads",
            "Proportionally shrinks images wider than the max width. Never enlarges, and applies to new uploads only.",
            $this->sw("webp_resize", !empty($s["webp_resize"])),
            true
          );

          $this->row(
            "Max Width (px)",
            "For example, a 6,000px upload becomes 2,400px wide with the height scaled to match.",
            '<input type="number" name="webp_max_width" value="' .
              esc_attr((int) ($s["webp_max_width"] ?? 2400)) .
              '" min="320" max="10000" step="10" class="cdg-input-inline">',
            true,
            "cdg-webp-resize-row",
            empty($s["webp_resize"]) ? "cdg-disabled" : ""
          );

          $this->row(
            "Keep Backups For (days)",
            "How long the originals backup zip is kept before it is deleted automatically. Between 7 and 90 days.",
            '<input type="number" name="webp_backup_retention_days" value="' .
              esc_attr((int) ($s["webp_backup_retention_days"] ?? 30)) .
              '" min="7" max="90" class="cdg-input-inline">',
            true
          );

          $this->section_label("Existing Images");
          $this->webp_tools_markup();

          echo "</div>";
        }
      );
    }
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: ADMIN
   * ═══════════════════════════════════════════════════════════ */

  /**
   * @param string[] $only Card keys to render; empty renders all.
   */
  private function tab_admin(array $s, array $only = []): void
  {
    if ($this->want($only, "login")) {
      $this->card(
        "Login Page",
        "Customize the WordPress login page with site branding and a cleaner experience.",
        function () use ($s) {
          $this->row(
            "Enable Custom Login",
            "Replaces the WordPress logo with the site logo, applies the site accent color, and styles the form as a card.",
            $this->sw("enable_custom_login", $s["enable_custom_login"])
          );

          $sub_class = !$s["enable_custom_login"] ? "cdg-disabled" : "";
          echo '<div id="cdg-login-sub-settings" class="' .
            esc_attr($sub_class) .
            '">';

          // Logo upload
          $logo_id = absint($s["login_logo_id"] ?? 0);
          $logo_src = $logo_id
            ? wp_get_attachment_image_url($logo_id, "thumbnail")
            : "";

          $logo_control =
            '<div class="cdg-media-picker">' .
            '<input type="hidden" name="login_logo_id" id="cdg-login-logo-id" value="' .
            esc_attr($logo_id ?: "") .
            '">' .
            '<div class="cdg-media-preview" id="cdg-login-logo-preview"' .
            ($logo_src ? "" : ' style="display:none;"') .
            ">" .
            '<img id="cdg-login-logo-img" src="' .
            esc_url($logo_src) .
            '" alt="">' .
            "</div>" .
            '<div class="cdg-media-btns">' .
            '<button type="button" class="cdg-btn cdg-btn-secondary" id="cdg-login-logo-upload">' .
            esc_html($logo_id ? "Change Logo" : "Select Logo") .
            "</button>" .
            '<button type="button" class="cdg-btn cdg-btn-link" id="cdg-login-logo-remove"' .
            ($logo_id ? "" : ' style="display:none;"') .
            ">Remove</button>" .
            "</div>" .
            "</div>";

          $this->row(
            "Login Logo",
            "Displayed in place of the WordPress logo on the login page. Leave empty to use the site&#8217;s Customizer logo, or the WordPress logo if none is set.",
            $logo_control,
            true
          );

          $this->row(
            "Hide &#8220;Back to Site&#8221; Link",
            "Removes the <code>#backtoblog</code> link beneath the login form.",
            $this->sw(
              "login_hide_backtoblog",
              $s["login_hide_backtoblog"]
            ),
            true
          );

          $this->row(
            "Hide Register Link",
            "Hides the Register link. Only relevant when user registration is enabled in Settings.",
            $this->sw(
              "login_hide_register_link",
              $s["login_hide_register_link"]
            ),
            true
          );

          $this->row(
            "Hide Language Switcher",
            "Removes the language dropdown added in WordPress 5.9+.",
            $this->sw(
              "login_hide_language_switcher",
              $s["login_hide_language_switcher"]
            ),
            true
          );

          echo "</div>";

          $this->row(
            "Generic Error Messages",
            'Replaces specific error messages like &#8220;The password you entered for <em>username</em> is incorrect&#8221; with a generic message to prevent user enumeration.',
            $this->sw("login_generic_errors", $s["login_generic_errors"])
          );
        }
      );
    }

    if ($this->want($only, "branding")) {
      $this->card(
        "Admin Branding",
        "Customize the WordPress admin footer with CDG branding.",
        function () use ($s) {
          $this->row(
            "Enable Custom Footer",
            "Replaces &#8220;Thank you for creating with WordPress&#8221; with custom text.",
            $this->sw("enable_admin_branding", $s["enable_admin_branding"])
          );

          $this->row(
            "Footer Text",
            "HTML allowed &#8212; links, <code>em</code>, <code>strong</code> are supported.",
            '<input type="text" name="admin_footer_text" value="' .
              esc_attr($s["admin_footer_text"]) .
              '" class="cdg-input" style="width:320px;">'
          );
        }
      );
    }

    if ($this->want($only, "theme_color")) {
      $this->card(
        "Browser Theme Color",
        'Controls the <code>&lt;meta name="theme-color"&gt;</code> tag used by mobile browsers to tint the address bar.',
        function () use ($s) {
          $this->row(
            "Mode",
            "",
            $this->radio_group(
              "theme_color_mode",
              [
                "auto" => [
                  "Auto",
                  "Reads Divi&#8217;s accent color automatically",
                ],
                "custom" => ["Custom", "Use a manually specified hex color"],
                "disabled" => [
                  "Disabled",
                  "Do not output a theme-color meta tag",
                ],
              ],
              $s["theme_color_mode"]
            )
          );

          $hex = esc_attr($s["theme_color_hex"]);
          $this->row(
            "Custom Color",
            "Only used when mode is set to &#8220;Custom&#8221;. Enter a valid hex value.",
            '<div class="cdg-color-row">' .
              '<div class="cdg-color-swatch" id="cdg-color-swatch" style="background-color:' .
              $hex .
              ';"></div>' .
              '<input type="text" name="theme_color_hex" value="' .
              $hex .
              '" class="cdg-input cdg-input-w100" placeholder="#F34F27">' .
              "</div>",
            false,
            "cdg-custom-color-row",
            $s["theme_color_mode"] !== "custom" ? "cdg-disabled" : ""
          );
        }
      );
    }

    if ($this->want($only, "notices")) {
      $this->card(
        "Admin Notices",
        "Plugins and themes fill the top of admin screens with banners: reviews, upsells, update reminders. This moves them into a <strong>Notices</strong> button in the admin bar, with a count, so they're one click away instead of in the way.",
        function () use ($s) {
          $this->row(
            "Move Notices to the Admin Bar",
            "Notices that confirm something you just did (&#8220;Post updated&#8221;, &#8220;Settings saved&#8221;), CDG Core&#8217;s own notices, and WordPress warnings about crashed or paused plugins stay where they are.",
            $this->sw("hide_admin_notices", (bool) $s["hide_admin_notices"])
          );
        }
      );
    }

    if ($this->want($only, "admin_css")) {
      $this->card(
        "Custom Admin CSS",
        "Raw CSS injected into every admin page via <code>&lt;style&gt;</code> in the <code>&lt;head&gt;</code>.",
        function () use ($s) {
          echo '<div class="cdg-textarea-wrap">';
          echo '<textarea name="custom_admin_css" rows="12" class="cdg-input cdg-input-mono" style="width:100%;">' .
            esc_textarea($s["custom_admin_css"]) .
            "</textarea>";
          echo "</div>";
        }
      );
    }
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: ROLES
   * ═══════════════════════════════════════════════════════════ */

  /**
   * Static capability comparison for the Roles tab's "Role Capabilities"
   * card. Mirrors CDG_Core_Roles::MANAGER_BLOCKLIST and the fact that
   * Staff is an exact clone of Editor — kept here as an editorial summary
   * rather than computed live, since it groups individual capability
   * strings into reader-facing categories. Update alongside
   * MANAGER_BLOCKLIST if that list ever changes.
   */
  private function capability_matrix(): void
  {
    $rows = [
      [
        __("Content", "cdg-core"),
        __("Posts, pages, media, comments", "cdg-core"),
        true,
        true,
        true,
      ],
      [
        __("Appearance", "cdg-core"),
        __("Themes, menus, widgets, customizer", "cdg-core"),
        true,
        true,
        false,
      ],
      [
        __("Site Settings", "cdg-core"),
        __("Settings pages, General, Permalinks…", "cdg-core"),
        true,
        true,
        false,
      ],
      [
        __("Plugins & Theme Files", "cdg-core"),
        __("Install, update, delete, edit", "cdg-core"),
        true,
        false,
        false,
      ],
      [
        __("User Management", "cdg-core"),
        __("Create, edit, delete, promote", "cdg-core"),
        true,
        false,
        false,
      ],
      [
        __("Core Updates & File Editor", "cdg-core"),
        __("update_core, edit_files", "cdg-core"),
        true,
        false,
        false,
      ],
    ];

    $check = '<span class="cdg-cap-full"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg></span>';
    $none  = '<span class="cdg-cap-none"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="5" y1="12" x2="19" y2="12"/></svg></span>';

    echo '<div class="cdg-matrix-wrap"><table class="cdg-matrix"><thead><tr>';
    echo "<th>" . esc_html__("Capability area", "cdg-core") . "</th>";
    echo '<th class="cdg-matrix-role">' . esc_html__("Administrator", "cdg-core") . "</th>";
    echo '<th class="cdg-matrix-role">' . esc_html__("Manager", "cdg-core") . "</th>";
    echo '<th class="cdg-matrix-role">' . esc_html__("Staff", "cdg-core") . "</th>";
    echo "</tr></thead><tbody>";

    foreach ($rows as $row) {
      [$label, $sub, $admin, $manager, $staff] = $row;
      echo "<tr>";
      echo '<td class="cdg-matrix-cap">' . esc_html($label) . '<span class="cdg-matrix-cap-sub">' . esc_html($sub) . "</span></td>";
      echo '<td class="cdg-matrix-role">' . ($admin ? $check : $none) . "</td>"; // phpcs:ignore WordPress.Security.EscapeOutput
      echo '<td class="cdg-matrix-role">' . ($manager ? $check : $none) . "</td>"; // phpcs:ignore WordPress.Security.EscapeOutput
      echo '<td class="cdg-matrix-role">' . ($staff ? $check : $none) . "</td>"; // phpcs:ignore WordPress.Security.EscapeOutput
      echo "</tr>";
    }

    echo "</tbody></table></div>";
    echo '<p class="cdg-matrix-foot">' .
      wp_kses_post(
        __(
          "Capabilities added by other plugins (Divi, Wordfence, Yoast&#8230;) on top of Administrator carry through to Manager automatically &#8212; only the six areas above are ever removed. Use <code>Rebuild Roles</code> below if a third-party plugin adds new capabilities after Manager was first created.",
          "cdg-core"
        )
      ) .
      "</p>";
  }

  private function tab_roles(array $s): void
  {
    $enabled = (bool) $s["enable_custom_roles"];
    $roles_rebuilt = isset($_GET["roles-rebuilt"]) && $_GET["roles-rebuilt"] === "true";

    $status_badge = '<span class="cdg-status-pill ' .
      ($enabled ? "cdg-status-on" : "cdg-status-off") .
      '"><i></i>' .
      ($enabled ? esc_html__("Active", "cdg-core") : esc_html__("Off", "cdg-core")) .
      "</span>";

    $this->card(
      "Custom Roles",
      "Creates dedicated Manager/Staff roles for client users, and auto-assigns native Administrator to CDG staff by email, separate from the default WordPress role-assignment flow. Off by default.",
      function () use ($enabled) {
        $this->row(
          "Enable Custom Roles",
          "Registers two roles: <strong>Manager</strong> (Administrator capabilities minus plugin/theme installs, user management, and core updates) and <strong>Staff</strong> (clone of Editor &#8212; content only). Also required for the Agency Email auto-assignment below to have any effect.",
          $this->sw("enable_custom_roles", $enabled)
        );
      },
      "",
      "",
      $status_badge
    );

    $sub_class = !$enabled ? "cdg-disabled" : "";
    echo '<div id="cdg-roles-sub-settings" class="cdg-card-stack ' . esc_attr($sub_class) . '">';

    $this->card(
      "Role Capabilities",
      "What each role can actually do, at a glance &#8212; Manager is Administrator minus four areas; Staff is an exact clone of Editor.",
      function () {
        $this->capability_matrix();
      }
    );

    $this->card(
      "Agency Access",
      sprintf(
        /* translators: %s: the hard-coded default Agency email */
        __("Any account recognized as Agency is automatically switched to WordPress's native <strong>Administrator</strong> role &#8212; not a lookalike clone &#8212; replacing whatever role it currently has, when an administrator creates the account or edits its profile. After that, logging in restores the role if it was changed. An account someone registers for themselves is never switched. Recognition is generous: the configured Agency Email below, the hard-coded default <code>%s</code> (always counts, even if you change the email above), or the username <code>cdgsupport</code>. Agency also always bypasses this plugin's own Sidebar tab visibility rules (Sidebar Menu Items, Custom Menu Links, and Plugin Visibility), regardless of what those rules target &#8212; independent of the Enable Custom Roles toggle.", "cdg-core"),
        CDG_Core_Roles::DEFAULT_AGENCY_EMAIL
      ),
      function () use ($s) {
        $this->row(
          "Agency Email",
          "The primary email match. The hard-coded default and the <code>cdgsupport</code> username also count in addition to whatever you put here, and self-heal if the Agency account is ever reassigned.",
          '<input type="email" name="agency_email" value="' . esc_attr($s["agency_email"]) . '" placeholder="' . esc_attr(CDG_Core_Roles::DEFAULT_AGENCY_EMAIL) . '" class="cdg-input">'
        );
      },
      "",
      "",
      '<span class="cdg-status-pill cdg-status-always"><i></i>' . esc_html__("Always Administrator", "cdg-core") . "</span>"
    );

    $this->card(
      "Role Visibility",
      "Controls what shows up in the role-assignment dropdown &#8212; not who can do what.",
      function () use ($s) {
        $this->row(
          "Hide Default WordPress Roles",
          "Removes Editor, Author, Contributor, and Subscriber from the Add User / Edit User / Bulk Edit role dropdowns, so only Administrator, Manager, and Staff can be newly assigned. Administrator always stays selectable there. Existing users keep whatever role they already have &#8212; nothing is reassigned automatically. Also hides those four roles' columns on the Sidebar tab's Plugin Visibility list, since they can't be newly assigned anyway.",
          $this->sw("hide_native_roles", $s["hide_native_roles"])
        );
      }
    );

    $this->card(
      "Maintenance",
      "Re-clones Manager and Staff from the site's <em>current</em> Administrator/Editor capabilities. Roles are normally only (re)created when missing, so a role created before another plugin added its own capabilities to Administrator won't pick those up on its own &#8212; use this to force a refresh if Manager or Staff is missing access another plugin grants to Administrator/Editor.",
      function () use ($roles_rebuilt) {
        $this->row(
          "Rebuild Roles",
          "",
          '<button type="submit" name="cdg_core_rebuild_roles" value="1" class="cdg-btn cdg-btn-warn">' .
            '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>' .
            esc_html__("Rebuild Roles", "cdg-core") .
            "</button>"
        );
        if ($roles_rebuilt) {
          echo '<div class="cdg-inline-success">' .
            '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 6L9 17l-5-5"/></svg>' .
            esc_html__("Rebuilt just now, from the current Administrator/Editor capabilities.", "cdg-core") .
            "</div>";
        }
      },
      "cdg-card-warn",
      '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>'
    );

    echo "</div>";
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: SIDEBAR
   * ═══════════════════════════════════════════════════════════ */

  /**
   * Render a single custom-link repeater row.
   *
   * @param int|string $index  Numeric index (or __INDEX__ for the JS template).
   * @param array      $link   Saved link data; empty array for a blank row.
   */
  private function render_custom_link_row($index, array $link = [], array $rules = []): void
  {
    $i          = esc_attr((string) $index);
    $id         = esc_attr($link["id"]     ?? "");
    $title      = esc_attr($link["title"]  ?? "");
    $icon       = esc_attr($link["icon"]   ?? "admin-generic");
    $url        = esc_attr($link["link"]   ?? "");
    $target     = ($link["target"] ?? "_self") === "_blank" ? "_blank" : "_self";
    $hidden_for = array_values(array_map("strval", (array) ($link["hidden_for"] ?? [])));

    // Existing (saved) links start collapsed to a summary line; a freshly
    // added, still-empty link starts open since it needs input right away.
    $has_data   = ($link["title"] ?? "") !== "" || ($link["link"] ?? "") !== "";
    $item_class =
      "cdg-custom-link-item cdg-icon-field" .
      ($has_data ? " cdg-cli-collapsed" : "");
    $toggle_label = $has_data ? __("Expand", "cdg-core") : __("Collapse", "cdg-core");

    $url_raw     = (string) ($link["link"] ?? "");
    $url_display = $url_raw !== "" ? (wp_parse_url($url_raw, PHP_URL_HOST) ?: $url_raw) : __("No URL set", "cdg-core");
    $target_label = $target === "_blank" ? __("New tab", "cdg-core") : __("Same window", "cdg-core");

    $hidden_labels = [];
    foreach ($hidden_for as $rid) {
      if (isset($rules[$rid])) {
        $hidden_labels[] = $rules[$rid]["name"];
      }
    }
    $hidden_summary = empty($hidden_labels)
      ? __("Visible to everyone", "cdg-core")
      : sprintf(
        /* translators: %s: comma-separated list of rule names */
        __("Hidden by %s", "cdg-core"),
        implode(", ", $hidden_labels)
      );
    ?>
    <div class="<?php echo esc_attr($item_class); ?>">
      <div class="cdg-custom-link-header">
        <div class="cdg-custom-link-header-top">
          <button type="button" class="cdg-cli-toggle" title="<?php echo esc_attr($toggle_label); ?>">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 6 15 12 9 18"/></svg>
          </button>
          <button type="button" class="cdg-icon-picker-btn" title="<?php esc_attr_e("Choose icon", "cdg-core"); ?>">
            <span class="dashicons dashicons-<?php echo $icon; ?>" data-icon="<?php echo $icon; ?>"></span>
          </button>
          <input type="hidden" name="custom_menu_links[<?php echo $i; ?>][id]"   value="<?php echo $id; ?>">
          <input type="hidden" name="custom_menu_links[<?php echo $i; ?>][icon]" class="cdg-icon-value" value="<?php echo $icon; ?>">
          <input type="text"
                 name="custom_menu_links[<?php echo $i; ?>][title]"
                 value="<?php echo $title; ?>"
                 placeholder="<?php esc_attr_e("Link title\xe2\x80\xa6", "cdg-core"); ?>"
                 class="cdg-input cdg-custom-link-title">
          <button type="button" class="cdg-custom-link-remove cdg-btn-icon" title="<?php esc_attr_e("Remove", "cdg-core"); ?>">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          </button>
        </div>
        <div class="cdg-custom-link-meta">
          <span><?php echo esc_html($url_display); ?></span>
          <span class="cdg-cli-meta-sep" aria-hidden="true">&middot;</span>
          <span><?php echo esc_html($target_label); ?></span>
          <span class="cdg-cli-meta-sep" aria-hidden="true">&middot;</span>
          <span><?php echo esc_html($hidden_summary); ?></span>
        </div>
      </div>
      <div class="cdg-custom-link-body">
        <div class="cdg-row">
          <?php $this->row(
            "URL",
            "Full URL for the link. Use a complete address (e.g. https://&hellip;) for external links.",
            '<input type="url" name="custom_menu_links[' . $i . '][link]" value="' . $url . '" placeholder="https://&hellip;" class="cdg-input">'
          ); ?>
        </div>
        <div class="cdg-row">
          <?php
          $target_opts = [
            "_self"  => ["Same window", ""],
            "_blank" => ["New tab",     ""],
          ];
          $this->row(
            "Open in",
            "",
            $this->radio_group_raw("custom_menu_links[{$i}][target]", $target_opts, $target)
          );
          ?>
        </div>
        <div class="cdg-row">
          <?php $this->row(
            "Hidden For Rules",
            "Users matching any of the selected rules will <strong>not</strong> see this link in the sidebar.",
            $this->rules_dropdown("custom_menu_links[{$i}][hidden_for]", $hidden_for, $rules)
          ); ?>
        </div>
      </div>
    </div>
    <?php
  }

  /**
   * Render a single row of the Visibility Rules repeater. Each rule stores
   * an ID, a display name, a set of role slugs, and a set of user IDs; every
   * "Hidden For Rules" dropdown elsewhere on this tab references those IDs.
   *
   * @param int|string $index  Numeric index (or __INDEX__ for the JS template).
   * @param array      $rule   Saved rule data; empty array for a blank row.
   */
  private function render_rule_row($index, array $rule = []): void
  {
    $i     = esc_attr((string) $index);
    $id    = esc_attr($rule["id"]   ?? "");
    $name  = esc_attr($rule["name"] ?? "");
    $roles = array_map("strval", (array) ($rule["roles"] ?? []));
    $users = array_map("intval",  (array) ($rule["users"] ?? []));

    $all_roles = wp_roles()->get_names();
    $all_roles = array_map("translate_user_role", $all_roles);

    // Pre-resolve the assigned users so the picker can show their labels
    // even before its dropdown is opened. Only the assigned ones are loaded
    // here — the picker itself is a lightweight click-to-add flow (see
    // rules_user_picker() below) instead of an eager list of every account.
    $assigned_users = [];
    if (!empty($users)) {
      foreach (get_users(["include" => $users, "fields" => ["ID", "display_name", "user_email"]]) as $u) {
        $assigned_users[(int) $u->ID] = [
          "id"    => (int) $u->ID,
          "label" => sprintf("%s (%s)", $u->display_name, $u->user_email),
        ];
      }
    }

    $has_data     = ($rule["name"] ?? "") !== "";
    $item_class   = "cdg-rule-item" . ($has_data ? " cdg-rule-collapsed" : "");
    $roles_count  = count($roles);
    $users_count  = count($users);
    $summary_bits = [];
    if ($roles_count) {
      $summary_bits[] = sprintf(_n("%d role", "%d roles", $roles_count, "cdg-core"), $roles_count);
    }
    if ($users_count) {
      $summary_bits[] = sprintf(_n("%d user", "%d users", $users_count, "cdg-core"), $users_count);
    }
    $summary = empty($summary_bits) ? __("No targets", "cdg-core") : implode(" \xc2\xb7 ", $summary_bits);
    ?>
    <div class="<?php echo esc_attr($item_class); ?>">
      <div class="cdg-rule-header">
        <button type="button" class="cdg-rule-toggle" title="<?php esc_attr_e("Expand", "cdg-core"); ?>">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 6 15 12 9 18"/></svg>
        </button>
        <svg class="cdg-rule-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
        <input type="hidden" name="visibility_rules[<?php echo $i; ?>][id]" value="<?php echo $id; ?>" class="cdg-rule-id">
        <input type="text"
               name="visibility_rules[<?php echo $i; ?>][name]"
               value="<?php echo $name; ?>"
               placeholder="<?php esc_attr_e("Rule name\xe2\x80\xa6 (e.g. Managers)", "cdg-core"); ?>"
               class="cdg-input cdg-rule-name">
        <span class="cdg-rule-summary"><?php echo esc_html($summary); ?></span>
        <button type="button" class="cdg-rule-remove cdg-btn-icon" title="<?php esc_attr_e("Remove", "cdg-core"); ?>">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <div class="cdg-rule-body">
        <div class="cdg-row">
          <?php
          $role_checks = "";
          foreach ($all_roles as $role_slug => $label) {
            $role_checks .= $this->check_item(
              "visibility_rules[{$i}][roles][]",
              in_array($role_slug, $roles, true),
              (string) $label,
              (string) $role_slug
            );
          }
          $this->row(
            "Assign to Roles",
            "Every user with any of these roles matches this rule.",
            '<div class="cdg-check-list">' . $role_checks . "</div>"
          );
          ?>
        </div>
        <div class="cdg-row">
          <?php $this->row(
            "Assign to Users",
            "Match specific accounts by name or email, in addition to any roles above.",
            $this->rules_user_picker("visibility_rules[{$i}][users]", $assigned_users)
          ); ?>
        </div>
      </div>
    </div>
    <?php
  }

  /**
   * A compact multi-select for the "Hidden For Rules" fields: renders a
   * button showing the selected rules as chips, plus a checkbox panel
   * underneath. Hidden checkbox inputs carry the submitted values so the
   * form still works if JS never boots.
   *
   * @param string $name_prefix  Form name (without the trailing []).
   * @param array  $selected     Rule IDs currently selected.
   * @param array  $rules        rule_id => rule row (name, etc.)
   */
  private function rules_dropdown(string $name_prefix, array $selected, array $rules): string
  {
    $name = esc_attr($name_prefix);

    if (empty($rules)) {
      return '<div class="cdg-rules-empty-hint">' .
        esc_html__("Add a rule under Visibility Rules above to hide items.", "cdg-core") .
        "</div>";
    }

    $chip_html = "";
    foreach ($selected as $rid) {
      if (!isset($rules[$rid])) {
        continue;
      }
      $chip_html .= '<span class="cdg-rules-chip">' . esc_html($rules[$rid]["name"]) . '</span>';
    }
    $placeholder = $chip_html === ""
      ? '<span class="cdg-rules-placeholder">' . esc_html__("Select\xe2\x80\xa6", "cdg-core") . "</span>"
      : "";

    $panel_rows = "";
    foreach ($rules as $rid => $rule) {
      $panel_rows .= '<label class="cdg-rules-option">' .
        '<input type="checkbox" name="' . $name . '[]" value="' . esc_attr($rid) . '"' .
        (in_array($rid, $selected, true) ? " checked" : "") . '>' .
        '<span class="cdg-check-box"></span>' .
        '<span>' . esc_html($rule["name"]) . '</span>' .
        '</label>';
    }

    return '<div class="cdg-rules-dropdown">' .
      '<button type="button" class="cdg-rules-trigger">' .
      '<span class="cdg-rules-chips">' . $chip_html . $placeholder . '</span>' .
      '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"/></svg>' .
      '</button>' .
      '<div class="cdg-rules-panel" hidden>' . $panel_rows . '</div>' .
      '</div>';
  }

  /**
   * User picker for the Visibility Rules card. Renders one hidden input per
   * already-assigned user, a search box, and (JS-populated) a live-searched
   * suggestion list. Server side, only the [][id] values submit — matching
   * how it's sanitized in CDG_Core_Visibility_Rules::sanitize().
   *
   * @param string                              $name_prefix
   * @param array<int, array{id:int,label:string}> $assigned
   */
  private function rules_user_picker(string $name_prefix, array $assigned): string
  {
    $name = esc_attr($name_prefix);
    $chips = "";
    foreach ($assigned as $u) {
      $chips .= '<span class="cdg-rules-user-chip" data-id="' . esc_attr((string) $u["id"]) . '">' .
        '<span>' . esc_html($u["label"]) . '</span>' .
        '<button type="button" class="cdg-rules-user-remove" title="' . esc_attr__("Remove", "cdg-core") . '" aria-label="' . esc_attr__("Remove", "cdg-core") . '">&times;</button>' .
        '<input type="hidden" name="' . $name . '[]" value="' . esc_attr((string) $u["id"]) . '">' .
        '</span>';
    }
    // AJAX endpoint uses admin-ajax with a nonce; see wp_ajax hook in this class.
    $nonce = wp_create_nonce("cdg_core_user_search");

    return '<div class="cdg-user-picker" data-name="' . $name . '" data-nonce="' . esc_attr($nonce) . '">' .
      '<div class="cdg-user-chips">' . $chips . '</div>' .
      '<input type="text" class="cdg-input cdg-user-search" placeholder="' . esc_attr__("Search users by name or email\xe2\x80\xa6", "cdg-core") . '">' .
      '<div class="cdg-user-suggestions" hidden></div>' .
      '</div>';
  }

  private function tab_sidebar(array $s): void
  {
    $captured_items = CDG_Core_Plugin_Visibility::get_captured_menu_items();
    $entry_names    = (array) ($s["sidebar_entry_names"]  ?? []);
    $entry_hidden   = (array) ($s["sidebar_entry_hidden"] ?? []);
    $submenu_names  = (array) ($s["sidebar_submenu_names"]  ?? []);
    $submenu_hidden = (array) ($s["sidebar_submenu_hidden"] ?? []);
    $custom_links   = array_values((array) ($s["custom_menu_links"]   ?? []));

    // rule_id => rule row. Also expose it to the JS-cloned templates below
    // so a newly added row's "Hidden For Rules" dropdown has options.
    $rules       = CDG_Core_Visibility_Rules::get_rules($this->plugin);
    $rules_saved = array_values((array) ($s["visibility_rules"] ?? []));

    echo '<div class="cdg-notice cdg-notice-info">' .
      '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>' .
      "<div>" .
      esc_html__(
        "Agency (the configured Agency Email, the built-in support@crawforddesigngp.com, or the cdgsupport username) always sees the full, unmodified sidebar. Everything below hides items by rule \xe2\x80\x94 create rules that target roles and/or specific users, then reference them from the hide fields.",
        "cdg-core"
      ) .
      "</div></div>";

    // ── Card 0: Visibility Rules ───────────────────────────────────────────
    $this->card(
      "Visibility Rules",
      "Named groups of roles and/or specific users. Every hide field below references these by name, so \"hide five things from Managers\" only needs one rule.",
      function () use ($rules_saved) {
        $count = count($rules_saved);
        echo '<div id="cdg-rules-list" data-count="' . esc_attr((string) $count) . '">';
        foreach ($rules_saved as $i => $rule) {
          $this->render_rule_row($i, $rule);
        }
        echo "</div>";

        $empty_style = $count > 0 ? ' style="display:none;"' : "";
        echo '<div class="cdg-snippets-empty" id="cdg-rules-empty"' . $empty_style . ">" .
          esc_html__("No rules yet. Add one below to start hiding items from specific users or roles.", "cdg-core") .
          "</div>";

        echo '<template id="cdg-rule-template">';
        $this->render_rule_row("__INDEX__");
        echo "</template>";

        echo '<div class="cdg-snippet-add-wrap">' .
          '<button type="button" id="cdg-rule-add" class="cdg-btn">' .
          '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>' .
          esc_html__(" Add Rule", "cdg-core") .
          "</button></div>";
      }
    );

    // ── Card 1: Sidebar Menu Items ─────────────────────────────────────────
    $this->card(
      "Sidebar Menu Items",
      "Rename any admin sidebar entry or hide it via a Visibility Rule. Items with submenu pages can be expanded to manage those too. Visit the WordPress dashboard once to populate this list.",
      function () use ($captured_items, $entry_names, $entry_hidden, $submenu_names, $submenu_hidden, $rules) {
        $real = array_filter($captured_items, fn($i) => !($i["separator"] ?? false));

        if (empty($real)) {
          echo '<div class="cdg-empty">' .
            esc_html__(
              "No menu items found yet. Visit the Dashboard to populate this list.",
              "cdg-core"
            ) .
            "</div>";
          return;
        }

        // Pre-pass: total/customized counts for the toolbar, computed the
        // same way "customized" is decided per-row below (own rename/hide,
        // or any submenu item's rename/hide).
        $total_count = count($real);
        $customized_count = 0;
        foreach ($real as $slug => $item) {
          $own_customized = !empty($entry_names[$slug]) || !empty($entry_hidden[$slug]);
          $sub_customized = false;
          foreach ((array) ($item["submenu"] ?? []) as $sub_slug => $sub_item) {
            if (!empty($submenu_names[$slug][$sub_slug]) || !empty($submenu_hidden[$slug][$sub_slug])) {
              $sub_customized = true;
              break;
            }
          }
          if ($own_customized || $sub_customized) {
            $customized_count++;
          }
        }

        echo '<div class="cdg-toolbar">';
        echo '<div class="cdg-search-input"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.35-4.35"/></svg>';
        echo '<input type="text" id="cdg-si-search" placeholder="' . esc_attr__("Search menu items\xe2\x80\xa6", "cdg-core") . '"></div>';
        echo '<button type="button" id="cdg-si-customized-toggle" class="cdg-chip-btn" aria-pressed="false">' .
          '<span class="cdg-chip-dot"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg></span>' .
          esc_html__("Customized only", "cdg-core") .
          "</button>";
        echo '<span class="cdg-count-chip">' .
          esc_html(
            sprintf(
              /* translators: 1: number of customized items, 2: total number of items */
              __("%1\$d of %2\$d customized", "cdg-core"),
              $customized_count,
              $total_count
            )
          ) .
          "</span>";
        echo '<div class="cdg-toolbar-spacer"></div>';
        echo '<button type="button" id="cdg-si-expand-all" class="cdg-text-btn">' .
          '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><polyline points="6 9 12 15 18 9"/></svg>' .
          esc_html__("Expand all", "cdg-core") .
          "</button>";
        echo "</div>";

        echo '<div class="cdg-legend"><span class="cdg-legend-dot"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg></span>' .
          esc_html__("renamed or hidden by at least one rule", "cdg-core") .
          "</div>";

        echo '<div class="cdg-scroll-region cdg-scroll-region-tall">';
        echo '<div class="cdg-si-list">';

        // Column headers.
        echo '<div class="cdg-si-row cdg-si-row-head">';
        echo '<div class="cdg-si-main">' . esc_html__("Menu Item", "cdg-core") . "</div>";
        echo '<div class="cdg-si-rename">' . esc_html__("Display As", "cdg-core") . "</div>";
        echo '<div class="cdg-si-rules-col">' . esc_html__("Hidden For Rules", "cdg-core") . "</div>";
        echo "</div>";

        foreach ($real as $slug => $item) {
          $title           = $item["title"] ?? $slug;
          $icon            = $item["icon"]  ?? "";
          $saved_name      = esc_attr($entry_names[$slug] ?? "");
          $entry_rule_ids  = (array) ($entry_hidden[$slug] ?? []);
          $slug_attr       = esc_attr($slug);
          $subs            = (array) ($item["submenu"] ?? []);
          $has_subs        = !empty($subs);

          // Auto-expand if any child already has saved rename/hide data,
          // same convenience the old accordion offered per-item.
          $sub_has_data = false;
          if ($has_subs) {
            foreach ($subs as $sub_slug => $sub_item) {
              if (
                !empty($submenu_names[$slug][$sub_slug]) ||
                !empty($submenu_hidden[$slug][$sub_slug])
              ) {
                $sub_has_data = true;
                break;
              }
            }
          }

          $is_customized = !empty($entry_names[$slug]) || !empty($entry_hidden[$slug]) || $sub_has_data;
          $title_attr    = esc_attr(strtolower($title));
          ?>
          <div class="cdg-si-row cdg-si-parent<?php echo $sub_has_data ? " cdg-si-parent-open" : ""; ?>" data-slug="<?php echo $slug_attr; ?>" data-title="<?php echo $title_attr; ?>" data-customized="<?php echo $is_customized ? "true" : "false"; ?>">
            <div class="cdg-si-main">
              <?php if ($has_subs): ?>
                <button type="button" class="cdg-si-toggle" data-parent="<?php echo $slug_attr; ?>" aria-expanded="<?php echo $sub_has_data ? "true" : "false"; ?>" title="<?php esc_attr_e("Show submenu items", "cdg-core"); ?>">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 6 15 12 9 18"/></svg>
                </button>
              <?php else: ?>
                <span class="cdg-si-toggle-spacer" aria-hidden="true"></span>
              <?php endif; ?>
              <?php if ($icon !== "" && strpos($icon, '/') === false && $icon !== 'div'): ?>
                <span class="dashicons dashicons-<?php echo esc_attr($icon); ?>" aria-hidden="true"></span>
              <?php else: ?>
                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
              <?php endif; ?>
              <span class="cdg-si-title"><?php echo esc_html($title); ?></span>
              <?php if ($is_customized): ?><span class="cdg-si-customized-dot" aria-hidden="true"></span><?php endif; ?>
            </div>
            <div class="cdg-si-rename">
              <input type="text" name="sidebar_entry_names[<?php echo $slug_attr; ?>]"
                     value="<?php echo $saved_name; ?>"
                     placeholder="<?php esc_attr_e("Display as\xe2\x80\xa6", "cdg-core"); ?>"
                     class="cdg-input">
            </div>
            <div class="cdg-si-rules-col">
              <?php echo $this->rules_dropdown("sidebar_entry_hidden[{$slug}]", $entry_rule_ids, $rules); // phpcs:ignore WordPress.Security.EscapeOutput ?>
            </div>
          </div>
          <?php if ($has_subs): foreach ($subs as $sub_slug => $sub_item):
            $sub_title       = $sub_item["title"] ?? $sub_slug;
            $sub_saved_name  = esc_attr($submenu_names[$slug][$sub_slug] ?? "");
            $sub_rule_ids    = (array) ($submenu_hidden[$slug][$sub_slug] ?? []);
            $sub_slug_attr   = esc_attr($sub_slug);
            $parent_attr     = esc_attr($slug);
            ?>
            <div class="cdg-si-row cdg-si-child<?php echo $sub_has_data ? " cdg-si-open" : ""; ?>" data-parent="<?php echo $parent_attr; ?>" data-slug="<?php echo $sub_slug_attr; ?>">
              <div class="cdg-si-main cdg-si-main-child">
                <span class="cdg-si-title cdg-si-title-child"><?php echo esc_html($sub_title); ?></span>
              </div>
              <div class="cdg-si-rename">
                <input type="text" name="sidebar_submenu_names[<?php echo $parent_attr; ?>][<?php echo $sub_slug_attr; ?>]"
                       value="<?php echo $sub_saved_name; ?>"
                       placeholder="<?php esc_attr_e("Display as\xe2\x80\xa6", "cdg-core"); ?>"
                       class="cdg-input">
              </div>
              <div class="cdg-si-rules-col">
                <?php echo $this->rules_dropdown("sidebar_submenu_hidden[{$slug}][{$sub_slug}]", $sub_rule_ids, $rules); // phpcs:ignore WordPress.Security.EscapeOutput ?>
              </div>
            </div>
          <?php endforeach; endif; ?>
          <?php
        }
        echo '<div class="cdg-empty" id="cdg-si-empty" style="display:none;">' .
          esc_html__("No menu items match your search.", "cdg-core") .
          "</div>";
        echo "</div>"; // .cdg-si-list
        echo "</div>"; // .cdg-scroll-region
      }
    );

    // ── Card 2: Custom Menu Links ──────────────────────────────────────────
    $this->card(
      "Custom Menu Links",
      "Add custom links to the admin sidebar. Each link can be shown to everyone or hidden by one or more Visibility Rules.",
      function () use ($custom_links, $rules) {
        $count = count($custom_links);

        echo '<div id="cdg-links-list" data-count="' . $count . '">';
        foreach ($custom_links as $i => $link) {
          $this->render_custom_link_row($i, $link, $rules);
        }
        echo "</div>";

        // Empty state.
        $empty_style = $count > 0 ? ' style="display:none;"' : "";
        echo '<div class="cdg-snippets-empty" id="cdg-links-empty"' . $empty_style . ">" .
          esc_html__("No custom links yet. Click the button below to add one.", "cdg-core") .
          "</div>";

        // Template for JS cloning.
        echo '<template id="cdg-link-template">';
        $this->render_custom_link_row("__INDEX__", [], $rules);
        echo "</template>";

        echo '<div class="cdg-snippet-add-wrap">' .
          '<button type="button" id="cdg-link-add" class="cdg-btn">' .
          '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>' .
          esc_html__(" Add Link", "cdg-core") .
          "</button></div>";
      }
    );

    // ── Card 3: Plugin Visibility ──────────────────────────────────────────
    $this->card(
      "Plugin Visibility",
      "Hide specific installed plugins from the Plugins page by Visibility Rule. <strong>Agency always sees every plugin</strong>, regardless of what&#8217;s configured here.",
      function () use ($s, $rules) {
        $all_plugins    = CDG_Core_Plugin_Visibility::get_all_plugins();
        $hidden_plugins = (array) ($s["hidden_plugins"] ?? []);

        if (empty($all_plugins)) {
          echo '<div class="cdg-empty">' . esc_html__("No plugins found.", "cdg-core") . "</div>";
          return;
        }

        uasort($all_plugins, fn($a, $b) => strcasecmp($a["Name"] ?? "", $b["Name"] ?? ""));

        echo '<div class="cdg-toolbar">';
        echo '<div class="cdg-search-input"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.35-4.35"/></svg>';
        echo '<input type="text" id="cdg-pv-search" placeholder="' . esc_attr__("Search plugins\xe2\x80\xa6", "cdg-core") . '"></div>';
        echo '<span class="cdg-count-chip">' .
          esc_html(
            sprintf(
              /* translators: %d: number of installed plugins */
              _n("%d plugin installed", "%d plugins installed", count($all_plugins), "cdg-core"),
              count($all_plugins)
            )
          ) .
          "</span>";
        echo "</div>";

        echo '<div class="cdg-scroll-region" style="max-height:none;">';
        echo '<div class="cdg-pv-list">';

        // Column headers.
        echo '<div class="cdg-pv-row cdg-pv-row-head">';
        echo '<div class="cdg-pv-main">' . esc_html__("Plugin", "cdg-core") . "</div>";
        echo '<div class="cdg-pv-rules-col">' . esc_html__("Hidden For Rules", "cdg-core") . "</div>";
        echo "</div>";

        foreach ($all_plugins as $plugin_file => $plugin_data) {
          $name       = $plugin_data["Name"] ?? $plugin_file;
          $rule_ids   = (array) ($hidden_plugins[$plugin_file] ?? []);
          $title_attr = esc_attr(strtolower($name));

          echo '<div class="cdg-pv-row" data-title="' . $title_attr . '">';
          echo '<div class="cdg-pv-main">';
          echo '<span class="cdg-si-title">' . esc_html($name) . "</span>";
          echo ' <span class="cdg-widget-id">' . esc_html($plugin_file) . "</span>";
          echo "</div>";
          echo '<div class="cdg-pv-rules-col">';
          echo $this->rules_dropdown("hidden_plugins[{$plugin_file}]", $rule_ids, $rules); // phpcs:ignore WordPress.Security.EscapeOutput
          echo "</div>";
          echo "</div>";
        }

        echo '<div class="cdg-empty" id="cdg-pv-empty" style="display:none;">' .
          esc_html__("No plugins match your search.", "cdg-core") .
          "</div>";
        echo "</div>"; // .cdg-pv-list
        echo "</div>"; // .cdg-scroll-region
      }
    );
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: CODE SNIPPETS
   * ═══════════════════════════════════════════════════════════ */

  private function tab_snippets(array $s): void
  {
    $snippets = array_values((array) ($s["code_snippets"] ?? []));

    echo '<div class="cdg-notice cdg-notice-warn">' .
      '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>' .
      "<div>" .
      esc_html__(
        "PHP snippets are executed server-side via eval(). Safe mode: a PHP snippet that throws an error or crashes the page is switched off automatically and an admin notice says why. In an emergency, add define('CDG_CORE_SNIPPETS_SAFE_MODE', true); to wp-config.php to skip every PHP snippet.",
        "cdg-core"
      ) .
      "</div>" .
      "</div>";

    $this->card(
      "Code Snippets",
      "Snippets run on the <strong>front end only</strong>. CSS, JS, and HTML are injected into the page head or footer. PHP runs on the <code>init</code> hook. For custom admin styles, use the <a href=\"" . esc_url( admin_url("options-general.php?page=cdg-core-settings&tab=admin") ) . "\" class=\"cdg-guide-link\">Admin tab &rsaquo; Custom Admin CSS</a>.",
      function () use ($snippets) {
        $count = count($snippets);

        echo '<div id="cdg-snippets-list" data-count="' .
          esc_attr((string) $count) .
          '">';

        foreach ($snippets as $i => $snippet) {
          $this->render_snippet_row($i, $snippet);
        }

        echo "</div>";

        // Always render — hidden via inline style when rows exist so JS can
        // reveal it after the last row is removed on the same page load.
        $empty_style = $count > 0 ? ' style="display:none;"' : '';
        echo '<div class="cdg-snippets-empty" id="cdg-snippets-empty"' .
          $empty_style .
          '>' .
          esc_html__("No snippets added yet.", "cdg-core") .
          "</div>";

        echo '<div class="cdg-snippet-add-wrap">';
        echo '<button type="button" class="cdg-btn cdg-btn-secondary" id="cdg-snippet-add">';
        echo '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>';
        echo esc_html__("Add Snippet", "cdg-core");
        echo "</button>";
        echo "</div>";

        echo '<template id="cdg-snippet-template">';
        $this->render_snippet_row("__INDEX__", []);
        echo "</template>";
      }
    );
  }

  private function render_snippet_row($index, array $snippet): void
  {
    $active   = !empty($snippet["active"]);
    $title    = esc_attr($snippet["title"] ?? "");
    $desc     = esc_attr($snippet["description"] ?? "");
    $type     = $snippet["type"] ?? "css";
    $location = $snippet["location"] ?? "head";
    $code     = esc_textarea($snippet["code"] ?? "");
    $idx      = is_string($index) ? $index : (string) $index;

    if (!in_array($type, ["css", "js", "html", "php"], true)) {
      $type = "css";
    }
    if (!in_array($location, ["head", "footer"], true)) {
      $location = "head";
    }

    $show_location = in_array($type, ["css", "js", "html"], true);
    $loc_style     = $show_location ? "" : ' style="display:none;"';

    echo '<div class="cdg-snippet-item">';

    // Safe mode switched this snippet off after an error. Not re-saved by
    // sanitize_settings(), so it clears the next time the tab is saved.
    if (!empty($snippet["safe_mode_error"])) {
      echo '<div class="cdg-notice cdg-notice-warn cdg-snippet-safe-mode">' .
        '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>' .
        "<div><strong>" . esc_html__("Switched off by safe mode.", "cdg-core") . "</strong> " .
        esc_html((string) $snippet["safe_mode_error"]) .
        "</div></div>";
    }

    // Active + title + type
    echo '<div class="cdg-snippet-top-row">';
    echo '<label class="cdg-switch" title="Active">';
    echo '<input type="checkbox" name="code_snippets[' .
      $idx .
      '][active]" value="1"' .
      ($active ? " checked" : "") .
      ">";
    echo '<span class="cdg-switch-slider"></span>';
    echo "</label>";
    echo '<input type="text" name="code_snippets[' .
      $idx .
      '][title]" value="' .
      $title .
      '" placeholder="' .
      esc_attr__("Snippet title", "cdg-core") .
      '" class="cdg-input">';
    echo '<select name="code_snippets[' .
      $idx .
      '][type]" class="cdg-select cdg-snippet-type">';
    foreach (
      ["css" => "CSS", "js" => "JavaScript", "html" => "HTML", "php" => "PHP"]
      as $val => $label
    ) {
      echo '<option value="' .
        esc_attr($val) .
        '"' .
        ($type === $val ? " selected" : "") .
        ">" .
        esc_html($label) .
        "</option>";
    }
    echo "</select>";
    echo "</div>";

    // Description
    echo '<input type="text" name="code_snippets[' .
      $idx .
      '][description]" value="' .
      $desc .
      '" placeholder="' .
      esc_attr__("Description (optional)", "cdg-core") .
      '" class="cdg-input">';

    // Location (JS / HTML only)
    echo '<div class="cdg-snippet-location-row"' . $loc_style . ">";
    echo '<span class="cdg-snippet-location-label">' .
      esc_html__("Location", "cdg-core") .
      "</span>";
    echo '<div class="cdg-radio-group">';
    foreach (["head" => "Head", "footer" => "Footer"] as $val => $label) {
      echo '<label class="cdg-radio-card">';
      echo '<input type="radio" name="code_snippets[' .
        $idx .
        '][location]" value="' .
        esc_attr($val) .
        '"' .
        ($location === $val ? " checked" : "") .
        ">";
      echo '<span class="cdg-radio-dot"></span>';
      echo '<span class="cdg-radio-text"><strong>' .
        esc_html($label) .
        "</strong></span>";
      echo "</label>";
    }
    echo "</div>";
    echo "</div>";

    // PHP-only note. eval() rejects an opening tag, which is an easy mistake
    // to make, and it failed silently before the error log was added.
    $php_style = $type === "php" ? "" : ' style="display:none;"';
    echo '<p class="cdg-snippet-php-note"' . $php_style . ">";
    echo esc_html__(
      "Paste PHP without an opening <?php tag - the snippet is evaluated as PHP already, so a leading tag stops it from running. Runs on init during front-end page loads only (not AJAX or REST), so Location does not apply.",
      "cdg-core"
    );
    echo "</p>";

    // Code
    echo '<textarea name="code_snippets[' .
      $idx .
      '][code]" rows="8" class="cdg-input cdg-input-mono cdg-snippet-code">' .
      $code .
      "</textarea>";

    // Footer
    echo '<div class="cdg-snippet-footer">';
    echo '<button type="button" class="cdg-btn cdg-btn-link cdg-snippet-remove">' .
      esc_html__("Remove Snippet", "cdg-core") .
      "</button>";
    echo "</div>";

    echo "</div>";
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: ADMIN COLUMNS
   * ═══════════════════════════════════════════════════════════ */

  private function tab_columns(array $s): void
  {
    $config = is_array($s["admin_columns"] ?? null) ? $s["admin_columns"] : [];
    $info = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>';

    if (!CDG_Core_Admin_Columns::acf_active()) {
      echo '<div class="cdg-notice cdg-notice-warn">' . $info . // phpcs:ignore WordPress.Security.EscapeOutput
        "<div>" . esc_html__("ACF isn't active, so only the Featured Image column is available.", "cdg-core") . "</div></div>";
    }

    $post_types = get_post_types(["show_ui" => true], "objects");
    $skip = ["attachment", "wp_block", "wp_navigation", "wp_template", "wp_template_part", "acf-field-group", "acf-post-type", "acf-taxonomy", "acf-ui-options-page", CDG_Core_Documentation::POST_TYPE ?? "cdg_documentation"];
    $shown = 0;

    foreach ($post_types as $pt => $obj) {
      if (in_array($pt, $skip, true) || strpos($pt, "et_") === 0 || strpos($pt, "gf_") === 0) {
        continue;
      }

      $fields = CDG_Core_Admin_Columns::available_fields($pt);
      $thumb_ok = post_type_supports($pt, "thumbnail");
      if (!$fields && !$thumb_ok) {
        continue;
      }
      $shown++;

      $cfg = is_array($config[$pt] ?? null) ? $config[$pt] : ["thumb" => false, "fields" => []];
      $selected = (array) ($cfg["fields"] ?? []);

      $this->card(
        $obj->labels->name,
        sprintf(
          /* translators: %s: post type slug */
          __("Columns for the <code>%s</code> list screen. Checked fields appear after the title, in the same order as in ACF. Text, number, date, choice and yes/no fields can be sorted by clicking the column header.", "cdg-core"),
          esc_html($pt)
        ),
        function () use ($pt, $fields, $thumb_ok, $cfg, $selected) {
          echo '<div class="cdg-check-grid">';
          if ($thumb_ok) {
            echo $this->check_item("admin_columns[{$pt}][thumb]", !empty($cfg["thumb"]), __("Featured image", "cdg-core")); // phpcs:ignore WordPress.Security.EscapeOutput
          }
          foreach ($fields as $key => $field) {
            $label = ($field["label"] !== "" ? $field["label"] : $field["name"]) . " (" . $field["type"] . ")";
            echo $this->check_item("admin_columns[{$pt}][fields][]", in_array($key, $selected, true), $label, (string) $key); // phpcs:ignore WordPress.Security.EscapeOutput
          }
          echo "</div>";
          if (!$fields) {
            echo '<p class="cdg-setting-hint" style="margin:0;padding:4px 20px 16px">' . esc_html__("No ACF fields are assigned to this post type.", "cdg-core") . "</p>";
          }
        }
      );
    }

    if ($shown === 0) {
      echo '<div class="cdg-notice cdg-notice-info">' . $info . "<div>" . // phpcs:ignore WordPress.Security.EscapeOutput
        esc_html__("No post types have ACF fields or featured images yet.", "cdg-core") . "</div></div>";
    }
  }

  /* ═══════════════════════════════════════════════════════════
   * TAB: GUIDE
   * ═══════════════════════════════════════════════════════════ */

  private function tab_guide(): void
  {
    // ── Overview ──────────────────────────────────────────────
    $this->card("About CDG Core", "", function () {
      echo '<div class="cdg-guide-body">';
      echo '<p class="cdg-guide-intro">CDG Core handles WordPress optimization, security hardening, and agency-specific features for Crawford Design Group client sites.</p>';
      echo '<p class="cdg-guide-intro" style="margin-top:10px;">Settings are organized into tabs in the left sidebar. The Security Audit is a separate read-only tool available under <a class="cdg-guide-link" href="' .
        esc_url(self::page_url("cdg-security-audit")) .
        '">Core &rsaquo; Security Audit</a>.</p>';
      echo "</div>";
    });

    // ── Features ──────────────────────────────────────────────
    $this->card(
      "Features",
      "Custom post types and dashboard enhancements.",
      function () {
        $this->section_label("Documentation System");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Documentation CPT",
          "Registers a <code>cdg_documentation</code> post type with category and tag taxonomies. Articles are created under Tools &rsaquo; Documentation and can be assigned to categories. Disable this if the site does not need an internal knowledge base."
        );
        $this->guide_item(
          "Dashboard Widgets",
          "When enabled, documentation articles appear on the WordPress dashboard in card widgets grouped by category. The Widget Style setting controls whether each category gets its own widget (Informative) or all articles are collapsed into one (Minimal)."
        );
        $this->guide_item(
          "Docs Per Widget",
          "Caps the number of articles shown per widget. If a category has more articles than the limit, they are truncated. Increase to 10&ndash;20 for larger knowledge bases."
        );
        echo "</div>";

        $this->section_label("CPT Dashboard Widgets");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "CPT Widgets",
          "Displays quick-access dashboard widgets for selected custom post types. Useful for giving editors fast access to common post types without navigating the admin menu."
        );
        $this->guide_item(
          "Post Types to Show",
          "Only custom post types registered at page load are listed. If a CPT is not appearing, ensure it is registered before CDG Core initializes (priority 10 on <code>init</code>)."
        );
        $this->guide_item(
          "Show Recent Posts",
          "When on, each CPT widget also shows a short list of recent entries. Set the limit to 1&ndash;3 for compact widgets."
        );
        echo "</div>";

        $this->section_label("Gravity Forms: Auto-Generate Form Page");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Auto-Generate Form Page",
          'When creating a new form, the "Add New Form" flyout includes an "Auto-Generate Form Page" checkbox. When checked, CDG Core automatically creates a published page under <code>/forms/</code> pre-loaded with a native Divi 5 Gravity Forms module pointing at the new form. A "View Form Page" button is injected into the form editor toolbar so you can jump to the page immediately.'
        );
        $this->guide_item(
          "Create Form Page for an existing or imported form",
          'Open the form in the Gravity Forms editor. If it has no page yet, a "Create Form Page" button appears next to Save Form. Click it, confirm or change the slug, and the page is created under <code>/forms/</code>; the button then turns into "View Form Page". Use this for imported forms and forms made before the plugin was installed.'
        );
        $this->guide_item(
          "Scheduled forms",
          'If a form has "Schedule form" turned on in its Form Settings with an end date, its form page is switched to Draft automatically at that date and time. Moving the end date later or turning scheduling off publishes the page again. Pages you set to Draft yourself are not touched.'
        );
        echo "</div>";
        echo '<div class="cdg-guide-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>Auto-generated form pages use the <code>cdg_form</code> custom post type. They are deleted (moved to Trash) automatically when the associated Gravity Forms form is deleted.</span></div>';
      }
    );

    // ── WP Cleanup ────────────────────────────────────────────
    $this->card(
      "WP Cleanup",
      "Site defaults, head tag cleanup, and dashboard widget management.",
      function () {
        $this->section_label("WordPress Comments &amp; Divi Defaults");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Disable Comments",
          "Completely removes the WordPress comment system site-wide: hides the Comments admin menu, disables Discussion settings, blocks direct access to comment-related admin pages, disables comment REST API endpoints, and redirects comment feeds. Safe to enable on all sites that do not use comments."
        );
        $this->guide_item(
          "Hide Divi Projects",
          "Unregisters Divi's built-in Projects post type along with its Project Categories and Project Tags taxonomies. Enable on any site that uses Divi but does not use the Projects feature."
        );
        $this->guide_item(
          "Hide Posts",
          "Switches off the built-in Post type: removes Posts, Categories, and Tags from wp-admin, the admin bar, menus, search, the REST API, and sitemaps, and returns a 404 for single posts and for blog, category, tag, date, and author archives. WordPress does not allow built-in post types to be unregistered, so existing posts stay in the database and return when this is turned off. A homepage set to show latest posts keeps working, so choose a static homepage under Settings &gt; Reading."
        );
        echo "</div>";

        $this->section_label("WordPress Head Cleanup");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "WordPress Version",
          'Removes the <code>&lt;meta name="generator"&gt;</code> tag that broadcasts the WordPress version. Reducing version exposure is a first-line hardening step. The Security Audit also checks for this.'
        );
        $this->guide_item(
          "Shortlink / Adjacent Posts / oEmbed / REST API Link",
          "Each removes a corresponding <code>&lt;link&gt;</code> tag from the document head. These are rarely needed on production sites and add unnecessary weight to every page response."
        );
        $this->guide_item(
          "WordPress Emojis",
          "Removes the emoji detection script and stylesheet that WordPress injects on every page. Saves two HTTP requests per page load on sites that do not use WordPress emoji shortcodes."
        );
        echo "</div>";

        $this->section_label("Dashboard Widgets");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "WordPress Core Widgets",
          "Toggle individual core dashboard widgets. Quick Draft, Events &amp; News, and the PHP/browser nag banners are hidden by default as they add noise for client accounts."
        );
        $this->guide_item(
          "Plugin Widgets",
          "Plugin-registered dashboard widgets are detected and listed here after you visit the Dashboard at least once. Check any that should be hidden from all users."
        );
        echo "</div>";
      }
    );

    // ── Security ──────────────────────────────────────────────
    $this->card(
      "Security",
      "Hardening toggles.",
      function () {
        $this->section_label("Security Hardening");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Disable XML-RPC",
          "Completely disables the <code>xmlrpc.php</code> endpoint. XML-RPC is a common target for brute-force amplification attacks. Disable unless a specific integration requires it (almost none do on modern sites)."
        );
        $this->guide_item(
          "Block Dangerous Uploads",
          "Prevents <code>.php</code>, <code>.exe</code>, <code>.js</code>, and other executable file types from being uploaded through the Media Library. Stops a common webshell upload vector."
        );
        $this->guide_item(
          "Remove X-Powered-By Header",
          'Strips the HTTP response header that reveals the PHP version to clients. Complements SpinupWP\'s server-level header hardening.'
        );
        $this->guide_item(
          "Disable Code Editor",
          "Hides the Appearance &rsaquo; Theme Editor and Plugins &rsaquo; Editor from the admin for users without <code>manage_options</code>. Prevents accidental or malicious code edits through the browser."
        );
        echo "</div>";
        echo '<div class="cdg-guide-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>Security headers (HSTS, X-Frame-Options, X-XSS-Protection, X-Content-Type-Options) are managed at the Nginx level by SpinupWP and are not duplicated here.</span></div>';
      }
    );

    // ── Site Access ───────────────────────────────────────────
    $this->card(
      "Site Access",
      "Staging protection, a site-wide password, maintenance mode, and public preview links.",
      function () {
        $this->section_label("Staging Protection");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Live Site URL",
          "The domain the site is live on. On any other domain, Core treats the site as staging. With no Live Site URL set, a <code>WP_ENVIRONMENT_TYPE</code> of staging, development or local also counts as staging. Leave this empty on the SpinupWP template site, so copies made from it start with nothing set."
        );
        $this->guide_item(
          "Block Search Engines on Staging",
          "On staging, every response gets an <code>X-Robots-Tag: noindex, nofollow</code> header and a noindex meta tag, robots.txt disallows everything, and sitemaps are turned off. The Reading setting <em>Discourage search engines</em> is never changed, so it can't travel to the live site with a push from staging."
        );
        $this->guide_item(
          "Admin bar status",
          "Logged-in editors see a pill in the admin bar: <strong>Staging</strong>, <strong>Maintenance mode</strong>, <strong>Password protected</strong>, or a red <strong>Search engines blocked</strong> when <em>Discourage search engines</em> is still ticked. On a confirmed live site that last one also shows as an admin notice."
        );
        echo "</div>";

        $this->section_label("Password Protection");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "How it works",
          "Visitors see a password page (status 401) until they enter the shared password; then a cookie keeps them in for 30 days. Logged-in users always get through. The REST API is closed to visitors who haven't entered it. Changing the password signs everyone out of the gate."
        );
        $this->guide_item(
          "Staging only vs Everywhere",
          "<strong>Staging only</strong> protects the site only while it's detected as staging, so the setting can safely stay on when the site is pushed live. <strong>Everywhere</strong> also protects the live domain, e.g. before launch."
        );
        echo "</div>";

        $this->section_label("Maintenance Mode");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Who sees what",
          "Visitors get the maintenance page with a <code>503</code> status and <code>Retry-After</code>, which tells search engines it's temporary. Anyone logged in who can edit content (Agency, Administrator, Manager, Staff, Editor) sees the normal site."
        );
        $this->guide_item(
          "Using a Divi page",
          "Build the page in Divi, as a draft or private page if you like, and pick it as the Maintenance Page. It replaces every URL for visitors, and Divi Theme Builder templates apply to it like any other page: to drop the header and footer, assign a Theme Builder template without them to that page under <em>Use On &rsaquo; Pages &rsaquo; Specific Pages</em>."
        );
        echo "</div>";

        $this->section_label("Public Preview Links");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Sharing a draft",
          "Open a draft, pending or scheduled post or page and click <strong>Create link</strong> in the <em>Public Preview</em> box. Anyone with the link sees the draft as last saved, without logging in. <strong>Turn off</strong> ends the link; creating it again makes a new one, so the old link never works again."
        );
        $this->guide_item(
          "When links end",
          "When the post is published (the old link then goes to the live page), when it's turned off, or after the expiry set on this tab. A valid link gets past the site password and maintenance mode for that one page. Preview pages are marked noindex and aren't cached."
        );
        echo "</div>";
        echo '<div class="cdg-guide-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>Saving this tab clears the SpinupWP page cache (when the SpinupWP plugin is active), so pages cached earlier aren\'t served around the password or maintenance page.</span></div>';
      }
    );

    // ── Performance ───────────────────────────────────────────
    $this->card(
      "Performance",
      "Gutenberg, query, image, revision, heartbeat, and media upload settings.",
      function () {
        $this->section_label("Block Editor (Gutenberg)");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Optimize (recommended for Divi sites)",
          "Removes Gutenberg CSS and JS on pages that are not using the block editor. On Divi sites this eliminates unnecessary asset loading on virtually every front-end page."
        );
        $this->guide_item(
          "Disable",
          "Replaces the block editor entirely with the Classic Editor. Use this only if the site has no block-based content and the team prefers the classic editing experience."
        );
        echo "</div>";

        $this->section_label("Query Optimizations");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Optimize Search",
          "Limits search queries to specific post types, reducing the number of database rows scanned per search request."
        );
        $this->guide_item(
          "Optimize Archives",
          "Restricts the fields returned by archive page queries to reduce memory usage per request."
        );
        echo "</div>";

        $this->section_label("Images");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Native Lazy Loading",
          'Adds <code>loading="lazy"</code> and an <code>aspect-ratio</code> inline style to images, reducing Cumulative Layout Shift and deferring off-screen image loads.'
        );
        $this->guide_item(
          "Always Remove medium_large",
          "Prevents WordPress from generating the 768px intermediate size on every upload. This size is rarely used on Divi sites and wastes disk space and upload time."
        );
        $this->guide_item(
          "Disable Image Sizes",
          "Stop specific image sizes from being generated on future uploads. Existing images are not affected; use a plugin like Regenerate Thumbnails if you need to clean up historical sizes."
        );
        $this->guide_item(
          "Remove DNS Prefetch",
          'Removes the <code>&lt;link rel="dns-prefetch" href="//s.w.org"&gt;</code> hint added by WordPress to the document head.'
        );
        echo "</div>";

        $this->section_label("Post Revisions");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Limited (recommended)",
          "Caps the number of revisions WordPress saves per post. 5 revisions is a reasonable default that preserves meaningful history without accumulating thousands of rows for frequently edited pages. This setting overrides any <code>WP_POST_REVISIONS</code> constant defined in <code>wp-config.php</code>."
        );
        echo "</div>";

        $this->section_label("Heartbeat");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Admin Heartbeat",
          "Controls how often the browser polls the server in admin pages. The default of 15 seconds is aggressive. 60 seconds is recommended for most sites; it still supports autosave and session keepalive with much less server load."
        );
        $this->guide_item(
          "Frontend Heartbeat",
          "The heartbeat API runs on the front end by default, serving no practical purpose on most sites. Disabled is recommended unless a theme or plugin requires it."
        );
        $this->guide_item(
          "Divi Builder Exception",
          "Keeps the heartbeat active while the Divi visual builder is open even if the admin heartbeat is otherwise throttled or disabled. Divi relies on the heartbeat for builder session management."
        );
        echo "</div>";

        $this->section_label("Media &amp; Uploads");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "SVG Uploads",
          "Allows SVG and SVGZ files in the Media Library with preview support and automatic dimension detection. The Restrict to Administrators option limits uploads to <code>manage_options</code> users. Enable the restriction unless editors need to upload SVGs directly."
        );
        $this->guide_item(
          "Font Uploads",
          "Enables OTF, TTF, WOFF, and WOFF2 uploads for use in Divi or custom <code>@font-face</code> declarations. Restrict to administrators in most cases."
        );
        $this->guide_item(
          "Lottie Uploads",
          "Enables <code>.json</code> and <code>.lottie</code> animation files in the Media Library. Restrict to administrators unless editors manage their own animation assets."
        );
        echo "</div>";
      }
    );

    // ── Image Optimization ────────────────────────────────────
    $this->card(
      "Image Optimization",
      "Make your pages load faster by converting and shrinking images. Find it under Core &rsaquo; Settings &rsaquo; Images, in the Image Optimization card.",
      function () {
        $this->section_label("What it does");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Faster pages, same look",
          "Image Optimization turns your photos and graphics into WebP, a newer image type with smaller files than JPG or PNG and the same look. It can also shrink the original files and scale down oversized uploads. Smaller images load faster and use less data on phones."
        );
        $this->guide_item(
          "It runs on its own",
          "Once it&#8217;s on, it optimizes every image you upload. You can handle the images already in your Media Library in one pass with the Existing Images tools (see below)."
        );
        $this->guide_item(
          "Is it safe?",
          "Yes. In Convert mode your original images stay in the Media Library untouched. Nothing is deleted unless you choose Replace originals, and that step requires a backup first."
        );
        echo "</div>";

        $this->section_label("How to turn it on");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Steps",
          "<ol><li>Go to <strong>Core &rsaquo; Settings &rsaquo; Images</strong> and scroll down to <strong>Image Optimization</strong>.</li><li>Switch on <strong>Optimize Images on Upload</strong>.</li><li>Choose a <strong>Mode</strong> (explained next).</li><li>Click <strong>Save changes</strong> in the bar at the bottom.</li></ol>New uploads get optimized from then on. Images already in your Media Library stay as they are until you run the Existing Images tools."
        );
        echo "</div>";

        $this->section_label("Which mode should I choose?");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Convert only (best place to start)",
          "Makes a WebP copy of each image and shows that copy to your visitors. Your original JPG or PNG stays in the Media Library, so you can go back at any time."
        );
        $this->guide_item(
          "Compress only",
          "Shrinks the original JPG or PNG file and keeps the same file type. Choose this if you don&#8217;t want WebP images. It replaces the original file with the smaller version, so take a backup before you run it on images you already have."
        );
        $this->guide_item(
          "Convert + Compress",
          "Makes the WebP copy, then shrinks the original too."
        );
        $this->guide_item(
          "Compression Level",
          "A number from 1 to 100. Around 80 balances small files and sharp images. A lower number gives smaller files and a softer picture. A higher number keeps more detail and makes bigger files."
        );
        echo "</div>";
        echo '<div class="cdg-guide-note">' . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>' . '<span>All current browsers show WebP. Browsers more than about five years old may not.</span></div>';

        $this->section_label("How to shrink very large uploads");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Steps",
          "<ol><li>In the Image Optimization card, switch on <strong>Resize Large Uploads</strong>.</li><li>Set the <strong>Max Width</strong>. The default of 2,400 pixels suits most sites.</li><li>Click <strong>Save changes</strong>.</li></ol>The plugin scales an image wider than your limit down to it, and shrinks the height by the same amount so nothing looks squashed. A photo 6,000 pixels wide becomes 2,400 pixels wide. It never enlarges a smaller image."
        );
        $this->guide_item(
          "Good to know",
          "Resizing applies to new uploads only. The plugin may leave a PNG that is a little over the limit as it is, when shrinking it would make the file bigger."
        );
        echo "</div>";

        $this->section_label("How to preview before you change anything");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Preview (dry run)",
          "Steps 1, 3 and 4 each have a <strong>Preview (dry run)</strong> button. It scans your site the same way the real step does and reports what it would do, such as how many images it found, how many pages it would update and how much space it would free. It changes nothing, so you can run it as often as you like."
        );
        echo "</div>";

        $this->section_label("How to optimize images you already have");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Steps",
          "<ol><li>Click <strong>Save changes</strong> first. These tools use your saved settings.</li><li>Under <strong>Existing Images</strong>, find <strong>1. Optimize existing images</strong> and click the button.</li><li>Watch the progress bar. Click <strong>Cancel</strong> to stop. If you close the page, come back later and click <strong>Resume</strong>.</li></ol>If your mode compresses, the tool asks for a recent backup before it changes your original files."
        );
        echo "</div>";

        $this->section_label("How to back up your originals");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Steps",
          "<ol><li>Under <strong>Existing Images</strong>, find <strong>2. Back up originals</strong>.</li><li>Click <strong>Create backup</strong> and wait for the green confirmation.</li></ol>The backup is a single file holding a copy of every JPG and PNG you have. It must be less than 24 hours old and newer than your most recent upload, so create a new one if you add images after making it. The plugin keeps the backup for 30 days unless you change <strong>Keep Backups For</strong>."
        );
        echo "</div>";

        $this->section_label("How to replace your originals with WebP (permanent)");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "What it does",
          "Switches your whole site to the WebP images and deletes the original JPG and PNG files to free up space. It updates the image links in your pages, posts, templates and Divi layouts, and settings such as your logo."
        );
        $this->guide_item(
          "Steps",
          "<ol><li>Run <strong>1. Optimize existing images</strong> so every image has a WebP version.</li><li>Create a fresh backup in <strong>2. Back up originals</strong>.</li><li>In <strong>3. Replace originals with WebP</strong>, click <strong>Replace originals</strong> and confirm.</li><li>Keep the page open until it says <strong>Finished</strong>. If it stops partway, come back and click <strong>Resume replace</strong>.</li><li>Clear your site&#8217;s page cache (for example in SpinupWP). Cached pages keep pointing at the old files until you clear it.</li></ol>"
        );
        $this->guide_item(
          "How to undo it",
          "Click <strong>Restore from backup</strong> and keep the page open until it says <strong>Finished</strong>. The plugin puts your original files back from every backup it still has and switches every link back. An image whose original is in none of them (because those backups expired, or it was added after your last backup) stays WebP, and the result tells you how many."
        );
        echo "</div>";

        $this->section_label("How to free up extra space (optional)");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "What it does",
          "When you upload a large image, WordPress keeps the untouched original next to the resized copy. Most sites never use these leftover originals, and they take up space. <strong>4. Free up space</strong> deletes the ones that are safe to remove. It keeps an original if a page, layout, setting or saved revision still links to it."
        );
        $this->guide_item(
          "Steps",
          "<ol><li>Create a fresh backup in <strong>2. Back up originals</strong>.</li><li>In <strong>4. Free up space</strong>, click <strong>Delete leftover originals</strong> and confirm.</li></ol>Your backup includes the leftover originals, so Restore brings them back."
        );
        echo "</div>";

        $this->section_label("Troubleshooting");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "A warning says the server can&#8217;t write WebP files",
          "Your hosting is missing the software that creates WebP images. Contact CDG support and we&#8217;ll turn it on."
        );
        $this->guide_item(
          "The Replace originals button is greyed out",
          "You need a backup that is less than 24 hours old and newer than your latest upload. Click <strong>Create backup</strong> in step 2, then try again."
        );
        $this->guide_item(
          "I still see the old images after replacing",
          "Your site&#8217;s page cache is showing older copies of your pages. Clear the page cache, then refresh your browser. If the old images stay, open the page in a private browsing window."
        );
        $this->guide_item(
          "A job stopped halfway",
          "Reload the page. A Resume button appears on the step that stopped. Click it to continue."
        );
        $this->guide_item(
          "An image looks soft, or its colors look different",
          "Raise the Compression Level, then upload the image again. Images the plugin already processed keep the level they were made with. Compressing an image removes extra information stored in the file, such as camera details. Photos with an unusual color profile can shift in color."
        );
        $this->guide_item(
          "Compress didn&#8217;t make a file smaller",
          "The file was already as small as the plugin could make it, so the plugin left it unchanged."
        );
        echo "</div>";
        echo '<div class="cdg-guide-note">' . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>' . '<span>The plugin saves backups in your uploads folder. Ask CDG support to confirm that your server blocks public access to the backup folder.</span></div>';
      }
    );

    // ── Admin ─────────────────────────────────────────────────
    $this->card(
      "Admin",
      "Login page branding, admin footer, theme color, and custom CSS.",
      function () {
      echo '<div class="cdg-guide-body cdg-guide-group">';

      $this->section_label("Login Page");
      $this->guide_item(
        "Enable Custom Login",
        "Applies site branding to the WordPress login page: replaces the WordPress logo with the site&#8217;s custom logo (set via Appearance &rsaquo; Customize), styles the form as a card on a light-gray background, and applies the site&#8217;s accent color (from the Browser Theme Color setting) to the submit button and input focus rings. If no custom logo is set, the layout improvements still apply but the WordPress logo remains."
      );
      $this->guide_item(
        "Generic Error Messages",
        'Replaces WordPress&#8217;s specific login errors (&#8220;The password you entered for <em>username</em> is incorrect&#8221;) with a single generic message. This prevents attackers from confirming valid usernames through login-form enumeration. Operates independently of the custom login toggle so it can be enabled on its own.'
      );
      $this->guide_item(
        "Hide Back to Site / Register / Language Switcher",
        "Removes links and UI elements below the login form that are rarely needed on client sites. The Register link only appears when user registration is enabled in Settings &rsaquo; General, so hiding it here is a belt-and-suspenders measure. The language switcher (added in WP 5.9) is hidden by default as most single-language sites do not need it."
      );

      $this->section_label("Admin Footer &amp; CSS");
      $this->guide_item(
        "Custom Footer",
        'Replaces the default "Thank you for creating with WordPress" footer text with the CDG branding link. The text field supports basic HTML: links, <code>em</code>, and <code>strong</code>.'
      );
      $this->guide_item(
        "Browser Theme Color",
        'Outputs a <code>&lt;meta name="theme-color"&gt;</code> tag used by Chrome, Safari, and other mobile browsers to tint the address bar. Auto mode reads the accent color from Divi\'s theme settings. Custom mode allows a specific hex value. Disable if the theme outputs its own theme-color tag.'
      );
      $this->guide_item(
        "Custom Admin CSS",
        "Raw CSS injected via a <code>&lt;style&gt;</code> block in the <code>&lt;head&gt;</code> of every admin page. Useful for per-site admin UI tweaks without maintaining a separate admin stylesheet. A set of CDG default styles (rounded inputs, consistent borders, orange accent links) is applied by default."
      );
      echo "</div>";
    });

    // ── Plugins ───────────────────────────────────────────────
    $this->card(
      "Plugin Visibility",
      "Control which plugins and sidebar menu items specific users can see.",
      function () {
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Plugin Page Visibility",
          "Checked plugins are hidden from the Plugins admin page for that user. The plugins remain fully active — only their row in the list is removed."
        );
        $this->guide_item(
          "Admin Sidebar Menu",
          "Checked menu items are removed from the left admin sidebar for that user. The underlying pages are still accessible by direct URL — this only hides the navigation entry."
        );
        $this->guide_item(
          "Common use",
          "Hide maintenance, security, or developer plugins from specific client accounts to keep the dashboard uncluttered and reduce the risk of accidental deactivation."
        );
        echo "</div>";
        echo '<div class="cdg-guide-note"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg><span>The Admin Sidebar list is populated on your first dashboard visit after activating a plugin.</span></div>';
      }
    );

    // ── Tools, Users, Media & Columns ─────────────────────────
    $this->card(
      "Redirects, Users, Media & Columns",
      "Features that live outside these settings tabs, plus the Admin Columns tab.",
      function () {
        $this->section_label("Redirects (Tools › Redirects)");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Redirects",
          'Add old URL &rarr; new URL redirects under <a class="cdg-guide-link" href="' . esc_url(self::page_url("cdg-redirects")) . '">Tools &rsaquo; Redirects</a>. <strong>Exact</strong> ignores case and trailing slashes, <strong>Wildcard</strong> uses <code>*</code> (<code>/old-blog/*</code> &rarr; <code>/news/*</code>), <strong>Regex</strong> uses <code>$1</code> in the target. Types: 301, 302, 307, or 410 Gone. The visitor\'s query string is passed along. Each redirect counts its hits.'
        );
        $this->guide_item(
          "404 Log",
          "Lists URLs visitors asked for that don't exist, with hit counts and the last referrer. Click Redirect on a row to fix it. Keeps the 2,000 most recently seen URLs, and can be turned off."
        );
        $this->guide_item(
          "Import / Export",
          "Paste or upload a CSV of <code>old URL, new URL, status, match, note</code> (only the first two are required) to load a relaunch redirect map in one go. Export downloads the same format."
        );
        echo "</div>";

        $this->section_label("Users");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Last Login column",
          "Users &rsaquo; All Users shows when each person last logged in, and the column can be sorted. Logins are recorded from Core 1.6.5 on, so older accounts may show <em>No login recorded</em>."
        );
        $this->guide_item(
          "Disable account",
          "Hover a user and click <strong>Disable account</strong> (or use the bulk action, or the checkbox on their profile). They're logged out everywhere and can't log in, reset their password, or use application passwords. Their content stays. You can't disable your own account, and only the Agency account can disable the Agency account."
        );
        echo "</div>";

        $this->section_label("Media");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "Replace file",
          "Open a file in the Media Library (or click <strong>Replace file</strong> on it) and use the <strong>Replace File</strong> box, then Update. The new file keeps the same URL, so every link and Divi module shows it. It must be the same type (a PDF for a PDF); an image already converted to WebP also accepts a JPG or PNG. Image sizes and WebP copies are rebuilt. Visitors who already loaded the old file may need to refresh."
        );
        echo "</div>";

        $this->section_label("Admin Columns");
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "ACF fields as columns",
          "On the Admin Columns tab, tick ACF fields (and/or the featured image) per post type to show them on that post type's list screen. Text, number, date, choice and yes/no columns sort when you click the header, which suits ACF number fields used to order Divi loops. Each user can still hide columns under Screen Options."
        );
        echo "</div>";
      }
    );

    // ── Security Audit ────────────────────────────────────────
    $this->card(
      "Security Audit",
      'A read-only diagnostic page available under <a class="cdg-guide-link" href="' .
        esc_url(self::page_url("cdg-security-audit")) .
        '">Core &rsaquo; Security Audit</a>.',
      function () {
        echo '<div class="cdg-guide-body cdg-guide-group">';
        $this->guide_item(
          "What it checks",
          "WP Generator meta tag exposure, WP_DEBUG on production, debug.log public accessibility, user enumeration via the REST API, PHP execution in the uploads directory, and inactive administrator accounts (90-day threshold)."
        );
        $this->guide_item(
          "Caching",
          "Results are cached for 1 hour using a WordPress transient. Click Re-run Audit to force a fresh check immediately, or wait for the cache to expire."
        );
        $this->guide_item(
          "Login Tracking",
          "CDG Core records a <code>cdg_last_login</code> timestamp on every successful login. This meta key is used by the inactive admins check. Accounts that have never logged in since the plugin was installed are flagged as unverified, not definitively inactive."
        );
        $this->guide_item(
          "HTTP checks",
          "The debug.log, user enumeration, and PHP execution checks make outbound HTTP requests from the server to itself. SpinupWP firewall rules or a CDN in front of the site may cause these checks to report pass even when the vulnerability exists at the origin."
        );
        echo "</div>";
      }
    );
  }

  /**
   * Render a single guide item (label + description) for the Guide tab.
   *
   * @param string $label Plain-text label.
   * @param string $desc  HTML description (wp_kses_post applied).
   */
  private function guide_item(string $label, string $desc): void
  {
    echo "<div>";
    echo '<div class="cdg-guide-item-label">' . esc_html($label) . "</div>";
    echo '<div class="cdg-guide-item-desc">' . wp_kses_post($desc) . "</div>";
    echo "</div>";
  }

  /* ═══════════════════════════════════════════════════════════
   * PRIVATE UTILITIES
   * ═══════════════════════════════════════════════════════════ */

  /** Build <option> tags for a <select> element. */
  private function select_options(array $options, string $current): string
  {
    $out = "";
    foreach ($options as $value => $label) {
      $selected = (string) $value === $current ? " selected" : "";
      $out .=
        '<option value="' .
        esc_attr((string) $value) .
        '"' .
        $selected .
        ">" .
        esc_html($label) .
        "</option>";
    }
    return $out;
  }

  /**
   * Radio group that allows raw HTML in the label (e.g. inline inputs).
   * Only use for developer-controlled labels, not user data.
   *
   * @param array $options  ['value' => ['HTML label', 'hint']]
   */
  private function radio_group_raw(
    string $name,
    array $options,
    string $current
  ): string {
    $out = '<div class="cdg-radio-group">';
    foreach ($options as $value => $info) {
      $label = $info[0];
      $hint = $info[1] ?? "";
      $checked = (string) $value === $current ? " checked" : "";

      $out .=
        '<label class="cdg-radio-card">' .
        '<input type="radio" name="' .
        esc_attr($name) .
        '" value="' .
        esc_attr((string) $value) .
        '"' .
        $checked .
        ">" .
        '<span class="cdg-radio-dot"></span>' .
        '<span class="cdg-radio-text"><strong>' .
        $label .
        "</strong>"; // phpcs:ignore WordPress.Security.EscapeOutput

      if ($hint !== "") {
        $out .= "<span>" . esc_html($hint) . "</span>";
      }

      $out .= "</span></label>";
    }
    $out .= "</div>";
    return $out;
  }
}
