=== AI SEO AutoFix ===
Contributors: mhkxx2
Donate link: https://mudassar.net/
Tags: seo, search console, yoast, schema, redirects
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.33
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find Google Search Console issues and apply safe SEO fixes, with Yoast support.

== Description ==

AI SEO AutoFix reads a WordPress site the way Search Console sees it. It records indexing, sitemap, metadata, schema, and content problems, then stores a fix that can be approved, applied, and rolled back.

* Connect Google Search Console. Properties load after the account connects.
* Detect striking-distance queries, low-CTR pages, content gaps, content decay, missing titles and descriptions, orphan pages, robots.txt conflicts, sitemap errors, and Core Web Vitals warnings.
* Apply redirects, canonicals, index directives, titles, descriptions, intro copy, content sections, schema, and image alt text. Applied changes keep a rollback.
* Work with Yoast SEO for title, meta description, canonical, robots, and schema. Product schema can use WooCommerce.
* Optional AI rewrite through your own OpenAI, Gemini, Claude, DeepSeek, or Grok key.
* Optional MCP connector so Cursor, Claude, Codex, Grok, or Antigravity can list issues on this site.

Search Console sign-in and the homepage PageSpeed check use `https://auth.mudassar.net`. AI requests go to the provider you select. Both stay off until **Allow External API Calls** is enabled in settings.

== External services ==

This plugin contacts these services only after a site administrator turns on **Allow External API Calls** and starts the related action.

* Google Search Console, through `https://auth.mudassar.net`, to connect the Google account, refresh tokens, and read search analytics, URL inspection, and sitemaps. The site URL and the OAuth tokens for that connection are sent. Privacy: https://policies.google.com/privacy and https://mudassar.net/
* PageSpeed checks, through `https://auth.mudassar.net/psi`, to score a URL. The page URL is sent. Privacy: https://mudassar.net/
* The AI provider saved in settings (OpenAI, Google Gemini, Anthropic, DeepSeek, or xAI), only when an administrator runs an AI action. The prompt and the saved API key are sent to that provider. Privacy policies: https://openai.com/policies/privacy-policy , https://policies.google.com/privacy , https://www.anthropic.com/legal/privacy , https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html , https://x.ai/legal/privacy-policy

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins → Add New.
2. Activate **AI SEO AutoFix**.
3. Open **AI SEO AutoFix → Settings**.
4. Connect Google Search Console and choose the property.
5. Leave **Allow External API Calls** on if you want Search Console, PageSpeed, and AI requests to run.

== Frequently Asked Questions ==

= Does this require Yoast SEO? =

No. Yoast is optional. When it is active, title, meta description, canonical, robots, and schema fixes can write to Yoast fields.

= Does this require an AI key? =

No. Issue detection and the safe technical fixes work without an AI provider. An API key is used only when you run an AI rewrite.

= Where do Search Console and PageSpeed requests go? =

They go through `https://auth.mudassar.net` after you enable external API calls. The service is documented in the External services section.

== Screenshots ==

1. Issues list with a recommendation and apply actions.
2. Settings for Search Console, the AI provider, and the MCP connector.

== Changelog ==

= 0.1.33 =
* Cart, checkout, account, and wishlist pages stay noindex. Queued index fixes for those URLs are rejected.

= 0.1.32 =
* The AI test result is escaped before it is printed.

= 0.1.31 =
* Tested up to WordPress 7.1. Translator notes and database queries updated for the plugin directory check.

= 0.1.30 =
* Applied fixes leave the open issues list immediately. Rollback opens the issue again.

= 0.1.29 =
* Page-speed scans return Core Web Vitals issues through the MCP connector.

= 0.1.28 =
* WooCommerce products, shop pages, and categories get product copy. Blog posts stay articles.

== Upgrade Notice ==

= 0.1.33 =
Utility store pages are no longer offered for indexing.

= 0.1.32 =
Escapes the AI test result in settings.

= 0.1.31 =
Directory check fixes. Requires WordPress 6.2 or newer.

= 0.1.30 =
Applied fixes are marked resolved as soon as they succeed.
