#!/usr/bin/env bash
#
# Regression tests for bin/backup-prune-local.sh
#
# Run: bash tests/scripts/backup-prune-local.test.sh
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
AS_OF="20261207T120000Z"
SCRIPT="$ROOT/bin/backup-prune-local.sh"

fail() { echo "FAIL: $*" >&2; exit 1; }
pass() { echo "PASS: $*"; }

[[ -x "$SCRIPT" ]] || fail "backup-prune-local.sh missing or not executable"
bash -n "$SCRIPT" || fail "backup-prune-local.sh syntax check failed"
pass "script syntax valid"

command -v php >/dev/null 2>&1 || fail "php is required for tests"
grep -q 'backup-prune-local' "$ROOT/bin/backup-run.sh" && fail "backup-run.sh must not invoke local prune"
pass "backup-run.sh left unchanged"

if "$SCRIPT" --dry-run --execute >/dev/null 2>&1; then
    fail "both flags should be rejected"
fi
pass "rejects --dry-run with --execute"

TMP_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/radium-prune-local.XXXXXX")"
trap 'rm -rf "$TMP_ROOT"' EXIT

STAGING="$TMP_ROOT/staging"
RUNS="$STAGING/runs"
OUTSIDE="$TMP_ROOT/outside-target"
mkdir -p "$RUNS" "$OUTSIDE"
printf 'keep-me' >"$OUTSIDE/marker"

write_manifest() {
    local dir="$1"
    local phase="$2"
    local upload_status="$3"
    local verified="$4"
    local top_level="${5:-0}"

    php -r '
        $dir = $argv[1];
        $phase = $argv[2];
        $uploadStatus = $argv[3];
        $verified = $argv[4] === "1";
        $topLevel = $argv[5] === "1";
        $id = basename($dir);
        $manifest = [
            "backup_id" => $id,
            "phase" => $phase,
        ];
        if ($uploadStatus !== "") {
            $upload = ["status" => $uploadStatus];
            if (! $topLevel) {
                $upload["artifacts_verified"] = $verified;
            }
            $manifest["upload"] = $upload;
        }
        if ($topLevel) {
            $manifest["artifacts_verified"] = $verified;
        }
        file_put_contents($dir . "/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    ' "$dir" "$phase" "$upload_status" "$verified" "$top_level"
}

make_run() {
    local id="$1"
    local dir="$RUNS/$id"
    mkdir -p "$dir"
    printf '%100s' '' >"$dir/payload.bin"
    printf '%s' "$dir"
}

# Within 7 days — never deleted.
write_manifest "$(make_run 20261207T080000Z)" cloud_uploaded completed 1
write_manifest "$(make_run 20261202T080000Z)" cloud_uploaded completed 1
write_manifest "$(make_run 20261206T080000Z)" local_staging "" 0
mkdir -p "$RUNS/20261204T080000Z"
printf '%100s' '' >"$RUNS/20261204T080000Z/payload.bin"
write_manifest "$(make_run 20261130T120000Z)" local_staging "" 0

# Older than 7 days. Newest 3 verified are 20261207, 20261202, and this one.
write_manifest "$(make_run 20261120T080000Z)" cloud_uploaded completed 1
# Eligible to prune.
write_manifest "$(make_run 20261101T080000Z)" cloud_uploaded completed 1
write_manifest "$(make_run 20261001T080000Z)" cloud_uploaded completed 1
# Unsafe to prune.
write_manifest "$(make_run 20260901T080000Z)" local_staging "" 0
mkdir -p "$RUNS/20260801T080000Z"
printf '%100s' '' >"$RUNS/20260801T080000Z/payload.bin"
write_manifest "$(make_run 20260701T080000Z)" cloud_uploaded completed 0
write_manifest "$(make_run 20260601T080000Z)" cloud_uploaded uploading 1
ln -s "$OUTSIDE" "$RUNS/20260501T080000Z"
write_manifest "$(make_run 20260515T080000Z)" cloud_uploaded completed 1 1

run_prune() {
    env BACKUP_STAGING_ROOT="$STAGING" BACKUP_PRUNE_AS_OF="$AS_OF" "$SCRIPT" "$@" 2>&1
}

DRY="$(run_prune --dry-run)"
printf '%s\n' "$DRY" | grep -q 'mode=dry-run kept=6 pruned=2 skipped=6 ' || fail "dry-run summary mismatch: $DRY"
printf '%s\n' "$DRY" | grep -q 'bytes_reclaimed=0 ' || fail "dry-run reclaimed bytes: $DRY"
printf '%s\n' "$DRY" | grep -q 'no local runs were deleted' || fail "dry-run deleted unexpectedly"
[[ -d "$RUNS/20261101T080000Z" ]] || fail "dry-run removed an eligible run"
[[ -d "$RUNS/20261207T080000Z" ]] || fail "dry-run removed a recent run"
[[ -d "$RUNS/20260801T080000Z" ]] || fail "dry-run removed a run with no manifest"
[[ -L "$RUNS/20260501T080000Z" ]] || fail "dry-run removed a symlink"
[[ -f "$OUTSIDE/marker" ]] || fail "dry-run followed a symlink"
pass "dry-run keeps recent, unverified, and newest verified runs"

ELIGIBLE="$(printf '%s\n' "$DRY" | sed -n 's/.*bytes_eligible=\([0-9][0-9]*\).*/\1/p' | tail -n 1)"
[[ -n "$ELIGIBLE" && "$ELIGIBLE" -gt 0 ]] || fail "dry-run bytes_eligible missing: $DRY"

EXEC="$(run_prune --execute)"
printf '%s\n' "$EXEC" | grep -q "mode=execute kept=6 pruned=2 skipped=6 bytes_reclaimed=${ELIGIBLE} bytes_eligible=${ELIGIBLE}" \
    || fail "execute summary mismatch: $EXEC"
[[ ! -d "$RUNS/20261101T080000Z" ]] || fail "execute left an old verified run"
[[ ! -d "$RUNS/20261001T080000Z" ]] || fail "execute left a second old verified run"
[[ -d "$RUNS/20261207T080000Z" ]] || fail "execute removed a run inside 7 days"
[[ -d "$RUNS/20261202T080000Z" ]] || fail "execute removed a second recent verified run"
[[ -d "$RUNS/20261206T080000Z" ]] || fail "execute removed local_staging inside 7 days"
[[ -d "$RUNS/20261204T080000Z" ]] || fail "execute removed a recent run with no manifest"
[[ -d "$RUNS/20261130T120000Z" ]] || fail "execute removed a run exactly 7 days old"
[[ -d "$RUNS/20261120T080000Z" ]] || fail "execute removed one of the newest 3 verified runs"
[[ -d "$RUNS/20260901T080000Z" ]] || fail "execute removed an old local_staging run"
[[ -d "$RUNS/20260801T080000Z" ]] || fail "execute removed an old run with no manifest"
[[ -d "$RUNS/20260701T080000Z" ]] || fail "execute removed an unverified upload"
[[ -d "$RUNS/20260601T080000Z" ]] || fail "execute removed an incomplete upload"
[[ -d "$RUNS/20260515T080000Z" ]] || fail "execute removed a run without nested artifacts_verified"
[[ -L "$RUNS/20260501T080000Z" ]] || fail "execute removed a symlink run"
[[ -f "$OUTSIDE/marker" ]] || fail "execute deleted the symlink target"
pass "execute prunes only old verified cloud_uploaded runs"

DEFAULT="$(env BACKUP_STAGING_ROOT="$STAGING" BACKUP_PRUNE_AS_OF="$AS_OF" "$SCRIPT" 2>&1)"
printf '%s\n' "$DEFAULT" | grep -q 'mode=dry-run' || fail "default mode is not dry-run"
[[ -d "$RUNS/20261207T080000Z" ]] || fail "default invocation deleted a run"
pass "default invocation is dry-run"

UNSAFE="$TMP_ROOT/not-runs"
mkdir -p "$UNSAFE"
if env BACKUP_RUNS_DIR="$UNSAFE" "$SCRIPT" --dry-run >/dev/null 2>&1; then
    fail "non-runs directory should be rejected"
fi
pass "rejects a directory that is not named runs"

echo "All backup-prune-local checks passed."
