#!/bin/bash
# ============================================================================
#  Penjaga proses website Semesta Teknologi Utama (Next.js di 127.0.0.1:3000).
#  Dijalankan cron (*/6): menyalakan aplikasi bila tidak berjalan/tidak merespons.
#  Menggantikan systemd/pm2 yang tidak tersedia di shared hosting.
#
#  Mengapa tidak cukup `kill -0 PID`:
#  setelah proses mati, nomor PID-nya bisa dipakai ulang oleh proses lain di
#  akun yang sama (aplikasi lain, PHP, cron). `kill -0` lalu tetap berhasil dan
#  penjaga mengira situs hidup, padahal port 3000 kosong. Karena itu yang
#  diperiksa adalah (1) PID benar-benar proses `next` dari folder aplikasi ini
#  dan (2) port 3000 benar-benar menjawab HTTP.
# ============================================================================
HOME_DIR=/home/semestat
APP_DIR=$HOME_DIR/stuweb-src
PIDFILE=$HOME_DIR/stuweb.pid
LOG=$HOME_DIR/stuweb-app.log
STATUS=$HOME_DIR/stuweb-status.txt
PORT=3000

# Hanya satu penjaga berjalan pada satu waktu.
exec 9>"$HOME_DIR/.stu-runner.lock"
flock -n 9 || exit 0

# Jangan jalan sebelum pemasangan selesai.
[ -f "$HOME_DIR/stu-deploy.done" ] || exit 0
[ -d "$APP_DIR/.next" ] || exit 0

export PATH="$HOME_DIR/.local/share/mise/shims:$HOME_DIR/.local/bin:$PATH"

# Batasi ukuran log (simpan 1 MB terakhir bila lewat 5 MB).
if [ -f "$LOG" ] && [ "$(stat -c%s "$LOG" 2>/dev/null || echo 0)" -gt 5242880 ]; then
  tail -c 1048576 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"
fi

# Apakah PID ini proses Next.js milik folder aplikasi ini?
is_ours() {
  local p="$1"
  [ -n "$p" ] && [ -d "/proc/$p" ] || return 1
  [ "$(readlink "/proc/$p/cwd" 2>/dev/null)" = "$APP_DIR" ] || return 1
  tr '\0' ' ' < "/proc/$p/cmdline" 2>/dev/null | grep -q 'next'
}

# Cari proses Next.js aplikasi ini walau berkas PID hilang/salah.
find_ours() {
  local d p
  for d in /proc/[0-9]*; do
    p=${d#/proc/}
    is_ours "$p" && { echo "$p"; return 0; }
  done
  return 1
}

# Apakah port 3000 menjawab HTTP? (kode apa pun selain 000 = hidup)
responding() {
  local code
  code=$(curl -s -o /dev/null -w '%{http_code}' -m 15 "http://127.0.0.1:$PORT/" 2>/dev/null)
  [ -n "$code" ] && [ "$code" != "000" ]
}

stop_pid() {
  local p="$1"
  is_ours "$p" || return 0
  kill "$p" 2>/dev/null
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    sleep 1
    [ -d "/proc/$p" ] || return 0
  done
  kill -9 "$p" 2>/dev/null
  sleep 1
}

note() { echo "$(date '+%F %T') $*" > "$STATUS"; }

PID=$(cat "$PIDFILE" 2>/dev/null)

# 1. Berkas PID menunjuk proses kita dan port menjawab -> sehat.
if is_ours "$PID" && responding; then
  note "OK pid=$PID"
  exit 0
fi

# 2. Proses kita ada tetapi PID-nya lain (berkas PID basi) -> perbaiki berkas.
REAL=$(find_ours)
if [ -n "$REAL" ] && responding; then
  echo "$REAL" > "$PIDFILE"
  note "OK pid=$REAL (berkas PID diperbaiki, sebelumnya $PID)"
  exit 0
fi

# 3. Proses kita ada tetapi tidak menjawab -> beri satu kesempatan lagi, lalu matikan.
if [ -n "$REAL" ]; then
  sleep 10
  if responding; then
    echo "$REAL" > "$PIDFILE"
    note "OK pid=$REAL (sempat lambat)"
    exit 0
  fi
  echo "=== proses $REAL tidak merespons, dimatikan $(date) ===" >> "$LOG"
  stop_pid "$REAL"
fi

# 4. Port 3000 dipakai proses lain? Jangan bentrok, catat saja.
if responding; then
  note "PERINGATAN: port $PORT dijawab proses lain, bukan aplikasi ini (pid berkas=$PID)"
  exit 0
fi

# 5. Nyalakan.
export NODE_ENV=production
export PORT
export HOSTNAME=127.0.0.1
export NODE_OPTIONS="--max-old-space-size=512"
export NEXT_TELEMETRY_DISABLED=1

cd "$APP_DIR" || { note "GAGAL: folder $APP_DIR tidak ada"; exit 1; }

OLDCMD=$(tr '\0' ' ' < "/proc/$PID/cmdline" 2>/dev/null | cut -c1-120)
echo "=== menyalakan aplikasi $(date) (pid lama=$PID, kini dipakai: ${OLDCMD:-tidak ada}) ===" >> "$LOG"
nohup node node_modules/next/dist/bin/next start -p "$PORT" -H 127.0.0.1 >> "$LOG" 2>&1 9>&- &
NEW=$!
echo "$NEW" > "$PIDFILE"

for _ in $(seq 1 30); do
  sleep 2
  responding && { note "DINYALAKAN pid=$NEW"; exit 0; }
  [ -d "/proc/$NEW" ] || break
done
note "GAGAL menyala pid=$NEW — lihat $LOG"
exit 1
