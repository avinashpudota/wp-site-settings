# Site Settings

All-in-one lightweight WordPress utility plugin for SMTP configuration, header/footer scripts, custom PHP snippets, static HTML caching, database optimization, and launch readiness monitoring. Version **2.2.0** requires WordPress 6.0+ and PHP 7.4+.

## What's New in 2.2.0

### LiteSpeed Static Cache Optimizations & Elementor Support
- **Single-pass `.htaccess` rules (`[S=2]`):** Evaluates method, host (`HTTP_HOST`), real file (`-f`), static asset extension, admin/REST/cache-dir URI, query-string, and cookie guards once instead of twice per request.
- **Safe cookies & tracking query params:** Allows analytics, chat widget, and consent cookies (`allow_safe` mode, plus custom **Extra Allowed Cookies**) and common marketing query parameters (`utm_*`, `fbclid`, `gclid`, `gclsrc`, `dclid`, `msclkid`, `mc_cid`, `mc_eid`, `yclid`, `_gl`, `ref`) to keep hitting `STATIC-HIT` directly on LiteSpeed without booting WordPress.
- **Zero DB writes during caching:** Removed `wp_options` cache index writes; cached file listings scan disk directly and `prune_except()` cleans stale files after rebuilds.
- **Zero-downtime rebuilds & smart invalidation:** `regenerate_all()` overwrites files atomically in place and prunes stale files at the end; in-place edits of existing published pages/posts invalidate only affected URLs, while drafts/auto-drafts/internal types are ignored and global Elementor templates, slug/parent changes, and withdrawals still purge stale cache.
- **Elementor polish:** Auto-clears cache on `elementor/core/files/clear_cache`, includes public CPTs (e.g. `e-landing-page`) in prebuilds, adds `nocache_headers()` to the fresh-nonce AJAX endpoint, and replaces `preg_replace` with safe `strripos` + `substr_replace` injection.
- **Headers & runtime polish:** Emits `Cache-Control: public, max-age=0, must-revalidate` and `Vary: Accept-Encoding` on cache hits, marks direct cache-directory requests `X-Robots-Tag: noindex, nofollow`, streams `PHP-HIT` responses via `readfile()`, caches `home_path`, and adds a non-blocking stampede lock on on-demand writes.
- Updated Move to Live widget copy to **Site Status** / **Everything Looks Good**.

## What's New in 2.0.0

### Move to Live Dashboard Widget & Overview Homepage
- Replaced the plain `admin_notices` banner with a modern **Move to Live Checklist** widget that is automatically added to the top of the WordPress Admin Dashboard (`wp_dashboard_setup`) for site administrators (`manage_options`).
- The same readiness card anchors the new **Overview** landing tab inside **Site Settings**, alongside live status cards for every module.
- Displays:
  - Status progress bar and overall score (`X/2 Ready`).
  - **SMTP Configuration** status (**Active** / **Inactive**) with encryption & port summary when ready (never exposes credentials).
  - **Database Status** (**Optimized** for 0–10 revisions, **Not Optimized** for 11+ or on query errors) with exact **Revisions** count and formatted **Database Size**.
  - Quick status footer for **Static Cache** (Enabled / Disabled) and direct action links.
- Loads a dedicated, lightweight stylesheet (`assets/dashboard-widget.css`) strictly on `index.php` and the plugin page.

### SMTP Optimization & Inline Test Email Feedback
- The **"Test email sent successfully."** (and error) feedback card now renders directly **below the Send Test Email controls** inside the Send Test Email section, complete with recipient address and UTC timestamp, and scrolls smoothly into view after submitting.
- Added password visibility toggle (eye icon), live **Active / Inactive** status badge, and pre-filled recipient email (admin email or last tested recipient).
- Hardened PHPMailer configuration: trims host/username/sender values, disables opportunistic `SMTPAutoTLS` only when encryption is explicitly set to `None`, sets a 15-second connection timeout, and ensures `wp_mail_failed` hook cleanup via `try ... finally`.
- Preserves blank password retention, explicit **Remove saved password** precedence, port validation (1–65535), and provider usernames such as `apikey`.

### Database Optimization
- Extracted database inspection and maintenance into `includes/class-avinash-db-optimizer.php`.
- **Automatic table optimization:** After deleting post revisions, `OPTIMIZE TABLE` is now run automatically on both `posts` and `postmeta` tables (on multisite, shared table optimization requires `manage_network_options`, while per-site revision cleanup remains available).
- Inspects MySQL/MariaDB `Msg_type` status rows from `OPTIMIZE TABLE` so real permission or table errors are surfaced accurately.
- Added KPI summary strip, **Optimize All** action, and instant client-side table filtering.
- Reuses fetched table metadata to compute total database size in a single query, and defers all database queries away from unrelated tabs (`SMTP`, `Scripts`, `Functions`, `Static`).

### Complete UI Revamp & Performance Optimizations
- Modern slate/blue admin UI with sticky header, unsaved-changes badge, `Ctrl+S` / `Cmd+S` save shortcut, `beforeunload` warning, destructive action confirmations, live sidebar status dots, Tab indentation in code editors, and instant table search filters.
- Static site cache optimizations: avoids redundant index option writes on misses/clears, guards `headers_sent()`, exits cleanly on `HEAD` hits without reading/echoing body, uses `LOCK_EX` on `.htaccess` writes, and adds a `get_stats()` helper.
- Short-circuited GitHub update checks (checks latest release first, falling back to tag then branch only when needed) while continuing to respect WordPress's auto-update toggle.

## Security & Recovery

- Capability boundaries are strictly enforced: `manage_options` + nonces for actions, `edit_plugins` for PHP snippets, `unfiltered_html` for raw header/footer scripts, and `manage_network_options` on multisite for shared database table inspection/optimization.
- Emergency recovery for custom snippets: add `define( 'AVINASH_SITE_SETTINGS_DISABLE_CUSTOM_FUNCTIONS', true );` to `wp-config.php` before WordPress loads to stop saved PHP snippets from executing.
- Static caching continues to exclude cookie-bearing requests, logged-in users, protected/unpublished posts, query strings, redirects, `Set-Cookie` / `no-cache` / `no-store` / `private` responses, and WooCommerce cart/checkout/account pages.
- See [SECURITY_REVIEW.md](SECURITY_REVIEW.md) for the security review history and remaining recommendations.

## Verification

Run the isolated regression test suite:

```bash
php tests/regression.php
```
