<?php
/**
 * Code Snippets Class
 *
 * Injects admin-managed CSS, JS, HTML, and PHP snippets into the site.
 *
 * Safe mode (1.12.0): a PHP snippet that throws, or that crashes the request
 * with a fatal error PHP can't catch (a redeclared function, memory
 * exhaustion, a compile error), is switched off automatically and an admin
 * notice says which one and why. The request that hit the error still fails,
 * but the next one loads without the snippet, so a typo can never take the
 * site down for longer than one page view. To turn every PHP snippet off at
 * once (e.g. if the admin itself won't load), define
 * CDG_CORE_SNIPPETS_SAFE_MODE as true in wp-config.php.
 *
 * @package CDG_Core
 * @since 1.7.0
 */

declare(strict_types=1);

class CDG_Core_Code_Snippets
{
  /** Non-autoloaded option holding the latest safe-mode event for the admin notice. */
  public const NOTICE_OPTION = "cdg_core_snippet_safe_mode";

  private const DISMISS_ACTION = "cdg_core_dismiss_snippet_safe_mode";

  /** Fatal error types that end the request and that safe mode reacts to. */
  private const FATAL_TYPES = [
    E_ERROR,
    E_PARSE,
    E_CORE_ERROR,
    E_COMPILE_ERROR,
    E_USER_ERROR,
    E_RECOVERABLE_ERROR,
  ];

  private CDG_Core $plugin;

  /** Settings index of the PHP snippet currently inside eval(), or null. */
  private static ?int $running = null;

  /** Settings indexes of every PHP snippet that ran during this request. */
  private static array $ran = [];

  /** Set once a fatal error has been handled, so the two handlers never both act. */
  private static bool $handled = false;

  public function __construct(CDG_Core $plugin)
  {
    $this->plugin = $plugin;
    add_action("wp_head",   [$this, "inject_head"],   999);
    add_action("wp_footer", [$this, "inject_footer"], 999);
    add_action("init",      [$this, "run_php"],       1);

    add_action("admin_notices", [$this, "render_safe_mode_notice"]);
    add_action("admin_post_" . self::DISMISS_ACTION, [$this, "handle_dismiss"]);
  }

  private function active(string $type, string $location = ""): array
  {
    $out = [];
    foreach ((array) ($this->plugin->get_settings()["code_snippets"] ?? []) as $i => $s) {
      if (!is_array($s) || empty($s["active"]) || ($s["type"] ?? "") !== $type) {
        continue;
      }
      if ($location !== "" && ($s["location"] ?? "head") !== $location) {
        continue;
      }
      // Keyed by settings index so safe mode can switch off the exact row.
      $out[$i] = $s;
    }
    return $out;
  }

  public function inject_head(): void
  {
    foreach ($this->active("css", "head") as $s) {
      echo "\n<style>\n" . $s["code"] . "\n</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
    foreach ($this->active("js", "head") as $s) {
      echo "\n<script>\n" . $s["code"] . "\n</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
    foreach ($this->active("html", "head") as $s) {
      echo "\n" . $s["code"] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
  }

  public function inject_footer(): void
  {
    foreach ($this->active("css", "footer") as $s) {
      echo "\n<style>\n" . $s["code"] . "\n</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
    foreach ($this->active("js", "footer") as $s) {
      echo "\n<script>\n" . $s["code"] . "\n</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
    foreach ($this->active("html", "footer") as $s) {
      echo "\n" . $s["code"] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
    }
  }

  public function run_php(): void
  {
    // Do not run PHP snippets during AJAX or REST API calls — output or header()
    // calls inside a snippet would corrupt the JSON response.
    if (wp_doing_ajax() || (defined("REST_REQUEST") && REST_REQUEST)) {
      return;
    }

    // Emergency switch: define('CDG_CORE_SNIPPETS_SAFE_MODE', true) in
    // wp-config.php skips every PHP snippet without touching the settings.
    if (defined("CDG_CORE_SNIPPETS_SAFE_MODE") && CDG_CORE_SNIPPETS_SAFE_MODE) {
      return;
    }

    $snippets = $this->active("php");
    if (empty($snippets)) {
      return;
    }

    // Two ways to catch a fatal error PHP won't throw as an exception:
    //  - WordPress's own fatal error handler runs first at shutdown and ends
    //    with wp_die(), which stops any later shutdown function. Its
    //    wp_php_error_message filter runs before that, so it's our hook.
    //  - When that handler is off (WP_DISABLE_FATAL_ERROR_HANDLER) or skips
    //    the error, our own shutdown function sees it instead.
    add_filter("wp_php_error_message", [$this, "on_wp_fatal_error"], 1, 2);
    register_shutdown_function([$this, "on_shutdown"]);

    foreach ($snippets as $i => $s) {
      $code = self::strip_open_tag((string) ($s["code"] ?? ""));

      if ($code === "") {
        continue;
      }

      self::$running = (int) $i;
      self::$ran[]   = (int) $i;

      try {
        eval($code); // phpcs:ignore Squiz.PHP.Eval.Discouraged
      } catch (\Throwable $e) {
        self::$running = null;
        $reason = self::describe($e->getMessage(), $e->getFile(), $e->getLine());

        error_log(
          sprintf(
            'CDG Core: PHP snippet "%s" failed and was switched off - %s: %s',
            $s["title"] ?? "untitled",
            get_class($e),
            $reason
          )
        );

        $this->disable_snippets([(int) $i], $reason);
      }

      self::$running = null;
    }
  }

  /**
   * wp_php_error_message filter: WordPress's fatal error handler is about to
   * show "There has been a critical error" and stop. Switch off the snippet
   * responsible first, then pass the message through untouched.
   *
   * @param string $message
   * @param array  $error   error_get_last() shape
   * @return string
   */
  public function on_wp_fatal_error($message, $error)
  {
    if (is_array($error)) {
      $this->handle_fatal($error);
    }
    return $message;
  }

  /**
   * Shutdown fallback for when WordPress's handler didn't run or didn't stop
   * the request.
   */
  public function on_shutdown(): void
  {
    $error = error_get_last();
    if (is_array($error)) {
      $this->handle_fatal($error);
    }
  }

  /**
   * Decide whether a fatal error came from a snippet and, if so, switch off
   * the snippet(s) responsible.
   *
   * - The fatal happened while a snippet was inside eval(): that snippet,
   *   wherever the error was raised (a core function it called counts too).
   * - The fatal happened later, in code a snippet defined (a hooked closure,
   *   a function it declared): PHP reports it as eval()'d code from this file
   *   but can't say which snippet. Every PHP snippet that ran is switched off
   *   rather than guessing.
   */
  private function handle_fatal(array $error): void
  {
    if (self::$handled) {
      return;
    }
    if (!in_array((int) ($error["type"] ?? 0), self::FATAL_TYPES, true)) {
      return;
    }

    $file = (string) ($error["file"] ?? "");

    if (self::$running !== null) {
      $indexes = [self::$running];
    } elseif (self::is_snippet_file($file) && !empty(self::$ran)) {
      $indexes = array_values(array_unique(self::$ran));
    } else {
      return;
    }

    self::$handled = true;

    $reason = self::describe(
      (string) ($error["message"] ?? ""),
      $file,
      (int) ($error["line"] ?? 0)
    );

    error_log("CDG Core: safe mode switched off PHP snippet(s) after a fatal error - " . $reason);

    $this->disable_snippets($indexes, $reason);
  }

  /**
   * Turn the given snippets off in the saved settings and record what
   * happened for the admin notice. Reads the option fresh rather than the
   * in-memory copy, so nothing else saved this request is overwritten.
   *
   * @param int[] $indexes Settings indexes into code_snippets.
   */
  private function disable_snippets(array $indexes, string $reason): void
  {
    $settings = get_option("cdg_core_settings", []);
    if (!is_array($settings) || !isset($settings["code_snippets"]) || !is_array($settings["code_snippets"])) {
      return;
    }

    $titles = [];
    foreach ($indexes as $i) {
      if (!isset($settings["code_snippets"][$i]) || !is_array($settings["code_snippets"][$i])) {
        continue;
      }
      $settings["code_snippets"][$i]["active"] = false;
      $settings["code_snippets"][$i]["safe_mode_error"] = $reason;
      $title = trim((string) ($settings["code_snippets"][$i]["title"] ?? ""));
      $titles[] = $title !== "" ? $title : __("Untitled snippet", "cdg-core");
    }

    if (empty($titles)) {
      return;
    }

    update_option("cdg_core_settings", $settings);
    update_option(
      self::NOTICE_OPTION,
      ["time" => time(), "snippets" => $titles, "error" => $reason],
      false
    );
  }

  /**
   * One-line, path-free description of an error for the notice and the
   * snippet row. Errors inside a snippet are reported by snippet line number;
   * anything else keeps its file name (not the full server path).
   */
  private static function describe(string $message, string $file, int $line): string
  {
    // Uncaught exceptions carry the whole stack trace in the message.
    $cut = strpos($message, "Stack trace:");
    if ($cut !== false) {
      $message = substr($message, 0, $cut);
    }
    // Drop " in /server/path/file.php:12" tails PHP adds to some messages.
    $message = (string) preg_replace('/\s+in\s+\S+(?::\d+|\(\d+\) : eval\(\)\'d code(?::\d+)?)\s*$/', "", trim($message));
    // Any other path PHP quotes ("previously declared in ..."): snippet code
    // becomes "a snippet", files keep only their base name.
    $message = (string) preg_replace('/\S*\(\d+\) : eval\(\)\'d code(?::\d+)?/', "a snippet", $message);
    // Paths inside the WordPress folder become relative (handles spaces in
    // folder names, which the generic rule below can't).
    if (defined("ABSPATH")) {
      $message = str_replace([ABSPATH, wp_normalize_path(ABSPATH)], "", $message);
    }
    $message = (string) preg_replace('#(?:[A-Za-z]:)?[\\/](?:[^\s:()\\/]+[\\/])+([^\s:()\\/]+)#', '$1', $message);

    if (self::is_snippet_file($file)) {
      $where = sprintf(__("line %d of the snippet", "cdg-core"), $line);
    } else {
      $where = sprintf("%s:%d", wp_basename($file), $line);
    }

    $text = trim($message) . " (" . $where . ")";
    return function_exists("mb_substr") ? mb_substr($text, 0, 300) : substr($text, 0, 300);
  }

  /** True when PHP names a file as code eval()'d from this class. */
  private static function is_snippet_file(string $file): bool
  {
    return strpos($file, "eval()'d code") !== false &&
      strpos(wp_normalize_path($file), wp_normalize_path(__FILE__)) === 0;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Admin notice
  // ─────────────────────────────────────────────────────────────────────────

  public function render_safe_mode_notice(): void
  {
    if (!current_user_can("manage_options")) {
      return;
    }

    $event = get_option(self::NOTICE_OPTION);
    if (!is_array($event) || empty($event["snippets"])) {
      return;
    }

    $snippets_url = admin_url("options-general.php?page=cdg-core-settings&tab=snippets");
    $dismiss_url  = wp_nonce_url(
      admin_url("admin-post.php?action=" . self::DISMISS_ACTION),
      self::DISMISS_ACTION
    );

    $names = implode(", ", array_map("strval", (array) $event["snippets"]));

    echo '<div class="notice notice-error"><p>';
    printf(
      /* translators: 1: snippet title(s), 2: error description */
      esc_html__('CDG Core safe mode switched off the PHP snippet(s) %1$s because of an error: %2$s', "cdg-core"),
      "<strong>" . esc_html($names) . "</strong>",
      "<code>" . esc_html((string) ($event["error"] ?? "")) . "</code>"
    );
    echo "</p><p>";
    echo '<a class="button button-primary" href="' . esc_url($snippets_url) . '">' . esc_html__("Review snippets", "cdg-core") . "</a> ";
    echo '<a class="button" href="' . esc_url($dismiss_url) . '">' . esc_html__("Dismiss", "cdg-core") . "</a>";
    echo "</p></div>";
  }

  public function handle_dismiss(): void
  {
    check_admin_referer(self::DISMISS_ACTION);

    if (!current_user_can("manage_options")) {
      wp_die(esc_html__("Permission denied.", "cdg-core"));
    }

    delete_option(self::NOTICE_OPTION);

    wp_safe_redirect(wp_get_referer() ?: admin_url());
    exit();
  }

  /**
   * eval() parses its argument as PHP already, so a leading `<?php` tag is a
   * ParseError rather than a no-op. Admins paste it out of habit, so strip it
   * (and a trailing close tag) instead of failing on it.
   */
  private static function strip_open_tag(string $code): string
  {
    // Long-form tag only: stripping `<?=` would silently discard an echo.
    $code = (string) preg_replace('/\A\s*<\?php\b/i', "", $code, 1);
    $code = (string) preg_replace('/\?>\s*\z/', "", $code, 1);

    return trim($code);
  }
}
