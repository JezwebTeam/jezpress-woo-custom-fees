# PLAN.md — JezPress Woo Custom Fees

**Slug:** `jezpress-woo-custom-fees` · **Prefixes:** fn `{prefix}_` / class `JPWCF_` / const `JPWCF_` · **Namespace:** `JezPress\WooCustomFees`
**Status:** Phase 1 (scaffold) — created <YYYY-MM-DD>.

> Dev-only file. Excluded from the release ZIP (`-x "*PLAN.md"`). Mirrors `.claude/build-playbook.md`; tick items as each phase passes its audit gate.

## The single thing it does
<one paragraph — the one job; resist scope creep>

## Confirmed decisions (locked)
1. <decision + why; rejected alternatives>
2. ...

## Build phases (playbook-aligned)
- [ ] **Phase 0 — Plan & scope.** Naming locked. GitHub repo under JezwebTeam org. *(no audit)*
- [ ] **Phase 1 — Scaffold.** Template copied, placeholders substituted (verify 0 leftovers), files renamed, CLAUDE.md + PLAN.md + `.claude/LEDGER.md` (seeded from `LEDGER.template.md`) written, 18-point pass. *(full audit)*
- [ ] **Phase 2 — Settings + admin.** *(full audit)*
- [ ] **Phase 3 — Core feature.** *(full audit)*
- [ ] **Phase 4 — Licence + Updater.** URL-param licence; live curl test. *(full audit + live test)*
- [ ] **Phase 5 — Release infra.** release.yml + readme.txt + .pot + uninstall.php. *(full audit)*
- [ ] **Phase 6 — First release (1.0.0).** Pre-release audit; tag → workflow → upload → changelog → dashboard patches. *(pre-release audit)*
- [ ] **Phase 7 — First deployment.** Known deployments row; ERPNext issues. *(no audit)*

## Data footprint
Every option / transient / cron event / table this plugin creates. Fill it in **as you add each one** (Phases 2–3), not at the end — this table is what Phase 5 checks `uninstall.php` against, so a missing row becomes an orphaned row in `wp_options` that nothing will ever surface. Rows below ship pre-wired by the template; add yours under each kind.

| Kind | Name | Created by | Cleaned by `uninstall.php` |
|---|---|---|---|
| option | `{prefix}_settings` | Phase 2 admin | ⬜ **add to `$options`** |
| option | `{prefix}_license_key` | activation defaults | ✅ `$options` |
| option | `{prefix}_license_data` | activation defaults | ✅ `$options` |
| option | `jzwb_lic_<md5(slug)[0..8]>` | licence singleton | ✅ hashed-option block |
| transient | `jezpress_lic_upd_<slug>` | updater cache (shared library) | ✅ explicit delete in uninstall.php |
| option | `jezpress_lic_state_<slug>` | licence state (shared library) | ✅ explicit delete in uninstall.php |
| option | `jezpress_licensing_site_key` | the site's one key, shared by every JezPress plugin | ❌ deliberately kept - not this plugin's |
| transient | `jezweb_license_message_jezpress-woo-custom-fees` | licence admin notices | ✅ explicit `delete_transient` |
| cron | `{prefix}_license_check` (daily) | licence singleton | ✅ unschedule block |
| table | *none* | — | — |

> Custom tables: avoid unless genuinely required. If one is unavoidable — `dbDelta()` + a `{prefix}_db_version` option + an explicit `DROP TABLE` in `uninstall.php`, and add both rows here.
>
> Watch the naming rule: the LIKE sweep only catches transients prefixed `{prefix}_`. Anything named otherwise (like the shared `jezweb_license_message_*`) needs its own explicit delete.

## Acceptance criteria
5–8 statements that are true when this plugin is done, each with *how it gets checked*. These are **functional** criteria — the Phase 6 pre-release audit is a code review and will not verify behaviour, so these become the feature-specific rows of the `## Testing Checklist` in `CLAUDE.md` (which is otherwise generic).

| # | Criterion | Verified by |
|---|---|---|
| 1 | <observable behaviour, stated so it can only be true or false> | <staging click-through / `curl` / WP-CLI / MCP `wp_get_option`> |
| 2 | Settings persist across save + reload; every key clamped by the sanitiser | staging: save, reload, inspect `{prefix}_settings` |
| 3 | Deactivate → reactivate leaves no duplicate cron or orphaned option | `wp_next_scheduled` + options diff |

> Bias these toward the failures that produce **no error message** — those are the ones no audit gate catches. Anything that throws a PHP warning or a 500 will be found anyway.

## Open items / to confirm
- <...>

## Audit-gate note
<record any deferred/manual audits and why>
