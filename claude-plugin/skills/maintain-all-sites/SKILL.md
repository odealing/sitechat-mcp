---
name: maintain-all-sites
description: Runs checks or maintenance across many WordPress sites at once through SiteChat. Use when the user says "all my sites", "every website", "check all sites", "update plugins everywhere", "clear cache on all sites", "change the phone number on all sites", "who has access to my sites", "weekly maintenance", "health report for my sites", or compares several of their WordPress sites.
---

# Maintain all sites at once

Use `sites_run_all` to run one tool on every connected site (or a list in `sites`) in parallel. Each site returns its own result or error; one failing site never stops the others.

## Health report (read-only, no confirmation needed)

Run these with `sites_run_all` and combine the results into one table per topic, one row per site:

1. `site_info` - WordPress and PHP version, theme, SEO and cache plugin.
2. `plugins_list` - count plugins with `update_available`; list them.
3. `site_health` - critical issues only.
4. `seo_audit` - counts of missing titles and descriptions.

End with a short "needs attention" list, ordered by severity (site down or unreachable > security or core updates > plugin updates > SEO gaps), and offer to fix them.

## Update plugins everywhere

1. Build the list from `plugins_list` on every site and show it (site → plugin → current → new).
2. Recommend backups. Wait for the user's yes.
3. Update site by site with `site_run` → `plugin_update` (confirm true), not all at once, so one broken site can be caught before the next. After each site, run `site_health`; stop and report if it fails.
4. Finish with `sites_run_all` → `cache_purge` scope all.

## Change text on every site (phone, address, prices)

1. Run `sites_run_all` → `builder_replace_text` with `{"all": true, "find": "…", "replace": "…"}`. This is a preview and covers builder pages.
2. Also run `sites_run_all` → `content_search_replace` with `dry_run: true` for non-builder content.
3. Show the combined preview and wait for the user's yes.
4. Apply per site with `dry_run: false` and `confirm: true`, then `cache_purge`.

## Access review

`sites_run_all` → `sessions_list` lists every AI connection on every site. Flag connections nobody recognizes, full-access keys idle for over 30 days, and failed or rejected sign-ins (`activity_log` with `status: "auth_failed"`). The owner revokes them in each site's Sessions tab.

## Clear cache everywhere

`sites_run_all` → `cache_purge` with `{"scope": "all"}`. No confirmation needed.

## Sites with an inactive license

If a site answers with a `license_` error, list it under "needs attention" with the message it returned (it includes the renewal links) and continue with the other sites.

## Unreachable sites

When a site returns an error, report it in plain words (key revoked, plugin switched off, firewall, site down) and keep going with the others. `sites_list` with `check: true` tests every connection.
