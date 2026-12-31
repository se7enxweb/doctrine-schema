#!/usr/bin/env bash
# commands.sh <project> <directory of this file>: what the documented commands do in a real project
set -uo pipefail
cd "$1"; here=$2; out=$(mktemp -d); mkdir -p migrations src/Entity
[ -f vendor/autoload.php ] || composer update --no-progress || exit 1
db=$PWD/var/data_dev.db
export APP_ENV=dev APP_DEBUG=0 DATABASE_URL="sqlite:///$db" MESSENGER_TRANSPORT_DSN=sync:// SEARCH_ENGINE=legacy
export APP_SECRET=0123456789abcdef0123456789abcdef
[ -s "$db" ] || { php bin/console exponential:install exponential-oss --no-interaction || exit 1; }
cp "$here/Note.php" src/Entity/Note.php
php bin/console cache:clear --no-interaction > /dev/null 2>&1 || { php bin/console cache:clear; exit 1; }
say() { echo "RESULT $*"; }
say "default entity manager: $(php bin/console debug:container --parameter=doctrine.default_entity_manager --format=json 2>/dev/null | tr -d '\n ')"
say "packages: $(jq -r '[.packages[]|select(.name|test("^doctrine/(orm|migrations|dbal)$"))|.name+" "+.version]|join(", ")' composer.lock)"
say "start: $(php "$here/tables.php" "$db")"
last=
diffcmd() { # <label> <arguments...>
    local label=$1 code=0 f; shift; touch "$out/m"; sleep 1.1
    php bin/console "$@" --no-interaction > "$out/log" 2>&1 || code=$?
    f=$(find migrations src/Migrations -name 'Version*.php' -newer "$out/m" 2>/dev/null | head -1)
    if [ -z "$f" ]; then say "$label: exit $code, no migration: $(grep -v -i deprecat "$out/log" | grep -v '^ *$' | tail -2 | tr -s ' \n' ' ' | cut -c1-200)"; last=; return; fi
    # only up(), down() creates the dropped tables again
    sed -n '/function up(/,/function down(/p' "$f" > "$out/up"
    say "$label: exit $code, DROP TABLE of platform tables $(grep -cE 'DROP TABLE .?(ez|ibexa_)' "$out/up"), all statements $(grep -c addSql "$out/up"), app_note $(grep -c 'CREATE TABLE app_note' "$out/up")"
    last="$out/$(basename "$f")"; mv "$f" "$last"
}
diffcmd "documented command" doctrine:migration:diff
diffcmd "with --em" doctrine:migrations:diff --em=default
diffcmd "with --em and filter" doctrine:migrations:diff --em=default --filter-expression='/^app_/'
[ -n "$last" ] && { echo "--- the generated migration"; sed -n '/function up(/,/^}/p' "$last"; mv "$last" migrations/; }
php bin/console doctrine:migrations:migrate --dry-run --no-interaction > "$out/log" 2>&1; say "migrate --dry-run: exit $?, $(php "$here/tables.php" "$db")"
php bin/console doctrine:migrations:migrate --allow-no-migration --no-interaction > "$out/log" 2>&1; say "migrate: exit $?, $(php "$here/tables.php" "$db")"
tail -4 "$out/log"
diffcmd "with --em and filter, again" doctrine:migrations:diff --em=default --filter-expression='/^app_/' --allow-empty-diff
upd() { local l=$1; shift; php bin/console "$@" > "$out/log" 2>/dev/null; say "$l: exit $?, DROP TABLE of platform tables $(grep -cE 'DROP TABLE .?(ez|ibexa_)' "$out/log")"; }
upd "schema:update --dump-sql" doctrine:schema:update --dump-sql
upd "schema:update --dump-sql --em" doctrine:schema:update --dump-sql --em=default
upd "schema:update --dump-sql --complete --em" doctrine:schema:update --dump-sql --complete --em=default
for a in "" "--em=default" "--em=default --skip-sync"; do php bin/console doctrine:schema:validate $a > "$out/log" 2>&1; say "schema:validate $a: exit $?, $(grep -E '\[(OK|ERROR|CAUTION|FAIL)' "$out/log" | tr -s ' \n' ' ' | cut -c1-220)"; done
upd "platform compare" ibexa:doctrine:schema:dump-sql --compare
