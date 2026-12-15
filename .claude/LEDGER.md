# Release ledger — JezPress Woo Custom Fees

**Slug:** `jezpress-woo-custom-fees`

> Dev-only, append-only **governance log**. Excluded from the release ZIP (the whole `.claude/` folder is excluded). One row per shipped version, **newest first**, appended at Phase 6 of every release once the pre-release audit verdict is known and the dashboard patches are confirmed.
>
> **Why it exists:** the `Audit` and `JezPress`/`Dashboard` columns are the point — they are the only durable record that the audit gate ran and the ship steps completed (git tags + `readme.txt` don't capture that). `Version`/`Date`/`Shipped` are just anchors that also live in git + `readme.txt`; keep `Shipped` to **one line** — do not reproduce the changelog here.

## Audit column values
- `clean` — pre-release audit found no Critical/High.
- `fixes (N H)` / `fixes (N C)` — N High/Critical found and fixed before the tag; re-audited if material.
- `blocked → fixed` — a Critical was present; shipped only after it was resolved (note what in the row).
- `manual` — subagents unavailable, manual self-review only (per `audit-guide.md` — say so explicitly).
- Append the layers that ran and the runtime smoke result, e.g. `fixes (2 H) - codex x2, fable x1, smoke pass, staging pass`. Write `codex unavailable` / `smoke unavailable` / `staging unavailable` when a layer could not run, so a partial gate is visible.

## JezPress / Dashboard column values
- **JezPress**: `uploaded + verified` (release-verifier PASS) · `uploaded` (verifier not run - say why) · `skipped` (no token) · `n/a`
- **Dashboard**: `patched` (description + changelog tabs) · `pending` · `n/a`

## Ledger
| Version | Date | Audit | Shipped | JezPress | Dashboard |
|---|---|---|---|---|---|
| 1.0.0 | 2026-12-15 | fixes (8 H) - codex x6, fable x2 (third fable round declined by Abner), smoke pass, staging pass | First release: drop-in replacement for Customs Fees for WooCommerce, with import of its settings, rules and product data | uploaded + verified (keyed updater check skipped - no licence key) | patched |
