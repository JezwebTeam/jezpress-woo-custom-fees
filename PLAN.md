# PLAN.md — JezPress Woo Custom Fees

**Slug:** `jezpress-woo-custom-fees` · **Prefixes:** fn `jpwcf_` / class `JPWCF_` / const `JPWCF_` · **Namespace:** `JezPress\WooCustomFees`
**Status:** Phases 1–3 code complete, audits pending — created 2026-12-13.

> Dev-only file. Excluded from the release ZIP (`-x "*PLAN.md"`). Mirrors `.claude/build-playbook.md`; tick items as each phase passes its audit gate.

## The single thing it does
Adds customs and import fees to the WooCommerce cart, checkout and order, calculated per product from the shipping destination, the product's country of origin, its category and its HS code. It is a JezPress rebuild of WooCommerce's **Customs Fees for WooCommerce** 1.3.5 (`customs-fees-for-woocommerce`, prefix `cfwc`) and must be a drop-in replacement: a store that switches plugins sees the same fees, the same fee line, the same admin screen in the same place, and keeps every rule, setting and product value.

## Confirmed decisions (locked)
1. **Same customer-facing output.** The cart/order fee is one line named exactly `Customs & Import Fees` (Xero and ShipStation on LH Agenda read order fee lines by name), with the same per-rule breakdown, the same label format (`Label (10%) x 2`) and the same email/order-received boxes. Breakdown markup carries the legacy `cfwc-*` classes next to ours so theme CSS that targets them keeps working.
2. **Same admin location.** The rule editor stays at WooCommerce → Settings → Tax → *Customs & Import Fees* (`tab=tax&section=customs`), so staff bookmarks and habits survive. The JezPress page (under JezPress Manager) carries Overview (status + import tools), Documentation and License tabs.
3. **Same rule schema.** Rules keep the old field names (`from_country`, `to_country`, `match_type`, `category_ids`, `hs_code_pattern`, `priority`, `stacking_mode`, `rule_id`, `valuation_method`, `base_includes`, ...). Legacy `country`/`origin_country` are folded into `to_country`/`from_country` with the old precedence (`from_country ?? origin_country`), so imported rules match identically. The calculator, matcher, stacking, specificity sort and compound `base_includes` resolution are ported behaviour-for-behaviour.
4. **Own storage, imported once.** `jpwcf_settings` (single array option, sanitiser clamps every key) + `jpwcf_rules` (rule list). Product meta `_jpwcf_hs_code` / `_jpwcf_country_of_origin`. Order meta `_jpwcf_fees_breakdown`, fee-item meta `_jpwcf_breakdown`.
5. **Import is a copy, never a move.** On activation, if the old plugin's data exists and ours has never been imported: copy options + rules, copy product meta in chunks (SELECT, then multi-row INSERT; lowest meta_id per post; only for posts that lack our key unless overwriting), record a `jpwcf_migration` receipt. Legacy rows are never modified or deleted, so switching back is always possible. Re-import is an explicit, nonce'd button on the Overview tab. When the old plugin is still active at activation it was the live one, so the import overwrites (rules, settings and product meta).
6. **Reads fall back to legacy data.** Product HS code/origin fall back to `_cfwc_*` when our key does not exist at all (a key saved empty is authoritative). Order breakdown falls back to `_cfwc_fees_breakdown` / `_cfwc_breakdown`, so the 1,718 historical LH Agenda orders keep their breakdown with no order migration.
7. **Never both at once.** Activating ours deactivates `customs-fees-for-woocommerce` in the same request (filter `jpwcf_auto_deactivate_legacy`, default true) after the import. If the old plugin is active anyway (reactivated later), ours goes passive: no fee, no settings section, no product fields — only an admin notice — so a cart can never be charged twice.
8. **Dead code in the original is not ported:** `CFWC_Ajax` and `CFWC_Blocks` (never loaded), the unreachable "general import rule" fallback loop, the tooltip JS (its `cfwc_params` was never localised), the `cron_schedules` filter. Quick edit is populated from hidden inline data instead of an AJAX round trip.
9. **Free plugin semantics for features.** Licence gates updates only (template's fail-open shared library).

## Build phases (playbook-aligned)
- [x] **Phase 0 — Plan & scope.** Naming locked. Old plugin studied end to end; LH Agenda live config read (3 rules, default origin custom CN, 338 origin + 75 HS rows, 1,718 orders with `_cfwc_fees_breakdown`, HPOS off). *(no audit)*
- [x] **Phase 1 — Scaffold.** Template copied from GitHub `JezwebTeam/wp-plugin-template@71f6891`, placeholders substituted (0 leftovers), `.claude/scripts/*` byte-identical, CLAUDE.md + PLAN.md + `.claude/LEDGER.md`. *(full audit — layer 1)* Phases 1-3 audited together: Codex R1-R5 + layer-2 reviewer (PASS WITH FIXES, all fixed) + Codex verification passes; harness 2,016 rows / 2,016 carts 0 mismatches, 38 import checks; smoke PASS 8.1 + 8.3.
- [x] **Phase 2 — Settings + admin.** `JPWCF_Settings` (defaults, sanitisers, rule normaliser), JezPress admin page (Overview/Documentation/License), WC Tax → Customs section (render + save), presets + AJAX apply, legacy import. *(full audit)*
- [x] **Phase 3 — Core feature.** Matcher, calculator, cart fee, order persistence, front-end/email/admin display, product fields (simple, variation, quick/bulk edit, CSV). *(full audit)*
- [ ] **Phase 4 — Licence + Updater.** Shared library untouched; adapter wired; licensing_test.py; keyless probes. *(full audit + live test at release)* Audited (see Phase 5); licensing_test 144/144 on 8.1 + 8.3. Open: live curl with a real key.
- [x] **Phase 5 — Release infra.** release.yml + readme.txt + .pot + uninstall.php. *(full audit)* 2026-12-14: phases 4+5 audited together by jezpress-code-reviewer (opus): PASS; M-1 uninstall now keeps every option when `jpwcf_/cfwc_uninstall_remove_data` is false, M-2 .pot regenerated (398 strings), L-2 plugin-list Settings link points at Overview while paused. L-1 (License tab unreachable without WooCommerce on WP < 6.5) left: WooCommerce is required.
- [x] **Staging test on LH Agenda staging** (`d8p3qzs7ck-staging.wpdns.site`): switch plugins, compare fees on the same carts.
  - 2026-12-14: installed by Abner; fees match (build token to confirm: round-5 build is `c589406e`). Read-only checks (Rocket staging id 356086): old plugin 1.3.5 inactive, ours active, WooCommerce 11.3.1; receipt 3 rules / 78 HS / 333 origins = old meta counts exactly; no lock or refresh left. Still to confirm by hand: a pre-switch order's breakdown (e.g. #65585; 1,495 fee items carry `_cfwc_breakdown`), classic + block checkout.
- [x] **Phase 6 — First release (1.0.0).** Pre-release audit; `/release`. *(pre-release audit)* Shipped 2026-12-15: codex x6, fable x2, smoke pass, staging pass, release verifier PASS (keyed update check skipped - no key). Bundle trimmed.
  - Before the bump: regenerate `languages/jezpress-woo-custom-fees.pot` (`wp i18n make-pot . languages/jezpress-woo-custom-fees.pot --exclude=ref,.playwright-mcp,.claude,includes/jezpress-licensing`) - `/release` bumps its version line but never rebuilds the strings, and release.yml checks only the version.
- [ ] **Phase 7 — First deployment.** LH Agenda live; Known deployments row. *(no audit)*

## Data footprint

| Kind | Name | Created by | Cleaned by `uninstall.php` |
|---|---|---|---|
| option | `jpwcf_settings` | Phase 2 settings | ✅ |
| option | `jpwcf_rules` | Phase 2 settings | ✅ |
| option | `jpwcf_version` | bootstrap | ✅ |
| option | `jpwcf_migration` | legacy import receipt | ✅ |
| option | `jpwcf_dismissed_notices` | notice dismissals | ✅ |
| option | `jpwcf_activated_at` | fresh-install activation (setup notice) | ✅ |
| transient | `jpwcf_rules_dependency_error` | rule save (cycle notice) | ✅ LIKE sweep |
| transient | `jpwcf_products_with_origin` | setup-status count cache | ✅ LIKE sweep |
| postmeta | `_jpwcf_hs_code`, `_jpwcf_country_of_origin` | product edit / import | ✅ removed (as the old plugin did) unless `jpwcf_uninstall_remove_data` returns false |
| order meta | `_jpwcf_fees_breakdown`, fee item `_jpwcf_breakdown` | checkout | never (order history) |
| session | `jpwcf_fees_breakdown` | cart calculation | WC session expiry |
| option | `jzwb_lic_<md5(slug)[0..8]>` | licence (pre-1.1 key) | ✅ |
| transient | `jezpress_lic_upd_<slug>` | shared library | ✅ |
| option | `jezpress_lic_state_<slug>` | shared library | ✅ |
| option | `jezpress_licensing_site_key` | shared by all JezPress plugins | ❌ deliberately kept |
| transient | `jezweb_license_message_jezpress-woo-custom-fees` | licence notices | ✅ |
| cron | `jpwcf_license_check` | pre-1.1 licence | ✅ |
| table | *none* | — | — |

## Acceptance criteria

| # | Criterion | Verified by |
|---|---|---|
| 1 | After switching on LH Agenda staging, the same cart (US address, CN-origin product in a ruled category) shows the same fee label and amount as the old plugin did | staging: screenshot before/after on identical carts |
| 2 | The import copies all 3 rules (ids, categories, rates), the 4 global settings, and every `_cfwc_*` product value; legacy rows are untouched | WP-CLI `option get jpwcf_rules`, meta counts before/after |
| 3 | Old orders still show the per-rule breakdown in My Account, admin order meta box and emails | staging: open a pre-switch order |
| 4 | With both plugins active, exactly one fee line is charged | staging: reactivate old plugin, check cart |
| 5 | Rule editor save → reload round-trips every field; a crafted POST cannot store an unknown enum, a bad country code or HTML in a label | staging + reviewer |
| 6 | Classic and block cart/checkout both charge the fee and the order keeps the breakdown | staging: both checkouts |
| 7 | Deactivate → reactivate does not re-import over edited rules | staging: edit a rule, toggle plugin |

## Open items / to confirm
- ~~`Tested up to: 7.1`~~ confirmed 2026-12-13: LH Agenda production runs WP 7.1.5, WooCommerce 11.3.2, Customs Fees for WooCommerce 1.3.5 (the ported version; 1.4.0 exists on WooCommerce.com but is not installed - re-check the old plugin's version on staging before switching).
- LH Agenda's 3 rules are editor-saved (rule_id present, `from_country`/`to_country` set), so no `legacy_spec` is stored for them. The site runs Object Cache Pro: the import's `wp_cache_delete_multiple` on postmeta is what keeps product reads fresh.
- GitHub repo `JezwebTeam/jezpress-woo-custom-fees` + JezPress registration happen at release time.

## Audit-gate note
`jezpress-code-reviewer` is not registered in this session (the repo's `.claude/agents/` arrived after session start), so layer 2 runs as a general-purpose agent briefed with that agent file, on Opus, per the dispatch-preference fallback.
