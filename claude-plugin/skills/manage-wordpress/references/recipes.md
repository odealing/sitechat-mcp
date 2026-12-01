# Recipes

Tool names below are run with `site_run` (site, tool, arguments). Check each tool's arguments with `site_tools` + `tool` the first time.

## SEO audit and fix
1. `seo_status` - which SEO plugin is active.
2. `seo_audit` - pages/posts missing SEO titles, descriptions, focus keywords, noindex, thin content, missing alt text.
3. For each item: read it (`seo_get`, `post_get`), write a title (≤ 60 chars, keyword first, brand last) and description (140-160 chars, benefit + call to action).
4. Show the proposed list, then `seo_update` in bulk (`items` array) after the user agrees.
5. `cache_purge` scope all.

## Missing alt text
1. `media_list` with `missing_alt: true`.
2. Write short literal descriptions from file names, titles and the posts that use them.
3. `media_bulk_alt` with the list.

## Plugin and theme updates
1. `plugins_list` (look for `update_available`) and `themes_list`.
2. Show what will update (name, current → new version). Suggest a backup first.
3. After yes: `plugin_update` (confirm true), then `site_health`, then `cache_purge`.
4. If the site breaks, offer `plugin_toggle` to deactivate the plugin that was just updated.

## Speed and cache
- Clear everything: `cache_purge` scope "all" (handles WP Rocket, LiteSpeed, W3TC, WP Super Cache, WP Fastest Cache, SiteGround, Breeze, Hummingbird, WP-Optimize, Nginx Helper, Cache Enabler, FlyingPress, Autoptimize, WP Engine, Kinsta, object cache).
- Read or change WP Rocket / LiteSpeed / W3TC settings: `cache_settings`.
- Clean the database (revisions, spam, transients): `cleanup`.

## Redirects
`redirects` with action list/add/delete. It uses the Redirection plugin, then Rank Math, then SiteChat's built-in redirects.

## Site settings
`settings_get` / `settings_update` for title, tagline, homepage, posts page, permalinks, search-engine visibility, timezone. Plugin settings live in options: `option_search` → `option_get` → `option_update`.

## Maintenance mode
`maintenance_mode` with `on` and an optional `message`. Remember to turn it off.

## WooCommerce
`woo_sales` (period report), `woo_products` / `woo_product_update` (prices, stock, sale prices), `woo_orders` / `woo_order_update` (status, notes).

## Page builder pages
See page-builders.md. Never use content_search_replace or post_update content on Elementor/WPBakery/Divi/Beaver/Bricks/Oxygen/Avada pages; use builder_replace_text and builder_update.

## Anything else (forms, Jetpack, block templates, other plugins)
1. `rest_routes` with a `filter` term to find the plugin's REST endpoints.
2. `rest_get` to read, `rest_request` to change (DELETE needs confirm).
