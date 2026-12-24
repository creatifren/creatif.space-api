#!/usr/bin/env bash
# Every migration, then Pest, on a real MySQL 8.0: what the "Tests (PHP 8.5, MySQL 8)" job in ci.yml runs, here.
# ./scripts/setup-php.sh mysql comes first, once. The server is a throwaway: its own folder in /tmp, a free port
# on 127.0.0.1, gone when this ends. It never reads the database settings in .env. Arguments go to Pest.
# (Production is MariaDB 10.11; ci.yml has always used MySQL 8.0 as the stand-in.)
set -euo pipefail
cd "$(dirname "$0")/.."
H="${CS_PHP_HOME:-$HOME/.cs-php}"; PHP="$H/php-mysql/bin/php"; B="$H/mysql/bin"
[[ -x "$PHP" && -x "$B/mysqld" ]] || { echo "No MySQL here yet: run ./scripts/setup-php.sh mysql"; exit 1; }
[[ -f .env ]] || { cp .env.example .env; "$PHP" artisan key:generate -q; }

T="$(mktemp -d /tmp/cs-mysql.XXXXXX)"; pid=""
trap '[[ -z "$pid" ]] || { kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null; } || true; rm -rf "$T"' EXIT
trap 'exit 130' INT TERM
own=(--no-defaults --datadir="$T/data"); [[ $EUID -ne 0 ]] || own+=(--user=root)
"$B/mysqld" "${own[@]}" --initialize-insecure > "$T/log" 2>&1 || { tail -5 "$T/log"; exit 1; }
port="$("$PHP" -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s,false),":"),1);')"
echo "CREATE DATABASE testing; CREATE USER 'testing'@'%' IDENTIFIED BY 'testing'; GRANT ALL ON *.* TO 'testing'@'%';" > "$T/init.sql"
"$B/mysqld" "${own[@]}" --bind-address=127.0.0.1 --port="$port" --socket="$T/sock" --mysqlx=0 --init-file="$T/init.sql" > "$T/log" 2>&1 & pid=$!

export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT="$port" DB_DATABASE=testing DB_USERNAME=testing DB_PASSWORD=testing DB_URL= DB_SOCKET= APP_CONFIG_CACHE="$T/config.php"
up() { "$PHP" -r 'try { new PDO("mysql:host=127.0.0.1;port=".getenv("DB_PORT").";dbname=testing", "testing", "testing"); } catch (Throwable) { exit(1); }'; }
for _ in $(seq 60); do up && break; kill -0 "$pid" 2>/dev/null || break; sleep 1; done
up || { echo "MySQL did not start:"; tail -5 "$T/log"; exit 1; }

"$PHP" artisan migrate --force --no-interaction
"$PHP" -d memory_limit=2G vendor/bin/pest "$@"
