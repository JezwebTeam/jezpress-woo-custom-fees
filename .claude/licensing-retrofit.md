# Moving an existing plugin onto the shared licensing library

For every licensed JezPress plugin built before the library (wp-plugin-template#1), on its **next release**. The nine plugins in wp-plugin-template#3 go first, because they switch features off when a licence check fails.

The result: features never depend on the licence, the plugin reads the site's one key, and it keeps updating on its existing staff key until that key is set. Nothing about the server routes changes.

## Steps

1. **Require PHP 8.1 first.** The library is PHP 8 code at include time, and WordPress holds back an update for an older PHP only when the server says so. Set `Requires PHP: 8.1` in the plugin header and in `readme.txt`, **and** in the plugin's JezPress catalogue entry (`jezpress plugins update <slug> --requires-php 8.1`, or the dashboard) before uploading the release. Otherwise a site on PHP 7.4 installs it and fatals.
2. **Copy the library unedited.** `cp -R <wp-plugin-template>/includes/jezpress-licensing includes/`. Do not change a byte. The newest copy on a site serves every JezPress plugin there.
3. **Load it at include time.** In the main plugin file, right after the constants:
   ```php
   require_once <CONST_PREFIX>_PLUGIN_DIR . 'includes/jezpress-licensing/load.php';
   ```
4. **Replace the licence class** with the template's adapter, `includes/class-jpwcf-license.php`, substituting the plugin's own prefixes, slug and name. Keep the class name, so existing calls still resolve.
   - If the old class stored its row under a name other than `jzwb_lic_<md5(slug)[0..8]>`, pass `'legacy_option' => '<name>'` in the adapter's `Library::register()` args.
   - If it used a different format, pass `'legacy_key' => callable` returning the decrypted key.
   - Either way the library reads the old row and never writes or deletes it.
5. **Delete the old updater.** Remove `class-<prefix>-updater.php`, its `require_once`, and the `new <X>_Updater(...)->...->initialize()` chain. The library registers the update hooks.
6. **Delete the old licence UI and notices.**
   - Remove `<prefix>_license_admin_notice()` and any other "activate your licence" notice. The library shows one combined notice on the Plugins and Updates screens.
   - The License tab calls `$license->render_tab_content()`, which now renders the shared panel.
7. **Check every caller of the old licence API.**
   ```bash
   grep -rnE "verify_integrity|handle_license_actions|admin_notices\(|scheduled_license_check|->deactivate\(|->activate\(|\['expires'\]|\['key'\]" --include='*.php' . | grep -v jezpress-licensing/
   ```
   - `verify_integrity()`, `handle_license_actions()`, `admin_notices()` and `scheduled_license_check()` are gone from the adapter, so a call fatals. Delete the call.
   - `activate( $key )` now saves the **site** key for every JezPress plugin. `deactivate()` releases only this plugin's activation. Check each caller still means that.
   - `get_license_data()` keeps `key` and `expires` for old readers. `expires` is the server's date or `''`, never `"lifetime"`.
8. **Remove every feature gate.** This is the step that fixes #3:
   ```bash
   grep -rnE "is_valid\(|is_active\(|get_status\(|license_status|->status|jzwb_lic_" --include='*.php' . | grep -v jezpress-licensing/
   ```
   Every hit that decides whether a feature, hook, shortcode, REST route, shipping rate, cron job or output runs gets deleted, so the feature runs unconditionally. List each removed gate in the release notes. `is_valid()` now always returns true, which covers a missed call site, but leave none behind.
9. **No licence options on activation.** Delete any `<prefix>_license_key` / `<prefix>_license_data` defaults in the activation hook. Options nothing reads are decoys (D12).
10. **uninstall.php:** add `delete_option( 'jezpress_lic_state_<slug>' )` and `delete_transient( 'jezpress_lic_upd_<slug>' )`. Never delete `jezpress_licensing_site_key`, which belongs to every JezPress plugin on the site.
11. **Bring the tests over:** copy `.claude/scripts/licensing_test.py`, `licensing-fixture.php` and `licensing-cases.php` from the template. Run `python3 .claude/scripts/licensing_test.py` (PHP 8.1 + 8.3), then the usual `/release` gates.
12. **Add the two library steps to the plugin's release skill, and record the switch.** From the template's `.claude/skills/release/SKILL.md`, copy two sections into the plugin's own copy, replacing `jezpress-woo-custom-fees` with the slug: the **Shared licensing library gate** block at the end of step 0, and all of **step 11a**, placed after the LEDGER step. Do not copy the whole file. The template's skill calls `codex_review.sh`, `smoke_test.py` and `staging_check.py`, which an older plugin may not have, and its audit step would then fail. On the switch release, step 11a finds no library in the previous tag and adds the plugin's row to wp-plugin-template#7. If the two sections were not copied over, add the row by hand once the switch release passes its verifier.

## Proving the feature keeps working (#3 done-when)

On staging, with the release candidate installed:

1. Put `.claude/scripts/licensing-fixture.php` in `wp-content/mu-plugins/`.
2. Add `define( 'JZFX_ALLOW_OTHER_HOSTS', true );` to wp-config.php, so the plugin's own APIs still answer.
3. Seed a revoked key:
   ```bash
   wp option update jzfx_state '{"keys":{"FX-REVOKED-0001":{"status":"revoked","expires_at":"","plugins":["*"],"limit":0}},"activations":{},"offline":false,"flat":false,"latest":"9.9.9","token":0}' --format=json
   wp option update jezpress_licensing_site_key FX-REVOKED-0001
   wp jezpress-license check        # status: invalid
   ```
4. Exercise the feature (the table below) and confirm it works.
5. Confirm the Plugins screen shows "Updates are paused … They keep working".
6. Remove the mu-plugin and the two options afterwards.

| Plugin | Feature that must keep working |
|---|---|
| elementor-phone-format | Phone numbers formatted (whole plugin) |
| media-replace | Media replace |
| tnt-express | TNT rates shown at checkout |
| image-alt-autogeneration | Alt text generated |
| gravityforms-gsheet | GSheet feed sent |
| download-permission-fixer | Download permissions fixed |
| smart-search | AI search answers |
| autocomplete-address | Address autocomplete |
| rest-sync-logger | REST log written |

Tick the plugin on wp-plugin-template#3 with the release version that passed.

## Keying a site (Phase 4, wp-support)

Per site, in this order, and only after the pilot passes:

```bash
wp jezpress-license audit            # must exit 0: every licensed plugin runs the library
wp jezpress-license set <SITE-KEY>   # stores the key, activates it for each library plugin
wp jezpress-license status           # every row: source=site, status=active
wp jezpress-license forget-staff-keys   # only when told to take the staff keys off
```

- `audit` exits 1 while any installed plugin holds a pre-library licence row and does not run the library. That plugin's library update is still authorised by the staff key. `forget-staff-keys` refuses in the same case, and also refuses unless every library plugin is active on the site key.
- **Activation limit.** Until the server counts one site per activation (D6, jezpress-update-server#11), each plugin on a site uses its own activation. Give a site key a limit of at least the number of licensed plugins on that site, or no limit, or `set` fails part-way. Those plugins stay on their staff key, and `status` shows it.
- `set` keeps the previous key unless the server accepts the new one for at least one plugin, so a typo never removes a working key.
