---
name: manage-wordpress
description: Manages a connected WordPress site through SiteChat. Use for any request about a WordPress website - writing or editing posts and pages, editing Elementor, WPBakery/Visual Composer, Divi, Beaver Builder, Bricks, Oxygen or Avada layouts, uploading images, alt text, SEO titles and meta descriptions (Yoast, Rank Math, All in One SEO, SEOPress), redirects, installing or updating plugins and themes, clearing WP Rocket/LiteSpeed/W3 Total Cache, menus, users, site settings, maintenance mode, WooCommerce products and orders, or "check/fix my website".
---

# Manage a WordPress site

All work goes through the SiteChat hub tools:

- `sites_list` - which sites are connected
- `site_tools` - the tools a site offers; `tool: NAME` returns its full argument schema
- `site_run` - run one tool on one site
- `sites_run_all` - run the same tool on several or all sites (see the maintain-all-sites skill)

If no site is connected, follow the connect-wordpress-site skill first.

## Workflow

1. **Pick the site.** With one site connected, use it. With several, use the one the user named; if unclear, ask which (list the ids).
2. **Get context once per conversation:** `site_run` → `site_info` (WordPress version, theme, active plugins, which SEO and cache plugins are present).
3. **Find the tool:** call `site_tools` once, then `site_tools` with `tool: NAME` before using a tool for the first time, so arguments are right. Do not guess argument names.
4. **Read before writing.** Fetch the post, page, setting or option before changing it, and change only what was asked.
5. **Destructive actions need a clear yes.** Deleting, plugin/theme/core install, update or delete, settings and option changes, user changes, bulk search-and-replace, database writes, file edits: describe exactly what will change (which items, old → new) and wait for the user's agreement. Only then pass `"confirm": true`. If the user already said to go ahead without asking, a summary line before acting is enough, but never set confirm on something they did not ask for.
6. **Search and replace:** always run `content_search_replace` with `dry_run: true` first and show the preview.
7. **After changing content, SEO or settings,** run `cache_purge` (scope "all" for site-wide changes, or the changed post) so visitors see the update.
8. **Report** what changed with links (the tool results include URLs). Keep it short.

## Page builder pages

If `site_info`, `builder_status` or the post shows a page builder (Elementor, WPBakery / Visual Composer, Divi, Beaver Builder, Bricks, Oxygen, Avada), edit it **only** with the `builder_*` tools. Editing `content` with `post_update` would not change what visitors see on those pages, or could break the layout. Read `references/page-builders.md` before the first builder edit in a conversation.

Typical flow: `builder_get` → `builder_update` / `builder_add_section` / `builder_element` → `cache_purge` → `page_check`.

## Images (media library and posts)

Never pass a local path (`/mnt/data/…`, `C:\…`, `~/…`) as a URL: the site cannot read the user's computer or a sandbox. Pick the route that matches where the image is:

- **File on this computer** (a path, or an image the user saved): `site_upload_file` with `path`, `alt`, `filename` (SEO name), and optionally `post_id`, `set_featured`, `insert`. It uses a one-time upload link, so large files are fine.
- **Whole article with local images in one step**: `site_publish_article` with `article` (title, content, status, categories, tags, excerpt, seo) and `images` (each `{path, key, alt, caption, featured}`); put `[[image:KEY]]` on its own line in the content where each image goes.
- **Public or signed image URL**: `media_upload` with `url` (the image file itself, not the web page), or `images[].url` in `publish_article`.
- **Image created with code in a sandbox that has internet access**: `media_upload_link` → upload with the returned `curl` → `media_upload` with `upload_id`.
- **Existing media**: `media_id` (set alt, featured or insert).
- Base64 only for very small files, always with `sha256`.
- `publish_article` keeps the post as a draft if any image fails and says why; fix the image or pass `on_image_error: "skip"`.
- Inside content, normal `<img>` tags to other sites are imported automatically by `post_create`, `post_update` and `publish_article`. `post_import_images` fixes older posts.
- JPEG/PNG become WebP when smaller; the same file is never uploaded twice (`reused_existing`).
- Never invent image URLs. If there is no real image, ask the user for one or leave it out. Write alt text that describes the image.
- Page builder pages: use `builder_add_section` image widgets or `builder_update` with the media id/URL.

## Custom CSS

For site-wide custom CSS use `custom_css_get` then `custom_css_set` (append by default; `mode: replace` needs confirm and returns `previous_css` for undo). Never edit the `custom_css` post or options directly. If it returns `css_permission_denied`, show the user the reason it gives (WordPress withholds `edit_css`, e.g. `DISALLOW_UNFILTERED_HTML` in wp-config.php, multisite, or a non-Administrator connection) and offer the alternatives it lists; do not try to get around it.

## Writing content

- Create posts and pages as **drafts** unless the user says publish. Use block-editor HTML (paragraphs, headings, lists) in `content`.
- Set categories and tags, an excerpt, and a featured image (see Images above). For a complete article with images, prefer `publish_article` (or `site_publish_article` for local files): one call, nothing half-published.
- Set SEO fields in the same call with `seo` (or later with `seo_update`): SEO title (≤ 60 characters), meta description (140-160 characters), focus keyword.
- Images need descriptive alt text (`media_update` or `media_bulk_alt`).

## Common jobs

See `references/recipes.md` for step lists (and `references/page-builders.md` for builder pages): SEO audit and fix, missing alt text, plugin updates, speed and cache, broken redirects, maintenance mode, WooCommerce reports, and anything that needs a plugin's own REST API (`rest_get` / `rest_request`).

## Who has access and what changed

- `sessions_list` shows every AI connection to the site: name, status, access level, last activity, IP and usage.
- `activity_log` shows what was done. It can filter by `connection`, `changes_only`, `status`, `tool`, `search` and `since`.
- Use them for "who is connected", "what did the AI change yesterday" and "why did that fail".
- Pausing, permissions and revoking are only for the site owner, in WordPress → Settings → SiteChat MCP → Sessions. Point them there.

## When a tool is missing

A tool can be hidden because its module is switched off under **Settings → SiteChat MCP → Controls**, because this connection's access level does not include it (**Sessions → Permissions**), because a safety switch is off under **Safety** (for example core updates, database writes, file editing, user management), because it is unticked under **Tools**, because the site is in read-only mode, or because the related plugin (WooCommerce, Jetpack) is not active. Tell the user which switch to turn on; do not try to work around it.

## Errors

- **License not active** (the site only offers `license_status`, or an error code starts with `license_`, e.g. `license_revoked`, `license_none`, `license_overdue`): stop and tell the user right away. Show the error text (or `license_status` → `tell_user`) exactly as given, including its links: buy or renew at https://odealing.com/shop, My Account at https://odealing.com/my-account/, license keys at https://odealing.com/my-account/api-keys/, then WordPress → Settings → SiteChat MCP → License. Nothing on the site was changed. Do not retry other tools.

- Key rejected / switched off / blocked by firewall: see the connect-wordpress-site skill.
- "Filesystem credentials required" on installs: the host needs `define('FS_METHOD', 'direct');` in wp-config.php.
- A result says "truncated": narrow it with `per_page`, `search`, `status` or `fields`.
