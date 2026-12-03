# SiteChat MCP 2.0: commercial licensing

How SiteChat MCP is licensed, activated, verified and updated through **Kestrel API Manager for WooCommerce** (store version 3.9.1) and **WooCommerce Subscriptions** (9.4.2) on odealing.com.

> **Release status:** this has been tested against a mock license server that follows the documented API, on real WordPress installs (single site and multisite). It has **not** yet run against the live odealing.com store, real orders or real subscription renewals. Complete the [live store checklist](#9-live-store-acceptance-checklist-required-before-release) on a staging copy of odealing.com before selling it. Until then this is a **release candidate**, not a production release.

---

## 1. For customers: install and activate

1. Buy a license at odealing.com: **Monthly** (USD 47 / month), **Annual** (USD 525 / year) or **Lifetime** (one-time payment). Every package allows **one website**.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose `sitechat-mcp.zip`, then **Install** and **Activate**. The same ZIP works for every package.
3. Go to **Settings → SiteChat MCP → License**, paste the license key from **odealing.com → My Account → API Keys**, and click **Activate license**. The package is detected automatically. If one key holds several packages, pick one from the list.
4. **Moving to another website:** click **Deactivate license** on the old site (or deactivate it in your account under API Keys), then activate the new site.
5. **Cloned or moved sites:** if the site's address changes, SiteChat asks for reactivation. A copy of a site never reuses the original's activation.

When a license isn't valid (expired, cancelled, refunded, deactivated or revoked), the AI tools stop with a clear message. **Nothing else changes:** your content, settings, connections and public website are not touched, and the License tab stays available so you can renew or reactivate.

## 2. ODealing store configuration (required)

| Setting | Value |
|---|---|
| **Products** | **2543** Monthly (subscription), **2544** Annual (subscription), **2542** Lifetime (simple product) |
| **Every product → API tab** | *API* enabled; **Activation limit: 1**; *Version* = the latest release (e.g. `2.0.0`); attach the release ZIP as the downloadable file; fill *Requires WordPress* (6.0), *Tested up to*, *Requires PHP* (7.4), the description and the **changelog**; *Plugin/theme* = plugin |
| **Lifetime (2542)** | API access **does not expire** (no access-expiry time) |
| **Monthly / Annual** | API access follows the subscription status (WooCommerce Subscriptions) |
| **API Manager → Settings → "Ignore test activations"** | **Off**, unless ODealing decides that staging sites should not use an activation. The plugin itself never exempts staging. |
| **Downloads** | Keep download URLs expiring (API Manager default), whether stored locally or on S3 |
| **HTTPS** | Valid certificate on odealing.com (the plugin verifies certificates and refuses invalid ones) |
| **Caching / CDN / WAF** | Exclude `/?wc-api=wc-am-api` from page caching. Allow `POST` requests with a form body to it. |
| **My Account → API Keys** | Enabled, so customers can see and remove activations |

**Plugin build for each release:**

1. Set `Version:` in the header of `sitechat-mcp.php` and `SCMCP_VERSION`, and update `readme.txt` (Stable tag and changelog).
2. Run `./build.sh` and upload `dist/sitechat-mcp.zip` to **all three products**.
3. Set the same **Version** in each product's API tab.

The plugin header `Update URI: https://odealing.com/` makes WordPress take updates only from odealing.com, never from WordPress.org.

**Links** (License tab, locked screens and the AI's license message): buy or renew a plan at https://odealing.com/shop/, My Account at https://odealing.com/my-account/, and license keys and activated websites at https://odealing.com/my-account/api-keys/. The support link still points to the home page; set it with the `scmcp_license_links` filter or tell me the URL.

## 3. API integration

**Endpoint:** `https://odealing.com/?wc-api=wc-am-api`. Actions and parameters come from the [API documentation](https://woocommerce.com/document/api-documentation/):

| Action | Sent | Used from the response |
|---|---|---|
| `product_list` | `api_key`, `instance` | `data.product_list.wc_subs_resources[]` and `non_wc_subs_resources[]` → `product_id`, `product_title` (to detect the package) |
| `activate` | `api_key`, `product_id`, `instance`, `object`, `version` | `success`, `activated`, `message`, `data` (activation counts) |
| `status` | `api_key`, `product_id`, `instance`, `version` | `success`, `status_check` (`active`/`inactive`), `data` counts, `data.api_key_expirations` (renewal or expiry date for display) |
| `deactivate` | `api_key`, `product_id`, `instance` | `success`, `deactivated`, counts |
| `update` | `api_key`, `product_id`, `plugin_name`, `instance`, `version`, `slug` (only `product_id` and `plugin_name` when unlicensed) | `data.package`: `new_version`, `package` (protected download URL), `tested`, `requires_php`, `upgrade_notice`, `url` |
| `information` | same as `update` (no `slug`) | `data.info`: `name`, `version`, `author`, `homepage`, `requires`, `tested`, `requires_php`, `last_updated`, `sections` (description, changelog) |

Parameter values:

- `object` is the site address without the scheme, e.g. `example.com` or `example.com/blog`, as the official library sends it.
- `plugin_name` is `sitechat-mcp/sitechat-mcp.php`.
- `instance` is a random 32-character ID per installation.

**Error handling:** API errors (`success: false`, `error`, `data.error_code`) are definite answers. Network failures, non-200 responses and non-JSON pages (maintenance or firewall pages) count as **temporary failures**.

### Relation to the official PHP library

The official library is [kestrelcommerce/wc-api-manager-php-library](https://github.com/kestrelcommerce/wc-api-manager-php-library), v2.12.2, GPL-3.0+. SiteChat uses the **same actions, parameters and response fields** through its own client (`includes/license/client.php`). The library isn't bundled unchanged because some of its behaviour conflicts with this project's security requirements:

| Library v2.12.2 | SiteChat client | Why |
|---|---|---|
| Puts every parameter, including `api_key`, in the URL query string, even on POST | Sends parameters in the **POST body**. Only if the server ignores the body does it fall back to the query string, and the License tab shows which mode is in use. | Keeps license keys out of web server and proxy access logs. |
| Turns off TLS verification (`sslverify => false`) on hosts it guesses are staging, including `*.wpengine.com`, `*.kinsta.cloud` and `*.cloudwaysapps.com` | TLS verification is **always on**, and the license URL must be HTTPS. | Requirement: enable SSL certificate verification. |
| Plugin details use the deprecated `plugininformation` action plus `maybe_unserialize()` of the response | Uses the JSON `information` action; nothing from the server is unserialized. | Unserializing remote data risks PHP object injection. |
| Separate settings page; hides the "not activated" notice on staging hosts | The License tab lives inside the SiteChat dashboard; no staging exemption. | Requirements: dashboard layout, and no automatic staging exemption. |
| Customers may type a product ID | The product is found with `product_list` (falling back to trying the three IDs with `activate`), plus an optional package selector. | Requirement: one ZIP for all three products, nothing hard-coded. |

**One thing to confirm on the live store:** the documentation says the API accepts GET or POST, but it doesn't say whether POST **body** parameters are read. The client tries the body first and falls back automatically. After the first activation on staging, check the License tab → *Offline grace period and data sent* → **Request mode**. It should read "POST body".

## 4. Architecture

### License states and what they allow

| State | Meaning | AI tools |
|---|---|---|
| `active` | Verified within the re-check window | ✅ |
| `grace` | The server can't be reached, but the last success is within the grace period (default 7 days, configurable 1–14) | ✅ (a warning is shown) |
| `overdue` | No successful check for longer than the grace period | ❌ until a check succeeds |
| `inactive` | The store says this site's activation is not active (for example, removed in My Account) | ❌ |
| `revoked` | The store refused the key: expired, cancelled, on hold after a failed renewal, refunded, revoked, or unknown key or product | ❌ |
| `site_changed` | The site address differs from the activated one (clone, migration, domain change) | ❌ until reactivated here (with a new instance ID) |
| `none` | Never activated, or deactivated | ❌ |

The store is the only authority. The plugin **never** works out expiry from billing dates:

- **Lifetime** licenses therefore never expire on the site.
- A **pending-cancellation** subscription keeps working for as long as WooCommerce Subscriptions keeps API access (until the paid period ends).
- **Renewals and reactivations** take effect at the next check (within 12 hours, or straight away with *Check license status*).

### Where the license is enforced

- **Every MCP tool call** goes through `scmcp_call_tool()`. That is the single choke point for MCP over HTTP, ChatGPT Actions (`/actions/call` and `/actions/upload`) and the Claude connector. The license check runs there, **in addition to** WordPress authentication, capabilities, SiteChat access levels, module switches, IP allowlists and confirmation of destructive actions. A license never grants any WordPress permission.
- **File upload links** (`/sitechat/v1/upload/…`) also check the license.
- **When the license is not active:**
  - `tools/list` offers **only** `license_status`, and the MCP `initialize` instructions tell the AI to show the user the license message first.
  - Every other tool call (including cached tool lists) returns that message with the Shop, My Account and License keys links, the error code `license_<state>`, and the instruction to show it exactly.
  - In WordPress, all SiteChat screens except **License** show a locked panel with the same links. **Sessions** stays usable so connections can still be paused or revoked (a security choice). Feature settings, new connection keys, activity export and new OAuth approvals are blocked.
  - The public website, content and stored settings are never touched.

### Verification schedule

- **WP-Cron** runs `scmcp_license_cron` twice a day. As a safety net for sites with broken cron, an MCP request (never a visitor page view) may trigger one check when the last attempt is more than 12 hours old.
- **Failures** retry with backoff after 1, 2, 4, 8 and 12 hours (single cron events), using a lock against parallel checks.
- **Grace** is measured from the last successful verification and is never indefinite: the maximum is 14 days.

### Single-site enforcement

- **One activation per license,** enforced by API Manager's activation limit of 1.
- **Instance ID:** a random 128-bit ID per installation, stored in `scmcp_license_instance`.
- **Bound to the site address:** the activation is tied to the canonical address (lowercase host, port and path; `www.` ignored). A different address means `site_changed`. Reactivating there creates a **new** instance ID, so a clone can never take over the original's activation; it has to win its own slot, which fails while the original holds it.
- **Multisite:** each site in the network has its own license and instance (as API Manager does). Plugin updates are network-wide and use the **main site's** license.

### Updates

- **New versions:** WordPress's `pre_set_site_transient_update_plugins` filter and the modern `update_plugins_odealing.com` filter (`Update URI`) both read the `update` action, cached for 12 hours, or 1 hour after a failure.
- **"View details":** `plugins_api` with the JSON `information` action, showing version, changelog, the required WordPress and PHP versions and the tested-up-to version.
- **Download links:** the package URL comes from the server only for a valid, activated key, and it expires. As extra protection, `upgrader_pre_download` refuses to start a SiteChat download on a site without a valid license.
- **Data is kept:** updates replace plugin files only. Settings, connection keys, OAuth apps, the activity log and the license all live in the database and are kept. Both update paths were tested: the one-click update and auto-update, where the plugin stays active, and the manual update screen, which deactivates, installs and reactivates the plugin.

### Security

- **The key is encrypted at rest** with libsodium (or OpenSSL AES-256-GCM as a fallback), using a key derived from `AUTH_KEY` and `SECURE_AUTH_KEY` in `wp-config.php`. The `scmcp_license` option is not autoloaded.
- **The key is never output:** it is masked in the UI, never in JavaScript, REST or MCP responses, never in the activity log, and scrubbed from error messages.
- **The AI tools can't read it:** they refuse SiteChat options (`option_get`) and SQL that mentions `scmcp_license`.
- **Forms:** `manage_options` capability, nonces, sanitized input and escaped output.
- **No server secrets in the plugin:** no WooCommerce REST consumer keys or secrets and no master keys. API Manager's public client API needs only the customer's own license key.
- **License is separate from MCP authentication:** MCP keys and OAuth tokens are unrelated to the license key.

### Data sent to odealing.com

Only these fields, over HTTPS, twice a day, plus on activation, deactivation and update checks:

- the license key
- the product ID
- the installation's random instance ID
- the site address (`object`)
- the SiteChat version
- the plugin file name (`sitechat-mcp/sitechat-mcp.php`) and slug

No content, users, emails or visitor data are sent. The same list appears in the License tab. Add it to the ODealing privacy policy.

## 5. Changed files (2.0.0)

| File | Change |
|---|---|
| `includes/license/client.php` | **new**: API Manager client (documented actions, POST body, TLS verification, no unserialize) |
| `includes/license/license.php` | **new**: states, activation and discovery, encryption, scheduled checks with backoff and grace, clone detection, `license_status` tool, enforcement gate |
| `includes/license/updater.php` | **new**: native updates, plugin details, protected downloads, multisite handling |
| `admin/license-page.php` | **new**: License tab (dark, #FF7900), form handlers, notices |
| `sitechat-mcp.php` | version 2.0.0, `Update URI`, includes, `license_grace_days` setting |
| `includes/registry.php` | license gate in `scmcp_call_tool()` |
| `includes/uploads.php` | license check on upload links |
| `includes/server.php` | MCP `initialize` instructions explain an unlicensed state |
| `includes/tools/system.php` | `db_query` refuses license data |
| `admin/settings.php` | License tab (opens by default when unlicensed) |
| `uninstall.php` | removes license options, cache and cron events |
| `readme.txt` | 2.0.0 changelog |
| `tests/license/*` | mock API Manager, licensing, admin HTTP and multisite tests |
| `tests/real-wp/*`, `tests/wp-posts.php` | existing suites now run with a test license |

## 6. Test results (December 3, 2026)

**Environment:**

- WordPress 7.3-alpha (trunk) on SQLite, PHP 8.3.6
- Mock API Manager over HTTPS with its own test CA (certificate verification on)
- A second mock server with an untrusted certificate

| Suite | Result |
|---|---|
| Licensing (`tests/license/license-test.php`): all three packages, discovery, privacy, storage, clone/second site/transfer, renewal, pending cancellation, on hold, cancellation, expiry, refund, revocation, reactivation, lifetime, outages and grace, TLS failure, cron, updates (detection, details, protected downloads, both install paths, data kept), MCP authentication unchanged | **95 / 95** |
| Admin forms over HTTP (login cookie, nonces, capability, notices) | **13 / 13** |
| Multisite (subdirectory network, per-site licenses, network updates) | **12 / 12** |
| Existing features on real WordPress (media, upload pipeline, Claude connector) | **89 / 89** |
| Existing simulated suites (MCP protocol, OAuth, controls, page builders, …) | **185 / 185** |
| PHP 7.4 / WordPress 6.0 compatibility | static scan clean (no PHP 8-only syntax, no unguarded post-6.0 functions); **not run** on PHP 7.4 or WordPress 6.0 |

Mapping to your test list:

| # | Your test | Status |
|---|---|---|
| 1–3 | Monthly, annual, lifetime activation | ✅ against the mock |
| 4 | Second website rejected | ✅ |
| 5 | Deactivation and domain transfer | ✅ |
| 6 | Successful renewal | ✅ simulated |
| 7 | Failed renewal and cancellation | ✅ simulated |
| 8 | Refund and revocation | ✅ simulated |
| 9 | Licensing server outage | ✅ (HTTP 503, maintenance page, untrusted TLS, grace expiry, backoff) |
| 10 | Update delivery | ✅ |
| 11 | Unauthorized download rejected | ✅ |
| 12 | Existing MCP authentication and features | ✅ |
| 13 | Multisite | ✅ |
| 14 | WordPress/PHP compatibility | ⚠️ static scan only |

For 6–8, the mock reproduces what API Manager answers after each WooCommerce Subscriptions event. Real orders and renewals have **not** been tested yet: see §9.

## 7. Limitations

- **Not run against the live store.** Exact error wording, the `api_key_expirations` structure and whether POST body parameters are accepted must be confirmed on odealing.com. The plugin only uses message wording for friendlier hints ("no activations remaining", "already activated"); its decisions use the documented `success`, `activated`, `deactivated` and `status_check` fields.
- **Same-address clones aren't detected.** A clone that keeps exactly the same address (for example a local copy that overrides `hosts`) looks identical and can't be told apart without contacting the store from both sites.
- **The code can be modified.** WordPress plugins are distributed as PHP source (GPL). Licensing deters copying and controls updates and support, but it can't technically stop someone from editing the code. The real protection is the server side: update downloads and support need a valid license.
- **Renewal date** comes from `api_key_expirations` when present. Otherwise the tab shows "See your account".
- **Not yet tested:** PHP 7.4 and WordPress 6.0 to 6.x were not run, only checked statically. Test on a PHP 7.4 staging site before claiming support.
- **Support link:** still points to the odealing.com home page until a support URL is provided.

## 8. Customization (developers)

| Hook / constant | Purpose |
|---|---|
| `SCMCP_LICENSE_API_URL` (constant) | Store root, default `https://odealing.com/`. Must be HTTPS; useful for a staging store. |
| `scmcp_license_api_url` (filter) | Same, at runtime |
| `SCMCP_LICENSE_STORE_URL` (constant) | Base for the account, renew, purchase and support links |
| `scmcp_license_products` (filter) | Product IDs and labels (2542, 2544, 2543) |
| `scmcp_license_links` (filter) | Account, API keys, renew, purchase and support URLs |
| `scmcp_license_http_args` (filter) | HTTP arguments for license requests (TLS stays on) |
| `scmcp_license_activated` / `scmcp_license_deactivated` (actions) | Hooks after activation or deactivation |

## 9. Live store acceptance checklist (required before release)

Use a **staging copy of odealing.com** with WooCommerce test or sandbox payments, and two separate WordPress staging sites. Point both sites at the staging store with `define('SCMCP_LICENSE_API_URL', 'https://staging.odealing.com/');`.

1. Configure the three products as in §2. Buy each with a test payment. Activate on site A; confirm the package, counts and renewal date.
2. Check **Request mode = POST body** on the License tab (if it shows "query string", tell me).
3. Try the same key on site B: it must be rejected. Deactivate on A, activate on B. Then deactivate from My Account → API Keys and click *Check license status* on B: it should show inactive.
4. Renew a subscription early (WooCommerce Subscriptions → *Process renewal*): the license stays active and the date moves on.
5. Fail a renewal (on hold), cancel (pending cancellation, then cancelled), let a subscription expire, refund an order, and revoke a key. After each, click *Check license status* and confirm the expected state.
6. Reactivate the subscription: the license becomes active again.
7. Publish version 2.0.1 on the products; check Dashboard → Updates and "View details" on a licensed site, and confirm there's **no** download on an unlicensed one.
8. Briefly block the store (maintenance mode or a firewall rule): the site enters grace; restore it and it becomes active again.
9. Re-run `tests/real-wp/run.sh` style checks on a licensed staging site: ChatGPT and Claude connections, page builders, uploads.

When all nine steps pass, set `Stable tag` and release 2.0.0 as production.
