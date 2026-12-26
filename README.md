# Hevard_Guard

A request filter for Magento 2. It checks every request (storefront, admin, REST, SOAP, GraphQL) before Magento dispatches it, and blocks (HTTP 403) or logs the ones that match a rule.

- **Bundled rules** stop known Magento exploits ("virtual patches"). They are a stopgap: apply Adobe's patches as well.
- **Custom rules** block anything else you need, without a code deploy: a path, an IP range, a request field name, or a pattern in field values.

Tested on Magento Open Source 2.4.6-p15 (PHP 8.2), 2.4.7-p10 (PHP 8.3), 2.4.8-p5 (PHP 8.4) and 2.4.9 (PHP 8.4 and 8.5), and on Adobe Commerce 2.4.8-p1 with B2B (PHP 8.3). Needs Magento 2.4.6 or newer and PHP 8.2 to 8.5.

## Install

```bash
composer require hevard/module-guard
bin/magento module:enable Hevard_Guard
bin/magento setup:upgrade
bin/magento cache:flush
```

In production mode, also run `bin/magento setup:di:compile` and `bin/magento setup:static-content:deploy` before the cache flush. Rule updates need Magento's cron to be running.

(Or copy the module to `app/code/Hevard/Guard/`.)

## Bundled rules

| Rule id | What it stops | Default |
|---|---|---|
| `cve-2025-54236-upload-path` | SessionReaper stage 1: the customer address file upload used to plant a session file. Stores with file or image customer address attributes: set to log only (the next rule still stops the attack) | block |
| `cve-2025-54236-session-config` | SessionReaper stage 2: nested `sessionConfig` / `savePath` keys in API input | block |
| `cve-2025-24434-async-group-id` | APSB25-08: a customer group id sent to the asynchronous customer-create API, which let an anonymous caller choose their own customer group | block |
| `cve-2024-34102-sourcedata` | CosmicSting XXE: the `sourceData` and `dataIsURL` keys in API input | block |
| `cve-2022-24086-template-directive` | TrojanOrder and template injection: `{{var …}}`, `{{block …}}` and similar (also glued, like `{{varthis…}}`) in storefront and GraphQL input | block |
| `cve-2022-24086-template-directive-rest` | The same over REST, limited to the customer-facing endpoints (guest carts, `carts/mine`, `customers`, B2B negotiable carts and quote requests), so admin and integration content saves keep their `{{media}}` / `{{widget}}` directives | block |
| `cve-2022-24086-template-directive-soap` | The same over SOAP, limited to the customer-facing services (carts, checkout, customer, gift messages, B2B quotes) | block |
| `cve-2026-48356-file-info` | PolyShell: custom-option file uploads (`file_info`) through the API | block |
| `cve-2026-48356-file-info-ext` | PolyShell: those uploads with a script or web-page file name (`.php`, `.phtml`, `.html`, `.svg`, `.js` …); stays on if you set the rule above to log only | block |
| `cve-2026-75650-styles-gadget` | StyleSmuggler: `styles[…]` input carrying the class-loading gadget keys (`generatorClass`, `with_resolved`), in storefront, REST, SOAP and GraphQL input | block |
| `cve-2026-75650-styles-key` | StyleSmuggler variant watch: any `styles` key in GraphQL input (log only: an attribute coded `styles` is a legal filter) | log |
| `cve-2026-91013-quoted-email` | APSB26-153 stored XSS: email addresses with a quoted local part (`"…"@domain`), which patched Magento also rejects | block |

Generic SQL injection and XSS rules (pattern rules that no single CVE covers) are not in the free built-in set. They come with Hevard Guard Plus, through rule updates.

Field names are compared without case or underscores, the way Magento maps them (`source_data` = `sourceData`).
If the store adds file custom options to the cart over REST, set `cve-2026-48356-file-info` to log only.

**Rule revisions.** A rule can carry `"rev"`, a whole number (missing = 0). When a built-in rule and a rule update share an id, the higher `rev` wins, and a tie goes to the update. Every change to a built-in rule must bump its `rev` and update its line in `Test/Unit/Model/_files/bundled-revisions.json`; `BundledRulesTest::testChangedRuleBumpsRev` fails otherwise. Without the bump, a store keeps an older copy from a rule update instead of the fixed rule.

## Configuration

Hevard Guard › Overview & Settings in the admin menu, or Stores › Configuration › Security › Hevard Guard (default scope only). The page opens with an **Overview**: a button to hevard.com/guard (it promotes Plus while the store is on the Free plan), protection status and active rule count, the plan (Free, or the name the server sends for a valid license, with a Manage link when it sends one), rule versions, last check and Check now, plus any server messages.

| Setting | Config path |
|---|---|
| Enabled | `hevard_guard/general/enabled` |
| License Key (Plus License box) | `hevard_guard/plus/license_key` (stored encrypted) |
| Rules: log only | `hevard_guard/rules/log_only` (comma-separated rule ids, built-in and update rules) |
| Rules: disabled | `hevard_guard/rules/disabled` (comma-separated rule ids, built-in and update rules) |
| Custom rules | `hevard_guard/rules/custom` (JSON rows) |

Each custom rule row is one rule; all filled columns must match:

- **Path prefix**, e.g. `customer/address_file/upload`. Case, `index.php/`, store codes (storefront and REST) and URL encoding are normalised, and `_` counts as `/` the way Magento's router reads it (`address_file/upload` = `address/file_upload`).
- **IP / CIDR**: comma-separated IPs or ranges (IPv4 and IPv6).
- **Input key**: a request field name anywhere in the body or query string.
- **Input pattern**: a case-insensitive regex on field values. A plain word (no regex syntax) is the fastest.
- **Mode**: block, log only, or off.

From the command line, for example during an incident:

```bash
bin/magento config:set hevard_guard/rules/custom '{"r1":{"name":"block bad bot","ip":"203.0.113.0/24","mode":"block"}}'
bin/magento cache:flush
```

### Emergency off switch

```bash
bin/magento config:set hevard_guard/general/enabled 0
bin/magento cache:flush
```

The command line never passes through the filter, so this works even when a bad rule has locked you out of the admin.

## Rule updates and Plus license

The module checks in with the Hevard update server and installs the rule bundle the server picks for the store. It works without a key (Free plan). A Plus license key unlocks what the server sends for that license; the server also names the plan shown in the Overview.

- **What is sent**, and nothing else (no visitor IPs, customer data, logs or admin URL; as with any HTTPS request, the server sees the calling IP):
  - the store view base URLs;
  - the module, built-in rules, installed update and Magento versions, and the Magento edition;
  - a random install id;
  - the license key if set;
  - a one-time nonce.
- **When:**
  - once an hour, at a minute that is fixed per store so that stores don't all call at once. A small cron job runs every minute to see if it is time, and contacts the server only then; the server can't change the schedule;
  - right away on **Check now**, on saving a different key, on turning the module on;
  - `bin/magento hevard:guard:update`, which prints the status.
- **Trust:**
  - the manifest must be signed (Ed25519) by a key shipped in `etc/di.xml` and echo the request's nonce and install id;
  - the bundle must match the size and SHA-256 in the signed manifest;
  - the bundle must also carry its own signature from a second key that is never on the server, so a hacked server can't send its own rules;
  - https only (plain http only to 127.0.0.1 / localhost / [::1]);
  - 64 KiB manifest, 2 MiB bundle.
- **Failures** never touch the installed rules. They show in the Overview on the settings page, and the next hourly check tries again.
- **Update rules:**
  - a rule with the same id as a built-in rule replaces it when its `rev` is equal or higher (see Rule revisions);
  - `mode: off` from the server switches a rule off even if you set it to log only, until a module version ships that rule with a higher `rev`;
  - rules with a newer schema, an invalid pattern or an invalid `rev` are skipped, and the rest installs.
- **Your settings are never changed by an update:**
  - the Log only / Disabled lists and custom rules are separate config;
  - when an update changes a rule you overrode, the settings page lists it under "Updated since you changed them" until you click **Mark as reviewed**.
- **No opt-out** of rule updates: while the module is enabled it checks in every hour. Switching the module off stops all contact. To stop a rule you don't want, set it to log only or disabled.
- **Messages** from the server show on the settings page; `critical` ones also show in the admin system message bar until dismissed.

Local development or staging against your own feed: add trusted keys in `app/etc/env.php`, which needs file access, then point `hevard_guard/feed/url` at it (there's no admin field, so use SQL or a config.php/env.php override):

```php
'hevard_guard' => [
    'trusted_keys' => ['dev' => '<base64 Ed25519 public key>'],
    'trusted_rule_keys' => ['dev-rules' => '<base64 Ed25519 public key>'],
],
```

State lives in the flags `hevard_guard_feed` (status) and `hevard_guard_feed_bundle` (installed rules), plus `hevard_guard/feed/installed` (bundle hash, the rule cache key). Storefront requests read none of it directly.

## Client IP behind a proxy

IP rules use Magento's `RemoteAddress`. Behind Cloudflare or a load balancer, configure RemoteAddress trusted proxies first (its `alternativeHeaders` / `trustedProxies` arguments in DI), or IP rules see the proxy's IP instead of the visitor's.

## Logs

`var/log/hevard_guard.log`, one line per match: rule id, mode, area, method, normalised path, client IP, user agent, and for blocks the reference shown to the visitor. Request bodies, cookies and auth headers are never logged.

## False positives: block reference

A blocked visitor sees `Forbidden. Blocked by Hevard Guard. Reference: HG-XXXXXXXX`. The reference is random, so the page never tells an attacker which rule fired.

When a customer reports it, open Hevard Guard › Block Lookup (also linked from the top of the Rules group on the configuration page) and paste the reference (or the whole message). The page shows the rule, the request (area, method, path, IP, user agent) and the time, with two buttons:

- **Set to log only** (try this first): the request is allowed and matches stay in the log, so you can still see real attacks.
- **Disable**: the rule is switched off.

They write the same settings as the configuration page (the log-only / disabled lists, or the custom rule's mode). Rules from an update show as "(update)". To switch a rule back to block, use the configuration page.

The lookup reads the newest 64 MB of the current `hevard_guard.log`. References from rotated or older logs are not found.

## How it stays fast

- Rules are compiled once into `var/hevard_guard/rules_<hash>.php` and served by OPcache from shared memory. There are no Redis, database or JSON reads per request. A rule change produces a new file name, so no cache flush is needed. The new file is cached by OPcache about 2 seconds after it is written.
- Rules are indexed by area and method. The request body is only read when a rule needs it. REST reuses Magento's own parsed body.
- Value checks look for a required substring first (for example `{{`) and only run the regex when it's present.
- If anything inside the filter fails, the request is allowed and the error is logged (fail open).
- Unanchored patterns run once over all input values joined together, and are confirmed value by value only on a hit. A rule can also list pre-check words (e.g. `sleep`, `benchmark`), so most requests skip its regex entirely.
- Patterns are written so padding can't push them into a PCRE error or a slow path (tested with 1 MB of hostile input per rule).

Measured on a 42,000-product catalog (PHP 8.4 with OPcache, the 12 bundled rules plus one custom rule, real config). The time is the guard's own work per request:

| Request | p50 | p95 |
|---|---|---|
| Search, category and layered-filter pages | 16–19 µs | 19–32 µs |
| Checkout REST shipping-information | ~27 µs | ~42 µs |
| GraphQL product search | ~21 µs | ~35 µs |

In an earlier test with 16 bundled rules, pages took the same time end to end with the guard on and off (within noise), both on full renders and on full-page-cache hits.

Run the benchmark:

```bash
php -d opcache.enable_cli=1 vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist --no-extensions app/code/Hevard/Guard/Test/Benchmark
```

## Tests

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist --no-extensions app/code/Hevard/Guard/Test/Unit
```

## License

MIT with the [Commons Clause](https://commonsclause.com/), see [LICENSE](LICENSE). In short: use it free on any store, including commercial ones, and change it as you like, but don't sell it or a product or service that is mostly this module. The LICENSE file is what counts, not this summary.
