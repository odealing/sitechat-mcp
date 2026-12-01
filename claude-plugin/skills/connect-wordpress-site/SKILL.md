---
name: connect-wordpress-site
description: Connects a WordPress site to Claude through SiteChat. Use when the user says "connect my site", "add my WordPress site", "add another website", pastes a key starting with "sitechat_", asks how to set up SiteChat, or asks which sites are connected.
---

# Connect a WordPress site

Each WordPress site needs the **SiteChat MCP** WordPress plugin installed and activated. The site then gives a one-line connection key that Claude stores on this computer. Any number of sites can be connected.

## If the user pasted a key (text containing `sitechat_`)

1. Call `site_connect` with the whole pasted text as `connection_key` (the tool finds the key inside it). Pass `nickname` only if the user gave a short name.
2. On success, confirm in one line: site name, how many tools it offers, and the full list of connected sites.
3. Offer one next step, e.g. "Want an overview of the site, or an SEO check?"
4. Never repeat the key back.

## If the user wants to connect but has no key yet

Give these steps in plain language:

1. In WordPress, install the SiteChat MCP plugin (Plugins → Add New → Upload Plugin → choose `sitechat-mcp.zip` → Install → Activate). The site must use HTTPS.
2. Go to **Settings → SiteChat MCP → Connection keys**.
3. Type a name such as "Claude" and click **Create key**.
4. Click **Copy connection key** and paste it here in the chat.

Repeat for every site. One key per site.

## Errors from site_connect

- "not a SiteChat connection key" / "damaged" → the copy was incomplete; ask them to copy it again with the Copy button.
- "rejected" → the key was revoked or its creator is no longer an admin; ask for a new key.
- "not JSON" / firewall → a security plugin, Cloudflare rule or host firewall is blocking `/wp-json/sitechat/v1/`. Ask them to allow that path (Wordfence, iThemes/Solid Security, "Disable REST API" plugins, Cloudflare WAF bot rules are the usual causes).
- "switched off" → turn on "MCP server on" in Settings → SiteChat MCP → Safety & permissions.
- "not using HTTPS" → install an SSL certificate first.
- "Could not reach" → site down or wrong address.

## Listing and removing sites

- "Which sites are connected?" → `sites_list` (use `check: true` when they want to know if every connection still works).
- "Remove site X" → `site_disconnect`, and remind them to revoke the key in WordPress too if it should never work again.
