---
name: release
description: Run the full JezPress release pipeline for this plugin (jezpress-woo-custom-fees) end to end — automatic two-layer pre-release audit loop (Codex GPT-6.1 Sol layer 1, then jezpress-code-reviewer on Fable as the final reviewer, then a runtime smoke test in WordPress Playground, then a staging compatibility check on a build Abner installs by hand, before the bump), version bump, commit, tag, push, GitHub release workflow, JezPress upload, per-version changelog, dashboard Description/Changelog tab patches, a read-only release-verifier gate (jezpress-release-verifier: server record, every version, dashboard tabs, live updater both directions, ZIP contents), LEDGER append, and an auto-posted Google Chat announcement held until the verifier passes (threaded one-parent-per-day). Use when the user says "release X.Y.Z", "ship X.Y.Z", or "roll X.Y.Z". Pass the target version (and optionally a one-line summary) as the argument.
argument-hint: X.Y.Z [one-line changelog summary]
---

# Release pipeline — jezpress-woo-custom-fees

Target version: **$ARGUMENTS** (first token = `X.Y.Z`; remainder, if any, = changelog hint).

Run these in order. This skill runs in the main session, so you keep full context. `git push`, `gh release`, `jezpress` upload and the Google Chat announcement **auto-send, no prompt** (policy 2026-06-17) - the announcement only after the step-10 verifier returns PASS. The `ask`-gated steps (`curl`/`wget`, `gh repo`, destructive git) prompt for approval; that's intended.

**Drive it end to end without asking for go-aheads.** The gates run automatically: the Codex layer-1 review and then `jezpress-code-reviewer` at step 1, the runtime smoke test at step 1c, the staging check at step 1d (after Abner installs the test build), `jezpress-release-verifier` at step 10. Stop and ask Abner **only** at these points:

| Stop | Step |
|---|---|
| `jezpress whoami` fails (only an interactive `jezpress login` fixes it) | 0 |
| Codex still has an open CRITICAL/HIGH after round 4, or layer 2's round 2 raises a NEW CRITICAL/HIGH that round 1 did not (never run a layer-2 round 3 unasked) | 1 |
| Smoke test still FAILs after 3 fix attempts, or exits 3 and `--extra-plugin` cannot fix it | 1c |
| Staging test ZIP is built: ask Abner to install it on staging (always - he installs by hand) | 1d |
| Staging check still FAILs after a fix, or keeps exiting 3 | 1d |
| A finding is a product trade-off, not a code defect (the fix changes behaviour customers rely on) | 1 |
| The plugin has `requires_license: true`: ask for a licence key + its exact activated `site_url` | 10 |
| Verifier FAIL that its fix table says cannot be self-fixed (`owner_email`, a leaked ZIP, a self-update to the installed version, a licensed plugin serving unlicensed) | 10 |

Everything else - fixes, re-audits, push, tag, upload, PATCHes, ledger, announcement - proceeds on its own.

Facts for this plugin:
- Slug: `jezpress-woo-custom-fees` · GitHub: `JezwebTeam/jezpress-woo-custom-fees` · Version const: `JPWCF_VERSION`
- Token: `~/.jezpress-token` (Bearer, never commit)
- **Licence keys are not stored on disk** (policy 2026-08-26). When one is needed, ask Abner for the key and its exact activated `site_url`.
- Audit details: `.claude/audit-guide.md`. Google Chat card recipe: the `## Google Chat Notifications` section in this plugin's `CLAUDE.md`.

## 0. Environment preflight — do this FIRST, it saves a half-finished release

Use `python3`, never `python` (macOS has no `python` binary). Check the JezPress CLI is still authenticated before touching anything. Only an interactive `jezpress login` refreshes the token; the MCP stays authenticated but **cannot upload ZIPs**, so a stale token strands the release between the git push and the publish:

```bash
jezpress whoami || echo "RUN 'jezpress login' BEFORE CONTINUING"
```

**Shared licensing library gate.** `includes/jezpress-licensing/` must be byte-identical to the library on wp-plugin-template's `origin/main`. Compare against the fetched remote, not the clone's working tree (it may be dirty or behind). **Any output stops the release** before the audit and the bump. (In wp-plugin-template itself this is the source: skip the step.)

```bash
TPL="${JEZPRESS_TEMPLATE_DIR:-$HOME/Projects/JEZWEB/wp-plugin-template}"
git -C "$TPL" fetch -q origin main || echo "STOP: cannot fetch wp-plugin-template"
rm -rf <scratch>/tpl-lib && mkdir -p <scratch>/tpl-lib
git -C "$TPL" archive origin/main includes/jezpress-licensing | tar -x -C <scratch>/tpl-lib
diff -rq <scratch>/tpl-lib/includes/jezpress-licensing includes/jezpress-licensing
```

Never edit the copy here to make the diff pass. If the template's library moved on, copy it again unedited (`.claude/licensing-retrofit.md` step 2), re-run `python3 .claude/scripts/licensing_test.py`, and audit the change with the release. If the copy here differs from a template that did not move, the library change belongs in the template first, with a version bump (one version number, one content).

## 1. Pre-release audit loop (MANDATORY gate - BEFORE the bump)

Audit first, bump after (`jezpress-pre-release-audit` in `~/.claude/memory/`). The version must not move until this loop exits.

Two layers, both automatic - **do not ask** (`jezpress-phase-end-audit` in `~/.claude/memory/`). Both run in the foreground: the release waits on them. Details: `.claude/audit-guide.md` → *Two review layers*.

**Write one context brief** to a scratch file (`<scratch>/brief.md`) and reuse it for both layers. It must contain **no reviewer findings**, so layer 2's blind pass stays blind. Findings and fixes go in a separate `<scratch>/l1-history.md` (one line per finding: `r1 H-1 <summary> -> fixed in admin.php:88`). The brief covers:
- what the release changes and why (issue numbers),
- the plugin header's `Requires PHP`, and whether this is a WooCommerce extension,
- `php -l` and baseline-subtracted PHPCS results for the changed files,
- a sanity checklist tailored to the surfaces touched (AJAX/REST, settings sanitiser, custom tables, updater/licence, templates),
- the NOT-to-flag list from the agent file.

**1a. Layer 1 - Codex (GPT-6.1 Sol).**

```bash
.claude/scripts/codex_review.sh --range v<PREV>..HEAD --uncommitted --brief <scratch>/brief.md --out <scratch>/codex-round<N>.md
```

Apply **every** CRITICAL/HIGH, record each in `l1-history.md`, re-lint (`php -l`), and re-run with `--brief` pointing at a concatenation of `brief.md` + `l1-history.md` (`cat brief.md l1-history.md > codex-brief-r<N>.md`), until it reports no open CRITICAL/HIGH. Never append the history to `brief.md` itself. Exit 2 is a usage error (bad range, bad `--out`): fix the call and re-run - it is NOT "unavailable". **First release (no tag yet):** use `--range "$(git hash-object -t tree /dev/null)..HEAD"` (the empty tree, so the whole first commit is in scope - `<root-commit>..HEAD` would leave it out). Exit 3 or 4 means Codex is unavailable: note `layer 1: unavailable` and go straight to 1b - never skip 1b.

**1b. Layer 2 - `jezpress-code-reviewer` (Fable, final).** Pass **no `model` override** here - the release gate is the one round that runs on the agent file's Fable (phase-end gates run it on Opus, see `audit-guide.md` → *Round budget*). **Fable limit reached** (the dispatch is refused with a usage-limit message, or this session already had to switch to Opus): re-dispatch the same round with `model: "opus"` (Opus 5.5, effort high), note `fable unavailable -> opus` for the step-11 ledger row, and carry on - do not wait for the reset and do not skip the round. Dispatch it with the scope (`git diff v<PREV>..HEAD`, `git diff HEAD`, **and** any untracked files listed by `git status --porcelain`, which `git diff` never shows), the **list of changed files** (so it stays inside them - every extra file it opens is a cache write), `brief.md` (findings-free), and - named separately, to open only after its blind pass - the paths to **every** layer-1 round report (`codex-round1.md`, `codex-round2.md`, ...) and `l1-history.md`. A finding fixed in round 1 does not reappear in round 2's report, so passing only the last report hides it from the final reviewer. It reviews blind, then rules on every layer-1 finding, fixed or open.

**Loop on layer 2 - at most two rounds per release.** (Round budget set 2026-10-09: on every multi-round release on record the Critical/High findings came in round 1, round 2 confirmed the fixes, and rounds 3-5 returned PASS with nothing open. Each extra round cost 3-7M subagent tokens plus 20-40 main-session turns at full context. Codex re-runs cost no Claude tokens, so Codex does the iterating.)
1. Read the verdict and the layer-1 rulings. Keep a round log covering both layers, e.g. `codex r1: BLOCK (C-1 missing nonce) -> fixed; codex r2: PASS; fable r1: PASS WITH FIXES (H-1 unescaped label; rejected L1 M-2) -> fix verified by codex r3` - step 11 records it.
2. `PASS` -> exit the loop.
3. `BLOCK` or `PASS WITH FIXES` -> apply **every** CRITICAL/HIGH, re-lint the touched files (`php -l`), then decide by the size of the fix:
   - **Not material** (a one-line guard, an added escape/nonce/capability call, a copy change): verify it with one more Codex pass on the fix diff only (`--uncommitted`, brief = `brief.md` + `l1-history.md`), and exit when Codex reports it resolved. Say so in the round log.
   - **Material** (new logic, a changed query, anything on a money / auth / capability / gateway / order-status / updater-licence / SQL / file-write / external-HTTP path): re-dispatch layer 2 **once** - round 2 - with the fix diff and round 1's findings, so it checks the fixes rather than starting over.
4. Round 2: `PASS`, or every round-1 finding ruled `CONFIRMED - RESOLVED` -> exit. A **new** CRITICAL/HIGH that round 1 did not raise -> fix it, re-lint, verify with Codex, then **stop and ask Abner** before any further layer-2 round: a diff that keeps producing new Highs needs a human look, not a third automated pass.
5. MEDIUMs: apply when cheap, otherwise list them for the commit message. LOWs: commit message. A finding that is a product trade-off: **stop and ask Abner**, present the options, do not pick one silently.

If subagents are unavailable, do a manual self-review against `.claude/audit-guide.md` and **label it `manual`** (plus the Codex result, if layer 1 ran) - it is not the independent gate, and the ledger must say so.

State every round's verdict, for both layers, in the final summary.

**1c. Runtime smoke test (MANDATORY - after the audit, before the bump).** The review layers read code; this runs it. It boots a throwaway WordPress Playground at the declared `Requires PHP` and 8.3, installs its dependencies (WooCommerce only for a WooCommerce add-on, Gravity Forms from the local copy only for a Gravity Forms add-on), activates the plugin, loads every admin menu page, the REST index and the front end (shop/product/cart/checkout for WooCommerce), then deactivates, reactivates and runs `uninstall.php` - all on a temp copy:

```bash
python3 .claude/scripts/smoke_test.py --out <scratch>/smoke.md
```

About 3-5 minutes, up to ~10 for a WooCommerce plugin (it downloads WooCommerce on each boot); run it in the background. Exit codes:
- `0` PASS -> continue. Lines marked **Ignored** broke with the plugin inactive too (WooCommerce's wc-admin pages under Playground) and are not the plugin's.
- `1` FAIL -> fix it, re-run `php -l`, re-run the smoke test. A runtime fix is a code change: if it is material, send it back through layer 2 with the smoke report.
- `3` environment problem (Playground missing, boot failed, a Gravity Forms add-on with no local Gravity Forms copy at `JEZSMOKE_GRAVITYFORMS_DIR` / `~/Projects/JEZWEB/gravityforms`, another commercial dependency) -> provide it (`--extra-plugin <local folder>` for others) and re-run; if it cannot run, record `smoke unavailable` in the ledger and say so. Never report it as a pass.

If you doubt a clean result, `python3 .claude/scripts/smoke_test.py --self-test` must report `SELF-TEST PASS` (it runs a deliberately broken plugin).

**1d. Staging compatibility check (MANDATORY - after 1c passes, before the bump).** Playground is a clean WordPress; staging has the real neighbours (WooCommerce, Gravity Forms, Elementor Pro, other JezPress plugins). **Which staging site** is machine-local: `python3 .claude/scripts/staging_check.py config` prints its `site_url` and `rocket_site_id` from `~/.claude/jezpress-staging.json` - never hard-code them here. If it reports no site, stop and ask Abner. Abner installs the build **by hand**; the check is read-only - never deactivate, uninstall, submit a form or place an order on staging, and never turn off coming-soon mode.

1. Build the test ZIP (release.yml's file list + a `jezsmoke-build.txt` marker with a random token):
   ```bash
   python3 .claude/scripts/staging_check.py build --out <scratch>/jezpress-woo-custom-fees-staging.zip
   ```
2. **Stop and ask Abner** to install it on the staging site (`site_url` from `config`): *Plugins > Add New > Upload Plugin > Replace current with uploaded*, and to say when it is done. Give him the ZIP path.
3. Fetch a fresh single-use login link (`rocketnet_wordpress` → `get_login_url` with the config's `rocket_site_id`) and write it to `<scratch>/stg-login.txt` with the Write tool.
4. Run the check (5-20 min; run it in the background). It reads the site from the config:
   ```bash
   python3 .claude/scripts/staging_check.py check \
     --login-url-file <scratch>/stg-login.txt --zip <scratch>/jezpress-woo-custom-fees-staging.zip --out <scratch>/staging.md
   ```
   It proves staging runs this exact build (the marker token), crawls every admin menu page, the REST index and the front end (WooCommerce pages for a WooCommerce add-on) as admin, and reads only this plugin's debug-log entries plus any fatal between two run markers.
5. Exit `0` PASS -> continue. `1` FAIL -> fix, re-run 1c, rebuild, ask Abner to reinstall, re-check. `3` environment problem (build not installed, login link used up - fetch a fresh one, debug log not proven) -> fix the cause and re-run; never record it as a pass. A `slow page` WARN is worth a look but does not block.

The staging site needs a one-time setup (debug log + helper mu-plugin). To switch to a new staging site, follow *Setting up a staging site* in `.claude/audit-guide.md`; the check reports exit `3` - never a pass - on a site that is not set up.

## 2. Bump the version in all 4 places
Set `X.Y.Z` in every one, then confirm no stale refs remain:
1. `jezpress-woo-custom-fees.php` plugin header `Version:`
2. `jezpress-woo-custom-fees.php` `define( 'JPWCF_VERSION', '…' )`
3. `readme.txt` `Stable tag:`
4. `languages/jezpress-woo-custom-fees.pot` `Project-Id-Version:`

Verify: `grep -rn "<previous version>" jezpress-woo-custom-fees.php readme.txt languages/*.pot` returns nothing version-related.

## 3. Update readme.txt
- Add a new `= X.Y.Z =` block under `== Changelog ==` (newest first).
- Add a matching `= X.Y.Z =` entry under `== Upgrade Notice ==`.
- Copy is grounded in the actual work done, including the fixes the audit loop produced, and the summary argument. **Don't fabricate.**
- **ASCII punctuation only** — straight quotes and hyphens, never em-dashes or curly quotes. They reach customers' "View details" popups as mojibake (`â€"`).
- **Regenerate `README.md`** (the GitHub replica) and commit it with the release: `python3 .claude/scripts/readme_to_md.py`. Never edit `README.md` by hand; CI's `readme-sync` job fails when it drifts from `readme.txt`.

## 4. Commit
Write the message to a file (PowerShell here-strings are invalid in the Bash tool), then commit:
```bash
# write .git/COMMITMSG.txt (subject + body), ending with the Co-Authored-By line
git -c user.name='Jezweb' -c user.email='abner@jezweb.net' commit -F .git/COMMITMSG.txt
rm -f .git/COMMITMSG.txt
```

**Before this commit, bring the workflows up to the template** (plugins scaffolded before 2026-09-25):
- `release.yml` still has an `Upload to JezPress` or `Notify Google Chat` step -> delete everything after `Create GitHub release` and the header's secrets block, matching the template's file.
- No `.github/workflows/lint.yml` -> copy the template's unchanged (set its first matrix entry to this plugin's `Requires PHP` if that is not 8.1).

Parse-check each (`ruby -ryaml -e 'YAML.load_file("<file>")'`) and include them in this commit. This release's own CI runs are the test: the lint run must print `Linted N PHP files` with N > 0. A workflow edit needs the `workflow` scope to push - use the SSH remote.

## 5. Tag + push (auto-approves)
```bash
git tag vX.Y.Z
git push origin main
git push origin vX.Y.Z
```

## 6. Watch the release workflow
```bash
gh run list --workflow=release.yml --limit 1 --json databaseId,status -q '.[0]'
gh run watch <id> --exit-status
```
It gates on header/const/Stable-tag/.pot version match — a failure here means step 2 was incomplete. The Node-20 deprecation annotation is a warning only.

## 7. Download the built zip + upload to JezPress
Run as separate commands (a combined `rm && mkdir && download && upload` chain gets denied):
```bash
mkdir -p /tmp/rel<XYZ>
gh release download vX.Y.Z --repo JezwebTeam/jezpress-woo-custom-fees --dir /tmp/rel<XYZ> --clobber
jezpress plugins upload jezpress-woo-custom-fees /tmp/rel<XYZ>/jezpress-woo-custom-fees-X.Y.Z.zip --ver X.Y.Z --channel stable --sync-metadata
```

**Keep the ZIP until step 10 passes** - the verifier compares its file list with what `release.yml` should have built from the tag.

Server-side traps the verifier checks for, and how to fix each **with the raw API, never the CLI or the JezPress MCP** (the MCP's `update` wipes `owner_email`):
- **First release only:** register with `jezpress plugins create` (CLI, not the MCP - the MCP leaves `owner: unassigned`). `create` defaults `requires_license: true`; PATCH it to `false` if this plugin is unlicensed.
- **`tested_wp`:** `--sync-metadata` matches "tested up to" unanchored, so a `WC tested up to:` line above `Tested up to:` publishes a nonexistent WP version. `jezpress plugins update --tested-wp` reports success and does nothing. Fix: `PATCH /api/dev/plugins/jezpress-woo-custom-fees` with `{"tested_wp": "X.Y"}`.

## 8. Per-version changelog — raw API, NOT the CLI

`jezpress plugins changelog` **stores nothing and still exits 0 when the text starts with `-`**, which plain-text bullet lists routinely do. Use the versions endpoint, which also carries the per-version `requires_php`/`requires_wp` (`--sync-metadata` only sets the top-level ones, and `/api/v1/update` serves the per-version values):

```bash
# ver.json: {"changelog": "<plain text of the = X.Y.Z = block, ASCII>", "requires_php": "<header>", "requires_wp": "<header>"}
curl -s -X PATCH -H "Authorization: Bearer $(cat ~/.jezpress-token)" \
  -H "Content-Type: application/json" --data-binary @ver.json \
  "https://updates.jezpress.com/api/dev/plugins/jezpress-woo-custom-fees/versions/X.Y.Z" \
  -o /dev/null -w "HTTP %{http_code}\n"
```

**Writes are eventually consistent**: this endpoint returns 200 without persisting, and edge caches alternate stale and fresh reads. Poll the GET for the new value (a single stale read proves nothing) and re-PATCH only if several reads over ~20s all show the old value. Step 10 audits **every** version, not just this one.

## 9. Dashboard Description + Changelog tabs (raw API)
The dashboard reads `plugin.sections.description` / `plugin.sections.changelog` — separate from the per-version changelog, so they go via the raw API. Build both from `readme.txt`:
- **Description** = the `== Description ==` block converted to HTML (`<p>`, `<h3>`, `<ul>/<li>`, `<strong>`, `<code>`).
- **Changelog** = ALL versions, newest-first, as plain text `Version X.Y.Z` headers with `  - bullet` lines.

**Fold punctuation to ASCII while building** - the server mangles non-ASCII into mojibake even when `json.dumps` escapes it, and because the Changelog tab aggregates every version, one folded PATCH repairs all historical entries:

```python
_ASCII = {0x2018:"'",0x2019:"'",0x201C:'"',0x201D:'"',0x2013:'-',0x2014:'-',
          0x2026:'...',0x00A0:' ',0x2022:'-',0x00B7:'-',0x00D7:'x'}
def to_ascii(t):
    return t.translate(_ASCII).encode('ascii','ignore').decode('ascii')
```

Write **ONE** temp `.json` file (session scratchpad or `$TMPDIR`; Windows Python cannot write to `/tmp`) containing BOTH fields. Body shape — note `sections` carries **both** keys:

```json
{"description":"<html>","changelog":"<text>","sections":{"description":"<html>","changelog":"<text>"}}
```

Then PATCH **once**:

> **Do NOT send two sequential single-field PATCHes.** The server **replaces the whole `plugin.sections` object** on every write, so a changelog-only PATCH wipes the description a prior description-only PATCH set, and vice versa. Caught on the 2026-07-13 `jezpress-woo-checkout-field-editor` v1.0.0 release: sequential patching produced `desc:1775 chlog:0`, then `desc:0 chlog:456`; one combined PATCH gave `desc:1775 chlog:456` and stuck. Reads are also cache-laggy, so a GET straight after a single-field PATCH can show the *other* field as 0 chars and look like a failed write when it actually clobbered. See the `jezpress-dashboard-sections-combined-patch` user-level memory.

```bash
curl -s -X PATCH -H "Authorization: Bearer $(cat ~/.jezpress-token)" -H "Content-Type: application/json" \
  --data-binary @<file> "https://updates.jezpress.com/api/dev/plugins/jezpress-woo-custom-fees" -o /dev/null -w "HTTP %{http_code}\n"
```
Delete the temp file after. Step 10 reads both sections back.

## 10. Verify the release (MANDATORY gate - blocks steps 11 and 12)

Dispatch `jezpress-release-verifier` automatically, foreground, with the version, the previous version and the ZIP path:

> Verify release `X.Y.Z` of `jezpress-woo-custom-fees` (previous `PREV`). ZIP: `/tmp/rel<XYZ>/jezpress-woo-custom-fees-X.Y.Z.zip`. Repo root: `<repo>`.

It runs `.claude/scripts/verify_release.py` (read-only) and checks, all read back from the server rather than trusted from a 200: the version spots and readme entries, the tag on origin, the ZIP's folder/main file/version, no dev material, the ZIP file list identical to the tag's tracked files minus `release.yml`'s rsync excludes, `current_version`, the stable channel, `owner_email`, top-level `requires_php`/`requires_wp`/`tested_wp`, the new version's changelog and `requires_php`/`requires_wp`, **every** historical version's changelog, both dashboard `sections` (the changelog must contain `Version X.Y.Z`), mojibake anywhere, `/api/v1/update` from `PREV` offering `X.Y.Z`, `/api/v1/update` at `X.Y.Z` offering nothing (a self-update to the installed version is an unsatisfiable prompt), and - for a licensed plugin - that the endpoint refuses without a key. It re-polls to rule out stale edge-cache reads before calling anything a FAIL.

- **PASS** -> continue to step 11. Report WARNs in the final summary; they never block.
- **FAIL** -> apply the fix the verifier names, then **re-dispatch the verifier**. Loop until PASS. Do not run step 11 or 12 while any FAIL stands.
- **FAIL it says cannot be self-fixed** -> stop and tell Abner (stop table above).

**Licensed plugins:** the verifier reports `SKIP update endpoint` without a key. Ask Abner for the key and its exact activated `site_url` (it must match the activation exactly, or the server answers `invalid_license` without saying why). Write the key to a file in the session scratchpad with the Write tool - **never put it on a command line**, because approved commands are recorded verbatim in `.claude/settings.local.json` - then re-dispatch the verifier with `--license-key-file <path> --site-url <url>`, and delete the file afterwards. The key travels as the `license_key` **URL query param**; `license_required` in the result means it was not sent that way (see `.claude/updater-contract.md`).

You can run the script directly for a quick look (`python3 .claude/scripts/verify_release.py --version X.Y.Z --prev PREV --zip <zip>`), but the gate is the agent's verdict.

Once the verifier passes, delete `/tmp/rel<XYZ>` and any temp payload files.

## 11. Append to `.claude/LEDGER.md`

Add one row, **newest first**, in the ledger's own columns:

```
| X.Y.Z | <YYYY-MM-DD> | <audit value> - codex xN, fable xN, smoke pass, staging pass (or `codex unavailable` / `fable unavailable -> opus` / `smoke unavailable` / `staging unavailable`) | <one-line summary> | uploaded + verified | patched |
```

Build the Audit column from the step-1 round log using the legend in `LEDGER.md` (`clean` / `fixes (N H)` / `blocked → fixed` / `manual`, plus the layers that ran and the smoke result, e.g. `codex x2, fable x1, smoke pass, staging pass` or `codex unavailable`) - never reconstruct or round up a verdict. The ledger is the durable per-plugin release history — append every release, not just 1.0.0. Commit it (`Record X.Y.Z in the ledger`) and push to `main`.

## 11a. Library adoption row on wp-plugin-template#7

wp-plugin-template#7 lists every plugin that ships the shared licensing library and the library version it bundles. When the library changes, that table tells us which plugins need to copy it again. Compare the library this release bundles with the one the previous release bundled:

```bash
lib_ver() { git show "$1:includes/jezpress-licensing/load.php" 2>/dev/null | grep -oE "register\( '[0-9.]+'" | grep -oE '[0-9.]+'; }
NEW_LIB=$(lib_ver vX.Y.Z); OLD_LIB=$(lib_ver vPREV)
echo "library: ${OLD_LIB:-none} -> ${NEW_LIB:-none}"
TPL="${JEZPRESS_TEMPLATE_DIR:-$HOME/Projects/JEZWEB/wp-plugin-template}"
git -C "$TPL" rev-parse --short origin/main   # the template commit fetched in step 0
```

- **`none -> none`**, or the same version on both sides: skip this step.
- **`none -> <v>`** (this is the release that switched the plugin to the library): **add** a row for `jezpress-woo-custom-fees`.
- **`<old> -> <new>`** (the library was copied again): **update** the plugin's existing row (Release, Library, Template commit, Date), and add the new version to the Notes.

Row: `| jezpress-woo-custom-fees | X.Y.Z | <NEW_LIB> | \`<template commit>\` | <YYYY-MM-DD> | <notes> |`. Write the Notes only from what this release recorded: the licensing suite result (`N/N`, PHP 8.1 + 8.3), how the pre-library key carries over, and the step-10 keyed updater check (`verified against the live server` or `SKIP - no licence key`). Never put a licence key or a client site URL in the row. The issue is public.

Edit the issue body and add no comments:

```bash
gh issue view 7 --repo JezwebTeam/wp-plugin-template --json body -q .body > <scratch>/issue7.md
# add or update the jezpress-woo-custom-fees row in the table, then:
gh issue edit 7 --repo JezwebTeam/wp-plugin-template --body-file <scratch>/issue7.md
gh issue view 7 --repo JezwebTeam/wp-plugin-template --json body -q .body | grep '^| jezpress-woo-custom-fees '
```

The issue is shared, so fetch it right before you edit it, and touch only this plugin's row. (In wp-plugin-template itself, skip this step.)

## 12. Announce on Google Chat (auto-send, threaded one-parent-per-day)
Only after the step-10 verifier returned PASS. Post the release card automatically — **no approval prompt** (policy 2026-06-17). Group by plugin + day: the first `jezpress-woo-custom-fees` release of the day creates a parent card; later releases that day land as **thread replies** under it. The date string is the only state — no message ID to store.

- **threadKey** = `jezpress-woo-custom-fees-$(TZ='Australia/Sydney' date +%Y-%m-%d)`
- Append to the webhook URL: `&messageReplyOption=REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD`
- Include in the JSON body: `"thread": { "threadKey": "<threadKey>" }`
- Source the webhook from `~/.claude/memory/jezpress-google-chat-webhook.md` at run time — **never commit it**.
- Card copy from the `= X.Y.Z =` readme block (`<br>`-joined, ASCII punctuation); slug `jezpress-woo-custom-fees`, title `JezPress Woo Custom Fees`, repo `JezwebTeam/jezpress-woo-custom-fees`.

See the `## Google Chat Notifications` section in this plugin's `CLAUDE.md` for the full threaded cardsV2 curl (it already includes the `thread.threadKey` + `messageReplyOption` wiring). Confirm HTTP 200, then report to Abner:
- what shipped,
- **every audit round's verdict** and what was fixed (the audit-ran confirmation he requires),
- the release-verifier result, with its WARNs,
- that the ledger row is committed and pushed, and the Chat post's HTTP status,
- and one closing line: **"Release done - `/clear` before the next task."** A release's audit reports, smoke logs and server reads stay in context forever otherwise; sessions kept open across releases measured 400K-970K context per turn (2026-10-09).

> Note: `curl` is in the `ask` list, so the raw-API PATCHes (steps 7-9) and this Google Chat POST prompt during a release — by design, since `curl` can reach any URL. Everything else (push, gh release, jezpress upload) auto-approves. The verifier's own GETs run inside its script, not as bare `curl` commands.
