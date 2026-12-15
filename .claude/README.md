# `.claude/` — Reusable JezPress plugin knowledge bundle

This folder is **portable, committed, repo-safe** knowledge that Claude Code auto-loads when you open the project (via the `@import` lines in the repo-root `CLAUDE.md`). Copy this whole folder into any JezPress plugin to reuse the standards.

## What's here

| File | Purpose |
|---|---|
| `build-playbook.md` | *Build only.* The ordered 7-phase sequence for building a JezPress plugin end-to-end. Start here. |
| `scaffold-standard.md` | 18-point acceptance checklist + canonical-source pointers. Auto-loaded during a build; in a shipped plugin it stays on disk because both audit layers check code against it. |
| `updater-contract.md` | The licence/updater HTTP contract (the counter-intuitive `license_key`-in-URL rule). |
| `audit-guide.md` | How to run the phase-end / pre-release audit gates. |
| `PLAN.template.md` | *Build only.* Skeleton for the repo-root `PLAN.md` (the live phase checklist for a build). |
| `LEDGER.template.md` | *Build only.* Skeleton for `.claude/LEDGER.md` — the per-plugin, append-only release + audit log (one row per shipped version). |
| `skills/release/SKILL.md` | The `/release X.Y.Z` skill — the full release pipeline (two-layer audit loop → runtime smoke test → staging check → bump → tag → push → upload → changelog → dashboard tabs → release-verifier gate → LEDGER → Google Chat). Self-contained; uses `jezpress-woo-custom-fees`/`JPWCF`/`JezPress Woo Custom Fees` placeholders. |
| `codex-review-prompt.md` | Standing instructions for the **layer-1** reviewer (OpenAI Codex, GPT-6.1 Sol). Read by `scripts/codex_review.sh`. |
| `scripts/codex_review.sh` | Runs the layer-1 review: Codex in a read-only sandbox over a diff range plus a brief, writes the report. `.claude/scripts/codex_review.sh --range vPREV..HEAD --brief <file> --out <file>`. Exit 2 = usage error (bad range or `--out`), 3 = Codex not installed or logged in, 4 = Codex run failed. |
| `scripts/smoke_test.py` | **Runtime smoke test** (third layer): runs the plugin in a throwaway WordPress Playground at `Requires PHP` + 8.3, with WooCommerce / Gravity Forms (local copy) loaded only for real add-ons - activate, every admin page, REST, front end (WooCommerce shop/cart/checkout), deactivate, reactivate, uninstall - and fails on 5xx, critical-error pages or plugin fatals/warnings. Needs `npm install -g @wp-playground/cli`. `python3 .claude/scripts/smoke_test.py`; `--self-test` proves it catches errors. |
| `licensing-retrofit.md` | Moving an existing plugin onto the shared licensing library (wp-plugin-template#1/#3): the steps, the per-plugin "feature keeps working" proof, and the `wp jezpress-license` order for keying a site. |
| `scripts/licensing_test.py` | **Licensing contract test**: runs the plugin in WordPress Playground against a fixture update server (no network, no real keys) and checks the library's contract - fail-open, one site key via WP-CLI, stored `home` as identity, nested-reply expiry, URL-param carrier, fresh download URL at install time, no release from a subfolder install, legacy staff-key fallback, offline grace, the audit gate. Scaffolds a throwaway copy when run in the template. `python3 .claude/scripts/licensing_test.py`. |
| `scripts/licensing-fixture.php` / `licensing-cases.php` | The fixture server (a mu-plugin answering `updates.jezpress.com` in-process) and the test cases `licensing_test.py` runs. Never ship either. |
| `scripts/staging_check.py` | **Staging compatibility check** (fourth layer, `/release` step 1d): `build` makes the test ZIP (release file list + build-marker token) for Abner to install on staging by hand; `check` proves that build is live, crawls staging read-only as admin and reads only this plugin's debug-log entries through the helper mu-plugin. |
| `scripts/staging-sentinel.php` | The admin-only helper mu-plugin installed on staging as `wp-content/mu-plugins/jezsmoke-sentinel.php`: writes run markers to the debug log and returns the filtered log slice. Source of truth for what is on staging. |
| `agents/jezpress-code-reviewer.md` | The **final (layer-2)** senior WP code reviewer (Claude Fable, auto-discovered): reviews blind, rules on every layer-1 finding, gives the gating verdict. |
| `agents/jezpress-release-verifier.md` | Read-only post-upload gate (Sonnet) run at `/release` step 10: reads back the server record, every version, the dashboard tabs and the live updater, checks the ZIP, and holds the Chat announcement on any FAIL. Generic - identical in every plugin. |
| `scripts/verify_release.py` | The deterministic checks the verifier runs. Generic: slug = repo folder name; the expected ZIP file list comes from `release.yml`'s rsync excludes (or `git archive` when there is no `release.yml`). Usable by hand: `python3 .claude/scripts/verify_release.py --version X.Y.Z --prev PREV --zip <zip>`. |
| `scripts/readme_to_md.py` | Generates the repo-root `README.md` (GitHub replica, with badges) from `readme.txt`, the source of truth. `--check` exits 1 when they drift - run by `lint.yml`'s `readme-sync` job. Never edit `README.md` by hand. |

> **No permission settings in this bundle** (standard since 2026-12-04). `settings.json` and `settings.local.json` are both git-ignored and never copied: permissions are per person, so each developer keeps them in their own `~/.claude/settings.json`. Without an allowlist there, `/release` asks before push, tag, GitHub release and upload.
>
> `LEDGER.md` (if present) is a **per-plugin instance**, not part of the bundle — when copying `.claude/` into a new plugin, re-seed it from `LEDGER.template.md`, don't carry the old plugin's ledger over.

## How to reuse in a new plugin

1. Copy this `.claude/` folder into the new plugin repo.
2. Add the `@import` block (see repo-root `CLAUDE.md`) so the docs auto-load.
3. Copy `PLAN.template.md` → repo-root `PLAN.md` and fill it in.
4. Copy `LEDGER.template.md` → `.claude/LEDGER.md` and substitute `JezPress Woo Custom Fees` / `jezpress-woo-custom-fees`. Leave the rows empty until the first release.
5. After the first release (build-playbook Phase 6), trim to the shipped-plugin bundle below.

## Shipped-plugin bundle (existing plugins and bundle refreshes)

A plugin that has shipped carries everything in this folder **except** the three *Build only* files: `build-playbook.md`, `PLAN.template.md`, `LEDGER.template.md`. Its `CLAUDE.md` auto-loads only `@.claude/LEDGER.md`; `scaffold-standard.md` stays on disk, unloaded, for the reviewers. When refreshing an existing plugin's bundle from this template, copy the rest, keep the plugin's own `LEDGER.md` (seed one from the template only if it has none), and leave `.claude/scripts/*` byte-identical to the template.

## Hard rule: NO SECRETS in this folder

These repos are public on GitHub. **Never** put licence keys, the Google Chat webhook URL, or any credential here. Secrets stay in the machine-local, git-ignored `~/.claude/memory/` and are sourced at run time only. This bundle is the *non-secret* half of the standards.

> Source of truth: these are repo-local copies of the JezPress standards. The authoritative originals live in `~/.claude/memory/` (user-level) and the `wp-plugin-template` repo. Keep this bundle in sync when the standards evolve.
