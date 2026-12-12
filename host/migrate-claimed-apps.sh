#!/usr/bin/env bash
#
# Rames — Pindahkan direktori app hasil `claim`/`adopt` ke root app agent.
#
# Latar: `claim`/`adopt` hanya menyelaraskan metadata + secret; direktori app
# tetap di root control plane lama (mis. /opt/rames/apps/<app>) sementara agent
# memakai root-nya sendiri (mis. /opt/rames-agent/apps/<app>). Akibatnya
# deploy/start/rebuild berikutnya ditolak agent:
#   "Direktori artefak app (...) sudah ada dan bukan clone git" atau
#   "...sudah ada dan bukan milik app ini (tanpa penanda kepemilikan)".
#
# Skrip ini TIDAK menghapus apa pun: sumber tetap utuh, direktori tujuan yang
# sudah ada diarsipkan (rename .bak-<timestamp>), dan cadangan tar dibuat lebih
# dulu. Default = DRY-RUN; perubahan hanya terjadi dengan `--apply`.
#
# Perilaku per jenis app (menentukan aturan materialisasi agent):
#   - repo Git (punya remote `origin`): direktori disalin apa adanya (termasuk
#     `.git`) lalu kepemilikannya disamakan dengan user container agent, sebab
#     agent menganggap direktori sah hanya bila `git -C <dir> remote get-url
#     origin` berhasil DI DALAM container.
#   - compose (tanpa repo): direktori TIDAK disalin utuh — agent menolak
#     direktori non-kosong tanpa penanda `.rames-artifact.json`. Direktori lama
#     hanya diarsipkan; setelah "Deploy Ulang" berhasil, salin data bind secara
#     manual (perintahnya dicetak skrip).
#
# Pemakaian:
#   ./host/migrate-claimed-apps.sh --from /opt/rames/apps --apps "cpjunior bitoko"
#   ./host/migrate-claimed-apps.sh --from /opt/rames/apps --all --apply
#   ./host/migrate-claimed-apps.sh --help
#
# Wajib dijalankan sebagai root di HOST tempat agent berjalan (bukan di dalam
# container): skrip memakai rsync/chown pada filesystem host.
set -euo pipefail

PROG="$(basename "$0")"
FROM_DIR="/opt/rames/apps"
TO_DIR="/opt/rames-agent/apps"
CONTAINER="rames-agent"
BACKUP_DIR="/root/rames-appdir-backups"
OWNER=""
APPLY=0
ASSUME_YES=0
ALL=0
APPS=()

usage() {
    cat <<EOF
$PROG — pindahkan direktori app hasil claim/adopt ke root app agent (host sama).

Opsi:
  --from DIR       Root app control plane lama (default: $FROM_DIR)
  --to DIR         Root app agent (default: $TO_DIR)
  --container N    Nama container agent (default: $CONTAINER) — dipakai untuk
                   menentukan owner dan memverifikasi clone
  --owner UID:GID  Owner direktori tujuan (default: user di dalam container)
  --app NAME       App yang diproses (boleh diulang)
  --apps "A B"     Daftar app dipisah spasi
  --all            Proses semua direktori di --from
  --apply          Benar-benar mengubah (default: dry-run)
  --yes            Tanpa konfirmasi interaktif
  --backup-dir DIR Direktori cadangan tar (default: $BACKUP_DIR)
  -h, --help       Bantuan ini

Contoh:
  $PROG --from /opt/rames/apps --apps "cpjunior bitoko"            # dry-run
  $PROG --from /opt/rames/apps --apps "cpjunior bitoko" --apply
EOF
}

log() { printf '%s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

need_root() {
    [ "$(id -u)" -eq 0 ] || die "jalankan sebagai root (sudo $PROG ...)"
}

parse_args() {
    while [ $# -gt 0 ]; do
        case "$1" in
            --from) FROM_DIR="${2:?--from butuh nilai}"; shift 2 ;;
            --to) TO_DIR="${2:?--to butuh nilai}"; shift 2 ;;
            --container) CONTAINER="${2:?--container butuh nilai}"; shift 2 ;;
            --owner) OWNER="${2:?--owner butuh nilai}"; shift 2 ;;
            --app) APPS+=("${2:?--app butuh nilai}"); shift 2 ;;
            --apps)
                read -r -a _list <<< "${2:?--apps butuh nilai}"
                APPS+=("${_list[@]}")
                shift 2
                ;;
            --all) ALL=1; shift ;;
            --apply) APPLY=1; shift ;;
            --yes) ASSUME_YES=1; shift ;;
            --backup-dir) BACKUP_DIR="${2:?--backup-dir butuh nilai}"; shift 2 ;;
            -h|--help) usage; exit 0 ;;
            *) die "opsi tidak dikenal: $1 (lihat --help)" ;;
        esac
    done
}

container_running() {
    command -v docker >/dev/null 2>&1 || return 1
    [ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null)" = "true" ]
}

resolve_owner() {
    if [ -n "$OWNER" ]; then
        printf '%s' "$OWNER"
        return 0
    fi
    local uid gid
    uid="$(docker exec "$CONTAINER" id -u 2>/dev/null || true)"
    gid="$(docker exec "$CONTAINER" id -g 2>/dev/null || true)"
    [ -n "$uid" ] && [ -n "$gid" ] || return 1
    printf '%s:%s' "$uid" "$gid"
}

# Klasifikasi WAJIB memastikan direktori itu punya repo SENDIRI.
# `git -C <dir> remote get-url origin` saja tidak cukup: git menelusuri ke
# direktori induk, dan root control plane lama biasanya berada DI DALAM repo
# Rames — semua direktori app akan tampak "repo" dengan remote repo Rames.
app_kind() {
    local dir="$1" top other
    [ -d "$dir/.git" ] || { printf 'compose'; return 0; }
    top="$(git -C "$dir" rev-parse --show-toplevel 2>/dev/null || true)"
    [ -n "$top" ] || { printf 'compose'; return 0; }
    other="$(realpath -e "$dir" 2>/dev/null || printf '%s' "$dir")"
    top="$(realpath -e "$top" 2>/dev/null || printf '%s' "$top")"
    if [ "$top" = "$other" ] && git -C "$dir" remote get-url origin >/dev/null 2>&1; then
        printf 'repo'
        return 0
    fi
    printf 'compose'
}

collect_apps() {
    if [ "${#APPS[@]}" -gt 0 ]; then
        printf '%s\n' "${APPS[@]}"
        return 0
    fi
    [ "$ALL" -eq 1 ] || die "tentukan app: --app NAME, --apps \"A B\", atau --all"
    local entry
    for entry in "$FROM_DIR"/*/; do
        [ -d "$entry" ] || continue
        basename "$entry"
    done
}

validate_name() {
    local name="$1"
    [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || die "nama app tidak sah: $name"
}

main() {
    parse_args "$@"
    need_root

    [ -d "$FROM_DIR" ] || die "direktori sumber tidak ada: $FROM_DIR"
    [ -d "$TO_DIR" ] || die "direktori tujuan tidak ada: $TO_DIR (agent belum terpasang?)"

    local owner
    if [ "$APPLY" -eq 1 ]; then
        container_running || die "container agent '$CONTAINER' tidak berjalan — nyalakan dulu (docker compose -f docker-compose.agent.yml -p rames-agent up -d)"
        owner="$(resolve_owner)" || die "gagal menentukan owner container; isi manual dengan --owner UID:GID"
        mkdir -p "$BACKUP_DIR"
        chmod 700 "$BACKUP_DIR" 2>/dev/null || true
    else
        owner="$(resolve_owner 2>/dev/null || true)"
        [ -n "$owner" ] || owner="<uid:gid container $CONTAINER>"
    fi

    local stamp run_ok=0 run_fail=0 name src dst kind backup archive
    stamp="$(date +%Y%m%d-%H%M%S)"

    log "mode           : $([ "$APPLY" -eq 1 ] && echo APPLY || echo 'DRY-RUN (tambahkan --apply)')"
    log "from           : $FROM_DIR"
    log "to             : $TO_DIR"
    log "container      : $CONTAINER"
    log "owner tujuan   : $owner"
    [ "$APPLY" -eq 1 ] && log "backup dir     : $BACKUP_DIR"
    log ""

    mapfile -t targets < <(collect_apps)
    [ "${#targets[@]}" -gt 0 ] || die "tidak ada app untuk diproses"

    for name in "${targets[@]}"; do
        validate_name "$name"
        src="$FROM_DIR/$name"
        dst="$TO_DIR/$name"

        if [ ! -d "$src" ]; then
            log "[SKIP] $name — sumber tidak ada ($src)"
            run_fail=$((run_fail + 1))
            continue
        fi
        if [ -L "$src" ]; then
            log "[SKIP] $name — sumber berupa symlink"
            run_fail=$((run_fail + 1))
            continue
        fi

        kind="$(app_kind "$src")"
        log "[PLAN] $name ($kind)"

        if [ "$APPLY" -eq 0 ]; then
            log "       src=$src dst=$dst owner=$owner"
            case "$kind" in
                repo) log "       aksi: arsipkan tujuan (bila ada) → tar cadangan → rsync (termasuk .git) → chown → verifikasi git di container" ;;
                compose) log "       aksi: arsipkan tujuan (bila ada) → tar cadangan → (tanpa rsync) deploy ulang dari dashboard → salin data bind manual" ;;
            esac
            continue
        fi

        if [ "$ASSUME_YES" -eq 0 ]; then
            local answer
            read -r -p "       lanjutkan? [y/N] " answer
            case "$answer" in
                y|Y) ;;
                *) log "       dilewati atas permintaan operator"; continue ;;
            esac
        fi

        backup="$BACKUP_DIR/$name-$stamp.tgz"
        if ! tar czf "$backup" -C "$FROM_DIR" "$name"; then
            log "[FAIL] $name — gagal membuat cadangan ($backup)"
            run_fail=$((run_fail + 1))
            continue
        fi
        log "       cadangan: $backup"

        if [ -e "$dst" ]; then
            archive="$dst.bak-$stamp"
            if ! mv "$dst" "$archive"; then
                log "[FAIL] $name — gagal mengarsipkan direktori tujuan ($dst)"
                run_fail=$((run_fail + 1))
                continue
            fi
            log "       arsip tujuan: $archive"
        fi

        if [ "$kind" = "repo" ]; then
            if ! rsync -aHAX -- "$src/" "$dst/"; then
                log "[FAIL] $name — rsync gagal; direktori tujuan mungkin tidak lengkap"
                run_fail=$((run_fail + 1))
                continue
            fi
            if ! chown -R "$owner" -- "$dst" 2>/dev/null; then
                log "[FAIL] $name — chown gagal"
                run_fail=$((run_fail + 1))
                continue
            fi
            if docker exec "$CONTAINER" git -C "$dst" remote get-url origin >/dev/null 2>&1; then
                log "[ OK ] $name — direktori siap; tekan Rebuild di dashboard"
                run_ok=$((run_ok + 1))
            else
                log "[WARN] $name — rsync+chown selesai, tetapi 'git -C $dst remote get-url origin' gagal DI DALAM container $CONTAINER."
                log "       Periksa: docker exec $CONTAINER sh -lc 'git -C $dst remote -v; id; ls -a $dst | head'"
                log "       Bila 'dubious ownership': owner tujuan harus sama dengan user container (sekarang $owner)."
                run_fail=$((run_fail + 1))
            fi
        else
            log "[ OK ] $name — direktori lama diarsipkan; agent akan membuat direktori baru saat Deploy Ulang."
            log "       Setelah Deploy Ulang sukses, salin data bind bila ada:"
            log "         rsync -aHAX --exclude='.rames-artifact.json' --exclude='docker-compose*.yml' \\"
            log "           '$src/' '$dst/' && chown -R $owner '$dst'"
            run_ok=$((run_ok + 1))
        fi
        log ""
    done

    log "ringkasan: siap=$run_ok bermasalah=$run_fail"
    if [ "$APPLY" -eq 0 ]; then
        log "(dry-run — tidak ada yang diubah; ulangi dengan --apply)"
    fi
    [ "$run_fail" -eq 0 ] || exit 1
}

main "$@"
