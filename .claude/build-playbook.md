# JezPress plugin build playbook (7 phases)

Follow these phases **in order** when scaffolding/building a JezPress plugin. Each phase has an audit gate. Don't reorder; don't skip the audits. This sequences *when* to do things — `scaffold-standard.md` is *how*.

## Phase 0 — Plan & scope *(no audit)*
- Define the **single thing** the plugin does. Resist scope creep.
- Pick: slug (`jezpress-<thing>`), fn prefix (`<x>_`), class/const prefix (`<X>_`), namespace segment.
- Create the GitHub repo **under the JezwebTeam org** (not a personal account). Actions auto-enable.

## Phase 1 — Scaffold *(full phase-end audit)*
- Start from `wp-plugin-template` (clone or copy the local working copy). Drop the template `.git/` before `git init`, and delete `QUICKSTART.md` (template-only; the exact rename + placeholder commands are in it - use them).
- Bootstrap, licence, updater, admin, HPOS, security baseline, uninstall, manager registration are pre-wired — do NOT rebuild these. The licence and updater are the shared library in `includes/jezpress-licensing/`: never edit it inside a plugin.
- Substitute placeholders: `JezPress Woo Custom Fees` `jezpress-woo-custom-fees` `WooCustomFees` `jpwcf` `JPWCF` `JPWCF` `Adds customs and import fees to WooCommerce orders based on destination country, product origin, category and HS code.` `adds customs and import fees to WooCommerce carts and orders, calculated per product from the shipping destination, the product's country of origin, its category and its HS code.`. Rename files first, then content-replace. Verify zero leftover `{[A-Z_]*}` tokens (case-sensitive).
- Write the plugin's own `CLAUDE.md`, a repo-root `PLAN.md` (see `PLAN.template.md`), and seed `.claude/LEDGER.md` from `LEDGER.template.md` (empty rows until the first release).
- Run the 18-point checklist (`scaffold-standard.md`) as a verification pass.

## Phase 2 — Settings + admin *(full audit)*
- `<X>_Admin` with a single `<x>_settings` option + one sanitiser that clamps every key (allowlists for enums as `const`s).
- Tabs: General / Documentation / License.

## Phase 3 — Core feature *(full audit)*
- The thing the plugin does. AJAX pattern: `check_ajax_referer` FIRST → ownership/capability validation → `wp_unslash` + sanitize every superglobal → escape on output.
- Templates via `<x>_get_template()` (child → parent → plugin).

## Phase 4 — Licence + Updater *(full audit + live `curl` test)*
- Pre-wired: `<X>_License` adapter over the shared library. Nothing to build, only to verify. **No feature may depend on the licence** (fail-open; never call `is_valid()` to gate anything).
- Run `python3 .claude/scripts/licensing_test.py` (fixture server, PHP 8.1 + 8.3).
- **CRITICAL:** `license_key` as a **URL query param**, NOT a Bearer header — see `updater-contract.md`.
- Live-verify against `updates.jezpress.com` with a real key before declaring done (silent-fail risk otherwise).

## Phase 5 — Release infrastructure *(full audit)*
- `.github/workflows/release.yml` **ships in this template** - it is the canonical copy. Substitute the placeholders; do NOT write one from scratch, and do NOT copy one out of another plugin repo (that is how two "canonical" copies drifted five weeks apart, the older one missing a changelog-extraction fix). Its header comment carries a security invariant about never interpolating `${{ }}` into a `run:` block - keep it.
- `.github/workflows/lint.yml` **ships in this template** too: `php -l` on every tracked PHP file, on every push, on PHP 8.1 + 8.3. No placeholders. Keep its first matrix entry equal to `Requires PHP`. It skips the template repo itself (unscaffolded placeholders are not valid PHP) and runs in every plugin made from it - the first push after scaffolding should show `Linted N PHP files` with N > 0.
- Write `readme.txt` (Stable tag + all sections), `languages/<slug>.pot`, `uninstall.php` (remove all options/transients/licence/cron + any custom tables).
- Generate `README.md` from it: `python3 .claude/scripts/readme_to_md.py`. It is the GitHub-facing replica (badges, Markdown headings) and is never edited by hand; `readme.txt` stays the source of truth. `release.yml` excludes it from the ZIP, and `lint.yml`'s `readme-sync` job fails if the two drift.
- Set **no** repo secrets. `release.yml` only builds the ZIP and the GitHub release; the JezPress upload and the Google Chat card are the `/release` skill's (removed from CI 2026-09-25 - a CI `JEZPRESS_TOKEN` expires within ~30 days and turns every later run red).

## Phase 6 — First release *(pre-release audit MANDATORY)*
- Run the pre-release audit loop FIRST (non-negotiable gate): layer 1 Codex (`.claude/scripts/codex_review.sh`) until clean, then the final `jezpress-code-reviewer` (Fable); apply Critical/High; a second Fable round only for a material fix, never a third (`audit-guide.md` → *Round budget*). Then the runtime smoke test (`python3 .claude/scripts/smoke_test.py`) must PASS, then the staging compatibility check on a build Abner installs by hand (`staging_check.py`, `/release` step 1d).
- Then bump `1.0.0` across: plugin header `Version:`, `<PREFIX>_VERSION`, `readme.txt` `Stable tag:`, `.pot`, CLAUDE.md.
- Tag → push → watch the workflow → upload → per-version changelog + dashboard tab patches (raw API) → **`jezpress-release-verifier` gate** → Google Chat only on PASS — all orchestrated by the **`/release` skill** (`.claude/skills/release/`). On a first release the verifier is what catches the server defaults (`requires_license: true`, per-version `requires_php`, shadowed `tested_wp`).
- **Append a row to `.claude/LEDGER.md`** (newest first): version, date, audit verdict, one-line summary, JezPress + dashboard status. Do this every release, not just 1.0.0.
- **Trim to the shipped-plugin bundle** after 1.0.0 is verified: delete `.claude/build-playbook.md`, `.claude/PLAN.template.md`, `.claude/LEDGER.template.md`, and in `CLAUDE.md` replace the two build `@import` lines with `@.claude/LEDGER.md` (`.claude/README.md` → *Shipped-plugin bundle*). Keep `scaffold-standard.md`: the reviewers read it.

## Phase 7 — First deployment *(no audit)*
- Add a `## Known deployments` row to CLAUDE.md (prod URL, contact, owner, settings, quirks).
- File bugs as ERPNext issues with `client_management: <domain>`.

## Audit gates
| Phase | Audit |
|---|---|
| 0 Plan | — |
| 1 Scaffold | Full (architecture) |
| 2 Settings | Full (persistence) |
| 3 Core | Full (attack surface) |
| 4 Licence+Updater | Full + live curl |
| 5 Release infra | Full (pipeline) |
| 6 First release | **Pre-release (mandatory)** |
| 7 Onboarding | — |

Audits = two layers (`audit-guide.md`): Codex GPT-6.1 Sol via `.claude/scripts/codex_review.sh` (loops until clean; costs no Claude tokens), then the final `jezpress-code-reviewer` subagent (read-only, CRITICAL/HIGH/MEDIUM/LOW with file:line) - **one round per phase, dispatched with `model: "opus"`** (Opus 5.5; the release audit in Phase 6 is the round that runs on Fable); its Critical/High fixes are verified by a Codex pass, and the release audit re-reads everything. Low-risk phases may stop after layer 1 - say so. Consider `/clear` once a phase-end audit passes: `PLAN.md`, `LEDGER.md` and CLAUDE.md carry the state, the audit transcripts do not need to. Phases 2-3 (settings, admin pages, hooks, front-end output) and every release also run the runtime smoke test (`audit-guide.md` → *Runtime smoke test*). If subagents are unavailable, do a manual self-review and **say so explicitly**.
