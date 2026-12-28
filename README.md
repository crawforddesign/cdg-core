# CDG Core

WordPress optimizations, security hardening, and agency features for Crawford Design Group client sites.

## Version 1.17.4

### Requirements

- WordPress 6.0+
- PHP 8.0+
- Divi 4.0+
- SpinupWP hosting (recommended)

### Installation

1. Upload the `cdg-core/` folder to `/wp-content/plugins/`
2. Activate **CDG Core** from the Plugins page
3. Visit **Core › Overview** (top-level admin menu) to see site status, or **Core › Settings** to configure

### Features

- WordPress head cleanup & emoji removal
- Security hardening (XML-RPC, uploads, headers)
- **SVG upload support** with admin-only restriction
- **Font upload support** (OTF, TTF, WOFF, WOFF2) with admin-only restriction
- **Lottie/JSON upload support** with admin-only restriction
- Performance optimizations (Gutenberg, queries, images)
- **Image Optimization** - convert uploads to WebP, compress originals in place, and proportionally resize oversized uploads; bulk tools for existing libraries with backup, replace and restore (Settings > Performance)
- Gravity Forms / Divi compatibility fixes and auto-page generation
- Documentation system for editors
- CPT Dashboard widgets
- **Disable Comments** (full system disable)
- **Hide Divi Projects**
- **Rename "Posts"** - rebrand the built-in Post type's labels, sidebar menu, and icon
- **Expired transient cleanup** - daily cron removes stale transients to reduce database bloat
- **Plugin Visibility** - hide specific plugins from the Plugins page per role (native WordPress roles included, not just Manager/Staff); Agency always sees every plugin
- **Custom Roles** - opt-in Agency / Manager / Staff roles
- **Sidebar Menu Management** - rename/hide sidebar items and submenus per role
- Admin branding & default admin CSS
- **Site Access** - staging protection (noindex everywhere but the Live Site URL), a shared site password, and maintenance mode with a 503 and an optional Divi-built page
- **Redirects** (Tools › Redirects) - exact / wildcard / regex redirects (301, 302, 307, 410), hit counts, a 404 log, CSV import/export
- **Admin Columns** - ACF field values and featured images as sortable list-screen columns, per post type
- **Replace Media** - swap a Media Library file and keep its URL; sizes and WebP copies are rebuilt
- **User access** - sortable Last Login column, and disable/enable accounts without deleting them
- **Code snippet safe mode** - a PHP snippet that errors or fatals is switched off automatically, with an admin notice
- **Public preview links** - share a draft, pending or scheduled post with someone who has no login
- **Admin notices panel** - plugin and theme banners move into a Notices button in the admin bar

### File Structure

```
plugins/
+-- cdg-core/
    +-- cdg-core.php                  <- Main plugin file
    +-- README.md
    +-- includes/
    |   +-- class-admin.php           <- Admin UI & settings
    |   +-- class-cleanup.php         <- WordPress head cleanup
    |   +-- class-cpt-dashboard.php   <- CPT dashboard widgets
    |   +-- class-defaults.php        <- Comments & Divi defaults
    |   +-- class-documentation.php   <- Documentation CPT
    |   +-- class-site-guide.php      <- Site guide dashboard widget
    |   +-- class-font-support.php    <- Font upload support
    |   +-- class-gf-auto-page.php    <- GF auto page generation
    |   +-- class-gravity-forms.php   <- GF/Divi compatibility
    |   +-- class-site-access.php     <- Staging noindex, site password, maintenance mode
    |   +-- class-overview.php        <- Core › Overview: status tiles + needs-attention list
    |   +-- class-redirects.php       <- Tools › Redirects: redirects + 404 log
    |   +-- class-admin-columns.php   <- ACF field columns on list screens
    |   +-- class-media-replace.php   <- Replace a media file in place
    |   +-- class-user-access.php     <- Last Login column, disable accounts
    |   +-- class-public-preview.php  <- Public preview links for drafts
    |   +-- class-admin-notices.php   <- Admin notices panel in the admin bar
    |   +-- class-lottie-support.php  <- Lottie upload support
    |   +-- class-performance.php     <- Performance optimizations
    |   +-- class-plugin-visibility.php <- Plugin visibility control
    |   +-- class-security.php        <- Security hardening
    |   +-- class-svg-support.php     <- SVG upload support
    |   +-- class-webp-support.php    <- Image optimization (WebP / compress / resize)
    |   +-- class-webp-bulk.php       <- Bulk convert, replace originals, restore, cleanup
    |   +-- class-webp-backup.php     <- Originals backup zips + expiry cron
    |   +-- plugin-update-checker/    <- Vendored update checker (GitHub Releases)
    +-- admin/
        +-- js/
        |   +-- admin-script.js
        |   +-- gf-auto-page.js       <- GF auto-page JS
        +-- css/
            +-- admin-style.css
            +-- gf-auto-page.css
```

### Settings Sections

Settings live at **Core › Settings**, grouped in the sidebar. Each section saves only its own settings.

| Group           | Section              | Description                                                                            |
| --------------- | -------------------- | -------------------------------------------------------------------------------------- |
| **Site**        | **Site Access**      | Live Site URL / staging noindex, site password, maintenance mode, public preview links |
|                 | **Content Types**    | Comments, Divi Projects, default Posts, post renaming                                  |
|                 | **Documentation**    | Documentation system settings, plus article and category management                   |
| **Performance** | **Speed & Database** | Gutenberg, queries, revisions, transient cleanup, heartbeat, head cleanup              |
|                 | **Images**           | Upload optimization, image sizes, and the existing-images stepper                      |
| **Security**    | **Hardening**        | XML-RPC, dangerous uploads, X-Powered-By, code editor, SVG/Font/Lottie uploads         |
|                 | **Roles & Access**   | Custom Manager / Staff roles; Agency auto-assigned by email                            |
| **Admin**       | **Branding & Login** | Login page, admin branding, theme color, custom admin CSS                              |
|                 | **Dashboard**        | CPT dashboard widgets and default dashboard widgets                                    |
|                 | **Admin Menu**       | Rename/hide sidebar menu items and submenus per role, plus per-role Plugin Visibility  |
|                 | **List Columns**     | ACF fields and featured image as list-screen columns, per post type                    |
|                 | **Notices**          | Admin notices panel                                                                    |
| **Developer**   | **Code Snippets**    | Admin-managed CSS, JS, HTML, and PHP snippets                                          |
|                 | **Guide & Help**     | In-admin reference for the plugin's features                                           |

### SpinupWP Compatibility

CDG Core is designed to work alongside SpinupWP hosting. The following security headers are handled by SpinupWP at the Nginx level and are **not** duplicated by this plugin:

- **Strict-Transport-Security (HSTS)**
- **X-XSS-Protection**
- **X-Frame-Options**
- **X-Content-Type-Options**

CDG Core complements SpinupWP by handling:

- **X-Powered-By removal** (not handled by SpinupWP defaults)
- **XML-RPC disabling**
- **Dangerous file upload blocking**
- **Code editor restrictions** (classic editor code view, plus the Theme/Plugin File Editor screens for every role)

### Image Optimization: protect the backup folder (nginx)

The Replace originals step saves a zip of every original JPG/PNG to `wp-content/uploads/cdg-webp-backups/`. The plugin writes an `.htaccess` there, but SpinupWP runs nginx, which ignores `.htaccess`, so the zips are downloadable by URL unless nginx blocks the folder. The file names are randomized, which makes them hard to guess but is not a substitute for blocking access.

On each SpinupWP site, add a file such as `/sites/<domain>/nginx/deny-cdg-backups.conf` containing:

```nginx
location ^~ /wp-content/uploads/cdg-webp-backups/ {
    deny all;
}
```

Then run `sudo nginx -t && sudo service nginx reload`, and confirm with `curl -I https://<domain>/wp-content/uploads/cdg-webp-backups/` (expect `403`). The `^~` matters: it stops nginx's static-file rules from matching the zip first.

### Defaults Tab

#### Disable Comments

Completely disables WordPress comments:

- Removes comment support from all post types
- Hides Comments menu from admin
- Hides Discussion settings page
- Blocks access to comment admin pages
- Disables comment REST API endpoints
- Disables comment feeds (301 redirect to home)
- Removes pingback headers

#### Hide Divi Projects

Fully disables Divi's built-in Projects post type:

- Unregisters the `project` post type
- Removes Project Categories taxonomy
- Removes Project Tags taxonomy
- Redirects any direct access to project admin pages

#### Hide Posts

Switches off WordPress's built-in Post type for sites without a blog. WordPress doesn't allow built-in post types or taxonomies to be unregistered, so existing posts stay in the database and return when the setting is turned off.

- Removes Posts, Categories, and Tags from wp-admin, the admin bar, and Appearance > Menus
- Removes Quick Draft and post listings from the dashboard
- Redirects any direct access to Posts admin pages
- Removes posts from site search, the REST API, the posts feed, and sitemaps
- Returns a 404 for single posts and for blog, category, tag, date, and author archives (Categories or Tags shared with a custom post type keep their archives)
- A homepage set to "Your latest posts" keeps working, so choose a static homepage under Settings > Reading

#### Rename "Posts"

Rebrands the built-in Post type across wp-admin — labels, sidebar menu entry, and menu icon. Purely cosmetic: the post type's slug, rewrite rules, and permalinks are untouched.

- **Singular / Plural labels** — drive "Add New," "Edit," "All …," search/trash messages, and the admin bar's "+ New" dropdown
- **Menu icon** — replaces the default icon in the sidebar, picked from the same dashicon picker used by Custom Menu Links
- Disabled by default

Note: a handful of deeply hardcoded WordPress core strings (the Dashboard "At a Glance" widget's post counts, "Recently Published") read literal `_n( 'Post', 'Posts', ... )` calls rather than the post type's label object, and may still say "Post(s)" even with this enabled.

### Security Tab

#### SVG Upload Support

When enabled, SVG and SVGZ files can be uploaded through the Media Library with preview support and automatic dimension detection.

- **Enable SVG Uploads**: Disabled by default
- **Restrict to Admins**: Enabled by default

#### Font Upload Support

When enabled, custom font files can be uploaded through the Media Library for use with Divi or custom CSS `@font-face` declarations.

Supported formats: OTF, TTF, WOFF, WOFF2

- **Enable Font Uploads**: Disabled by default
- **Restrict to Admins**: Enabled by default

#### Lottie Upload Support

When enabled, Lottie animation files can be uploaded through the Media Library for use with Divi or animation libraries.

Supported formats: .json, .lottie

- **Enable Lottie Uploads**: Disabled by default
- **Restrict to Admins**: Enabled by default

### Documentation Tab

An internal documentation system for client sites: a `cdg_documentation` post type with its own categories, surfaced as dashboard widgets so editors see the guidance without hunting for it.

Documentation has no sidebar menu entry of its own. Everything is managed from this tab:

- **Documentation System** — enable/disable the post type, toggle the dashboard widgets, choose the widget style (Informative = one widget per category, Minimal = a single consolidated widget), and set how many articles each widget shows
- **Articles** — the 50 most recently edited articles with status, categories, and last-modified date, plus View/Edit actions and an Add New button. Editing itself happens on WordPress's normal post editor
- **Categories** — every category with its article count, linking out to the standard term editor

The one documentation screen that isn't here is the **viewer**, which lives at **Tools → Documentation**. It's where the dashboard widgets link to, styled to match the rest of CDG Core rather than raw admin markup.

### Gravity Forms Tab

#### Divi Compatibility Fixes

Prevents Divi from deferring Gravity Forms scripts on pages with forms, fixing "gf_global is not defined" errors. Supports auto-detect and manual page slug modes.

#### Auto-Page Generation

When creating a new Gravity Forms form, an optional checkbox in the form creation flyout will automatically generate a draft `cdg_form` custom post type page pre-loaded with a native Divi 5 Gravity Forms module pointed at the new form. A "View Form Page" button is injected next to the Save Form button in the form editor.

### Plugin Visibility (Sidebar Tab)

The Sidebar tab's Plugin Visibility card lets you hide specific plugins from the WordPress Plugins page per role — Administrator, Manager, Staff, or any other native role, not just non-administrators. Agency always sees every plugin regardless of what's checked. Plugins remain active - they are only hidden from the list view.

### Heartbeat Control

Control WordPress heartbeat API behavior:

- **Admin**: Set interval (60s recommended) or disable
- **Frontend**: Set interval or disable (disabled recommended)
- **Exception**: Divi Visual Builder (heartbeat enabled when builder is active)

### Post Revisions

Control how many revisions WordPress keeps:

- **Unlimited**: WordPress default behavior
- **Disabled**: No revisions saved
- **Limited**: Specify a number (e.g., 5 revisions per post)

Note: The CDG Core setting overrides any `WP_POST_REVISIONS` constant in `wp-config.php`.

### Database Cleanup

Daily cron removes transients whose expiration has already passed, using WordPress's own `delete_expired_transients()`. Only ever touches rows WordPress itself already considers dead, so it's safe alongside Divi's own caching. Enabled by default.

### Admin Branding

- Custom admin footer text with CDG branding
- CDG Core version and WordPress version in footer
- Default admin CSS for polished admin UI (rounded corners, consistent borders, CDG accent color)
- Custom admin CSS field for per-site overrides

### Deployment

CDG Core is deployed from GitHub using a shell script. See `CDG-Core-Deployment-Guide.md` for the full workflow.

```bash
# Deploy to all servers
GITHUB_TOKEN="your_token" ./deploy-cdg-core.sh all

# Deploy to production only
GITHUB_TOKEN="your_token" ./deploy-cdg-core.sh anchorage

# Deploy to development only
GITHUB_TOKEN="your_token" ./deploy-cdg-core.sh development
```

### Updating an Installed Site (wp-admin)

As of 1.9.3, CDG Core ships with [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) (vendored at `includes/plugin-update-checker/`), pointed at this repo's GitHub Releases. This is what makes "Update available" and the native "Update Now" button show up on a client site's Plugins page — sites no longer need the manual "re-upload the zip and replace" flow, which could throw a critical error on swap.

**Cutting a release:**

1. Bump the `Version:` header in `cdg-core.php` (and `CDG_CORE_VERSION`) to the new version number.
2. On GitHub, draft a new Release from `main` and tag it (e.g. `v1.9.9`).
3. Publish it with a title and changelog. No zip needs to be built or attached.

No manual zip step is required: when a release has no matching zip asset, the vendored Plugin Update Checker (`Puc\v5p7\Vcs\GitHubApi`, see `downloadUrl` fallback in `includes/plugin-update-checker/Puc/v5p7/Vcs/GitHubApi.php`) falls back to GitHub's own auto-generated source zip for the tag (`zipball_url`) — a valid single-folder archive that WordPress's plugin upgrader installs correctly given the repo root already matches the plugin's file layout (see the 1.9.0 restructure below). Attaching a named zip asset (e.g. `cdgcore.zip`) still works if one is ever needed — a matching asset takes priority over the zipball fallback — it's just no longer a required step.

Installed sites will see the update within ~12 hours (WordPress's normal update-check cadence), or immediately if an admin clicks "Check again" on the Updates screen. From there it's a normal one-click "Update Now" — no deactivate/reactivate workaround needed.

Auto-updates are not enabled by default. If you want a given site to apply releases unattended, an admin can turn on "Enable auto-updates" for CDG Core from that site's Plugins page — this uses WordPress's own fatal-error-protected update path.

### Changelog

#### 1.17.4

- **Security: Managers can no longer use WordPress's hidden All Settings screen** (`/wp-admin/options.php`), which can write any option. It now needs an account that can assign roles. Normal settings pages are not affected.
- **Fix: images with the same name but different extensions no longer share one WebP file.** `photo.jpg` and `photo.png` in the same folder both became `photo.webp`, so one could show the other's picture, and Replace could delete an original with no correct copy left. Each now gets its own (`photo.jpg.webp`, `photo.png.webp`), Replace skips an image without one, and a WebP somebody uploaded is never overwritten. While WebP conversion is on, a new upload that would clash is renamed (`photo-1.png`). Sites with existing clashes should run step 1 of the bulk image tool again.
- **Removed the Native Lazy Loading setting.** It added `loading="lazy"` to images WordPress had deliberately left it off, such as the main image on a page, which delays that image. WordPress lazy-loads the rest by itself.
- **Quick-add dashboard widgets now match the Site guide widget.** They also respect the 1–10 limit on recent posts, leave out posts the user can't edit, and don't show an empty box to users who can't add anything.
- **Fix: YouTube and Vimeo videos show in documentation articles.** Other iframes are still removed.

#### 1.17.3

- **Redirects moved from the Core menu to Tools › Redirects**, so clients can use it on sites where the Core menu is hidden. Old links redirect. It still needs `manage_options`; filter `cdg_core_redirects_capability` to open it to other roles.
- **Security: an account can no longer make itself Administrator by matching the Agency username or email.** With Custom Roles on, anyone who registered as `cdgsupport`, or changed their own email to the Agency Email on a front-end account page, was switched to Administrator. The switch now only happens when an administrator creates or edits the account; logging in restores it only for accounts that have already been Administrator.
- **Security: Managers can no longer reach Administrator through settings.** Roles & Access and Code Snippets now need an administrator, and Managers can't change the site's default role for new users.
- **Security: SVG sanitising closes several gaps.** Script links hidden behind a renamed `xlink` prefix or a tab character, and HTML elements such as `<iframe>`, are removed. SVG and Lottie files uploaded through the REST API as a raw body are now checked too.
- **Fix: Image Optimization no longer changes the "last modified" date** of the pages and documentation articles whose image links it rewrites. The Site guide listed those articles as just updated.
- **Fix: the 404 log is pruned again after the plugin is deactivated and reactivated.** The daily job was never rescheduled, so the log could grow without limit.
- **Fix:** deleting a redirect clears the page cache, like adding or editing one. Exported redirects starting with `=`, `+`, `-` or `@` import back unchanged.
- **Fix:** "Recent" times in the CPT dashboard widgets were off by the site's UTC offset.
- **Fix:** the reset-password screen shows its real error instead of "Incorrect username or password".

#### 1.17.2

- **Fix: Restore from backup now brings back everything it can.** It used to read only the newest backup, so after a second Replace (which needs a fresh backup, made once the first round's originals were already gone) the first round's images stayed WebP. Restore now reads every backup that hasn't expired: the newest in full, and older ones for originals the plugin deleted. It runs in short batches like Replace, so large libraries can't time out, and an interrupted restore can be resumed with *Resume restore*. `wp cdg webp restore` runs the same job.
- **Restore says what it couldn't do.** The result lists how many images stayed WebP and how many leftover originals stayed deleted because no backup has their original, and any file that could not be written.
- **Fix: restored images are no longer compressed twice.** The "already compressed" flag now records when each image was compressed, and Restore only clears it when the copy it put back is older than that compression.
- **Fix:** links to uppercase `.JPG`/`.PNG` originals are switched back too, and the Restore button is disabled when no usable backup is left.

#### 1.17.1

- **Fix: transparent PNGs keep their transparency when converted to WebP, compressed or resized.** On servers without Imagick, PNGs that mark one colour as transparent (common after running them through a PNG optimiser) came out with that colour visible in the WebP, and compressing or resizing them at upload could overwrite the original with an opaque copy. They are now handled with real transparency, and a re-encoded PNG that has lost its transparency is thrown away so the original is kept. Logos and flat graphics whose lossy WebP isn't smaller than the PNG are now also tried as lossless WebP, and the smaller file is used (PHP 8.1+).

#### 1.17.0

- **New: let the client past maintenance mode with the site password** (Site Access › Maintenance Mode › *Let In Visitors With the Site Password*). Visitors still get the maintenance page on every URL; anyone who enters the site password sees the whole site for 30 days. Add `?cdg_unlock` to any URL to send a client straight to the password box, then that page. A small *Have a password?* link on the maintenance page opens the same box (it can be turned off). Uses the Password Protection password and cookie whether or not Password Protection is on, so unlocked visitors bypass the SpinupWP page cache. The Password field is no longer dimmed when Password Protection is off.

#### 1.16.0

- **New: Site guide dashboard widget.** One widget replaces the old one-widget-per-category documentation widgets. *Full* style: search across every article, category chips with counts, a pinned *Start here* article (the first article in a "Getting Started" category; filter `cdg_core_site_guide_pinned` to change it), and the most recently updated articles with a one-line summary (the excerpt, or the first sentence) and a *New* badge for 14 days. *Compact* style: search plus a tile per category. Empty categories are hidden. With no published articles, editors don't see the widget and admins get a "Write the first article" box. On phones the chips become a Category dropdown. *Browse all articles* opens a new index of every article at Tools › Documentation.

#### 1.15.0

- **New top-level "Core" menu.** Overview, Settings, Redirects, Autoloaded Options and Security Audit now sit together under one menu instead of being spread across Settings and Tools. Old bookmarks (`options-general.php?page=cdg-core`, `tools.php?page=…`, `&tab=…`) redirect to the new pages.
- **New: Overview page.** Shows the environment, security audit result, autoload size against the limit, image optimization progress and 404s from the last week, plus a "Needs attention" list (live URL unset, search engines blocked on a live site, maintenance mode on, failed audit checks, autoload near the limit, image issues) with a link to fix each one.
- **Settings regrouped.** Sections are grouped into Site, Performance, Security, Admin and Developer, and named for what they do (Speed & Database, Images, Hardening, Branding & Login, List Columns, Notices…). Each section saves only its own settings, so saving one section never resets another.
- **Save bar.** A sticky bar counts unsaved changes, offers Discard, and warns before you leave the page with unsaved changes. It replaces the save button in the sidebar.
- **Settings search.** Find any setting by name from the page header; results jump to the card and highlight it.
- Accessibility: every switch has a real label and `role="switch"`, visible keyboard focus everywhere, the active section is marked with `aria-current`, and off-state switches have enough contrast. On phones the section list becomes a dropdown.
- Confirmations use an in-page dialog instead of the browser popup. Replacing originals with WebP asks you to type REPLACE.
- Image Optimization: the four tools are now a numbered stepper that shows which steps are done, which comes next, and which are locked until you have a current backup.
- Autoloaded Options: shared page header, a meter showing the active size against the 800 KB limit, a filter box with *Page builder only* and *Hide protected*, and a lock icon on protected options.
- Security Audit and Redirects use the shared page header and SVG status icons. Redirect tabs show the number of redirects and 404s from the last week, and redirect types are color-coded.

#### 1.14.0

- **Autoloaded Options: bulk select.** Tick several options (or the select-all box) and click *Disable Selected*; the header shows how many are selected and their combined size. Recent Changes gets the same checkboxes with *Re-enable Selected*. Protected options have no checkbox and are still refused server-side. Each change is still logged on its own so it can be undone individually (the log now keeps 200 entries and shows the latest 25).
- Autoloaded Options: the summary now shows the **active (not disabled)** autoload size — the number WordPress warns about — alongside the total including options disabled here, plus a "saved" badge for options disabled from this screen.
- Security Audit: the WP_DEBUG check follows SpinupWP's recommendation to leave `WP_DEBUG` on with the log outside the webroot. `WP_DEBUG` on with `WP_DEBUG_DISPLAY` off now passes on SpinupWP (or when the log is outside the webroot); it only fails when errors are shown on screen. A SpinupWP note is added under Recommended Action.
- Redirects: CDG icon next to the page title, Note sits on the same row as Match and Type, and more space between the Add and list cards.
- Image Optimization: step 1 now remembers which images it skipped or failed and why (file missing, not a JPG/PNG, conversion failed), with a *Review* list linking to each image. Step 3 no longer hard-blocks when some images have no WebP copy: it lists them and offers *Skip these and replace the rest*. Those images stay as JPG/PNG and untouched. WP-CLI: `wp cdg webp replace --skip-missing`.

#### 1.13.0

- **New: public preview links** (Site Access tab, on by default). Drafts, pending and scheduled posts of any public post type get a *Public Preview* box in the editor (classic and block editor) with Create link / Copy / Turn off. Links look like `/?cdg_preview=ID.key`, load the post as the main query so Divi Theme Builder templates apply, send noindex and no-cache headers, and get past the site password and maintenance mode for that page only. Links expire after a set number of days (default 14, or never), end when the post is published (the old link then 301s to the live post), and get a new key each time they're created.
- **New: admin notices panel** (Admin tab, off by default). Notices printed through the `admin_notices` hooks are captured and moved into a *Notices* button in the admin bar, with a count. Page feedback such as "Post updated", CDG Core's own notices, and WordPress's recovery-mode, paused-plugin and deactivated-plugin warnings stay in place. Developers can keep others in place with the `cdg_core_keep_admin_notice` filter.
- Redirects: the compiled rules option is now autoloaded when there are 300 rules or fewer (it was always loaded separately), so a front-end page load no longer costs an extra database query on sites without a persistent object cache.
- Removed the last per-page database query CDG Core made on the front end (a lookup for the "flush rewrite rules" flag, which usually didn't exist). Core now adds no queries to a normal page load; a 404 adds one, to the 404 log.

#### 1.12.0

- **New: Site Access tab.** Set the *Live Site URL*; on any other domain the site counts as staging and gets `X-Robots-Tag: noindex`, a noindex meta tag, a `Disallow: /` robots.txt and no sitemaps. The *Discourage search engines* option is never touched, so nothing noindexed travels to live with a push. The admin bar shows Staging / Maintenance / Password / "Search engines blocked" status, and a confirmed live site with *Discourage search engines* ticked gets an admin notice. A shared **site password** (staging only, or everywhere) uses a `wp-postpass_*` cookie so SpinupWP's page cache bypasses unlocked visitors, and closes the REST API to visitors who haven't entered it. **Maintenance mode** serves a 503 + `Retry-After` with either a built-in page or any page (drafts work), loaded as the main query so Divi Theme Builder templates apply. Saving the tab purges the SpinupWP page cache via `spinupwp_purge_site()` when available.
- **New: Tools › Redirects.** Exact, wildcard and regex redirects with 301/302/307/410, hit counts, loop and duplicate checks, query-string passthrough, CSV import/export, and a 404 log (one row per URL, capped at 2,000, daily prune). Rules are compiled into one option so a page load costs one option read. New tables: `{prefix}cdg_redirects`, `{prefix}cdg_404_log`.
- **New: Admin Columns tab.** Tick ACF fields and/or the featured image per post type; simple field types are sortable (posts without a value are kept).
- **New: Replace file** on the Edit Media screen (linked from the list view and the grid view's details panel). Same attachment ID and URL; the upload goes through `wp_handle_upload()` so every upload check still applies; old sizes and WebP siblings are deleted and rebuilt.
- **New: Users › Last Login column** (sortable) and **Disable account** (row action, bulk action, profile checkbox): blocks login after the password check, ends all sessions, blocks password resets and application passwords.
- **New: code snippet safe mode.** A PHP snippet that throws, or that causes an uncatchable fatal (e.g. a redeclared function), is switched off automatically, marked on the Code Snippets tab, and reported in an admin notice. `define('CDG_CORE_SNIPPETS_SAFE_MODE', true);` in `wp-config.php` skips all PHP snippets.

#### 1.11.6

- Image Optimization: the **Quality** setting now applies to WebP files. WordPress resets the encoder to its own default (86 for WebP) whenever an image changes format, so every JPG converted to WebP was coming out at 86 whatever the setting said. At the default of 80, WebP files are now about 20% smaller.
- Image Optimization: compressed JPEGs (originals and every generated size) are now saved as progressive JPEGs, which are 3–14% smaller at the same quality and start drawing sooner on slow connections.
- Image Optimization: uploads that get resized to the max width are no longer compressed a second time afterwards. They were already saved at your quality during the resize, so the extra pass only cost image quality.

#### 1.11.5

- Added **Hide Posts** (Cleanup tab): switches off the built-in Post type in wp-admin and on the front end. Existing posts are kept.
- Fixed the icon picker dropdown: it opened in the wrong place on a scrolled page, could run off the edge of the screen, and had no background.

#### 1.11.4

- Gravity Forms: form pages now follow the form's schedule. When **Schedule form** is on in the form's settings and an end date is set, the form page switches to Draft at that date and time (site timezone). If the end date is later pushed out or scheduling is turned off, a page the schedule drafted is published again; pages you set to Draft yourself are left alone. Runs on WP-Cron, so on low-traffic sites it can fire a few minutes late unless a real server cron is set up.

#### 1.11.3

- Gravity Forms: forms that don't have a page yet (imported forms, or forms created before the plugin) now get a **Create Form Page** button in the form editor, next to Save Form. It asks for a slug (defaults to the form title), creates the `cdg_form` page, then turns into **View Form Page**. Previously the page could only be generated from the Add New Form flyout.

#### 1.11.2

- Fixed "Create backup" (Image Optimization, step 2) stopping partway on large libraries. The whole zip was built in one request, so a web server timeout left an orphaned zip on disk that the plugin never recorded, and Replace then reported no backup. The backup now builds in short batches with a progress bar (keep the page open until it finishes), images are stored without recompression for speed, and the backup is only recorded once every file is in. Starting a new backup discards any unfinished one. Any zips already in `uploads/cdg-webp-backups/` from failed attempts can be deleted.

#### 1.11.1

- Gravity Forms auto-generated form pages now use Divi 5's native Gravity Forms module (`divi/gravity-forms`) instead of the third-party Divi GF Styler (`dnxte/gravity-forms`), so they no longer depend on that plugin. The old styler's module preset is no longer applied. Pages already generated with the old block are unchanged.

#### 1.11.0

- **Image Optimization (Settings > Performance).** New card with three modes: *Convert only* (writes a `.webp` copy next to each JPG/PNG and serves it on the front end), *Compress only* (re-encodes the original in place at the chosen level) and *Convert + Compress* (WebP first, then compress). A **Compression Level** (1-100, default 80) applies to both. Optional **Resize Large Uploads** shrinks new uploads proportionally to a max width (default 2400px), never enlarges, and turns off WordPress's own `-scaled` copy so only one right-sized original is kept. A PNG that is only slightly over the max width is left alone when resizing would make the file bigger.
- **Existing Images tools.** Bulk convert/compress with progress and resume; a backup zip of every JPG/PNG (kept 7-90 days, default 30; the zip name is randomized); **Replace originals** (rewrites image links in every post type, options, post meta and term meta, switches each attachment to native WebP, deletes the originals; refuses to run without a backup that is under 24 hours old and newer than the latest upload); **Restore from backup**; and an optional **Free up space** step that deletes WordPress's leftover pre-scaled/pre-rotated originals only when nothing links to them. WP-CLI: `wp cdg webp convert|replace|restore|status`.
- **Dry run.** Steps 1, 3 and 4 each have a **Preview (dry run)** button that runs the same scan as the real step and reports counts (images found, pages and settings that would change, files and space that would be freed) without writing anything. Replace's preview and its real run were checked against each other and match exactly.
- **Replace now covers every post type.** Post types are read from the database as well as from registration, because some plugins (Divi's Theme Builder layouts) only register theirs on certain requests, which made a Replace started from wp-admin skip them while WP-CLI did not.
- **Front end.** Image URLs are swapped to WebP only where the `.webp` file exists: `<img>`, `srcset`, `data-*` lazy-load attributes, CSS `url()` and inline styles, via content filters plus a page-wide output pass. Links (`href`), social/SEO meta tags and JSON-LD keep original URLs. Not applied in the admin, REST, Customizer preview or the Divi builder/preview. Works with or without month- and year-based upload folders.
- **Divi.** Rewrites Divi 5 block JSON (including escaped slashes), Divi 4 shortcodes, Library and Theme Builder layouts, and options such as the Divi logo. Replace and Restore clear Divi's static CSS cache (`et-cache`) directly.
- **SVG uploads** now save width/height in attachment metadata, which stops WordPress core logging "undefined array key" warnings on REST uploads.
- Note: compressing in place drops embedded metadata (EXIF); colour profile handling depends on the server's image library.

#### 1.10.1

- Broadened Agency recognition. `CDG_Core_Roles::is_agency_user()` now returns true if any of the following match, case-insensitive: the site's configured Agency Email, the hard-coded default `support@crawforddesigngp.com` (always counts, even after the setting is changed), or the username `cdgsupport`. The visibility-bypass side (Sidebar Menu Items, Custom Menu Links, Plugin Visibility) runs regardless of the Enable Custom Roles toggle now, so CDG support always sees the full sidebar and every installed plugin. The auto-Administrator-assignment side stays gated on Enable Custom Roles, since forcibly rewriting a user's role is a role-management concern rather than a visibility one.

#### 1.10.0

- **Visibility Rules for the Sidebar tab.** Every hide field on the Sidebar tab — Sidebar Menu Items, Custom Menu Links, and Plugin Visibility — now targets one or more named **Visibility Rules** instead of raw role slugs. A rule is a group of role slugs and/or specific user IDs, defined once in a new **Visibility Rules** card at the top of the Sidebar tab and referenced by every hide field afterwards. Rules can target any registered WordPress role and any real user account by name/email search, so "hide this from Alice, Bob, and everyone in the Editor role" is a single rule that gets picked from a dropdown wherever it's needed.
- The per-row Administrator/Manager/Staff checkbox columns were replaced with a compact **Hidden For Rules** multi-select dropdown that shows the currently selected rules as chips. The old per-role "Select all" column headers on Plugin Visibility are gone with them, since one rule can now hide a plugin from every role at once.
- Agency still bypasses every rule unconditionally, exactly as it bypassed the per-role hide checkboxes before. Agency recognition is broader now: the account is Agency if any of the *configured* Agency Email, the *hard-coded* default `support@crawforddesigngp.com`, or the username `cdgsupport` matches — case-insensitive, and independent of the **Enable Custom Roles** toggle for the visibility bypass. The auto-Administrator-assignment side still requires custom roles to be on, since that's a role-management concern.
- **Upgrade wipes existing hide rules.** The old fields stored role slugs directly and can't be reinterpreted as rule IDs, so `sidebar_entry_hidden`, `sidebar_submenu_hidden`, `hidden_plugins`, and each custom link's `hidden_for` are cleared once on upgrade to 1.10.0. Renames (both entry names and submenu names), custom link titles/URLs/icons, and the custom-role/agency-email settings are all preserved — only the *which roles is this hidden from* selections need to be re-created under the new Rules model.

#### 1.9.15

- **Fixed PHP code snippets silently failing when the pasted code included an opening `<?php` tag.** `eval()` parses its argument as PHP already, so a leading tag is a `ParseError` rather than a no-op — and because `run_php()` caught `\Throwable` and discarded it, such a snippet simply never ran, with nothing in the page, the error log, or the admin to say why. A leading `<?php` and a trailing `?>` are now stripped before evaluation. `<?=` is deliberately left alone: stripping it would silently discard an echo, so it still errors — but now it errors into the log.
- **PHP snippet failures are now logged.** `run_php()` still catches `\Throwable` so a broken snippet can never white-screen a site, but it now writes the snippet's title, exception class, message, file, and line to `error_log()` instead of discarding it. A silently swallowed `ParseError` here was effectively undebuggable from the front end.
- The Snippets admin now shows a note on PHP-type snippets: no opening tag is needed, they run on `init` during front-end page loads only (AJAX and REST are skipped so snippet output can't corrupt a JSON response), and the **Location** setting does not apply to them — `active("php")` is called without a location argument, so head/footer has never affected PHP snippets.

#### 1.9.14

- Documentation tab: the Articles and Categories list rows now use the same `16px 20px` padding as setting rows elsewhere in Settings, instead of sitting flush against the card edges.
- Documentation viewer: cards now carry 32px of padding on all sides, with the shared card header/body padding zeroed inside the viewer so the spacing stays exactly 32px.

#### 1.9.13

- **Documentation moved out of Tools into its own Settings tab.** The post type and its taxonomy no longer register a menu entry at all (`show_in_menu` is `false` for both); article and category management now live in a new **Documentation** tab in CDG Core Settings, which lists articles (with status, categories, and last-modified date) and categories (with article counts) and links out to WordPress's native edit screens for the actual editing. The documentation settings themselves — enable toggle, dashboard widgets, widget style, docs per widget — moved there from the Features tab. The **Documentation viewer** intentionally stays under Tools: it's a reading surface for the whole site rather than an editing one. It was relabeled from "View" to "Documentation" now that the list screen it used to sit beneath is gone.
- Restyled the Documentation viewer and category archive in the CDG Core design system (`.cdg-v2`) instead of raw WordPress admin markup, including a scoped prose style for article content. The stylesheet is now enqueued on those two screens; the settings-form JS and media library are not, since neither has anything to do there.
- Fixed the dashboard widgets' "view article" links, which pointed at `admin.php?page=cdg-view-doc`. The viewer is parented to `tools.php`, so its hook is `tools_page_*` and `admin.php` can't resolve it — only screens parented to an admin page (like the category archive) work that way. They now point at `tools.php?page=cdg-view-doc`.
- Fixed an escaping bug where a Code Snippet's **Title** or **Description** gained an extra backslash before every apostrophe on each save. WordPress magic-quotes `$_POST`, and `sanitize_text_field()` doesn't strip slashes — only `wp_unslash()` does. The snippet `code` field already handled this; the two text fields didn't, so the slashes compounded indefinitely. Fixed the same omission in custom menu link titles, the Post rename singular/plural labels, sidebar entry and submenu renames, the admin footer text, and Custom Admin CSS (where it was mangling backslashes and quotes in stylesheets). Note this stops new slashes accumulating but doesn't clean values already saved — affected titles need to be re-typed once.
- **Security:** the "Restrict to Administrators" toggle for SVG, font, and Lottie uploads could be bypassed. The `upload_mimes` filter checked capabilities correctly, but the paired `wp_check_filetype_and_ext` filter did not — it stamped a valid extension/MIME pair onto any matching file regardless of who was uploading, which is all `wp_handle_upload()` needs to accept it. Both filters now share one capability check.
- **Security:** the SVG sanitizer passed `LIBXML_NOENT` to `DOMDocument::loadXML()`, which despite its name *enables* entity substitution — opting into the behavior behind XXE and billion-laughs expansion. Removed, and SVGs carrying a `DOCTYPE` are now rejected outright. Event-handler attributes are also stripped by `on*` prefix rather than a fixed list, which was missing handlers like `onmouseenter`, `onwheel`, and `onpointerdown`.
- The Documentation viewer now checks `read_post` before rendering, so drafts and private articles aren't readable by anyone who can guess a post ID.
- Tools → Autoloaded Options no longer reports "failed" when toggling an option that's already in the requested state — `wp_set_option_autoload()` returns `false` when nothing needed writing, which isn't a failure.

#### 1.9.12

- Fixed the Documentation **Categories** link, still missing from Tools after 1.9.11's fix. That fix set the taxonomy's own `show_in_menu` to `'tools.php'`, but WordPress core never actually reads that value in this configuration: the only place a taxonomy's `show_in_menu` gets turned into a submenu link is a loop in `wp-admin/menu.php` that runs solely for post types with their own top-level menu (`show_in_menu === true`, checked strictly) — and post types nested under an existing menu (like Documentation under Tools) skip that loop entirely. Unlike post types, which get a dedicated fallback (`_add_post_type_submenus()` in `wp-includes/post.php`) for exactly this nested case, taxonomies have no such fallback in core. Categories is now added the same way View Documentation already is: a manual `add_submenu_page( 'tools.php', ... )` call pointed at the real `edit-tags.php` screen.

#### 1.9.11

- Added a **Tools → Autoloaded Options** page: lists the site's autoloaded `wp_options` rows by size (mirroring Site Health's own "Autoloaded options could affect performance" check, including its 800 KB threshold), and lets an admin disable autoload per option with one click. Only the `autoload` column is ever touched — the option's value is never read back or rewritten. A hard-coded list of WordPress-core and CDG Core options (enforced server-side, not just hidden in the UI) can't be disabled from this screen, and every change is logged with a one-click Undo.
- Fixed a menu regression from 1.9.10's Tools nesting: both the Documentation taxonomy's **Categories** screen and the **View Documentation** page were still registering their submenu under the post type's own slug (`edit.php?post_type=cdg_documentation`), which only renders as a real menu entry when a post type has its own top-level menu. Once the post type moved under Tools, that slug stopped being a valid menu parent and WordPress silently dropped both links from the sidebar — the pages still existed and were reachable by direct URL, just invisible in the nav. Both now point at `tools.php` directly, same as the post type itself.

#### 1.9.10

- Documentation CPT now lives under **Tools → Documentation** instead of its own top-level sidebar menu (`register_post_type()`'s `show_in_menu` set to `'tools.php'`). Its own sub-tabs (viewer pages, categories) are unaffected — they're registered against the post type's own `edit.php?post_type=cdg_documentation` slug regardless of where that slug sits in the menu tree. `menu_position`/`menu_icon`, which only apply to top-level items, were dropped from the registration since they no longer do anything. Sites that used the Sidebar tab to rename/hide Documentation as a top-level entry will need to reconfigure that under Tools's submenu section.

#### 1.9.9

- Added a "Rename 'Posts'" feature (Defaults tab, off by default): rebrands the built-in Post type's labels, sidebar menu entry, and icon across wp-admin without touching its slug, rewrite rules, or permalinks. Uses `register_post_type_args` for the label set (all ~28 keys, since WordPress core ships every one explicitly for `post` — none are left for auto-fill to catch) and a direct `admin_menu` rewrite for the sidebar entry itself, which WordPress builds from hardcoded strings rather than the post type's labels. Note: this same feature previously shipped in 1.2.0 and was explicitly removed in 1.3.0; no reason for that removal is recorded in the changelog or commit history.
- Added scheduled cleanup of expired transients (Performance tab, on by default): a daily cron calling WordPress's own `delete_expired_transients()` to reduce database bloat, scoped so it only ever touches rows already past their own expiration.
- "Disable Code Editor" (Security tab) now also blocks the Theme Editor and Plugin Editor screens entirely, for every role — previously it only hid the classic editor's raw-HTML code view, despite its description already claiming to cover the file editor screens.

#### 1.9.7

- Sidebar tab: Sidebar Menu Items gained search, a "Customized only" filter, and expand/collapse-all — the list runs 30–50+ rows once submenus are counted and had no way to jump to one. Fixed the grid's missing responsive breakpoint (no fallback below 782px — it just squeezed) with a horizontal-scroll safety net, now also applied to Plugin Visibility. Plugin Visibility gained per-role select-all column headers and now covers the full role set (Administrator, Editor, Author, Contributor, Subscriber, Manager, Staff); its Editor/Author/Contributor/Subscriber columns hide automatically when Roles &rsaquo; "Hide Default WordPress Roles" is on, since those roles can't be newly assigned anyway — saved state for them isn't lost, the checkboxes stay in the form, just visually hidden. Custom Menu Links now collapse to a one-line summary instead of staying permanently expanded.
- Roles tab: split the single "Custom Roles" card into five — Custom Roles (with an Active/Off status pill), a new Role Capabilities comparison table (Administrator vs. Manager vs. Staff, derived from `CDG_Core_Roles::MANAGER_BLOCKLIST`), Agency Access, Role Visibility, and a visually distinct amber "Maintenance" card for Rebuild Roles.

#### 1.9.6

- Removed the custom "Agency" role (`cdg_agency`, a clone of Administrator). It caused a real-world bug: a third-party plugin (Gravity Forms) gated its own admin menu on the literal `administrator` role rather than a capability, so an Agency account — despite holding every one of Administrator's capabilities — never saw that menu item. The Agency Email setting now switches the matching account to WordPress's native Administrator role directly instead of a lookalike clone, which has no such gap. That account continues to bypass every Sidebar tab hide rule (Sidebar Menu Items, Custom Menu Links, Plugin Visibility) unconditionally, now matched by email instead of role (`CDG_Core_Roles::is_agency_user()`). Sites with users still on the old `cdg_agency` role are migrated to Administrator automatically on upgrade, and the retired role is removed. Manager and Staff are unaffected.
- The Roles tab's "Rebuild Roles" button (introduced in 1.9.5) now only re-clones Manager and Staff, since Agency is no longer a cloned role.

#### 1.9.5

- Added a "Rebuild Roles" button to the Roles tab (Custom Roles card). Agency/Manager/Staff are normally only (re)created when missing, so a role created before another plugin (e.g. Gravity Forms) added its own capabilities to Administrator won't pick those up on its own — this forces a re-clone from the site's current live Administrator/Editor capabilities.

#### 1.9.4

- Removed the "Howdy," greeting from the admin bar account menu (`CDG_Core_Cleanup::remove_howdy()`), leaving just the username. Small test change to exercise the new GitHub-release update flow end to end.

#### 1.9.3

- Added GitHub-based automatic updates: vendored [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) (`includes/plugin-update-checker/`), pointed at this repo's Releases. Client sites now get a native "Update available" / "Update Now" prompt on the Plugins page instead of requiring a manual zip re-upload. See "Updating an Installed Site" below for the release process. Auto-updates are off by default.
- Hardened `cdg-core.php` against being parsed twice in a single request (unguarded class/constant/function declarations could fatal — "critical error" — if the plugin's files were swapped mid-request during a manual update, requiring a deactivate/reactivate to recover). All top-level declarations are now wrapped in `class_exists()` / `function_exists()` guards.

#### 1.9.2

- Agency is no longer manually assignable from the Add User / Edit User / Bulk Edit role dropdowns, regardless of the "Hide Default WordPress Roles" toggle. Instead, added an **Agency Email** setting (Roles tab, default `support@crawforddesigngp.com`) — the account holding that email is automatically switched to Agency, replacing whatever role it had, on login, account creation, and profile edits.
- "Hide Default WordPress Roles" now hides Editor, Author, Contributor, and Subscriber only; Administrator always stays selectable in those dropdowns.
- Sidebar Menu Items and Custom Menu Links can now also be hidden from **Administrator**, not just Manager/Staff (`CDG_Core_Roles::target_roles()` gained a third entry).
- Removed the Sidebar tab's "Menu Order" card (per-role drag-and-drop sidebar reordering) and its underlying `sidebar_menu_order` setting entirely.

#### 1.9.1

- Restored Plugin Visibility (removed during the 1.9.0 sidebar restructure, originally added in 1.6.5) as a new card in the Sidebar tab: hide specific installed plugins from the Plugins page per role. Targetable roles now include the native WordPress roles (Administrator, Editor, Author, Contributor, Subscriber) in addition to Manager/Staff, so a plugin can be hidden from a client even on sites that never enable custom roles. Agency always bypasses this and sees every plugin.

#### 1.9.0

- Added Roles tab: opt-in **Agency / Manager / Staff** custom roles (Agency = full Administrator clone for CDG staff; Manager = Administrator minus plugin/theme installs, user management, and core updates; Staff = clone of Editor). Includes an option to hide native WordPress roles from the role-assignment dropdowns.
- Sidebar tab reworked to target the new **Manager** and **Staff** roles directly instead of individual users; Agency always sees the full, unmodified sidebar
- Added submenu-level renaming and hiding to the Sidebar tab (previously top-level menu items only)
- Documentation dashboard widgets now support per-category dashboard column placement
- Added one-time migration to clear the legacy default "Custom Admin CSS" value for sites that never customized it, without touching sites that did
- New file: `includes/class-roles.php`
- Repo restructured: plugin files moved from a nested `cdg-core/` subfolder to the repo root; removed duplicate README

#### 1.7.0

- Converted from a must-use plugin to a standard plugin (install to `/wp-content/plugins/`, activate from the Plugins page)
- Merged loader file into the main plugin file (`cdg-core.php`), which now carries a standard plugin header
- Added `register_activation_hook()` / `register_deactivation_hook()` to flush rewrite rules on activation/deactivation
- Updated in-admin guide copy that referenced mu-plugin behavior

#### 1.6.5

- Fixed GravityForms auto-page creation broken by GF 2.10.x admin UI changes (flyout button class renamed from `__footer-primary-button` to `__foot-primary-button`)
- Added Plugin Visibility feature: hide specific plugins from the Plugins page for non-administrator users
- Added Plugins settings tab with alphabetically sorted plugin checklist
- Added `class-plugin-visibility.php`
- Changed settings radio group layout from vertical column to horizontal row
- Changed plugin list to use two-column grid layout

#### 1.3.1

- Added Font upload support (OTF, TTF, WOFF, WOFF2) with admin-only restriction
- Added Lottie/JSON upload support (.json, .lottie) with admin-only restriction
- Added default admin CSS for polished admin UI styling
- Added admin JS toggles for Font and Lottie admin-only options
- New classes: `CDG_Core_Font_Support`, `CDG_Core_Lottie_Support`

#### 1.3.0

- Removed post type renaming feature (Posts rename)
- Removed Divi Projects renaming feature
- Fixed duplicate DNS prefetch removal between Cleanup and Performance classes
- Extracted duplicate `gf_global` data construction into shared private method
- Fixed Documentation component creating duplicate instances during activation
- Fixed redundant type check in `add_lazy_loading()` method
- Fixed leading space in inline style concatenation for aspect-ratio
- Fixed version constant mismatch between loader and main plugin file
- Changed comment feed disable from 403 to 301 redirect for better SEO
- Added plugin activation/deactivation cache invalidation for dashboard widgets
- Added `is_array()` safety check on `get_option()` return in `load_settings()`
- Added proper `esc_html()` escaping to version constant in admin footer
- Cleaned up admin JavaScript (removed rename-related toggle handlers)
- Code cleanup and PHPDoc improvements

#### 1.2.1

- Removed X-Frame-Options header (handled by SpinupWP at Nginx level)
- Removed Gravity Forms heartbeat exception (simplified heartbeat control)
- Moved frontend heartbeat control to `init` hook for more reliable script deregistration
- Updated Security tab description to clarify SpinupWP handles security headers
- Code cleanup and documentation improvements

#### 1.2.0

- Added "Defaults" tab for WordPress/Divi default modifications
- Added Disable Comments feature (full comment system disable)
- Added Hide Divi Projects feature
- Added Rename Divi Projects feature
- Moved Rename Posts from Features tab to Defaults tab
- Consolidated post type modification functionality into new `CDG_Core_Defaults` class

#### 1.1.0

- Added SVG upload support
- Added admin-only restriction option for SVG uploads
- Added SVG preview support in Media Library

#### 1.0.0

- Initial release
