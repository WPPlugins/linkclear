=== LinkClear — Local Broken Link Checker ===
Contributors: artosstudio
Tags: broken link checker, link checker, 404, redirects, seo
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

100% local, shared-hosting-safe broken link checker with smart 3-bucket false-positive triage. Zero cloud accounts, zero URL limits, zero bloat.

== Description ==

LinkClear checks all links (`<a href>`) and images (`<img src>`) across your WordPress posts, pages, and all public custom post types directly on your own server — with **no external cloud account**, **no URL count caps**, **no post-type restrictions**, **no global wp-admin nag banners**, and **zero frontend HTML modification**.

= Why LinkClear? =

* **100% Local & Private:** All scanning and HTTP checks run inside WordPress using `wp_safe_remote_head()` and `wp_safe_remote_get()`.
* **Smart 3-Bucket False-Positive Killer:** Many WAFs and CDNs (such as Cloudflare) reject `HEAD` requests with `403` or `429`. LinkClear automatically retries with a lightweight ranged `GET` (`Range: bytes=0-4095`) and separates results into:
  * **Confirmed Broken:** `404`, `410`, `451`, DNS failures, and unreachable hosts.
  * **Bot-Blocked / Needs Quick Check:** `403`, `429`, and `503` challenges — separated so you never accidentally delete valid links, with a 1-click "Open in New Tab to Verify" link.
  * **Redirects:** `301`, `302`, `307`, and `308` chains with hop count and final destination URL.
* **Shared-Hosting Safe:** Deduplicates identical URLs via SHA-256 hashing so 500 posts linking to the same URL trigger 1 check, not 500. Micro-batches (`3–15` URLs per tick), a 12-second execution budget, and per-host rate limiting prevent timeouts and self-inflicted rate limits.
* **Clean Inline Remediation:** Fix broken URLs directly from **Tools → LinkClear** with **Edit URL** (preserves WordPress post revisions), **Unlink** (keeps anchor text), **Ignore**, or **Re-check**.

= Optional Pro Companion =

Need automated background monitoring or agency workflows? The separate [LinkClear Pro](https://www.artosstudio.com/linkclear/) companion plugin adds scheduled daily/weekly scans with new-broken-only email/webhook digests, Bulk Find & Replace with Dry-Run preview, a lightweight 301 Redirect Map, extra scanners (Menus, Widgets, WooCommerce Short Descriptions, Excerpts & ACF/Post Meta), and CSV/HTML client reports.

== Installation ==

1. Upload the `linkclear` folder to `/wp-content/plugins/` or install via **Plugins → Add New**.
2. Activate **LinkClear**.
3. Open **Tools → LinkClear** and click **Start Scan**.

== Frequently Asked Questions ==

= Does LinkClear require an external account or API key? =

No. Everything runs locally on your WordPress site.

= Does LinkClear modify my live frontend pages? =

Never. LinkClear never filters `the_content` or injects strikethrough CSS onto visitor pages.

= Does it leave database tables behind if I uninstall it? =

You can enable **Clean Uninstall** under **Tools → LinkClear → Settings** to automatically remove all LinkClear tables, options, and transients when uninstalling the plugin.

== Screenshots ==

1. Tools → LinkClear triage dashboard with 3-bucket summary cards and micro-batch stepper.
2. Filterable link table with inline Edit URL, Unlink, Ignore, and Re-check actions.
3. Bot-Blocked triage with 1-click Open in New Tab verification.
4. Shared-hosting-safe batch and timeout settings.

== Changelog ==

= 1.0.0 =
* Initial release with custom indexed tables, `WP_HTML_Tag_Processor` extractor, micro-batch runner, 3-bucket `HEAD` → `GET` false-positive engine, and `Tools → LinkClear` triage UI.
