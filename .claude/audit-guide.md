# JezPress audit guide — phase-end + pre-release gates

Two mandatory gates, same machinery:
- **Phase-end audit** — at the end of every build phase that adds attack surface, persists data, integrates externally, or lands architecture later phases build on. Gates the *build*.
- **Pre-release audit** — before bumping the version on any release. Gates the *ship*. Non-negotiable.

Light diff-review only (no agent) for purely cosmetic phases (icons, CSS polish, copy edits, single-file renames). **State which path you took** so the gate is visibly honoured.

## Two review layers

Every full audit runs two reviewers from different vendors, because one model reviewing its own kind of code shares its blind spots:

| Layer | Reviewer | Role |
|---|---|---|
| 1 | **Codex, GPT-6.1 Sol** via `.claude/scripts/codex_review.sh` (read-only sandbox) | Broad first pass. Its CRITICAL/HIGH findings are fixed, and it re-reviews, before layer 2 runs. |
| 2 (final) | **`jezpress-code-reviewer` agent, Claude Fable** | Reviews blind, then rules on every layer-1 finding (`CONFIRMED - OPEN` / `CONFIRMED - RESOLVED` / `REJECTED` / `UNVERIFIED`). **Its verdict gates.** |

**When each layer runs:**
- **Pre-release audit:** both layers, always. Layer 2 at most **two rounds** (see *Round budget* below).
- **Phase-end or feature audit on a high-risk diff** (money, auth/capability, gateway, order status, updater/licence, SQL, file writes, external HTTP): both layers, layer 2 **once**.
- **Other full audits** (low-risk logic, settings that don't touch the above): layer 1 alone is enough. Brief layer 2 only if layer 1 returned `BLOCK` or you are unsure. State which path you took.

**Round budget (2026-10-09).** Codex iterates; Fable rules. Codex re-runs cost no Claude tokens, so it loops until it has no open CRITICAL/HIGH (4 rounds, then ask). Fable's job is the independent final call, and the record shows where its value is: on every multi-round audit to date the Critical/High findings came in round 1, round 2 confirmed the fixes, and rounds 3-5 returned PASS with nothing open - at 3-7M subagent tokens plus 20-40 main-session turns each. So:

| Gate | Codex | `jezpress-code-reviewer` | Model |
|---|---|---|---|
| Phase-end / feature audit | loop to clean | **1 round.** Apply its CRITICAL/HIGH, `php -l`, verify the fix diff with one Codex pass. No re-dispatch - the release audit re-reads all of it. | **Opus 5.5**: dispatch with `model: "opus"` on the Agent call (overrides the agent file). Effort stays high. |
| Pre-release audit | loop to clean | **round 1; round 2 only if a round-1 fix was material** (new logic, a changed query, a high-risk path). Non-material fixes are verified by a Codex pass instead. A new CRITICAL/HIGH in round 2 -> fix, verify, then stop and ask. Never a round 3 unasked. | **Fable 5.1**: the agent file's model; pass no override. The one call that gates a ship gets the strongest model. |

**Model split (2026-10-09).** A reviewer round is ~3M tokens, 90% cache reads, 9% cache writes (every file it opens), under 1% output - measured over 135 runs. At list price that is about $4.56 on Fable and $2.09 on Opus 5.5; the gap is the cache-write and output rates, and the usage limit is weighted the same way. Phase-end rounds are the frequent ones and the release audit re-reads their range, so they run on Opus; the release round stays on Fable. Opus is also a different model from the Fable main session that wrote the code, which keeps the author/reviewer split.

**Fable fallback (Abner's rule, 2026-10-09).** Fable has its own weekly cap (50% of the plan's weekly pool). If the release-round dispatch is refused with a usage-limit message, or the main session is itself running on Opus because Fable is exhausted, re-dispatch the **same** round with `model: "opus"`, effort high, and nothing else changed - the brief, the scope and the two-round budget stay as they are. Record it in the ledger's audit column as `fable unavailable -> opus` (same convention as `codex unavailable`), and say so in the release summary. Never wait for the Fable reset to ship, and never skip the round.

**Brief tightly.** Cache writes are ~70% of a round's cost and come from the files the reviewer opens. Give it the diff range, the list of changed files, the brief and the lint results; the agent file tells it to stay inside that scope and reach for `grep`/`sed` over `cat`. That cuts more per round than the model choice does, on either model.

The gate's moments do not change (every trigger in `jezpress-phase-end-audit` still fires), every CRITICAL/HIGH is still fixed before the work is reported, and every fix is still re-checked by a reviewer that is not the author - the budget only stops the third and fourth passes that found nothing.
- **Codex unavailable** (the script exits 3 or 4; exit 2 is a usage error - fix the invocation, it is not "unavailable"): run layer 2 alone, brief it with `layer 1: unavailable`, and say so in the user-facing update and the ledger.

The release itself is checked after upload by `jezpress-release-verifier` (Claude Sonnet). That agent checks the shipped release, not the code, so it stays a single layer.

## Runtime smoke test (third layer)

Both review layers read code. Most bugs that reached customers were runtime ones that clean reviews passed: hook-timing bugs, a strict_types filter callback fataling when another plugin passes `false`, a WooCommerce screen rendering blank. `.claude/scripts/smoke_test.py` catches that class by running the plugin in a throwaway WordPress Playground (no Docker): activate, every admin menu page, REST index, front end (shop/product/cart/checkout for WooCommerce), deactivate, reactivate, `uninstall.php`, at the declared `Requires PHP` and 8.3. It works on a temp copy, never the repo.

```bash
python3 .claude/scripts/smoke_test.py [--php 8.1] [--zip <release.zip>] [--extra-plugin <dir>] --out <scratch>/smoke.md
```

- **When:** before every version bump (`/release` step 1c), and at the end of any build phase that adds hooks, settings, admin pages or front-end output. 3-5 minutes, up to ~10 with WooCommerce; run it in the background.
- **Verdicts:** exit 0 PASS, 1 FAIL (an HTTP 4xx/5xx, a critical-error page, or a PHP fatal/warning from the plugin's own path), 2 usage error (fix the call), 3 environment problem or harness error (not a verdict - say so, never call it a pass). A core warning that appears only after activation is a WARN worth reading. Notices/deprecations from the plugin are WARN. Pages marked **Ignored** broke with the plugin inactive as well; the test crawls once before activating so the plugin is only blamed for what it changes.
- **WooCommerce and Gravity Forms load only for a real add-on.** WooCommerce: `Requires Plugins: woocommerce`, Woo/WC in the slug or name, or a class extending a `WC_*` base class. Gravity Forms: `Requires Plugins: gravityforms`, or a class extending `GFAddOn` / `GFFeedAddOn` / `GFPaymentAddOn`. Code inside `integrations/`, `modules/`, `compat/` or a `woocommerce/` / `gravityforms/` folder is optional support and does not count, and `WC requires at least` alone does not either - so turnstile, lms and spam-filter run without them. The report says why each was loaded. Override with `--woo yes|no` / `--gravityforms yes|no`.
- **Gravity Forms is commercial**, so it comes from a local copy: `JEZSMOKE_GRAVITYFORMS_DIR`, default `~/Projects/JEZWEB/gravityforms`. A Gravity Forms add-on with no copy there exits 3. Other commercial dependencies: `--extra-plugin <folder>`.
- **Proving silence means something:** `--self-test` runs a deliberately broken plugin and must report `SELF-TEST PASS`.

## Staging compatibility check (fourth layer)

Playground is a clean WordPress. Staging has the plugin's real neighbours - WooCommerce, Gravity Forms, Elementor Pro, other JezPress plugins - so it catches conflicts no clean install can (the Rank Math `false` filter fatal, wc-dangerous-goods styling every fee row). It runs before every version bump, after the Playground test passes (`/release` step 1d):

1. `python3 .claude/scripts/staging_check.py build --out <scratch>/<slug>-staging.zip` - release.yml's file list plus a `jezsmoke-build.txt` marker with a random token.
2. Abner installs it by hand (Upload Plugin > Replace current with uploaded).
3. Fresh Rocket login link (`get_login_url` for the config's `rocket_site_id`) into a file, then `staging_check.py check --login-url-file <f> --zip <zip> --out <scratch>/staging.md`.

**Which staging site** is machine-local, in `~/.claude/jezpress-staging.json` - `staging_check.py config` prints it:

```json
{ "site_url": "https://<staging>", "rocket_site_id": 123456, "label": "...", "debug_log": "/home/<user>/jezsmoke-<random>.log",
  "plugins": { "<slug>": { "site_url": "https://<client-staging>", "rocket_site_id": 654321 } } }
```

A `plugins.<slug>` entry overrides the default for that one plugin.

Never hard-code the site in a plugin repo. `JEZSMOKE_STAGING_CONFIG` points at another file; `check --site` overrides the URL for one run.

### Setting up a staging site (one-time, when switching)

1. Update `~/.claude/jezpress-staging.json` with the new `site_url` and `rocket_site_id` (Abner supplies both) - as the top-level default, or under `"plugins": {"<slug>": {...}}` when only one plugin should use it (e.g. a client's staging that holds that plugin's real data). `staging_check.py config`, run inside a plugin repo, shows which site that plugin resolves to.
2. Debug log - via `rocketnet_wordpress run_wpcli`, **not** by viewing `wp-config.php` (that dumps the DB password and salts into the transcript). In this order, or visitors see errors: `config set WP_DEBUG_DISPLAY false --raw`, then `config set WP_DEBUG_LOG /home/<user>/jezsmoke-<random hex>.log`, then `config set WP_DEBUG true --raw`. The log goes in the account's **home folder, outside the web root** (`config path` shows where the web root is) - Rocket serves `wp-content/*.log` publicly, so a log under `public_html` is downloadable by anyone with the URL, random name or not (found 2026-10-05: both staging logs were readable until moved). Record the path as `debug_log`. Confirm the front page still loads with no visible PHP errors.
3. Helper: upload `.claude/scripts/staging-sentinel.php` as `wp-content/mu-plugins/jezsmoke-sentinel.php` with `rocketnet_access upload_file` (plain text, never base64) and check the byte size matches the local file.
4. Prove it: run `check --no-build-check` from any plugin already installed there. A PASS with a log section means the setup works; exit 3 names what is missing.
5. Tell Abner the site now runs with `WP_DEBUG` on (errors hidden from visitors, written to the log).

`check` proves staging runs that exact build (marker token), crawls every admin menu page, the REST index and the front end as admin (read-only GETs; never deactivates, uninstalls, submits or orders), and asks the staging helper mu-plugin for only this plugin's log entries plus any fatal between two run markers - staging logs ~10 KB of other plugins' noise per request, so nothing else is read. Each page has a hard 60 s deadline and the run a 20 min budget; slow pages are WARNs. Exit 0 PASS, 1 FAIL, 2 usage, 3 environment (build not installed, login link used, log not proven) - never a pass.

## How to run a gate

1. **Isolate the diff.** `git diff <prev-phase>..HEAD -- <paths>` or the staged/changed files for this phase.
1b. **Run layer 1.** Write the brief (below) to a scratch file, then:
   ```bash
   .claude/scripts/codex_review.sh --range <prev>..HEAD [--uncommitted] --brief <brief-file> --out <scratch>/codex-round<N>.md
   ```
   It takes a few minutes; run it in the background if you have other work. `--out` must be outside the repo (the script refuses otherwise). Apply every CRITICAL/HIGH, re-lint, and re-run it with the fix diff until it returns no open CRITICAL/HIGH (4 rounds at most, then stop and ask). Keep **every** round's report and a one-line fix history per finding in a separate history file. The brief itself must stay findings-free so layer 2's blind pass is really blind: for round 2+, pass Codex `brief + history` concatenated into a new file, never append to the brief.
2. **Dispatch the `jezpress-code-reviewer` agent** (layer 2, read-only, **once** at a phase-end gate with `model: "opus"`; at most twice at a release on Fable, no override - *Round budget* above) with the paths to every layer-1 round report plus the fix history (or `layer 1: unavailable` - layer 1 is never skipped deliberately; the only optional layer is layer 2, on low-risk audits). Its scope includes untracked files from `git status --porcelain`, since `git diff` never shows them. Also give it:
   - the exact diff/scope,
   - the phase name and what it introduced,
   - a phase-tailored sanity checklist (AJAX → nonce+cap+sanitise+ownership; updater → URL/method/auth carrier+fallback+transient namespace; settings → sanitiser allowlist; custom table → prepare+dbDelta+uninstall-drop),
   - the "NOT to flag" list (core funcs, established conventions, out-of-scope code).
2b. **Lint before you dispatch, and hand the result in.** `php -l` on every changed file and a
   baseline-subtracted `phpcs --standard=WordPress` cost almost nothing and you need them anyway.
   Passing them into the brief stops the reviewer repeating the work and lets it spend its budget
   on what static analysis cannot see.
3. **Read the verdict.** Surface every CRITICAL/HIGH to the user. Note each finding's evidence
   label — `CONFIRMED` (the reviewer reproduced it) carries more weight than `PLAUSIBLE` (static
   reasoning), and a `PLAUSIBLE` finding on a critical path is worth reproducing before acting.

> **What the tools cannot tell you.** A clean `php -l` means the file parses, nothing more. It will
> not catch a call to a function you deleted, a `class_exists()` guard around an autoloader that is
> not registered yet, or a hook that fires too early to do anything — `woocommerce_loaded` runs at
> `plugins_loaded` priority -1, before a plugin that registers its autoloader at priority 20, so
> anything autoloader-dependent hooked there is silently inert. Those are read-and-reason findings,
> and they are where the expensive bugs live.

## Acting on findings

- **CRITICAL / HIGH** — fix before declaring the phase complete. Re-audit if the fix is material.
- **MEDIUM** — user judgement: fix now or document as known in `PLAN.md`.
- **LOW** — note in the commit message / PR description.

## Phases requiring a FULL audit (no exceptions)

AJAX/REST endpoints · nonce/capability surfaces · settings persistence & sanitisers · custom tables/SQL · file uploads/filesystem writes · updater/licence/external HTTP · hook map / base classes / template helpers later phases depend on · frontend assets handling user-supplied data.

## Dispatch preference

Layer 1 is always `.claude/scripts/codex_review.sh`; layer 2 is always the committed **`jezpress-code-reviewer`** agent (`.claude/agents/`, pinned to Fable). Never substitute `general-purpose` for either. If subagents are unavailable (e.g. spend limit), do a **manual self-review** against this guide and **say so explicitly** in the user-facing update — a manual pass is not the same as the independent gate, and the user needs to know which they got.

> Why this matters: an architectural mistake caught at Phase 2 costs minutes; the same mistake caught at release forces a refactor touching every later phase. Per-phase gates also keep each report focused on one diff instead of an overwhelming end-of-project sweep.
