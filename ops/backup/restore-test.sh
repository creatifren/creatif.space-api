#!/usr/bin/env bash
# Can the newest database copy be restored? Run on the server as root, in the
# aaPanel terminal, after Rizal's yes:
#
#   API_DIR=<live API folder> bash ops/backup/restore-test.sh
#
# Downloads the newest copy from the private backups bucket and imports it into
# a SECOND, throwaway MariaDB: its own process, folder and socket under /root,
# no network port, none of the live server's settings. Compares it with the live
# database and removes everything again. Needs no database admin password.
#
# The live database is only counted, by the app itself. Prints table names and
# counts, never contents.
set -euo pipefail
umask 077
API_DIR="${API_DIR:?set API_DIR to the live API folder}"
PHP="${PHP:-/www/server/php/85/bin/php}"
BASE="${MYSQL_BASE:-/www/server/mysql}"
WEB="${WEB_USER:-www}"
TABLES="users social_posts social_post_targets social_accounts social_approval_links subscriptions migrations"
DB=cs_restore_test
# Left by a run that was killed (older than an hour, so never one that is running).
find /root /tmp -maxdepth 1 -type d \( -name "cs-restore.*" -o -name "cs-restore-dl.*" \) -mmin +60 -exec rm -rf {} + 2>/dev/null || true
W="$(mktemp -d /root/cs-restore.XXXXXX)"
D="$(mktemp -d /tmp/cs-restore-dl.XXXXXX)"
PID=""
cleanup() {
  # Only the process this script started.
  if [[ -n "$PID" ]] && kill -0 "$PID" 2>/dev/null; then kill "$PID"; wait "$PID" 2>/dev/null || true; fi
  rm -rf "$W" "$D"
  echo "removed the test database"
}
trap cleanup EXIT

SERVER="$(ls "$BASE"/bin/mariadbd "$BASE"/sbin/mariadbd 2>/dev/null | head -1)" || true
CLIENT="$(ls "$BASE"/bin/mariadb "$BASE"/bin/mysql 2>/dev/null | head -1)" || true
INSTALL="$(ls "$BASE"/scripts/mariadb-install-db "$BASE"/scripts/mysql_install_db "$BASE"/bin/mariadb-install-db 2>/dev/null | head -1)" || true
[[ -x "$SERVER" && -x "$CLIENT" && -n "$INSTALL" ]] || { echo "FAIL: MariaDB programs not found under $BASE"; exit 1; }
(( $(df --output=avail /root | tail -1) > 2000000 )) || { echo "FAIL: less than 2 GB disk free"; exit 1; }
(( $(awk '/MemAvailable/{print $2}' /proc/meminfo) > 1000000 )) || { echo "FAIL: less than 1 GB memory free"; exit 1; }

# As the web user, so no root-owned files end up in the app's folders.
chown "$WEB" "$D"
app() { (cd "$API_DIR" && runuser -u "$WEB" -- env HOME="$D" OUT="$D/db.sql.gz" TABLES="$TABLES" "$PHP" artisan tinker --execute="$1"); }

echo "1/4 newest copy"
app '
  $d = Storage::disk("backups"); $k = collect($d->allFiles("db"))->filter(fn ($f) => str_ends_with($f, ".sql.gz"))->sort()->last();
  if (! $k) { echo "NONE"; return; }
  $in = $d->readStream($k); $out = fopen(getenv("OUT"), "wb"); stream_copy_to_stream($in, $out); fclose($out); echo $k;' | tail -1
echo
[[ -s "$D/db.sql.gz" ]] || { echo "FAIL: no copy downloaded"; exit 1; }
mv "$D/db.sql.gz" "$W/db.sql.gz"
gzip -t "$W/db.sql.gz"
# The live database may share this disk: room for three times the data, and 2 GB to spare.
need_kb=$(( $(zcat "$W/db.sql.gz" | wc -c) / 1024 * 3 + 2000000 ))
(( $(df --output=avail /root | tail -1) > need_kb )) || { echo "FAIL: not enough disk for this copy"; exit 1; }

echo "2/4 start a separate MariaDB"
# --no-defaults first: never read the live server's settings or data folder.
"$INSTALL" --no-defaults --basedir="$BASE" --datadir="$W/data" --user=root \
  --auth-root-authentication-method=normal --skip-test-db > "$W/install.log" 2>&1 || { tail -5 "$W/install.log"; exit 1; }
nice -n 10 "$SERVER" --no-defaults --basedir="$BASE" --datadir="$W/data" --user=root --socket="$W/s.sock" \
  --pid-file="$W/pid" --skip-networking --skip-log-bin --innodb-buffer-pool-size=128M --performance-schema=OFF > "$W/server.log" 2>&1 &
PID=$!
db() { "$CLIENT" --no-defaults --socket="$W/s.sock" -uroot -N -B "$@"; }
for _ in $(seq 1 60); do db -e 'SELECT 1' > /dev/null 2>&1 && break; kill -0 "$PID" 2>/dev/null || break; sleep 1; done
[[ "$(db -e 'SELECT @@datadir')" == "$W/data/" ]] || { echo "FAIL: the test server did not start"; tail -5 "$W/server.log"; exit 1; }

echo "3/4 import"
db -e "CREATE DATABASE $DB CHARACTER SET utf8mb4"
s=$(date +%s)
zcat "$W/db.sql.gz" | db "$DB"
echo "imported in $(( $(date +%s) - s ))s"

echo "4/4 compare (copy / live now)"
app 'foreach (explode(" ", getenv("TABLES")) as $t) { echo "LIVE $t ".DB::table($t)->count()."\n"; } echo "LIVE_TABLES ".count(DB::select("select table_name from information_schema.tables where table_schema = database() and table_type = \"BASE TABLE\""))."\n";' > "$W/live"
bad=0
c="$(db -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'")"
l="$(awk '$1=="LIVE_TABLES"{print $2}' "$W/live")"
echo "  tables $c / $l"
[[ "$c" == "$l" ]] || { echo "  number of tables differs (normal only after a migration since the copy)"; bad=1; }
for t in $TABLES; do
  c="$(db -e "SELECT COUNT(*) FROM \`$DB\`.\`$t\`" 2>/dev/null || echo MISSING)"; l="$(awk -v t="$t" '$1=="LIVE" && $2==t{print $3}' "$W/live")"
  echo "  $t $c / ${l:-?}"
  if [[ "$c" == MISSING || -z "$l" ]] || (( c == 0 && l > 0 )); then bad=1; fi
done
broken="$(db -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'" | while read -r t; do db -e "CHECK TABLE \`$DB\`.\`$t\`" | awk '$3=="error" || ($3=="status" && $4!="OK")'; done)"
[[ -z "$broken" ]] || { echo "  damaged tables found"; bad=1; }
if [[ $bad -eq 0 ]]; then echo "RESTORE_OK"; else echo "RESTORE_CHECK_FAILED"; exit 1; fi
