# SiteChat for WordPress (Claude plugin)

By [ODealing](https://odealing.com/)

Manage all your WordPress websites from Claude by chatting.

## Setup

1. On each WordPress site, install and activate the **SiteChat MCP** WordPress plugin (`sitechat-mcp.zip`). The site must use HTTPS.
2. In WordPress go to **Settings → SiteChat MCP → Connection keys**, create a key, and click **Copy connection key**.
3. In Claude, say "connect my site" and paste the key. Repeat for every site.

## What's included

- **SiteChat hub (MCP server):** a small local connector (Node.js 18+, no extra packages) that stores your sites' keys in `~/.sitechat/sites.json` (readable only by you) and passes requests to the right site.
  - Tools: `sites_list`, `site_connect`, `site_disconnect`, `site_tools`, `site_run`, `sites_run_all`, `site_upload_file` (local files → media library over one-time upload links), `site_publish_article` (article + local images in one step).
  - Set `SITECHAT_CONFIG` to store the file somewhere else.
- **Skills:**
  - connect-wordpress-site: adds sites and fixes connection problems.
  - manage-wordpress: handles content, page builders (Elementor, WPBakery/Visual Composer, Divi, Beaver Builder, Bricks, Oxygen, Avada), SEO, media, plugins, cache, settings, WooCommerce, sessions and activity.
  - maintain-all-sites: runs health reports, updates, site-wide text changes, access reviews and cache clears across every site.

## Safety

- Keys act as the WordPress admin who created them. Revoke a key any time in WordPress, and it stops working at once.
- Destructive actions (deleting, updates, settings changes) need your "yes" in the chat. Each site also enforces this itself.
- Every action is recorded in that site's **Settings → SiteChat MCP → Activity log**.

## Requirements

The hub runs on your computer, so the plugin works in the Claude desktop app and Claude Code. Node.js 18 or newer must be available.
