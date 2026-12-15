#!/usr/bin/env python3
"""Licensing contract test for the shared JezPress licensing library.

Runs the plugin in a throwaway WordPress Playground against a FIXTURE update
server (licensing-fixture.php, a mu-plugin answering updates.jezpress.com
in-process - no network, no production, no real keys) and checks the done-when
criteria of wp-plugin-template#1 and #2:

  - revoked key: features keep working (is_valid() true), lapsed notice shows
  - one WP-CLI command stores one key that every library plugin uses
  - on a site answering on two domains, every request sends the stored home
  - the next release arrives through the current GET /api/v1/update route,
    key in the query string, and a fresh signed URL is fetched at install time
  - an expiry stored from the nested reply: yesterday -> expired notice,
    next year -> that date and no notice
  - plus: legacy staff-key fallback (1.0.4 and pre-1.0.4 rows), refused site
    key falls back, offline grace, typo key rejected, lazy activation, address
    mismatch, and the audit that blocks staff-key removal.

A second fixture plugin bundles the library one patch newer, so the run also proves
the newest copy on a site is the one loaded and that both plugins share it.

Works in the unscaffolded template (it scaffolds a throwaway copy as
`jezpress-demo`) and in any plugin made from it (slug = repo folder name).

Usage (from the plugin repo root):
  python3 .claude/scripts/licensing_test.py            # PHP 8.1 and 8.3
  python3 .claude/scripts/licensing_test.py --php 8.3

Exit codes: 0 PASS, 1 FAIL, 3 environment problem (Playground missing, boot failed).
Needs `npm install -g @wp-playground/cli`.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
LIB_REL = Path("includes/jezpress-licensing")
TOKENS = re.compile(r"\{(PLUGIN_[A-Z_]+|PREFIX|CLASS_PREFIX|CONST_PREFIX)\}")
DEMO = {
    "{PLUGIN_SLUG}": "jezpress-demo", "{PLUGIN_NAME}": "JezPress Demo", "{PLUGIN_NAMESPACE}": "Demo",
    "{PLUGIN_DESCRIPTION_LONG}": "Demo plugin.", "{PLUGIN_DESCRIPTION}": "Demo plugin.",
    "{CLASS_PREFIX}": "JPDEMO", "{CONST_PREFIX}": "JPDEMO", "{PREFIX}": "jpdemo",
}
CASES = [
    "registry", "cli_setup", "@wp jezpress-license set FX-SITE-KEY-0001", "cli_after_set",
    "expiry_next_year", "expired_yesterday", "expired_no_history", "set_expired_then_renew", "outage_on_set",
    "https_move", "subfolder_remove", "remove_unconfirmed", "refusal_cached", "empty_download", "unreadable_reply", "flat_reply", "revoked_fail_open", "update_route",
    "two_domains", "two_domains_run", "legacy_fallback", "legacy_host_salt", "site_refused_fallback",
    "offline_grace", "typo_key", "typo_keeps_fallback", "replace_releases_old", "deactivate_one_plugin",
    "unknown_error_no_lock", "refused_then_accepted", "partial_remove_retry", "legacy_record_https_move",
    "refused_expired_then_renewed", "partial_remove_check_between", "outage_first_https_move",
    "expired_resave_no_clone", "lost_activation_reply",
    "uncovered_plugin_no_block", "expired_unactivated_no_block", "expired_refusal_keeps_held",
    "failed_replace_keeps_old_knowledge", "old_record_shape_released", "history_cap_keeps_held",
    "fallback_still_released", "lost_reply_clone",
    "visitor_no_update_fetch", "stale_banner_not_carried", "up_to_date_clears_banner", "resave_rollback_clone", "replace_reports_unreleased",
    "lazy_activation", "mismatch", "audit",
]
IGNORE = {".git", ".github", ".claude", "node_modules"}


def find_playground() -> str | None:
    for d in (Path.home() / ".local/bin", Path("/opt/homebrew/bin"), Path("/usr/local/bin")):
        if d.is_dir():
            os.environ["PATH"] = f"{d}{os.pathsep}{os.environ.get('PATH', '')}"
    return shutil.which("wp-playground-cli")


def copy_tree(src: Path, dest: Path) -> None:
    shutil.copytree(src, dest, ignore=lambda d, names: [n for n in names if n in IGNORE or n.endswith(".zip")])


def prepare_plugin(repo: Path, work: Path) -> tuple[Path, str]:
    """Copy the plugin; scaffold it as jezpress-demo when it is the raw template."""
    template = (repo / "wp-plugin-template.php").exists()
    slug = "jezpress-demo" if template else repo.name
    dest = work / slug
    copy_tree(repo, dest)
    if not template:
        return dest, slug

    (dest / "wp-plugin-template.php").rename(dest / f"{slug}.php")
    for path in sorted(dest.rglob("*"), key=lambda p: len(p.parts), reverse=True):
        if "{PREFIX}" in path.name or "{PLUGIN_SLUG}" in path.name:
            path.rename(path.with_name(path.name.replace("{PREFIX}", DEMO["{PREFIX}"]).replace("{PLUGIN_SLUG}", slug)))
    for path in dest.rglob("*"):
        if path.is_file() and path.suffix in {".php", ".js", ".css", ".txt", ".pot"}:
            text = path.read_text(encoding="utf-8", errors="replace")
            if TOKENS.search(text):
                for token, value in DEMO.items():
                    text = text.replace(token, value)
                path.write_text(text, encoding="utf-8")
    return dest, slug


LIBTWO_VERSION = ""  # set by prepare_fixture_plugins: the real library version plus one patch


def prepare_fixture_plugins(repo: Path, work: Path) -> tuple[Path, Path]:
    """libtwo bundles the library one patch newer than the real copy; oldone is a licensed plugin not on the library."""
    global LIBTWO_VERSION
    two = work / "jezpress-libtwo"
    shutil.copytree(repo / LIB_REL, two / "jezpress-licensing")
    load = two / "jezpress-licensing" / "load.php"
    found = re.search(r"JezPress_Licensing_Versions::register\( '(\d+)\.(\d+)\.(\d+)'", load.read_text())
    if not found:
        raise SystemExit("could not find the version registration line in load.php")
    LIBTWO_VERSION = f"{found[1]}.{found[2]}.{int(found[3]) + 1}"
    text, n = re.subn(r"JezPress_Licensing_Versions::register\( '[^']+'", f"JezPress_Licensing_Versions::register( '{LIBTWO_VERSION}'", load.read_text())
    if n != 1:
        raise SystemExit("could not find the version registration line in load.php")
    load.write_text(text)
    (two / "jezpress-libtwo.php").write_text(
        "<?php\n/**\n * Plugin Name: JezPress LibTwo (fixture)\n * Version: 1.0.0\n */\n"
        "require_once __DIR__ . '/jezpress-licensing/load.php';\n"
        "add_action( 'plugins_loaded', static function () {\n"
        "\t\\JezPress\\Licensing\\Library::register( array( 'slug' => 'jezpress-libtwo', 'file' => __FILE__,"
        " 'name' => 'JezPress LibTwo', 'version' => '1.0.0' ) );\n}, 20 );\n"
    )
    old = work / "jezpress-oldone"
    old.mkdir()
    (old / "jezpress-oldone.php").write_text("<?php\n/**\n * Plugin Name: JezPress Old One (fixture)\n * Version: 1.0.0\n */\n")
    return two, old


def blueprint(slug: str) -> dict:
    steps: list[dict] = [
        {"step": "activatePlugin", "pluginPath": f"/wordpress/wp-content/plugins/{slug}"},
        {"step": "activatePlugin", "pluginPath": "/wordpress/wp-content/plugins/jezpress-libtwo"},
    ]
    for case in CASES:
        if case.startswith("@"):
            steps.append({"step": "wp-cli", "command": case[1:]})
            continue
        steps.append({"step": "runPHP", "code":
                      f"<?php define( 'JZFX_CASE', '{case}' ); define( 'JZFX_SLUG', '{slug}' ); define( 'JZFX_LIBTWO_VERSION', '{LIBTWO_VERSION}' ); require '/jzfx/licensing-cases.php';"})
    return {"steps": steps}


def run(php: str, plugin: Path, slug: str, two: Path, old: Path, work: Path) -> tuple[list[str], list[str], list[str]]:
    vdir = work / f"php{php}"
    results, tests, mu = vdir / "results", vdir / "tests", vdir / "mu"
    for d in (results, tests, mu):
        d.mkdir(parents=True)
    shutil.copy(HERE / "licensing-cases.php", tests / "licensing-cases.php")
    shutil.copy(HERE / "licensing-fixture.php", mu / "jzfx-fixture.php")
    (vdir / "blueprint.json").write_text(json.dumps(blueprint(slug), indent=1))

    cmd = ["wp-playground-cli", "run-blueprint", f"--php={php}", "--wp=latest", "--verbosity=quiet",
           "--mount-dir", str(plugin), f"/wordpress/wp-content/plugins/{slug}",
           "--mount-dir", str(two), "/wordpress/wp-content/plugins/jezpress-libtwo",
           "--mount-dir", str(old), "/wordpress/wp-content/plugins/jezpress-oldone",
           "--mount-dir", str(mu), "/wordpress/wp-content/mu-plugins",
           "--mount-dir", str(tests), "/jzfx",
           "--mount-dir", str(results), "/jzfx-results",
           "--blueprint", str(vdir / "blueprint.json")]
    proc = subprocess.run(cmd, cwd=vdir, capture_output=True, text=True, timeout=900)

    passes, fails, env = [], [], []
    for case in [c for c in CASES if not c.startswith("@")]:
        out = results / f"{case}.json"
        if not out.exists():
            fails.append(f"{case}: no result written (the case did not run or fataled)")
            continue
        data = json.loads(out.read_text())
        if data.get("error"):
            fails.append(f"{case}: {data['error']}")
        for check in data.get("checks", []):
            line = f"{case}: {check['what']}"
            if check["ok"]:
                passes.append(line)
            else:
                fails.append(f"{line}  (got: {check.get('got')})")
    if proc.returncode != 0 and not passes:
        tail = (proc.stdout + proc.stderr).strip().splitlines()[-15:]
        env.append("Playground run failed:\n    " + "\n    ".join(tail))
    elif proc.returncode != 0:
        tail = (proc.stdout + proc.stderr).strip().splitlines()[-6:]
        fails.append("Playground exited non-zero:\n    " + "\n    ".join(tail))
    return passes, fails, env


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--php", action="append", help="PHP version (repeatable). Default: 8.1 and 8.3.")
    ap.add_argument("--keep", action="store_true", help="Keep the work directory.")
    args = ap.parse_args()

    repo = Path.cwd()
    if not (repo / LIB_REL / "load.php").exists():
        print(f"No {LIB_REL}/load.php here - run from the plugin repo root.", file=sys.stderr)
        return 2
    if not find_playground():
        print("ENV: wp-playground-cli not found (npm install -g @wp-playground/cli).", file=sys.stderr)
        return 3

    work = Path(tempfile.mkdtemp(prefix="jzlic-"))
    verdict = 0
    try:
        plugin, slug = prepare_plugin(repo, work / "src")
        two, old = prepare_fixture_plugins(repo, work / "src")
        for php in args.php or ["8.1", "8.3"]:
            print(f"== PHP {php} ({slug})")
            passes, fails, env = run(php, plugin, slug, two, old, work)
            for line in passes:
                print(f"  PASS  {line}")
            for line in fails:
                print(f"  FAIL  {line}")
            for line in env:
                print(f"  ENV   {line}")
            if env:
                verdict = max(verdict, 3) if verdict != 1 else 1
            elif fails:
                verdict = 1
            print(f"  -> {len(passes)} passed, {len(fails)} failed")
    finally:
        if args.keep:
            print(f"Work directory kept: {work}")
        else:
            shutil.rmtree(work, ignore_errors=True)

    print({0: "PASS", 1: "FAIL", 3: "ENV (not a verdict on the plugin)"}[verdict])
    return verdict


if __name__ == "__main__":
    sys.exit(main())
