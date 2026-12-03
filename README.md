# SiteChat MCP: manage WordPress from ChatGPT & Claude

By [ODealing](https://odealing.com/)

Chat with Claude or ChatGPT to manage WordPress sites. You can write and edit pages, change Elementor or Divi layouts, fix SEO, clear caches, update plugins and check WooCommerce sales, across one site or many.

| Folder | What it is |
|---|---|
| [`wordpress-plugin/`](wordpress-plugin) | **SiteChat MCP**, the WordPress plugin. It turns a site into a secure MCP server with 87 tools. |
| [`claude-plugin/`](claude-plugin) | **SiteChat for WordPress**, the Claude plugin. One connector for all your sites, plus skills. |
| [`tests/`](tests) | Automated tests: a simulated WordPress (187 checks) and a real WordPress on SQLite (`tests/real-wp`, 89 checks). |
| [`docs/`](docs) | [Licensing](docs/LICENSING.md) (activation, store setup, API, architecture, tests) · [Image uploads from ChatGPT & Claude](docs/IMAGE-UPLOADS.md) |

## What it can do

- **Content:** posts, pages, custom post types, custom fields (ACF), revisions, categories and tags, comments, and safe search & replace.
- **Images & publishing:** AI-generated images from ChatGPT (file params and Custom GPT files), files from your computer (Claude plugin), one-time upload links, signed URLs and base64, converted to WebP, de-duplicated and placed in articles. `publish_article` writes, illustrates and publishes an article in one call. See [docs/IMAGE-UPLOADS.md](docs/IMAGE-UPLOADS.md).
- **Page builders:**
  - Supported: Elementor (incl. Pro), WPBakery / Visual Composer, Divi 4, Beaver Builder, Bricks, Avada, Oxygen (text) and the block editor.
  - Read any layout and edit text, links, images and styles.
  - Add sections; move, duplicate, hide or remove elements.
  - Use templates and change global colors and fonts.
  - Every change makes a backup first, so it can be undone.
- **SEO:** Yoast, Rank Math, All in One SEO, SEOPress and The SEO Framework. Edit titles, descriptions and focus keywords, run audits and manage redirects.
- **Cache:** purge WP Rocket, LiteSpeed, W3 Total Cache and 12 more; change WP Rocket, LiteSpeed and W3TC settings.
- **Site:** plugins, themes, core updates, menus, users, settings and options, maintenance mode, cron jobs, database cleanup and site health.
- **Integrations:** WooCommerce products, orders and sales, Jetpack modules, and any plugin with a REST API.
- **Control:**
  - Switch modules and individual tools on or off.
  - Give each connection its own access level (Full, Content & design, Read-only or Custom), IP allowlist, expiry, pause and revoke.
  - Set rate limits and email alerts.
- **Visibility:**
  - The **Sessions** tab shows what's active now, last activity and IP, and usage.
  - The **Activity** log records every action, confirmation, blocked call and rejected sign-in, with filters and CSV export.

## License

SiteChat MCP 2.0 is commercial software from [ODealing](https://odealing.com/): Monthly, Annual or Lifetime license, one website each. See [docs/LICENSING.md](docs/LICENSING.md).

## Install

### 1. WordPress (each site)
1. Download `sitechat-mcp.zip` from [Releases](../../releases), or run `./build.sh`.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, then Install and Activate. The site must use HTTPS.
3. Go to **Settings → SiteChat MCP → License** and activate your license key.
4. Go to **Settings → SiteChat MCP → Connection keys → Create key**.

### 2a. Claude (manage many sites)
- Claude Code: run `/plugin marketplace add odealing/sitechat-mc`, then `/plugin install sitechat-wordpress@odealing`.
- Claude desktop app: install `sitechat-wordpress.plugin` from Releases (or `./build.sh`).
- Then say "connect my site" and paste each site's connection key.

### 2b. ChatGPT
Use one of these:
- **Developer mode app:** paste the "ChatGPT app URL" shown when you create the key, and choose **No authentication**.
- **Custom GPT:** go to Actions → **Import from URL** and paste `https://YOUR-SITE/wp-json/sitechat/v1/openapi.json`. Set Authentication to API key, Bearer, and paste the key.

### Or connect with sign-in (OAuth)
Add `https://YOUR-SITE/wp-json/sitechat/v1/mcp` as a custom connector in Claude or ChatGPT, then approve it in WordPress.

## Safety

- **Destructive actions** need your explicit "yes" in the chat (`confirm=true`).
- **Off by default:** core updates, SQL writes and file editing.
- **Never touched:** wp-config.php and core files are always blocked.
- **Secrets:** they are hidden from results, and keys are stored only as hashes.
- **Backups:** keep your own backups too, because AI can make mistakes.

Full details are in [`wordpress-plugin/readme.txt`](wordpress-plugin/readme.txt).

## Development

```bash
./tests/run-all.sh   # PHP 7.4+ with pdo_sqlite, Node 18+
./tests/license/run.sh                               # licensing: real WordPress + mock API Manager over HTTPS
./tests/real-wp/setup.sh && ./tests/real-wp/run.sh   # features on real WordPress (needs the mock license server running)
./build.sh           # creates dist/sitechat-mcp.zip and dist/sitechat-wordpress.plugin
```

Most tests use a simulated WordPress; the media tests run on a real WordPress. Test changes on a staging site before using them in production.

Other plugins can add tools with the `scmcp_register_tools` action (see readme.txt).

## License

GPL-2.0-or-later © [ODealing](https://odealing.com/)
