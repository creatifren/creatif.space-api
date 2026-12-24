#!/usr/bin/env bash
# ./scripts/check.sh — the gate before main (Workflow v4, 18 Nov 2026). main is deployed automatically
# by the VPS timer (ops/autodeploy), so nothing reaches main without a PASS here.
#
# Everything runs here, not on GitHub Actions (Rizal, 24 Dec 2026). It runs what changed: the MCP server
# (mcp/), the auto-deploy scripts (ops/autodeploy/), and for the API PHPStan + Pest on PHP 8.5, as in
# production, and the API + MCP contract smoke. A migration or hand-written SQL also runs on MySQL 8.0
# (scripts/pest-mysql.sh). No PHP 8.4+ on this machine: ./scripts/setup-php.sh first (about a minute, no root
# needed); for the MySQL step: ./scripts/setup-php.sh mysql (once, about 4 minutes).
# Merge only when this says PASS. Migrations: merge commit message needs [migrate-ok] (Rizal's yes),
# or the VPS holds the deploy.
set -uo pipefail
cd "$(dirname "$0")/.."
PHP_HOME="${CS_PHP_HOME:-$HOME/.cs-php}"; [[ -x "$PHP_HOME/env/bin/php" ]] && export PATH="$PHP_HOME/env/bin:$PATH"
LOGS=.check-logs; rm -rf "$LOGS"; mkdir -p "$LOGS"
fails=0; t0=$(date +%s)

step() { # name cmd...
  local name="$1"; shift; local s=$(date +%s)
  if "$@" > "$LOGS/$name.log" 2>&1; then echo "PASS $name ($(( $(date +%s) - s ))s)"
  else echo "FAIL $name ($(( $(date +%s) - s ))s) — tail $LOGS/$name.log:"; tail -15 "$LOGS/$name.log" | cut -c1-400 | sed 's/^/   /'; fails=$((fails + 1)); fi
}

git fetch -q --depth=50 origin main 2>/dev/null || true
base="$(git merge-base HEAD origin/main 2>/dev/null || echo origin/main)"
changed="$( { git diff --name-only "$base"; git diff --name-only; git ls-files --others --exclude-standard; } | sort -u)"
echo "changed: $(echo "$changed" | grep -c .) files vs origin/main"

# <<<, not a pipe: with pipefail, `| grep -q` can kill the left side and turn a match into "no".
need() { grep -qE "$1" <<< "$changed"; }
node_ready() { [[ -d mcp/node_modules ]] && ! need '^mcp/package-lock\.json$' || ( cd mcp && npm ci --silent ); }
# What the PHP side reads: everything but docs, markdown, the deploy script and the MCP server's own files.
# mcp/src and ops/staging stay in: McpRouteAllowlistTest and StagingKitTest read them.
php_changed="$(echo "$changed" | grep -Ev '^(docs/|ops/autodeploy/|mcp/[^/]*$|mcp/(test|docs|public|contract|scripts|free-tools)/)|\.md$' || true)"
php_ok=0; php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' 2>/dev/null && php_ok=1

if need '^mcp/'; then
  step mcp-install node_ready
  step mcp-lint bash -c 'cd mcp && npm run -s lint'
  step mcp-typecheck bash -c 'cd mcp && npm run -s typecheck'
  step mcp-test bash -c 'cd mcp && npm test --silent'
fi
if need '^ops/autodeploy/'; then
  step autodeploy-test bash ops/autodeploy/test/cs-deploy.test.sh
  step autodeploy-syntax bash -n ops/autodeploy/install.sh
fi
step public-emails bash scripts/check-public-emails.sh

if [[ -n "$php_changed" ]] || need '^mcp/'; then
  if [[ $php_ok -eq 1 ]]; then
    export COMPOSER_ALLOW_SUPERUSER=1
    step php-install php "$(command -v composer)" install --no-interaction --prefer-dist --no-progress
    [[ -f .env ]] || { cp .env.example .env; php artisan key:generate -q; }
    if [[ -n "$php_changed" ]]; then
      step phpstan vendor/bin/phpstan analyse --no-progress --memory-limit=2G
      step pest php -d memory_limit=2G vendor/bin/pest
    fi
    need '^mcp/' || step mcp-install node_ready
    step mcp-build bash -c 'cd mcp && npm run -s build'
    step mcp-contract scripts/mcp-contract-smoke.sh
  else
    echo "FAIL php: no PHP 8.4+ here. Run ./scripts/setup-php.sh, then this again."; fails=$((fails + 1))
  fi
fi
if need '^database/migrations/'; then
  echo "NOTE migration: needs Rizal's yes; the merge commit message must contain [migrate-ok]."
fi
new="$(git ls-files -z --others --exclude-standard -- app routes database | xargs -0 -r sed 's/^/+/')"
if need '^(database/migrations/|scripts/(pest-mysql|setup-php)\.sh$)' ||
  grep -qE '^\+.*(Raw\(|DB::(raw|statement|select|unprepared|update|insert|delete)\()' <<< "$(git diff "$base" -- app routes database)"$'\n'"$new"; then
  step pest-mysql scripts/pest-mysql.sh
fi

echo "----"
if [[ $fails -eq 0 ]]; then echo "CHECK PASS ($(( $(date +%s) - t0 ))s)"; exit 0
else echo "CHECK FAIL: $fails step(s) — do not merge"; exit 1; fi
