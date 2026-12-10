#!/usr/bin/env bash
#
# Rames — Backup STATE dashboard harian ke S3 via restic (host) — Fase 1 relokasi
#
# Dijalankan terjadwal oleh systemd timer (host/systemd/state-backup.timer),
# memicu worker di dalam container dashboard:
#
#   docker exec <container> php cli/relocate.php backup
#
# Seluruh logika backup state (repo restic state, isi snapshot, retensi) ada di
# cli/relocate.php; skrip ini HANYA menjembatani timer host → worker container
# (pola host/backup.sh, SPECS §8a). CLI exit 0 juga saat fitur BELUM
# dikonfigurasi (mencetak SKIP) — itu bukan kegagalan; exit ≠0 hanya untuk
# kegagalan nyata. Log ditulis ke stdout sehingga tertangkap systemd journal:
#
#   journalctl -u state-backup.service
#
# Dipasang oleh host/install.sh sebagai systemd timer
# (host/systemd/state-backup.{service,timer}).
#
# Konfigurasi via environment (bisa di-set di /etc/rames/state-backup.env):
#   STATE_BACKUP_HOST_CONTAINER  nama container dashboard     (default: rames-webman)
#   DOCKER                       binary docker host           (default: docker)
#   STATE_BACKUP_TIMEOUT         batas tunggu run, detik      (default: 2100)
#
# Kredensial S3 & password repo state TIDAK dibaca di sini: nilainya diteruskan
# ke container lewat `environment:` compose (RESTIC_STATE_*/AWS_*), dan password
# repo state WAJIB disimpan di luar server (RESTIC_STATE_PASSWORD_FILE, chmod
# 0600). JANGAN menyimpan secret di file env host ini — ia dapat dibaca proses lain.
#
# Sengaja TANPA `set -e`: bila worker gagal kita ingin melihat diagnostik dan
# meneruskan exit code-nya (pola host/backup.sh), bukan mati senyap.

set -uo pipefail

log() { echo "[$(date '+%F %T')] $*"; }

STATE_BACKUP_HOST_CONTAINER="${STATE_BACKUP_HOST_CONTAINER:-rames-webman}"
DOCKER="${DOCKER:-docker}"
STATE_BACKUP_TIMEOUT="${STATE_BACKUP_TIMEOUT:-2100}"

command -v "$DOCKER" >/dev/null 2>&1 || { log "Perintah 'docker' tidak ditemukan."; exit 1; }

# Container harus benar-benar berjalan sebelum `docker exec` (hindari pesan
# membingungkan dari docker bila dashboard sedang mati/di-recreate).
running="$("$DOCKER" inspect -f '{{.State.Running}}' "$STATE_BACKUP_HOST_CONTAINER" 2>/dev/null)"
if [ "$running" != "true" ]; then
    log "Container dashboard '$STATE_BACKUP_HOST_CONTAINER' tidak berjalan — backup state dilewati."
    exit 1
fi

log "Menjalankan backup state dashboard: docker exec $STATE_BACKUP_HOST_CONTAINER php cli/relocate.php backup"

if command -v timeout >/dev/null 2>&1; then
    timeout --signal=TERM "$STATE_BACKUP_TIMEOUT" \
        "$DOCKER" exec "$STATE_BACKUP_HOST_CONTAINER" php cli/relocate.php backup
    rc=$?
else
    "$DOCKER" exec "$STATE_BACKUP_HOST_CONTAINER" php cli/relocate.php backup
    rc=$?
fi

if [ "$rc" -eq 124 ]; then
    log "Backup state melewati batas waktu ${STATE_BACKUP_TIMEOUT}s — proses dihentikan."
fi

if [ "$rc" -ne 0 ]; then
    log "Backup state GAGAL (exit $rc). Cek: journalctl -u state-backup.service dan runtime/state-backup/status.json."
    exit "$rc"
fi

log "Backup state selesai (exit 0)."
exit 0
