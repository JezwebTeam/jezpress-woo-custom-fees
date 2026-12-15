# JezPress updater + licence contract

The transport below is implemented ONCE, in the shared library `includes/jezpress-licensing/src/class-api.php`. Plugins do not carry their own updater any more. Change it in wp-plugin-template only, then run `python3 .claude/scripts/licensing_test.py`, which asserts the carrier (query parameter, no Authorization header) against a fixture server.

The updater silently fails open — a broken updater returns no error, it just never injects an update. **End-to-end test against the live endpoint with a real licence key before declaring updater work done.**

## The contract (counter-intuitive — memorise it)

| Endpoint | Method | Auth carrier |
|---|---|---|
| `GET /api/v1/update` | GET | **URL query param `license_key=...`** (NOT a Bearer header) |
| `POST /api/v1/license/activate` | POST | JSON body `{"license_key":"..."}` |
| `POST /api/v1/license/validate` | POST | JSON body `{"license_key":"..."}` |
| `POST /api/v1/license/deactivate` | POST | JSON body `{"license_key":"..."}` |
| `* /api/dev/plugins/*` (admin) | varies | `Authorization: Bearer <JWT>` (NOT a licence key) |

`/api/v1/update` and the licence endpoints look symmetric but are NOT. The server reads the licence from the **URL query param only** on `/api/v1/update`; a Bearer header there is silently ignored. Do not "harden" it by moving the key into a header.

**Why this rule exists:** a senior-audit change once moved the licence into an `Authorization: Bearer` header to avoid leaking it in logs. The server ignored the header → every update check got `license_required` → no banner ever appeared. Shipped broken twice before being caught.

## Verification (run before declaring done)

```bash
curl -s "https://updates.jezpress.com/api/v1/update?plugin=<SLUG>&version=<OLD_VERSION>&site_url=https://www.example.com&license_key=<TEST_KEY>" | python -m json.tool
```
Expect: `{ "success": true, "update_available": true, "version": "...", "download_url": "..." }`.

Reply shapes. These are the server's real replies, from its source (`src/lib/license.ts`, `src/routes/public.ts`; PR #4 review) and live probes on 22 Oct 2026. `.claude/scripts/licensing-fixture.php` reproduces them, and `Api::parse_licence_reply()` reads them.

| Case | Reply (all HTTP 200) |
|---|---|
| Licence success | Nested: `{"success": true, "valid": true, "license": {"status": "active", "expires_at": "2027-05-01"}}`. Read the nested object first. Reading `$reply->expires` at the top level found nothing and recorded every key as "lifetime" (wp-plugin-template#2). |
| validate, bad key | `{"success": false, "valid": false, "error": "invalid_license", "message": "License key is invalid or revoked"}` |
| activate, bad key | `{"success": false, "error": "invalid_license", "message": "License key is invalid"}` (no `valid`) |
| **Expired**, on validate, activate and update | `{"success": false, "valid": false, "error": "expired_license", "message": "License has expired"}`. Flat, **with no date**. The only expiry the plugin can show is the one stored by its last successful check. |
| deactivate, no such activation | `{"success": false, "error": "deactivation_failed", "message": "Failed to deactivate license"}` |
| update, no key | `{"success": false, "error": "license_required", ...}` |
| update, success | `success`, `update_available`, `version`, `channel`, `download_url`, `changelog`, `requires_php`, `requires_wp`, `tested_wp`. Nothing else, so the "View details" name, author and description come from the plugin header. |

Rules that follow from these replies:
- No expiry means "no expiry recorded", stored as `''`. Never invent "lifetime".
- **Activations are keyed on scheme and host only** (server `auth.ts:214`). From a subfolder install (`example.com/staging`), a deactivate would free the activation of the site at the root of that host, which is production for a clone. `Library::release_is_safe()` blocks every release from a subfolder.
- **The download URL is not signed.** It is `/api/v1/download?plugin=&version=&site_url=` plus `license_key` for a licensed plugin. WordPress shows that URL on `update.php` (fixing that is the server's job, jezpress-update-server#7). `Client::refresh_package()` re-asks at install time, so the URL always carries the current key.
- Not yet confirmed against the source, so the client must not depend on them: `plugin_not_covered` (a key scoped to another plugin) and `activation_limit_reached`.

Failure modes:
- `license_required` → server saw no key (sent in a header it doesn't read, or wrong param name — it's `license_key` with an underscore).
- `invalid_license` → key reached server but isn't activated for this site_url/plugin. Activate first.
- `domain_not_registered` → the key is fine but the address does not match the activation. The server distinguishes `http://x` from `https://x` and `x` from `www.x`. The library sends `site_url` from `JezPress\Licensing\Library::site_url()` (the stored `home` option), never `home_url()`, which is filtered and varies per request on multi-domain installs. The site key is activated per plugin by `wp jezpress-license set`, and lazily on a plugin's first check; a staff (legacy) key is never auto-activated.
- HTTP 404 → wrong method (endpoint is GET-only; POST → 404, not 405).
- `update_available: false` when you expect true → reported `version` ≥ latest stable; re-check `<PREFIX>_VERSION` / header / `Stable tag` all match the new value.

## Bring-up checklist
1. Plugin header `Version:`, `<PREFIX>_VERSION`, `readme.txt` `Stable tag:` all match.
2. The plugin bundles `includes/jezpress-licensing/` unedited, and `licensing_test.py` passes (it asserts the URL-param carrier).
3. After first upload, run the curl with an old version → confirm `update_available: true`.
4. In WP admin: set site to older version → "Check for updates" → confirm banner.

> Test licence keys are git-ignored local-only at `~/.claude/memory/` — never commit them.
