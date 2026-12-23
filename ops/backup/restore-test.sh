#!/usr/bin/env bash
# Can the newest database copy be restored? Run on the server as root, in the
# aaPanel terminal, after Rizal's yes:
#
#   bash ops/backup/restore-test.sh
#
# Downloads the newest copy from the private backups bucket, imports it into a
# NEW, EMPTY database with its own throwaway user, compares it with the live
# one and removes both again.
#
# The live database is only counted. The import runs as a user that has rights
# on the test database alone, so a dump that names another database fails
# instead of touching it. Prints table names and counts, never contents.
#
# Needs: root's MySQL sign-in in /root/.my.cnf (mode 600), or MYSQL_CNF=<file>.
set -euo pipefail
umask 077
API_DIR="${API_DIR:?set API_DIR to the live API folder}"
PHP="${PHP:-/www/server/php/85/bin/php}"
CNF="${MYSQL_CNF:-/root/.my.cnf}"
export PATH="$PATH:/www/server/mysql/bin"
T="cs_restore_$(date -u +%Y%m%d%H%M%S)"
W="$(mktemp -d /root/cs-restore.XXXXXX)"
db() { mysql --defaults-extra-file="$CNF" -N -B "$@"; }
MADE=0
cleanup() {
  if [[ $MADE -eq 1 && "$T" == cs_restore_* ]]; then
    db -e "DROP DATABASE IF EXISTS \`$T\`; DROP USER IF EXISTS '$T'@'localhost';" && echo "removed $T"
  fi
  rm -rf "$W"
}
trap cleanup EXIT

[[ -r "$CNF" ]] || { echo "FAIL: no MySQL options file at $CNF"; exit 1; }
free_kb="$(df --output=avail /root | tail -1)"
(( free_kb > 2000000 )) || { echo "FAIL: less than 2 GB free"; exit 1; }

cd "$API_DIR"
LIVE="$("$PHP" artisan tinker --execute='echo config("database.connections.".config("database.default").".database");' | tail -1)"
[[ "$LIVE" =~ ^[A-Za-z0-9_]+$ ]] || { echo "FAIL: live database name not read"; exit 1; }

echo "1/5 newest copy"
OUT="$W/db.sql.gz" "$PHP" artisan tinker --execute='
  $d = Storage::disk("backups"); $k = collect($d->allFiles("db"))->filter(fn ($f) => str_ends_with($f, ".sql.gz"))->sort()->last();
  if (! $k) { echo "NONE"; return; }
  $in = $d->readStream($k); $out = fopen(getenv("OUT"), "wb"); stream_copy_to_stream($in, $out); fclose($out); echo $k;' | tail -1
[[ -s "$W/db.sql.gz" ]] || { echo "FAIL: no copy downloaded"; exit 1; }
gzip -t "$W/db.sql.gz"

echo "2/5 GTID"
if zcat "$W/db.sql.gz" | head -c 200000 | grep -q "GTID_PURGED"; then
  echo "note: the copy sets GTID_PURGED; left out here, and a real restore must decide on it"
fi

echo "3/5 import into $T"
PW="$(openssl rand -hex 24)"
MADE=1
db -e "CREATE DATABASE \`$T\` CHARACTER SET utf8mb4; CREATE USER '$T'@'localhost' IDENTIFIED BY '$PW'; GRANT ALL ON \`$T\`.* TO '$T'@'localhost';"
SOCK="$(db -e 'SELECT @@socket')"
printf '[client]\nuser=%s\npassword=%s\nsocket=%s\n' "$T" "$PW" "$SOCK" > "$W/test.cnf"
s=$(date +%s)
zcat "$W/db.sql.gz" | sed -e '/^SET @@GLOBAL.GTID_PURGED=/,/;$/d' -e '/^SET @@SESSION.SQL_LOG_BIN/d' -e '/^SET @MYSQLDUMP_TEMP_LOG_BIN/d' \
  | mysql --defaults-extra-file="$W/test.cnf" "$T"
echo "imported in $(( $(date +%s) - s ))s"

echo "4/5 compare (copy / live now)"
tables() { db -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$1' AND table_type='BASE TABLE' ORDER BY 1"; }
tables "$LIVE" > "$W/live"; tables "$T" > "$W/copy"
bad=0
if ! diff "$W/live" "$W/copy" > "$W/diff"; then echo "tables differ (normal only after a migration since the copy):"; cat "$W/diff"; bad=1; fi
for t in users social_posts social_post_targets social_accounts social_approval_links subscriptions migrations; do
  grep -qx "$t" "$W/copy" || { echo "  $t MISSING"; bad=1; continue; }
  c="$(db -e "SELECT COUNT(*) FROM \`$T\`.\`$t\`")"; l="$(db -e "SELECT COUNT(*) FROM \`$LIVE\`.\`$t\`")"
  echo "  $t $c / $l"
  (( c == 0 && l > 0 )) && bad=1
done

echo "5/5 clean up"
if [[ $bad -eq 0 ]]; then echo "RESTORE_OK"; else echo "RESTORE_CHECK_FAILED"; exit 1; fi
