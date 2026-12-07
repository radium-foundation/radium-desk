#!/usr/bin/env bash
#
# Radium Desk — local backup retention / pruning (standalone).
#
# Scans the local runs directory and removes only runs that are older than
# 7 days and whose manifest confirms a verified Cloud upload. Dry-run by
# default. --execute is required to delete.
#
# Does not run backups, does not upload, and does not touch Cloud storage.
#
# Daily cron (03:30 IST), from the repository root:
#   ./bin/backup-prune-local.sh --execute
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

PHP_BIN="${PHP_BIN:-$(command -v php || true)}"
STAGING_ROOT="${BACKUP_STAGING_ROOT:-/var/backups/radium-desk}"
RUNS_DIR="${BACKUP_RUNS_DIR:-${STAGING_ROOT%/}/runs}"

EXECUTE=0
DRY_RUN_FLAG=0
DATE_FLAVOR=""
AS_OF_ID=""
AS_OF_EPOCH=""
KEEP_SECONDS=$((7 * 24 * 60 * 60))
MIN_VERIFIED_KEEP=3

RUN_IDS=()
RUN_PATHS=()
RUN_STATUSES=()
RUN_BYTES=()
RUN_COUNT=0
VERIFIED_IDS=()
VERIFIED_COUNT=0
PROTECTED_IDS=()
PROTECTED_COUNT=0

KEPT=0
PRUNED=0
SKIPPED=0
BYTES_ELIGIBLE=0
BYTES_RECLAIMED=0

log() {
    echo "backup-prune-local.sh: $*" >&2
}

die() {
    log "ERROR: $*"
    exit 1
}

usage() {
    cat >&2 <<'EOF'
Usage: backup-prune-local.sh [--dry-run | --execute]

Local backup retention. Dry-run by default; --execute required to delete.
Keeps runs from the last 7 days, always keeps the newest 3 verified runs,
and deletes an older run only when its manifest has phase=cloud_uploaded,
upload.status=completed, and upload.artifacts_verified=true.

Environment:
  BACKUP_STAGING_ROOT   (default /var/backups/radium-desk)
  BACKUP_RUNS_DIR       (default {BACKUP_STAGING_ROOT}/runs)
  BACKUP_PRUNE_AS_OF    (optional UTC backup_id used as "now")
  PHP_BIN

Cron (03:30 IST):
  ./bin/backup-prune-local.sh --execute
EOF
}

parse_args() {
    local arg
    for arg in "$@"; do
        case "$arg" in
            --execute)
                EXECUTE=1
                ;;
            --dry-run)
                DRY_RUN_FLAG=1
                ;;
            --help|-h)
                usage
                exit 0
                ;;
            *)
                usage
                die "unknown argument: ${arg}"
                ;;
        esac
    done

    if [[ "$EXECUTE" -eq 1 && "$DRY_RUN_FLAG" -eq 1 ]]; then
        die "Pass either --dry-run or --execute, not both."
    fi
}

detect_date_flavor() {
    if date -u -d "1970-01-01 00:00:00" +%s >/dev/null 2>&1; then
        DATE_FLAVOR="gnu"
    elif date -u -j -f "%Y-%m-%d %H:%M:%S" "1970-01-01 00:00:00" +%s >/dev/null 2>&1; then
        DATE_FLAVOR="bsd"
    else
        die "unable to parse UTC dates with this date(1)"
    fi
}

resolve_as_of() {
    if [[ -n "${BACKUP_PRUNE_AS_OF:-}" ]]; then
        AS_OF_ID="${BACKUP_PRUNE_AS_OF}"
    else
        AS_OF_ID="$(date -u +%Y%m%dT%H%M%SZ)"
    fi

    if [[ ! "$AS_OF_ID" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
        die "BACKUP_PRUNE_AS_OF must be a UTC backup_id (YYYYMMDDTHHMMSSZ)"
    fi

    AS_OF_EPOCH="$(backup_id_epoch "$AS_OF_ID")"
}

backup_id_epoch() {
    local backup_id="$1"
    local ymd hms

    if [[ ! "$backup_id" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
        die "invalid backup id: ${backup_id}"
    fi

    ymd="${backup_id:0:4}-${backup_id:4:2}-${backup_id:6:2}"
    hms="${backup_id:9:2}:${backup_id:11:2}:${backup_id:13:2}"

    case "$DATE_FLAVOR" in
        gnu) date -u -d "${ymd} ${hms}" +%s ;;
        bsd) date -u -j -f "%Y-%m-%d %H:%M:%S" "${ymd} ${hms}" +%s ;;
        *) die "date flavor not detected" ;;
    esac
}

canon_dir() {
    local path="$1"
    local canon

    canon="$(cd "$path" && pwd -P)"
    [[ -n "$canon" ]] || die "unable to resolve path: ${path}"
    printf '%s' "$canon"
}

php_line() {
    [[ -n "$PHP_BIN" ]] || die "php is required"
    "$PHP_BIN" "$@" 2>/dev/null | tail -n 1
}

assert_safe_runs_dir() {
    local canon

    [[ "$RUNS_DIR" == /* ]] || die "BACKUP_RUNS_DIR must be an absolute path"
    [[ "$RUNS_DIR" != *..* ]] || die "BACKUP_RUNS_DIR must not contain .."
    [[ -d "$RUNS_DIR" ]] || die "runs directory does not exist: ${RUNS_DIR}"
    [[ ! -L "$RUNS_DIR" ]] || die "runs directory must not be a symlink: ${RUNS_DIR}"

    canon="$(canon_dir "$RUNS_DIR")"
    case "$canon" in
        /|/tmp|/private/tmp|/var|/var/backups|/home|/root|/Users|/etc|/usr|/bin|/sbin)
            die "refusing to prune unsafe runs directory: ${canon}"
            ;;
    esac

    [[ "$(basename "$canon")" == "runs" ]] || die "runs directory must be named runs: ${canon}"
    [[ "$canon" == /*/* ]] || die "runs directory is too shallow: ${canon}"

    RUNS_DIR="$canon"
}

dir_bytes() {
    local dir="$1"

    php_line -r '
        $dir = $argv[1];
        if (! is_dir($dir) || is_link($dir)) {
            echo "0";
            exit(0);
        }
        $total = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || ! $file->isFile()) {
                continue;
            }
            $total += $file->getSize();
        }
        echo (string) $total;
    ' "$dir"
}

manifest_status() {
    local manifest="$1"

    if [[ -L "$manifest" ]]; then
        printf 'symlink-manifest'
        return 0
    fi
    if [[ ! -f "$manifest" ]]; then
        printf 'no-manifest'
        return 0
    fi

    php_line -r '
        $data = json_decode((string) file_get_contents($argv[1]), true);
        if (! is_array($data)) {
            echo "invalid-manifest";
            exit(0);
        }
        $phase = (string) ($data["phase"] ?? "");
        $upload = $data["upload"] ?? null;
        $status = is_array($upload) ? (string) ($upload["status"] ?? "") : "";
        $verified = is_array($upload) && (($upload["artifacts_verified"] ?? null) === true);
        if ($phase === "cloud_uploaded" && $status === "completed" && $verified) {
            echo "verified";
            exit(0);
        }
        if ($phase === "local_staging") {
            echo "local-staging";
            exit(0);
        }
        if ($phase !== "cloud_uploaded") {
            echo "not-uploaded";
            exit(0);
        }
        if ($status !== "completed") {
            echo "upload-incomplete";
            exit(0);
        }
        echo "unverified";
    ' "$manifest"
}

is_protected() {
    local needle="$1"
    local i=0

    while [[ "$i" -lt "$PROTECTED_COUNT" ]]; do
        if [[ "${PROTECTED_IDS[$i]}" == "$needle" ]]; then
            return 0
        fi
        i=$((i + 1))
    done

    return 1
}

record_run() {
    local id="$1"
    local path="$2"
    local status="$3"
    local bytes="$4"

    RUN_IDS[$RUN_COUNT]="$id"
    RUN_PATHS[$RUN_COUNT]="$path"
    RUN_STATUSES[$RUN_COUNT]="$status"
    RUN_BYTES[$RUN_COUNT]="$bytes"
    RUN_COUNT=$((RUN_COUNT + 1))

    if [[ "$status" == "verified" ]]; then
        VERIFIED_IDS[$VERIFIED_COUNT]="$id"
        VERIFIED_COUNT=$((VERIFIED_COUNT + 1))
    fi
}

scan_runs() {
    local path base status bytes

    shopt -s nullglob
    for path in "$RUNS_DIR"/*; do
        base="$(basename "$path")"
        if [[ -L "$path" ]]; then
            record_run "$base" "$path" "symlink" 0
            continue
        fi
        if [[ ! -d "$path" ]]; then
            continue
        fi
        if [[ ! "$base" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
            record_run "$base" "$path" "unexpected-name" 0
            continue
        fi

        status="$(manifest_status "${path}/manifest.json")"
        bytes="$(dir_bytes "$path")"
        record_run "$base" "$path" "$status" "$bytes"
    done
    shopt -u nullglob
}

protect_newest_verified() {
    local id

    PROTECTED_COUNT=0
    if [[ "$VERIFIED_COUNT" -eq 0 ]]; then
        return 0
    fi

    while IFS= read -r id; do
        [[ -n "$id" ]] || continue
        PROTECTED_IDS[$PROTECTED_COUNT]="$id"
        PROTECTED_COUNT=$((PROTECTED_COUNT + 1))
        if [[ "$PROTECTED_COUNT" -ge "$MIN_VERIFIED_KEEP" ]]; then
            break
        fi
    done < <(printf '%s\n' "${VERIFIED_IDS[@]}" | sort -r)
}

delete_run() {
    local path="$1"
    local id="$2"
    local parent runs

    [[ ! -L "$path" ]] || die "refusing to delete symlink ${id}"
    [[ -d "$path" ]] || die "refusing to delete missing run ${id}"
    [[ "$(basename "$path")" == "$id" ]] || die "refusing to delete ${path}"
    [[ "$id" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] || die "refusing to delete unexpected name ${id}"

    parent="$(cd "$(dirname "$path")" && pwd -P)"
    runs="$(cd "$RUNS_DIR" && pwd -P)"
    [[ "$parent" == "$runs" ]] || die "refusing to delete outside runs: ${path}"

    rm -rf -- "$path"
}

classify_and_apply() {
    local i=0 id path status bytes age epoch reason

    while [[ "$i" -lt "$RUN_COUNT" ]]; do
        id="${RUN_IDS[$i]}"
        path="${RUN_PATHS[$i]}"
        status="${RUN_STATUSES[$i]}"
        bytes="${RUN_BYTES[$i]}"
        reason=""

        if [[ ! "$id" =~ ^[0-9]{8}T[0-9]{6}Z$ ]]; then
            reason="$status"
            log "skip ${id} ${reason}"
            SKIPPED=$((SKIPPED + 1))
            i=$((i + 1))
            continue
        fi

        epoch="$(backup_id_epoch "$id")"
        age=$((AS_OF_EPOCH - epoch))

        if [[ "$age" -le "$KEEP_SECONDS" ]]; then
            log "keep ${id} within-7-days"
            KEPT=$((KEPT + 1))
        elif is_protected "$id"; then
            log "keep ${id} newest-verified"
            KEPT=$((KEPT + 1))
        elif [[ "$status" == "verified" ]]; then
            log "prune ${id} ${bytes}"
            PRUNED=$((PRUNED + 1))
            BYTES_ELIGIBLE=$((BYTES_ELIGIBLE + bytes))
            if [[ "$EXECUTE" -eq 1 ]]; then
                delete_run "$path" "$id"
                BYTES_RECLAIMED=$((BYTES_RECLAIMED + bytes))
            fi
        else
            reason="$status"
            log "skip ${id} ${reason}"
            SKIPPED=$((SKIPPED + 1))
        fi

        i=$((i + 1))
    done
}

summarize() {
    local mode="dry-run"

    if [[ "$EXECUTE" -eq 1 ]]; then
        mode="execute"
    fi

    log "mode=${mode} kept=${KEPT} pruned=${PRUNED} skipped=${SKIPPED} bytes_reclaimed=${BYTES_RECLAIMED} bytes_eligible=${BYTES_ELIGIBLE}"
    if [[ "$EXECUTE" -ne 1 ]]; then
        log "no local runs were deleted (dry-run)"
    fi
}

main() {
    parse_args "$@"
    detect_date_flavor
    assert_safe_runs_dir
    resolve_as_of

    if [[ "$EXECUTE" -eq 1 ]]; then
        log "EXECUTE mode — verified local runs older than 7 days will be deleted"
    else
        log "dry-run — no local runs will be deleted"
    fi

    scan_runs
    protect_newest_verified
    classify_and_apply
    summarize
}

main "$@"
