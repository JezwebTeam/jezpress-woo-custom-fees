# JezPress scaffold standard — 18-point acceptance checklist

Canonical source = the `wp-plugin-template` repo + `jezpress-manager`. Cross-check against those; this is a verification checklist, not a replacement. Most items are already ✅ by using the template — you're checking the substitution preserved them.

1. **Plugin header**: Name, URI, Description, Version, Author, Author URI, Licence (GPL-2.0+), Licence URI, Text Domain, Domain Path, Requires at least (6.0+), Requires PHP (8.1+); WC headers when applicable.
2. **PHP version gate** at top of bootstrap — admin notice + `deactivate_plugins` if < 8.1.
3. **Constants**: `<PREFIX>_VERSION`, `_PLUGIN_DIR`, `_PLUGIN_URL`, `_PLUGIN_BASENAME`, `_PLUGIN_FILE`.
4. **HPOS + Cart/Checkout block compat** declared on `before_woocommerce_init` (only if a WC plugin).
5. **`index.php` silence file** in every directory.
6. **`declare(strict_types=1);` + ABSPATH guard** at the top of every PHP file.
7. **Single `<prefix>_settings` option** with one sanitiser clamping every key. Defaults centralised; enum allowlists as `const`s (`private`→`public` when consumed externally).
8. **AJAX**: `check_ajax_referer` FIRST → ownership/capability validation → unslash + sanitize every `$_POST`/`$_GET`. No raw superglobal reaches output.
9. **Licence**: the shared library `includes/jezpress-licensing/`, copied **unedited** from wp-plugin-template, `load.php` required from the main file at include time, and the `<CLASS_PREFIX>_License` singleton adapter registering with it. **Fail-open:** no feature reads the licence (`is_valid()` is deprecated and always true); notices say updates are paused, never that features are off. One key per site (`wp jezpress-license set`), the old `jzwb_lic_` row read but never written or deleted by the library (uninstall still removes the plugin's own row), and no licence options written on activation (they are decoys). See CLAUDE.md "Licence invariants".
10. **Updater**: provided by the library (`Client`), not a per-plugin class: `license_key` as a **URL query param** (NOT Bearer), `site_url` from the stored `home` option, and a fresh download URL fetched at install time. `python3 .claude/scripts/licensing_test.py` passes, then the end-to-end curl with a real licence. See `updater-contract.md`.
11. **`JezPress_Manager::register()`** in init when available; settings menu falls back to top-level otherwise.
12. **Templates** via `<prefix>_get_template()` (child theme → parent theme → plugin).
13. **Output escaping** in every template: `esc_url` / `esc_attr` / `esc_html` / `wp_kses` w/ allowlist. PHPDoc `@var` shapes.
14. **uninstall.php** removes all `<prefix>_*` options, transients (LIKE cleanup), hashed licence option, the library's `jezpress_lic_state_<slug>` / `jezpress_lic_upd_<slug>`, cron event (but never the shared `jezpress_licensing_site_key` or the library's `jezpress_licensing_daily` event, which belong to every JezPress plugin on the site) — **and any custom tables**.
15. **readme.txt** with Stable tag + `== Description ==`, `== Installation ==`, `== FAQ ==`, `== Screenshots ==`, `== Changelog ==`, `== Upgrade Notice ==`.
    **README.md** is generated from it (`python3 .claude/scripts/readme_to_md.py`) for GitHub - never hand-edited, excluded from the ZIP, kept in sync by `lint.yml`'s `readme-sync` job.
16. **`.github/workflows/release.yml`** — ships in this template (the canonical copy); substitute placeholders only. Never write one from scratch or copy from another plugin repo. Security invariant in its header: no `${{ }}` inside a `run:` block — the version comes from the git tag, which can carry shell metacharacters. Alongside it, **`.github/workflows/lint.yml`** (PHP syntax on 8.1 + 8.3 every push) ships unchanged; its first run must report a non-zero file count.
17. **Plugin `CLAUDE.md`** at repo root: slug, prefixes, file structure, hook map, settings shape, security baseline, release process.
18. **`## Google Chat Notifications` section in CLAUDE.md** — slug-aware cardsV2 curl that **sources the webhook URL from `~/.claude/memory/` at run time**. The URL is NEVER written into any committed file. Auto-sent on release, threaded one-parent-per-plugin-per-day (`<slug>-<Sydney date>` threadKey + `REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD`); policy 2026-06-17.

**Verify before declaring scaffold complete:** activates/deactivates cleanly, settings persist, no PHP warnings, zero leftover `{PLACEHOLDER}` tokens, works with and without JezPress Manager.
