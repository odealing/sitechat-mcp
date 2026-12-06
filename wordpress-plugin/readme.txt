=== SiteChat MCP — Manage WordPress from ChatGPT & Claude ===
Contributors: odealing
Update URI: https://odealing.com/
Donate link: https://odealing.com/
Plugin URI: https://odealing.com/
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later

Connect ChatGPT or Claude to your WordPress site and manage it just by chatting. By ODealing (https://odealing.com/).

== What it does ==

SiteChat MCP turns your site into a secure MCP (Model Context Protocol) server. Once connected, the AI can:

* Content: list, search, create, edit, schedule, duplicate, trash and restore posts, pages and any custom post type; custom fields (incl. ACF); revisions; site-wide search & replace (with a preview first); categories, tags and any taxonomy; comments (approve, spam, reply).
* Media: upload from a URL or file, edit titles/alt text/captions, bulk-fix missing alt text, set featured images, delete.
* SEO: one interface for Yoast SEO, Rank Math, All in One SEO, SEOPress and The SEO Framework — read/write SEO titles, meta descriptions, focus keywords, canonical, noindex and social fields; full-site SEO audit; redirects (Redirection plugin, Rank Math, or built-in); global SEO settings via options.
* Cache & speed: one-click purge for WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Optimizer, Breeze, Hummingbird, WP-Optimize, Nginx Helper, Cache Enabler, FlyingPress, Autoptimize, WP Engine, Kinsta and the object cache; read/change WP Rocket, LiteSpeed and W3 Total Cache settings.
* Plugins & themes: list, activate/deactivate, install from WordPress.org or a zip URL, update, auto-updates, delete; search the plugin directory; switch/install/update themes; WordPress core updates (off by default).
* Site: overview, health report, core settings (title, homepage, permalinks, search visibility…), any plugin option, menus, users and roles, scheduled tasks, database cleanup, maintenance mode, read-only SQL reports, file editing (off by default).
* Jetpack modules, WooCommerce products/orders/sales — and ANY plugin with a REST API (WooCommerce, Jetpack, Elementor, forms, block-theme templates, navigation, widgets…) through rest_get / rest_request.

== Page builders ==

Read and edit pages built with Elementor (incl. Pro), WPBakery Page Builder / Visual Composer, Divi 4, Beaver Builder, Bricks, Avada / Fusion Builder, Oxygen (text changes) and the block editor:
* See any layout as a list of elements with their texts, links, images and settings.
* Change headings, text, buttons, links, images, colors or any setting; Elementor page settings.
* Add sections (heading, text, image, button, HTML, spacer, divider, video, shortcode) at any position, in the page's own builder; start new pages in Elementor, Bricks, WPBakery, Divi, Avada or blocks.
* Move, duplicate, hide/show and remove elements.
* Safe find & replace inside builder data on one, several or all pages (preview first).
* Templates: list, apply (append/prepend/replace) and save, for each builder's library.
* Global design: Elementor Site Settings (global colors/fonts), Bricks palette, Divi theme options, block-theme Global Styles.
* Regenerate builder CSS; check the live page.
* Every change saves a layout backup first (last 5 per page) that can be restored.

== Controls, sessions & activity ==

* Controls: switch whole modules (content, page builders, media, SEO, menus, cache, plugins, themes, users, settings, maintenance, WooCommerce, Jetpack, REST, database, files) or single tools on/off; rate limit per connection; email alerts (new app, destructive actions, rejected keys).
* Per connection: access level (Full, Content & design, Read-only, Custom modules), IP allowlist, expiry date, note, pause/resume, revoke.
* Sessions: every connected app and key with live status (active now / idle / paused), last activity and IP, actions today/total, changes and failures. "Disconnect everything" emergency button.
* Activity: every action, refused confirmation, blocked call and rejected sign-in, with filters (connection, type, result, tool, dates, search), details and CSV export.
* The AI can read sessions and activity too (sessions_list, activity_log), but only the owner can change them.

== Installation ==

1. Plugins → Add New → Upload Plugin → choose sitechat-mcp.zip → Install → Activate.
2. Go to Settings → SiteChat MCP and copy your MCP server address:
   https://YOUR-SITE.com/wp-json/sitechat/v1/mcp
3. Your site must use HTTPS.

== Connect with a key (easiest, many sites) ==

1. Settings → SiteChat MCP → Connection keys → type a name → Create key. The key is shown once.
2. Claude: install the "SiteChat for WordPress" Claude plugin (sitechat-wordpress.plugin), say "connect my site" and paste the connection key. Repeat for each site; one Claude plugin manages them all.
3. ChatGPT Developer mode: new app → paste the "ChatGPT app URL" → No authentication.
4. ChatGPT Custom GPT (any paid plan): GPT editor → Configure → Actions → Create new action → Import from URL → paste the schema URL (https://YOUR-SITE.com/wp-json/sitechat/v1/openapi.json). Authentication → API Key → Bearer → paste the API key. Paste the suggested instructions into the GPT. For several sites, add one action per site.
Revoke a key any time under Connection keys.

== Connect Claude with sign-in (OAuth) ==

1. Claude → Customize → Connectors → Add custom connector (Team/Enterprise: an Owner adds it under Organization settings → Connectors).
2. Name it, paste the address, Add, then Connect.
3. You'll be sent to your site: log in and click Approve.
4. In a chat, enable the connector and say: "Give me an overview of my website."

Claude Code: claude mcp add --transport http mysite https://YOUR-SITE.com/wp-json/sitechat/v1/mcp then run /mcp to sign in.

== Connect ChatGPT with sign-in (OAuth) ==

1. Turn on Developer mode (ChatGPT settings; Business/Enterprise admins enable it for the workspace).
2. Create an app/connector with the address above and OAuth authentication.
3. Log in to WordPress and click Approve when asked.
Note: which ChatGPT plans can use write actions in developer mode can change; check OpenAI's current help pages.

== Example prompts ==

* "Run an SEO audit and fix every missing meta description on my published pages."
* "Write a 900-word blog post about local SEO in St. Louis, add 3 tags, set a featured image from this URL, save it as a draft."
* "Which plugins need updates? Update them all, then clear the cache."
* "Set the homepage to the 'Home' page and the blog to 'News'."
* "Find every image without alt text and write good alt text for them."
* "Replace our old phone number 555-0100 with 555-0199 everywhere — show me first."
* "Turn on WP Rocket's JS delay and CSS minify, then purge the cache."
* "Put the site in maintenance mode with the message 'Back at 6 PM'."
* "Show me this week's WooCommerce sales and the products that are out of stock."
* "Redirect /old-services/ to /services/ with a 301."

== Safety ==

* Sign-in uses OAuth 2.1 with PKCE. Only Administrators can approve a connection (configurable). The AI acts with the approving user's permissions; if that user loses admin rights, access stops immediately.
* Access tokens expire after 1 hour and refresh tokens rotate. Revoke any app in Settings → SiteChat MCP → Connect.
* Destructive actions (delete, updates, plugin/theme changes, settings changes, bulk replace) require your explicit "yes" in the chat (confirm=true).
* Safety switches: read-only mode; allow/deny deleting, installing plugins/themes, core updates, users, raw options, REST API, SQL reads/writes and file editing. Core updates, SQL writes and file editing are OFF by default.
* wp-config.php, WordPress core files and SiteChat's own settings can never be changed through the AI. Secrets in options and database results are hidden.
* Every action is recorded in Settings → SiteChat MCP → Activity log.
* Always keep backups. AI can make mistakes.

== Troubleshooting ==

* "Couldn't connect" / OAuth discovery fails: open https://YOUR-SITE.com/.well-known/oauth-authorization-server — it must show JSON. If you get a 404 from the web server (some Nginx configs block /.well-known/), ask your host to send /.well-known/oauth-* requests to WordPress (index.php). Cloudflare/WAF rules that block /wp-json/ for bots must allow the MCP address.
* Security plugins that disable the REST API for logged-out visitors: allow the route sitechat/v1 (Wordfence: no change needed in most cases; "Disable REST API" plugins: whitelist sitechat/v1).
* Apache dropping the Authorization header: add to .htaccess above the WordPress block:
  SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
* Plugin installs ask for FTP details: add define('FS_METHOD', 'direct'); to wp-config.php.
* Approve screen shows an old cached page: exclude ?scmcp_oauth= from your page cache.
* Apps that can't do OAuth: enable the Secret URL in Settings → SiteChat MCP → Secret URL (treat it like a password).

== Developers ==

Add your own tools from another plugin:

add_action('scmcp_register_tools', function () {
  scmcp_tool([
    'name' => 'my_tool', 'title' => 'My tool', 'desc' => 'What it does.',
    'props' => ['id' => ['type' => 'integer']], 'req' => ['id'],
    'mode' => 'read', 'cap' => 'edit_posts',
    'run' => function ($args) { return ['hello' => $args['id']]; },
  ]);
});

== Commercial license ==

SiteChat MCP requires a license from ODealing (Monthly, Annual or Lifetime; one website each). Activate it in Settings → SiteChat MCP → License. See docs/LICENSING.md.

== Changelog ==

= 2.0.0 =
* New: Additional CSS tools (custom_css_get / custom_css_set) so the AI changes Appearance → Customize → Additional CSS the proper way, with validation, undo text and a clear explanation when WordPress withholds the edit_css permission.
* Fix: activating an Annual or Monthly key could stop after trying the Lifetime package and show "No licensing resources exist" with a misleading "one website" hint. All three packages are now tried, and a key that matches none gets a clear checklist with links.
* When the license is not active, ChatGPT and Claude only see the license_status tool and show the user a clear message with links to the Shop (https://odealing.com/shop/), My Account (https://odealing.com/my-account/) and License keys (https://odealing.com/my-account/api-keys/).
* When unlicensed, every SiteChat screen except License shows a locked panel; Sessions stays available so connections can still be paused or revoked. Feature settings, new connection keys, activity export and new AI sign-in approvals are blocked.
* Commercial licensing with Kestrel API Manager for WooCommerce: License tab (activate, deactivate, check status, package, activations, renewal date, versions, last verification, account/renew/purchase/support links), automatic package detection for all three products from one ZIP.
* One website per license: per-installation instance ID bound to the site address; clones and domain changes need their own activation; transfer by deactivating the old site.
* Server-side entitlement in the MCP layer (all tools, ChatGPT Actions, upload links); WordPress permissions and SiteChat access controls are unchanged. Unlicensed sites keep their content, settings and public website; the License tab and license_status tool stay available.
* Twice-daily verification with retry backoff and a configurable offline grace period (default 7, max 14 days); temporary outages are distinguished from revocation.
* Native WordPress updates from odealing.com (Update URI), plugin details with changelog and requirements, protected download links, data kept on update.
* License key encrypted at rest, masked in the UI, never exposed to the AI, REST or logs; TLS verification always on; parameters in the POST body.

= 1.3.0 =
* AI images straight into WordPress: ChatGPT file params (developer-mode apps, incl. generated images), Custom GPT openaiFileIdRefs (new uploadImages action), one-time upload links (PUT or multipart) for Claude, agents and scripts, signed/temporary URLs, base64 with sha256 check. See docs/IMAGE-UPLOADS.md.
* New publish_article tool: article + images + featured image + SEO + status in one call; stays draft if an image fails.
* New media_upload_link tool. media_upload gains file, upload_id, media_id, filename, description, insert (placement in content), optimize and allow_duplicate (old arguments unchanged).
* Automatic WebP conversion (when smaller) and resizing (2560 px), configurable in Controls → Media uploads.
* Duplicate prevention by file hash and ChatGPT file id.
* Validation by file contents (HTML/SVG/scripts refused, images fully decoded, size and megapixel limits).
* Detailed errors with codes and hints; PHP fatal errors (e.g. out of memory) during a tool call are returned as a readable tool error instead of a generic internal error.
* Local paths like /mnt/data/… are explained instead of failing.
* SEO fields in publish_article never block publishing when no SEO plugin is active.

= 1.2.1 =
* Images in post content are now imported into the media library, attached to the post, linked (wp-image-ID, block id), and the first one becomes the featured image when there is none. Turn off per call with import_images=false.
* New tool post_import_images to fix existing posts whose images still point at other websites.
* Image downloads behave like a browser (fewer "403 Forbidden" from image hosts) and give clear errors: image not found, host refused, web page instead of image, file type not allowed.
* The same image URL is never imported twice; images already in the media library are reused.
* Featured image errors are reported instead of failing silently; uploading to a missing post is refused.
* Page builder image widgets are imported and attached to the page.
* Fixed a PHP warning in site_info when the WordPress.org update check fails.

= 1.2.0 =
* Page builders, Controls, Sessions and Activity.
