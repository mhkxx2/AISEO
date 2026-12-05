# AI SEO AutoFix

WordPress plugin that finds Google Search Console problems and applies safe SEO fixes, with Yoast support, AI content, and an MCP connector.

![AI SEO AutoFix feature image](assets/banner-1544x500.png)

**Author:** [Mudassar Hussain](https://mudassar.net/) · **Repository:** [github.com/mhkxx2/AISEO](https://github.com/mhkxx2/AISEO)

The premium plan is in [PREMIUM.md](PREMIUM.md). The first release step is the WordPress.org listing. License checks come after that. The WordPress.org readme is [readme.txt](readme.txt).

## What it does

AI SEO AutoFix reads a WordPress site the way Search Console sees it. It records indexing, sitemap, metadata, schema, and content problems, then stores a fix that can be approved, applied, and rolled back.

- Connect Google Search Console in one click. Properties load after the account connects.
- PageSpeed checks run through the AISEO server. The site does not need its own PageSpeed key.
- Detect striking-distance queries, low-CTR pages, content gaps, content decay, missing titles and descriptions, orphan pages, robots.txt conflicts, sitemap errors, and Core Web Vitals warnings.
- Apply redirects, canonicals, index directives, titles, descriptions, intro copy, content sections, schema, and image alt text. Applied changes keep a rollback.
- Work with Yoast SEO for title, meta description, canonical, robots, and schema. Product schema can use WooCommerce.
- Onboarding starts on activation and stays in the admin notices until Search Console is connected.
- New versions install from this GitHub repository. Auto-updates are on unless you turn them off on the Plugins screen.

## AI providers

Choose one provider in **AI SEO AutoFix → Settings**.

| Provider | Key | Model |
| --- | --- | --- |
| OpenAI | API key | Default model |
| Gemini | API key | Default model |
| Claude | [console.anthropic.com/settings/keys](https://console.anthropic.com/settings/keys) | Loaded from Claude after you save the key |
| DeepSeek | [platform.deepseek.com/api_keys](https://platform.deepseek.com/api_keys) | Loaded from DeepSeek after you save the key |
| Grok | [grok.com/dashboard/api-keys](https://grok.com/dashboard/api-keys) | Loaded from `https://api.x.ai/v1/models` |

**Refresh models** loads the list again. Image, video, and voice models are left out of the Grok list. Pick the model this site should use. If none is selected, the plugin uses a current text model for that provider.

## MCP connector

Every site running the plugin has its own connector:

`https://your-site.com/wp-json/aiseo/v1/mcp`

Generate the token in **Settings → MCP connector**. Send it on every request:

`Authorization: Bearer YOUR_TOKEN`

The token can list issues, run scans, generate content, apply fixes, and roll them back. It has the same reach as a plugin administrator. It does not reveal Search Console tokens or AI API keys.

| Tool | What it does |
| --- | --- |
| `site_status` | Site, Search Console connection, AI provider, and open issue counts |
| `list_issues` | Open issues, with status, type, and limit filters |
| `get_issue` | One issue, including evidence and saved AI analysis |
| `list_fixes` | Recent fix-log rows |
| `run_scan` | `daily`, `growth`, `robots`, `schema`, `meta`, `performance`, `cwv`, `speed`, or `sitemap`. `performance` is Search Console traffic decay (`CONTENT_DECAY`). `cwv` and `speed` test one page and return the PageSpeed score plus `CWV_LCP_HIGH`, `CWV_CLS_HIGH`, `CWV_INP_HIGH`, or `CWV_SCORE_LOW` issue ids. `list_issues` with `issue_type` `CWV` or `speed` returns those rows. |
| `analyze_issue` | Generate a fix and save it. Does not change the live page |
| `generate_content` | Write text with the provider selected in Settings |
| `generate_gap_section` | Write a content-gap section. Set `apply` to insert it |
| `apply_issue_fix` | Analyze if needed, apply the fix, and store a rollback |
| `apply_fix` | Apply a pending or approved fix by ID |
| `rollback_fix` | Roll back an applied fix |
| `apply_safe_fixes` | Run the safe-fix pass |
| `ping_sitemap` | Ping Google and flush permalinks |

Settings includes a copy-ready config for each client.

**Grok.** Settings → Connectors or MCP → add a custom remote server. Paste the connector URL and the Bearer header.

**Cursor.** Settings → MCP → HTTP server, or `.cursor/mcp.json`:

```json
{
  "mcpServers": {
    "aiseo": {
      "url": "https://your-site.com/wp-json/aiseo/v1/mcp",
      "headers": {
        "Authorization": "Bearer YOUR_TOKEN"
      }
    }
  }
}
```

**Claude.** Claude.ai or Claude Desktop → Settings → Connectors → Add custom connector. Claude Code:

```bash
claude mcp add --transport http aiseo https://your-site.com/wp-json/aiseo/v1/mcp --header "Authorization: Bearer YOUR_TOKEN"
```

**Codex.** Add this to `~/.codex/config.toml`:

```toml
[mcp_servers.aiseo]
url = "https://your-site.com/wp-json/aiseo/v1/mcp"

[mcp_servers.aiseo.http_headers]
Authorization = "Bearer YOUR_TOKEN"
```

**Antigravity.** Save this as `~/.gemini/antigravity/mcp_config.json`:

```json
{
  "mcpServers": {
    "aiseo": {
      "type": "http",
      "url": "https://your-site.com/wp-json/aiseo/v1/mcp",
      "headers": {
        "Authorization": "Bearer YOUR_TOKEN"
      }
    }
  }
}
```

## Install

1. Download this repository and place it in `wp-content/plugins/ai-seo-autofix`, or install the update from the Plugins screen once the plugin is already active.
2. Activate **AI SEO AutoFix**.
3. Finish the setup notice, then open **AI SEO AutoFix → Settings**.
4. Connect Google Search Console and choose the property.
5. Add one AI provider key and select its model.
6. Leave **Allow External API Calls** on. Search Console, PageSpeed, and AI requests stay off while it is unchecked.

WordPress 6.0+ and PHP 7.4+ are required.

## Logo

Use these files when the plugin, a site, or a social post needs the mark. The square logo is the same mark shown in WordPress admin.

| Use | File |
| --- | --- |
| Square logo, 512 px | [assets/logo.png](assets/logo.png) |
| Plugin icon, 256 px | [assets/icon-256x256.png](assets/icon-256x256.png) |
| Plugin icon, 128 px | [assets/icon-128x128.png](assets/icon-128x128.png) |
| Feature image, 1544×500 | [assets/banner-1544x500.png](assets/banner-1544x500.png) |
| Feature image, 772×250 | [assets/banner-772x250.png](assets/banner-772x250.png) |
| Social image, 1280×720 | [assets/feature-1280x720.jpg](assets/feature-1280x720.jpg) |

![AI SEO AutoFix logo](assets/logo.png)

## Admin

- Dashboard
- Issues
- Fix Log
- Growth, including Quick Win and Low CTR
- Settings

A dashboard widget shows SEO health from wp-admin home.

## Fixes

The fix engine can apply `REDIRECT_301`, `CANONICAL_OVERRIDE`, `NOINDEX_TO_INDEX`, `INDEX_TO_NOINDEX`, `META_TAG_UPDATE`, `INTRO_UPDATE`, `SHORT_DESC_UPDATE`, `CONTENT_EXPANSION`, `SCHEMA_JSONLD`, `SCHEMA_PRODUCT`, `SCHEMA_LOCALBIZ`, and `IMAGE_ALT_UPDATE`. Content and metadata changes store rollback data.

Safe fixes stay separate from broader AI recommendations. AI Auto-Apply is off until you turn it on. External requests are a setting. Uninstall cleanup is off until you turn it on.

## Scheduled work

Both jobs are aimed at 3:00 AM in the site timezone.

The daily job checks Search Console issues, 404 redirect suggestions, schema, missing metadata, orphan pages, Core Web Vitals, AI analysis, and the sitemap. The weekly job checks striking-distance queries, low CTR, content gaps, and content decay.

Search Analytics windows end three days before today, because the newest Search Console rows are still changing. A sitemap that Google has not downloaded yet is not treated as a fetch failure.

## Requirements for AI and Search Console

- An administrator account.
- **Allow External API Calls** enabled.
- A connected Search Console property for GSC reports.
- One provider key for AI analysis and content. OpenAI, Gemini, Claude, DeepSeek, or Grok.

Yoast SEO is optional. WooCommerce is optional and improves product schema. On a WooCommerce site, products, the shop, the homepage, categories, and other store pages get product or collection copy. Blog posts still get article sections. A site without WooCommerce keeps article and page writing. Apply refuses blog-style copy, including “best alternatives” roundups, on WooCommerce pages.

## Data

Activation creates `aiseo_gsc_properties`, `aiseo_snapshots`, `aiseo_issues`, `aiseo_fixes`, and `aiseo_settings`, using the site table prefix. Issues store severity, URL, evidence, recommended fix, and status. Fixes store the action, rollback, status, and error. With **Delete Data on Uninstall** enabled, uninstall removes those tables, options, transients, cron hooks, and `_aiseo_*` post meta.

## Code map

| File | Role |
| --- | --- |
| `ai-seo-autofix.php` | Bootstrap and version |
| `includes/class-plugin.php` | Lifecycle |
| `includes/class-admin-ui.php` | Admin screens, onboarding, settings |
| `includes/class-db.php` | Tables |
| `includes/class-auth.php` | Search Console connection |
| `includes/class-gsc-client.php` | Search Console API |
| `includes/class-issue-engine.php` | Detection and AI analysis |
| `includes/class-fix-engine.php` | Apply and rollback |
| `includes/class-llm-client.php` | OpenAI, Gemini, Claude, DeepSeek, and Grok |
| `includes/class-mcp.php` | MCP connector |
| `includes/class-yoast-integration.php` | Yoast output |
| `includes/class-robots-checker.php` | robots.txt |
| `includes/class-scheduler.php` | WP-Cron |
| `includes/class-updater.php` | GitHub updates |
| `uninstall.php` | Optional cleanup |
