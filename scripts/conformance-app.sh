#!/usr/bin/env bash
# Builds a fresh Laravel app that installs this package from the working
# tree, follows the customer-managed chat Quick Start, and runs the
# cross-framework conformance suite (hibira-io/chat-ui spec/conformance)
# against it over HTTP.
#
#   scripts/conformance-app.sh <app-dir> <chat-ui-dir> [sqlite|mysql|pgsql]
#
# MySQL/PostgreSQL read DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME,
# DB_PASSWORD from the environment (CI services).
set -euo pipefail

APP=${1:?app dir}
CHAT_UI=${2:?chat-ui checkout}
DB=${3:-sqlite}
PKG=$(cd "$(dirname "$0")/.." && pwd)
PORT=${PORT:-8765}

if [ ! -f "$APP/artisan" ]; then
  composer create-project laravel/laravel "$APP" --no-interaction --prefer-dist -q
fi
cd "$APP"

composer config repositories.hibira path "$PKG"
composer config minimum-stability dev
composer config prefer-stable true
composer require "hibira-io/laravel:*@dev" --no-interaction -q -W

# Token auth for the black-box suite (the app's own auth, not Hibira's).
php artisan install:api --no-interaction -q || true
grep -q HasApiTokens app/Models/User.php || sed -i 's/^\(\s*\)use HasFactory, Notifiable;/\1use HasFactory, Notifiable, \\Laravel\\Sanctum\\HasApiTokens;/' app/Models/User.php
grep -q HasApiTokens app/Models/User.php

cat > .env.conformance <<EOF
HIBIRA_APP_ID=1001
HIBIRA_APP_KEY=pk_conformance
HIBIRA_APP_SECRET=sk_conformance
HIBIRA_HOST=127.0.0.1
HIBIRA_PORT=9
HIBIRA_SCHEME=http
BROADCAST_CONNECTION=hibira
HIBIRA_CHAT_DELIVERY=worker
EOF
grep -v -E '^(HIBIRA_|BROADCAST_CONNECTION|DB_|CACHE_STORE)' .env > .env.tmp || true
cat .env.tmp .env.conformance > .env && rm .env.tmp .env.conformance
case "$DB" in
  sqlite)
    echo "DB_CONNECTION=sqlite" >> .env; rm -f database/database.sqlite; touch database/database.sqlite
    # Concurrent writers on SQLite need a busy timeout, WAL and IMMEDIATE
    # transactions (see README "SQLite"), otherwise parallel sends fail
    # with "database is locked".
    sed -i -e "s/'busy_timeout' => null/'busy_timeout' => 10000/" \
      -e "s/'journal_mode' => null/'journal_mode' => 'wal'/" \
      -e "s/'transaction_mode' => 'DEFERRED'/'transaction_mode' => 'IMMEDIATE'/" config/database.php
    # The rate limiter's database cache store is another SQLite writer; keep
    # it on files so the test measures chat writes only.
    echo "CACHE_STORE=file" >> .env
    ;;
  mysql|pgsql)
    {
      echo "DB_CONNECTION=$DB"
      echo "DB_HOST=${DB_HOST:-127.0.0.1}"
      echo "DB_PORT=${DB_PORT:-$([ "$DB" = mysql ] && echo 3306 || echo 5432)}"
      echo "DB_DATABASE=${DB_DATABASE:-chat}"
      echo "DB_USERNAME=${DB_USERNAME:-root}"
      echo "DB_PASSWORD=${DB_PASSWORD:-}"
    } >> .env ;;
esac

# The Quick Start.
php artisan hibira:chat:install --driver=local --no-interaction
# Mobile-style token auth for the API routes in this test app.
echo "HIBIRA_CHAT_MIDDLEWARE=api,auth:sanctum" >> .env
grep -q "Broadcast::routes" routes/api.php || printf "\nIlluminate\\\\Support\\\\Facades\\\\Broadcast::routes(['middleware' => ['auth:sanctum']]);\n" >> routes/api.php
php artisan migrate:fresh --force -q

# Three users with API tokens: A and B talk, C is an outsider.
php artisan tinker --execute '
foreach (["A" => "Ana", "B" => "Ben", "C" => "Cleo"] as $k => $n) {
  $u = App\Models\User::query()->create(["name" => $n, "email" => strtolower($n)."@example.test", "password" => bcrypt(str()->random(20))]);
  file_put_contents("storage/token_".$k, $u->createToken("conformance")->plainTextToken);
}' >/dev/null

php artisan hibira:chat:status || true
PHP_CLI_SERVER_WORKERS=${PHP_CLI_SERVER_WORKERS:-8} php artisan serve --port="$PORT" --no-reload >/tmp/conformance-serve.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null || true' EXIT
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/up" && break; sleep 0.2; done

CHAT_BASE_URL="http://127.0.0.1:$PORT/api/chat" \
CHAT_AUTH_URL="http://127.0.0.1:$PORT/api/broadcasting/auth" \
CHAT_TOKEN_A=$(cat storage/token_A) CHAT_TOKEN_B=$(cat storage/token_B) CHAT_TOKEN_C=$(cat storage/token_C) \
  node --test --test-reporter=spec "$CHAT_UI/spec/conformance/conformance.test.mjs"

# Hints were written for every change and none carries message text.
php artisan tinker --execute '
$rows = Hibira\Laravel\Chat\Local\Models\OutboxEvent::query()->get();
if ($rows->isEmpty()) { fwrite(STDERR, "no hints in the outbox\n"); exit(1); }
foreach ($rows as $r) { if (array_intersect(array_keys($r->payload), ["text","body","name"])) { fwrite(STDERR, "hint with content\n"); exit(1); } }
echo $rows->count()." hints, none with content\n";'
