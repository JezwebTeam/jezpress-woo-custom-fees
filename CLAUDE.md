# CLAUDE.md - JezPress Woo Custom Fees

## Reusable standards (auto-loaded)

These ship committed in `.claude/` and travel with every plugin scaffolded from this template. They auto-load via the lines below.

@.claude/build-playbook.md
@.claude/scaffold-standard.md

> Phase-specific docs load on demand (not auto-loaded): `.claude/updater-contract.md` (Phase 4), `.claude/audit-guide.md` (every audit gate). The release pipeline (two-layer audit loop → runtime smoke test → staging check → bump → tag → push → upload → changelog → dashboard tabs → release-verifier gate → LEDGER → Google Chat) is the **`/release` skill** (`.claude/skills/release/`). After the first release the plugin trims to the shipped-plugin bundle and auto-loads only `@.claude/LEDGER.md` - see `.claude/README.md`. Build state lives in `PLAN.md`.

## Overview

| | |
|---|---|
| Name | JezPress Woo Custom Fees |
| Slug | `jezpress-woo-custom-fees` |
| Prefixes | functions/options/hooks `jpwcf_`, classes/constants `JPWCF_`, meta `_jpwcf_` |
| Requires | WordPress 6.0+, PHP 8.1+, WooCommerce 8.0+ (`Requires Plugins: woocommerce`) |
| Replaces | **Customs Fees for WooCommerce** 1.3.x (WooCommerce.com, prefix `cfwc`) |

One job: add a "Customs & Import Fees" line to WooCommerce carts and orders, computed per shipped cart line from origin → destination, category and HS code, and import everything from Customs Fees for WooCommerce so a store can switch without anyone noticing.

### Drop-in contract with Customs Fees for WooCommerce (do not break)

- **Fee name** stays exactly `Customs & Import Fees` (`JPWCF_Cart::FEE_NAME`). Xero, ShipStation and reports read it.
- **Settings location** stays WooCommerce → Settings → Tax, section id `customs` (`JPWCF_WC_Settings::SECTION`).
- **Rule schema** is the old one, normalised: `from_country` (`?? origin_country`, present-but-empty wins), `to_country` (`?? country`), `match_type`, `category_ids`, `hs_code_pattern`, `type`, `rate`, `amount`, `priority`, `stacking_mode`, `valuation_method`, `base_includes`, `rule_id`, `taxable`, `tax_class`. Calculation order, rounding, labels (`Label (10%)`, `x N` grouping) and the dependency/cycle logic are ports - same cart, same fee.
- **Front-end markup** carries both `jpwcf-*` and the old `cfwc-*` classes, so theme CSS written for the old plugin still applies.
- **Own storage, legacy fallback on read**: options `jpwcf_settings`, `jpwcf_rules`; product meta `_jpwcf_hs_code`, `_jpwcf_country_of_origin` (read falls back to `_cfwc_*` when ours does not exist); order meta `_jpwcf_fees_breakdown` / fee item meta `_jpwcf_breakdown` (read falls back to `_cfwc_fees_breakdown` / `_cfwc_breakdown`, so pre-switch orders keep their breakdown).
- **Import is a copy**, never a move: `JPWCF_Migration::sync()` copies settings, rules, notice dismissals and product meta (chunked SELECT/DELETE + multi-row INSERT, lowest meta_id per post, cache invalidated). The old plugin's rows are never written or deleted. Modes: `first` (no receipt: everything; product values fill gaps, or replace ours for the posts it has a value for when it is the live one), `changes` (activation, "Switch now", takeover refresh: only what changed there since the last import - settings / rules by hash, product values per post and key against `jpwcf_migration_meta`, the stored map of its values at the last import; changed or removed there -> written or removed here, new there -> fills a gap; posts that no longer exist are ignored), `all` ("Import again": settings and rules replaced, every value it has replaces ours, removals since the last import applied). **No mode removes a value of ours for a product the old plugin never had** (no wholesale mirror: a deleted or duplicated product must never revert the store). Every write is verified (`persisted()`; meta queries check `last_error`); on a failure no receipt change, `sync()` returns `[]`, nothing is deactivated, and it is retried.
- **An uninstalled-then-reinstalled old plugin never deletes anything here**: the receipt stores `legacy_id` (the option_id of the `cfwc_rules` row; uninstall deletes the row, a reinstall creates a new one) and `note_legacy_gone()` marks `legacy_gone` when a running request sees the old data gone. Either makes the next sync a *reset*: what the old plugin holds now is still imported (the merchant may have set it up again), but its empty rule list never replaces ours; and "Import again" never applies an empty rule list at all and a product value missing there is never removed here. The id is read once per sync and handed to `changes()`; an unreadable id fails the sync (retried), never counts as a reset.
- **`cfwc_rules` is the legacy-data marker** (`has_legacy_data()`): the old plugin creates it on activation and its uninstall deletes it along with its meta, while settings like `cfwc_default_origin` outlive the uninstall. Never widen the marker: an import from that remnant would wipe live rules and product data.
- **Never both live**: activation imports (overwrite when the old plugin is active) then deactivates it on this site (`jpwcf_auto_deactivate_legacy` filter). If the old plugin is running anyway, this plugin is **paused** (no fees, no settings section) and shows a "Switch now" notice → `admin-post.php?action=jpwcf_legacy_import`.
- **Never network-wide**: a network-activated old plugin is never deactivated from a site (the import covers one site).
- **Takeover is settled before checkout, without losing edits made here**: whenever the old plugin is live after an import (paused mode calls `note_legacy_live()`; activation or "Switch now" that could not deactivate it), the receipt (autoloaded) gets `refresh`. `needs_import()` then hooks `run_pending()` on `init` @1 of the next request of any kind: `sync( changes )` if anything changed there, otherwise it just clears the flag. A first import (no receipt) runs the same way. One request at a time (`jpwcf_import_lock`, INSERT IGNORE, taken over after 5 minutes; a failed attempt keeps it as the back-off; "Switch now"/"Import again" take it too and report `busy`). A request that cannot finish the import charges from the old plugin's data for exactly the parts being brought over: `JPWCF_Settings::use_snapshot( settings|null, rules|null )` and `JPWCF_Product_Data::use_legacy_only( key => post => true )` for values changed or removed there (request-only, never written).
- **The old raw country fields reach the old filters**: a rule keeps its original `country` / `origin_country` in `legacy_fields` (never used for matching), and `JPWCF_Calculator::filter_rule()` hands every filter that receives a rule `country` / `origin_country` (`''` when absent, as for a rule the old editor created), so a snippet reading `$rule['country']` sees what it saw before.
- **A rule's dependency on itself is kept** (`base_includes`): the calculator treats it as a cycle and falls back to the own base, as the old plugin did. Only dependencies on rules that do not exist are dropped. The editor never offers a rule as its own dependency.
- **A rule stored without `taxable` keeps that absence** (the sanitiser never defaults it), so `fee_taxable_default` / `cfwc_fee_taxable_default` decides at calculation time, as in the old plugin. The editor's save sets it to true, as the old save did.
- **Old filter names still apply**: `jpwcf_apply_filters()` runs each `jpwcf_*` filter, then the `cfwc_*` name the old plugin used (via `apply_filters_deprecated`, only when hooked), so a store's snippets keep changing the fees. `cfwc_preset_templates` maps to `jpwcf_presets`; uninstall honours `cfwc_uninstall_remove_data`. Not carried: `cfwc_enable_calculation_logging` (our log is WP_DEBUG), `cfwc_countries_for_rules` (admin list), and four filters in functions the old plugin never calls (`cfwc_all_rules`, `cfwc_rules_for_country`, `cfwc_include_shipping_in_calculation`, `cfwc_include_taxes_in_calculation`).
- **Country codes** are validated against WooCommerce's unfiltered country list plus whatever `woocommerce_countries` adds (never only the filtered list: a filter that hides a country must not delete rules); `EU` is allowed in rules. A rule with an unknown code is dropped (it could never match). The rule editor, the Default Origin select and every product origin field (product, variation, quick/bulk edit, CSV; `JPWCF_Product_Data::countries()`) use the same list (`JPWCF_Settings::country_names()`), and the editor keeps an option for any saved code missing from it - never fall back to "Any", that widens the rule on the next save.
- **Not ported (dead code in the old plugin)**: `CFWC_Ajax`, `CFWC_Blocks`, tooltip JS, the general-rule fallback loop, custom cron schedules, the quick-edit AJAX endpoint (replaced by inline row data).

### Deliberate divergences from the old plugin

- Preset "Add"/"Replace" no longer saves immediately: it updates the editor and the merchant saves with "Save changes" (the old plugin saved, then also said "remember to save").
- A rules payload that is not valid JSON leaves the stored rules untouched (the old plugin saved an empty list).
- An HS pattern's empty comma pieces (`61,`) are ignored (the old plugin matched every product).
- Malformed countries / unknown match types drop the rule instead of widening it to "any".
- The rule editor escapes every value (the old one concatenated labels into HTML).
- Global insurance settings (`insurance_method`, `insurance_percentage`) have a UI; they had none before.
- A pre-1.1.4 rule (`country`/`origin_country` only) keeps its origin restriction when re-saved in the editor; the old editor's save silently dropped it (its `from_country` became a present-but-empty string).

### Zero-fee dependencies (do not "fix")

Only a positive fee counts as calculated, as in the old plugin. A rule whose `base_includes` names a rule that came to 0 never becomes ready, so it and everything still pending fall to the own-base fallback (no compounding at all, even on its positive dependencies). That is what the old plugin charged, so changing it changes money on switched stores.

### Tie-break parity (`legacy_spec`)

The old matcher broke priority ties with a "specificity" score computed from *raw* fields (+10 non-empty `to_country`, +5 non-empty `from_country` or `country`). Its editor always saved `country` = `to_country`, so editor-saved rules score "+10 if to, +5 if from or to" - what `JPWCF_Rule_Matcher::specificity()` computes from our normalised fields. Rules stored in another shape (preset applied but never re-saved; pre-1.1.4 rules) score differently, so `JPWCF_Migration::with_legacy_spec()` stores their original country score as `legacy_spec` (0/5/10/15) at import, and the first editor save drops it (as the old save normalised every rule). This affects only the ORDER of breakdown rows and which of two same-priority override/exclusive rules wins - never leave it out of the import.

Verified by an old-vs-new harness (Playground, both calculators on the same carts after a real import): every rule shape, stacking mode, valuation method, default-origin mode, destination and shipping amount compared row by row.

## File Structure

```
jezpress-woo-custom-fees.php          Bootstrap: constants, HPOS/blocks compat, activation (import), init, passive mode
uninstall.php                          Options, transients, product meta (filter jpwcf_uninstall_remove_data); keeps order meta and all cfwc_* data
includes/
  jpwcf-functions.php                  jpwcf_locate_template() / jpwcf_get_template() (child → parent → plugin)
  class-jpwcf-settings.php             jpwcf_settings + jpwcf_rules: defaults, allowlist consts, idempotent sanitisers
  class-jpwcf-product-data.php         HS code / origin fields: product, variation, quick/bulk edit, CSV; legacy-meta fallback
  class-jpwcf-rule-matcher.php         Rule matching, specificity, stacking, broken-dependency detection
  class-jpwcf-calculator.php           Per-line fees, valuation (FOB/CIF/CIF+ins), base_includes rounds, cycle notice
  class-jpwcf-cart.php                 woocommerce_cart_calculate_fees, breakdown → session/order/fee item
  class-jpwcf-display.php              Cart fee HTML, order totals, item meta, emails, thank-you box, frontend CSS
  class-jpwcf-order-admin.php          Order meta box (HPOS-aware) + item customs meta
  class-jpwcf-presets.php              Preset rule sets (ported) + merge algorithm
  class-jpwcf-notices.php              Setup / cycle / broken-dependency notices, one dismissal store + AJAX
  class-jpwcf-wc-settings.php          Tax → Customs & Import Fees section, save, preset AJAX
  class-jpwcf-migration.php            Import from Customs Fees for WooCommerce, deactivate it, "Switch now"
  class-jpwcf-admin.php                Own page: Overview (switch status) / Documentation / License
  class-jpwcf-license.php              Adapter over the shared licensing library
  class-jpwcf-loader.php               Hook loader (template)
  jezpress-licensing/                  SHARED library - never edit here
templates/                             cart-fee-breakdown.php, order-customs-info.php (theme-overridable)
assets/css/jpwcf-admin.css             Rule editor (ported styles), product fields, admin page
assets/css/jpwcf-frontend.css          Breakdown + info boxes
assets/js/jpwcf-rules.js               Rule editor (settings section)
assets/js/jpwcf-admin.js               Product list quick-edit prefill
```

## Hook map

| Hook | Class | Notes |
|---|---|---|
| `plugins_loaded` @20 | `jpwcf_init()` | paused when `JPWCF_Migration::legacy_running()` |
| `before_woocommerce_init` | bootstrap | HPOS + cart_checkout_blocks compat |
| `woocommerce_cart_calculate_fees` | `JPWCF_Cart` | one fee, name `Customs & Import Fees` |
| `woocommerce_checkout_create_order` / `_order_fee_item` | `JPWCF_Cart` | breakdown to order + fee item (classic and Store API) |
| `woocommerce_cart_totals_fee_html`, `woocommerce_get_order_item_totals`, `woocommerce_order_item_name`, `woocommerce_order_details_after_customer_details`, `woocommerce_email_after_order_table`, `woocommerce_email_order_meta` | `JPWCF_Display` | |
| `woocommerce_get_sections_tax`, `woocommerce_settings_tax`, `woocommerce_settings_save_tax` | `JPWCF_WC_Settings` | WC verifies nonce + `manage_woocommerce` before save |
| `wp_ajax_jpwcf_apply_preset` | `JPWCF_WC_Settings` | nonce `jpwcf_admin`, `manage_woocommerce`, never persists |
| `wp_ajax_jpwcf_dismiss_notice` | `JPWCF_Notices` | nonce `jpwcf_dismiss_notice`, key allowlist |
| `admin_post_jpwcf_legacy_import` | `JPWCF_Migration` | nonce + `manage_woocommerce` + `activate_plugins` |

## Data footprint

| Store | Key |
|---|---|
| Options | `jpwcf_settings`, `jpwcf_rules`, `jpwcf_version`, `jpwcf_migration` (import receipt, autoloaded), `jpwcf_migration_meta` (old values at the last import), `jpwcf_import_lock` (direct SQL only), `jpwcf_dismissed_notices`, `jpwcf_activated_at` |
| Transients | `jpwcf_rules_dependency_error`, `jpwcf_products_with_origin` |
| Product meta | `_jpwcf_hs_code`, `_jpwcf_country_of_origin` |
| Order / item meta | `_jpwcf_fees_breakdown`, `_jpwcf_breakdown` |
| Session | `jpwcf_fees_breakdown` |
| Licence (library) | `jezpress_lic_state_jezpress-woo-custom-fees`, `jezpress_lic_upd_jezpress-woo-custom-fees` |

## Admin page and JezPress Manager

Page slug `jezpress-woo-custom-fees` (`JPWCF_Admin::PAGE`), tabs `overview` / `docs` / `license`, capability `manage_options`. With the Manager it is registered through `JezPress_Manager::register()` with a callable `callback` (the Manager ignores `settings_url`); without it, a WooCommerce submenu "Custom Fees". The plugin-list "Settings" link goes to the WooCommerce Tax section; "License" to the License tab.

## JezPress Platform Services

### Update Server

- **URL:** https://updates.jezpress.com
- **Update Endpoint:** `/api/v1/update` (GET)
- **License Endpoints:**
  - `/api/v1/license/activate` (POST)
  - `/api/v1/license/deactivate` (POST)
  - `/api/v1/license/validate` (POST)

### CLI Commands

```bash
jezpress login                              # Authenticate with Google
jezpress whoami                             # Check current user
jezpress plugins list --mine                # List your plugins
jezpress plugins get <slug>                 # Plugin details
jezpress plugins preflight <slug> <zip>     # Validate before upload
jezpress plugins upload <slug> <zip>        # Upload new version
jezpress docs                               # Full documentation
```

### MCP Server

For Claude Desktop/Claude Code integration:
- **URL:** https://mcp.jezpress.com/mcp
- Provides tools for plugin management directly from AI assistants

## Security Requirements

1. **ABSPATH Check** - All files must have `defined( 'ABSPATH' ) || exit;`
2. **Nonce Verification** - All form submissions and AJAX requests
3. **Capability Checks** - Before any admin actions
4. **Input Sanitization** - All user input before storage
5. **Output Escaping** - All output before display
6. **index.php** - Every directory must have security index.php

## Release Workflow

**Run the `/release X.Y.Z` skill** (`.claude/skills/release/SKILL.md`). It is the source of truth for the whole pipeline: mandatory pre-release audit (Codex, then Fable) → runtime smoke test → staging compatibility check → version bump → commit → tag → push → GitHub release workflow → JezPress upload → per-version changelog → dashboard Description/Changelog tabs → `.claude/LEDGER.md` row → live updater verification → Google Chat announcement.

Don't hand-roll a release. Two things the manual route reliably gets wrong:

- **The version lives in 4 places, not 3** — plugin header `Version:`, `JPWCF_VERSION`, `readme.txt` `Stable tag:`, and `languages/jezpress-woo-custom-fees.pot`. `release.yml` gates on them matching, so a missed one fails CI.
- **`jezpress plugins upload` needs `--ver X.Y.Z --channel stable --sync-metadata`.** Without `--ver` it fails with "Plugin not found".

You also don't zip by hand — `.github/workflows/release.yml` builds the ZIP from the git tag and attaches it to the GitHub release, and `/release` downloads that artifact to upload. The structure below is what the workflow produces; it's here for debugging a rejected upload.

### ZIP Structure (Critical)

```
plugin-slug.zip
└── plugin-slug/                    ← Folder MUST match slug
    ├── plugin-slug.php             ← Main file MUST be slug.php
    ├── includes/
    ├── assets/
    ├── languages/
    ├── readme.txt
    └── uninstall.php
```

## MCP Tools (if connected)

Ask Claude: "Get the JezPress platform guide" for full documentation.

## Google Chat Notifications

When asked to "send release to Google Chat" or "notify Google Chat about release", build the cardsV2 payload below and POST it to the Jezweb release webhook.

**Webhook URL source.** The URL is stored in user-level memory at `~/.claude/memory/jezpress-google-chat-webhook.md`. **Never paste the URL into any committed file** — these repos are public on GitHub and anyone reading the file can post (spam, phishing) into the Jezweb space. The "do not commit" rule is hard.

**Auto-sent on every release (policy 2026-06-17 — no per-release approval).** Run the full release pipeline first (tag → workflow → JezPress upload → per-version changelog (raw API) → dashboard tab patches → release-verifier PASS), then post the card automatically. The `GCHAT_WEBHOOK_URL` GitHub repo secret stays UNSET so the GitHub workflow never double-fires — the card is posted from the `/release` flow instead.

**Threaded, one parent per plugin per day.** The card is posted with a per-plugin date threadKey (`jezpress-woo-custom-fees-<Sydney date>`) and `messageReplyOption=REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD`. The first release of the day creates the parent card; later releases that day post as **replies in that thread**. The date string is the only state — no message ID to track.

### How to Send Release Notification

```bash
# Source the webhook from user-level memory at run time. Never commit the URL.
WEBHOOK="$(grep -oP 'https://chat\.googleapis\.com/\S+' ~/.claude/memory/jezpress-google-chat-webhook.md | head -n1)"
VERSION="X.Y.Z"  # ← set this to the version being announced

# Per-plugin date threadKey (Australia/Sydney): first release of the day = parent card,
# later releases that day = replies under it.
THREAD_KEY="jezpress-woo-custom-fees-$(TZ='Australia/Sydney' date +%Y-%m-%d)"

# CHANGELOG: paste the plain-text bullets from readme.txt's `= X.Y.Z =` block,
# joined with `<br>` (Google Chat textParagraph treats HTML <br> as a line break).
CHANGELOG="Initial release.<br>- Feature one.<br>- Feature two."

cat > /tmp/jpwcf-gchat.json <<JSON
{
  "thread": { "threadKey": "${THREAD_KEY}" },
  "cardsV2": [{
    "cardId": "release-jezpress-woo-custom-fees-${VERSION}",
    "card": {
      "header": {
        "title": "🚀 JezPress Woo Custom Fees",
        "subtitle": "Version ${VERSION} Released"
      },
      "sections": [
        {
          "header": "What's New",
          "widgets": [
            { "textParagraph": { "text": "${CHANGELOG}" } }
          ]
        },
        {
          "widgets": [
            {
              "buttonList": {
                "buttons": [
                  { "text": "GitHub Release", "onClick": { "openLink": { "url": "https://github.com/JezwebTeam/jezpress-woo-custom-fees/releases/tag/v${VERSION}" } } },
                  { "text": "View Plugin",    "onClick": { "openLink": { "url": "https://admin.jezpress.com/dashboard/plugins/jezpress-woo-custom-fees" } } },
                  { "text": "Download Latest","onClick": { "openLink": { "url": "https://admin.jezpress.com/api/update-server/plugins/jezpress-woo-custom-fees/download?version=${VERSION}" } } }
                ]
              }
            }
          ]
        }
      ]
    }
  }]
}
JSON

# messageReplyOption is a QUERY param; the webhook URL already has ?key=&token=, so append with &.
curl --fail-with-body -s -X POST "${WEBHOOK}&messageReplyOption=REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD" \
  -H 'Content-Type: application/json; charset=UTF-8' \
  --data-binary @/tmp/jpwcf-gchat.json

rm -f /tmp/jpwcf-gchat.json
```

The `JezPress Woo Custom Fees`, `jezpress-woo-custom-fees`, `jpwcf` tokens get substituted to literal values during the scaffold's placeholder pass — so this block lands in every new plugin's CLAUDE.md pre-customised for that plugin.

### If the webhook is rotated

Update only `~/.claude/memory/jezpress-google-chat-webhook.md`. Every plugin's CLAUDE.md reads the URL from there at run time, so no per-plugin edits are needed.

## Full Docs

Run `jezpress docs` for complete platform guide with troubleshooting.

## Testing Checklist

### Before Release

- [ ] Plugin activates without errors
- [ ] Plugin deactivates without errors
- [ ] Settings page loads correctly
- [ ] Settings save and persist
- [ ] License activation works
- [ ] License deactivation works
- [ ] License status displays correctly
- [ ] Update check works (Check for updates link)
- [ ] JezPress Manager integration works (if manager active)
- [ ] No PHP warnings or notices
- [ ] All admin pages are accessible
- [ ] AJAX requests work correctly
- [ ] Nonces are verified properly
- [ ] Capabilities are checked

### Compatibility

- [ ] Works with latest WordPress
- [ ] Works with PHP 8.1
- [ ] Works without JezPress Manager
- [ ] Works with JezPress Manager

## Troubleshooting

### Plugin Not Appearing in JezPress Manager

1. Check if `JezPress_Manager` class exists
2. Verify registration happens after priority 5
3. Check that slug is not empty

### Licence invariants — do not "harden" these back

The licence and updater live in the shared library, `includes/jezpress-licensing/` (wp-plugin-template#1). Edit it **only in wp-plugin-template**, bump the version in its `load.php`, and copy the folder into plugins unchanged. A plugin that edits its copy forks the code that serves every other JezPress plugin on the same site. Each rule below replaced something that broke live sites.

- **Fail-open. No feature may depend on the licence.** Plugins used `is_valid()` to switch features off, so a lapsed key, a failed check or a rekey in the wrong order broke live sites (#3). `JPWCF_License::is_valid()` now always returns true and is deprecated. The licence state decides two things: what the admin is told, and whether the *server* hands out new versions. Notices say "updates are paused", never "features disabled". For display, use `get_status()` / `has_update_access()`.
- **One key per site, set by `wp jezpress-license set <key>`** (or the License tab, which does the same). It is stored plainly in `jezpress_licensing_site_key` (autoloaded, because the Manager status reads it on every request). It is not XOR'd or signed: local state unlocks nothing, so there is nothing to protect, and dropping the signature removes the failure class where a mismatch destroyed a key. Never push a key by writing an option directly (the fixture walkthrough in `.claude/licensing-retrofit.md` does, on staging, for a test key only).
- **The pre-library `jzwb_lic_<md5(slug)[0..8]>` row is read, never written or deleted** by the library (the plugin's own `uninstall.php` removes its own row, as it always did). It is the fallback key, which keeps a plugin updating on its staff key from the moment it ships the library. Only `wp jezpress-license forget-staff-keys` removes it, and that command refuses while `wp jezpress-license audit` lists any licensed plugin on the site that is not on the library (the Phase 4 order rule).
- **Read the server's real replies.** A success nests the licence (`{"valid": true, "license": {"status", "expires_at"}}`). Refusals are flat, and an expired key is `expired_license` **with no date**. `Api::parse_licence_reply()` reads the nested object first and falls back to top-level fields. It stores a missing expiry as "no expiry", never "lifetime" (#2), and treats a 200 carrying no answer as an outage. The fixture copies the real shapes (`updater-contract.md`); never test against invented ones.
- **A key is saved only after the server accepts it.** `set_site_key()` activates first and saves second, so a typo or an outage leaves the working key in place, and an outage is reported as one. A site key re-activates by itself once after an http→https or `www` move, never after a change of host (a clone).
- **Licence identity is the stored `home` option, never `home_url()`.** `home_url()` is filtered and varies per request on multi-domain installs (Birch Creative's August wipe). Every request goes through `Library::site_url()`, which keeps the stored scheme. It is filterable via `jezpress_licensing_site_url`, replacing the old per-plugin `jpwcf_canonical_site_url`.
- **Current routes, unchanged.** `GET /api/v1/update` carries the key as the `license_key` query parameter, never a header. They deliver the library's own release, so they stay as they are until the fleet has updated (`.claude/updater-contract.md`).
- **The download URL carries the key, and WordPress caches it.** `Client::refresh_package()` fetches a fresh URL on `upgrader_package_options`, so a key changed since the last check is the one used to download. Do not remove it.
- **Never release an activation from a subfolder install.** The server keys activations on scheme and host only, so a release from `example.com/staging` frees production's activation. `Library::release_is_safe()` guards every release ("Remove key", `deactivate()`, `clear`, `forget-staff-keys`, replacing a key). A release the server does not confirm leaves the local key in place.
- **No blocking call on a visitor's request.** Remote checks run on the daily cron, from WP-CLI, on a "Check now" / "Check for updates" click, or when an admin opens the License tab and the state is over 12 hours old. Never on the front end or on `admin-ajax.php`. If the server cannot be reached, the last known state stands for 30 days, then reads "unknown". Features run regardless.

`python3 .claude/scripts/licensing_test.py` proves all of the above against a fixture update server in WordPress Playground. Run it after any change to the library.

### License Issues

1. Verify API URL is correct (`https://updates.jezpress.com`)
2. Check license key format
3. Verify the site URL matches the registered domain — compare `get_option( 'home' )` against the `site_url` recorded for the activation, remembering the server distinguishes scheme and `www`
4. `wp jezpress-license status` shows each plugin's key source (site / legacy / none), status, expiry and last server message, without a network call; `wp jezpress-license check` re-checks now
5. Wrong key on a site? `wp jezpress-license set <key>`. It keeps the old key unless the server accepts the new one for at least one plugin
6. Per-plugin state is in the `jezpress_lic_state_<slug>` option; the site key is in `jezpress_licensing_site_key`

### Update Issues

1. Check transient cache: `jezpress_lic_upd_<slug>` (clear with "Check for updates")
2. Verify plugin slug matches JezPress
3. `wp jezpress-license status`: the key the updater sends is the one in the `key` column
4. Enable WP_DEBUG_LOG: refusals log as `[JezPress Licensing] <slug>: update check refused: <error>`

## References

- **JezPress Manager:** https://github.com/JezwebTeam/jezpress-manager
- **JezPress Woo Mailchimp:** https://github.com/JezwebTeam/jezpress-woo-mailchimp
- **JezPress Admin:** https://admin.jezpress.com
- **JezPress CLI:** `npm install -g @jezweb/jezpress-cli`
- **Support:** jez@jezweb.net
