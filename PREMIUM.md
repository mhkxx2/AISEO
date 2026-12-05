# Premium plan

Saved 5 December 2026. The plugin stays open source (GPL-2.0-or-later). Premium is a license, updates, and hosted limits on `https://auth.mudassar.net`. The PHP is not a secret.

License verification is not built yet. The first release step is a WordPress.org listing of the free plugin.

## Order

1. List the free plugin on WordPress.org.
2. After that listing is live, add license activate, check, and deactivate on `https://auth.mudassar.net`.
3. Gate only the Pro actions below. Do not remove a feature that already shipped in the WordPress.org release.

The GitHub repo remains the development line. The WordPress.org zip does not include the GitHub auto-updater. WordPress.org delivers those updates. `Update URI: https://github.com/mhkxx2/AISEO` stays on the GitHub build only.

## Free, in the WordPress.org plugin

These work with no license key:

- Google Search Console connect and the issues list
- Technical finds: 404s, accidental noindex, missing title or meta, robots.txt, sitemap, orphan pages
- Safe fixes one at a time: redirect, canonical, index or noindex, image alt
- Rollback of a fix that was already applied
- Yoast title and meta write-back
- Homepage PageSpeed score only
- MCP read tools: `site_status` and `list_issues`

## Pro, one site

A key issued on `https://auth.mudassar.net` unlocks:

- AI title, meta, intro, and gap copy
- Growth scans: striking distance, low CTR, content gap, content decay
- WooCommerce product, shop, and category copy
- Bulk apply and AI auto-apply
- Core Web Vitals on more than the homepage
- MCP tools that generate, apply, or roll back a change
- The weekly growth cron

## Agency

Pro, plus more than one site, a higher PageSpeed quota, and a client report of open issues, applied fixes, and scores.

## License check, when it is built

The broker already used for Search Console and PageSpeed is `https://auth.mudassar.net`.

- `POST /license/activate` with the key, site URL, and plugin version. Pro binds one host. Agency binds up to its site cap. The plugin stores the key encrypted, the same way it stores AI keys.
- `POST /license/check` at most once a day. The plugin caches a successful check for 24 hours. If the broker is down, the last success stays valid for 7 days. After that, Pro stops and Free keeps working.
- `POST /license/deactivate` frees the site slot.
- Revoking a key on the broker turns Pro off at the next check. Rollback of an already applied fix still works.
- The server stores a hash of the key, the plan, expiry, status, and each activated host. It does not store the raw key.
- There is no payment gateway in the first license version. Keys are created on the broker.

## WordPress.org listing rules for this plugin

- Submit from the author's WordPress.org account. Contributor slug in `readme.txt` must match that account.
- `readme.txt` and `license.txt` travel with the plugin. License is GPL-2.0-or-later.
- The review zip must not phone home for executable code. Leave `includes/class-updater.php` out of that zip.
- Disclose `https://auth.mudassar.net` (Search Console sign-in and PageSpeed) and the AI provider the user chooses. External calls stay behind **Allow External API Calls**.
- The free listing must be useful by itself. The Pro key is an optional add-on after the listing, not a lock on features that this first .org release already includes.

## Not in this step

Do not add the license client, the broker endpoints, or a paywall until the WordPress.org listing is accepted.
