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
if [ "${3:-}" = install ]; then
    again() { php bin/console exponential:install exponential-oss --no-interaction > "$out/log" 2>&1; say "$1: exit $?, $(php "$here/tables.php" "$db")"; grep -v '^{' "$out/log" | grep -v '^ *$' | cut -c1-400 | tail -${2:-25}; }
    again "installer again, no prototype, nothing changed"; again "a third time, no prototype"
    cp "$here/PlatformTablesFilter.php" src/; cp "$here/zz_platform_tables_filter.yaml" config/packages/
    php bin/console cache:clear --no-interaction > "$out/log" 2>&1 || { tail -30 "$out/log"; exit 1; }
    again "installer again, with the prototype"
    exit 0
fi
if [ "${3:-}" = line6 ]; then
    count() { php "$here/count.php" "$db"; }
    sql() { php bin/console doctrine:schema:update --dump-sql --complete "${@:2}" > "$out/log" 2>"$out/err"; say "$1: exit $?, statements $(grep -cE '^ *(CREATE|DROP|ALTER|INSERT|UPDATE|PRAGMA)' "$out/log"), of them on platform tables $(grep -cE '^ *(CREATE|DROP|ALTER|INSERT).*ibexa_' "$out/log"), on app_note $(grep -c app_note "$out/log")"; }
    say "before: $(count)"; sql "update, no prototype"
    cp "$here/PlatformTablesFilter.php" src/; cp "$here/zz_platform_tables_filter.yaml" config/packages/
    php bin/console cache:clear > "$out/log" 2>&1 || { tail -30 "$out/log"; exit 1; }
    sql "update, prototype"
    f=$(find vendor/se7enxweb vendor/ibexa -path '*Core/Doctrine/SchemaBuilderTablesSchemaListener.php' | head -1); echo "$f"
    sed -i 's/^        if (\$this->building) {/        if ($this->building || \\App\\PlatformTablesFilter::$active) {/' "$f"; grep -c 'PlatformTablesFilter' "$f"; php -l "$f"
    php bin/console cache:clear > /dev/null 2>&1
    sql "update, prototype and listener"; cat "$out/log"
    php bin/console doctrine:schema:update --force --complete > "$out/log" 2>&1; say "update --force: exit $?, $(count)"; tail -5 "$out/log"
    sql "update again"; say "note: $(php "$here/tables.php" "$db")"
    php bin/console doctrine:migrations:diff --no-interaction --allow-empty-diff > "$out/log" 2>&1; say "diff: exit $?, $(grep -v -i deprecat "$out/log" | grep -v '^ *$' | tail -2 | tr -s ' \n' ' ' | cut -c1-200)"
    php bin/console ibexa:doctrine:schema:dump-sql --compare > "$out/log" 2>/dev/null; say "platform compare: exit $?, $(wc -l < "$out/log") lines"
    php bin/console exponential:install exponential-oss --no-interaction > "$out/log" 2>&1; say "installer again: exit $?"
    exit 0
fi
if [ "${3:-}" = drop ]; then
    drop() { local l=$1; shift; php bin/console doctrine:schema:drop --dump-sql "$@" > "$out/log" 2>"$out/err"; say "$l: exit $?, DROP TABLE $(grep -c 'DROP TABLE' "$out/log"), of them platform $(grep -cE 'DROP TABLE .?(ez|ibexa_)' "$out/log"), content table $(grep -cE 'DROP TABLE .?(ezcontentobject|ibexa_content)\b' "$out/log"), app_note $(grep -c 'DROP TABLE.*app_note' "$out/log")"; grep 'DROP TABLE' "$out/log" | head -${n:-0}; }
    say "managers: $(php bin/console debug:container --parameter=doctrine.entity_managers --format=json 2>/dev/null | tr -d '\n ')"
    php bin/console dbal:run-sql "CREATE TABLE app_note (id INTEGER NOT NULL PRIMARY KEY, title VARCHAR(255) NOT NULL)" > /dev/null 2>&1; say "start with note: $(php "$here/tables.php" "$db")"
    n=12 drop "drop, no option"; n=12 drop "drop --em=default" --em=default; n=12 drop "drop --em=ibexa_default" --em=ibexa_default; n=0 drop "drop --full-database" --full-database
    say "after: $(php "$here/tables.php" "$db")"
    exit 0
fi
if [ "${3:-}" = generate ]; then
    touch "$out/m"; sleep 1.1; php bin/console doctrine:migrations:generate --no-interaction > "$out/log" 2>&1; code=$?
    f=$(find migrations src/Migrations -name 'Version*.php' -newer "$out/m" 2>/dev/null | head -1); say "generate: exit $code, $f"
    php -r '$f = $argv[1]; $s = preg_replace("/(function up\(.*?\{\n)/s", "$1        \$this->addSql(\"CREATE TABLE app_note (id INTEGER NOT NULL PRIMARY KEY, title VARCHAR(255) NOT NULL)\");\n", file_get_contents($f), 1); file_put_contents($f, $s);' "$f"; sed -n '/function up(/,/^    }/p' "$f"; php -l "$f"
    php bin/console cache:clear > /dev/null 2>&1
    php bin/console doctrine:migrations:migrate --dry-run --no-interaction > "$out/log" 2>&1; say "migrate --dry-run: exit $?, $(php "$here/tables.php" "$db")"
    php bin/console doctrine:migrations:migrate --no-interaction > "$out/log" 2>&1; say "migrate: exit $?, $(php "$here/tables.php" "$db")"; tail -4 "$out/log"
    exit 0
fi
last=
diffcmd() { # <label> <arguments...>
    local label=$1 code=0 f; shift; touch "$out/m"; sleep 1.1
    php bin/console "$@" --no-interaction > "$out/log" 2>&1 || code=$?
    f=$(find migrations src/Migrations -name 'Version*.php' -newer "$out/m" 2>/dev/null | head -1)
    if [ -z "$f" ]; then say "$label: exit $code, no migration: $(grep -v -i deprecat "$out/log" | grep -v '^ *$' | tail -2 | tr -s ' \n' ' ' | cut -c1-200)"; last=; return; fi
    # only up(), down() creates the dropped tables again
    sed -n '/function up(/,/function down(/p' "$f" > "$out/up"
    say "$label: exit $code, DROP TABLE of platform tables $(grep -cE 'DROP TABLE .?(ez|ibexa_)' "$out/up"), all statements $(grep -c addSql "$out/up"), app_note $(grep -c 'CREATE TABLE app_note' "$out/up")"
    last="$out/$(basename "$f")"; origin="$f"; mv "$f" "$last"
    if [ "$label" = "with --em" ] || [[ "$label" = cure* ]]; then echo "--- $label"; grep -oE "(CREATE|DROP|ALTER) (TABLE|INDEX|VIEW|SEQUENCE|UNIQUE INDEX) [^ (]+" "$out/up" | sort | uniq -c | head -80; fi
}
diffcmd "documented command" doctrine:migration:diff
diffcmd "with --em" doctrine:migrations:diff --em=default
diffcmd "with --em and filter" doctrine:migrations:diff --em=default --filter-expression='/^app_/'
[ -n "$last" ] && { echo "--- the generated migration"; sed -n '/function up(/,/^}/p' "$last"; mv "$last" "$origin"; }
php bin/console cache:clear > /dev/null 2>&1 # migrations can be services
php bin/console doctrine:migrations:migrate --dry-run --no-interaction > "$out/log" 2>&1; say "migrate --dry-run: exit $?, $(php "$here/tables.php" "$db")"
php bin/console doctrine:migrations:migrate --allow-no-migration --no-interaction > "$out/log" 2>&1; say "migrate: exit $?, $(php "$here/tables.php" "$db")"
tail -4 "$out/log"
diffcmd "with --em and filter, again" doctrine:migrations:diff --em=default --filter-expression='/^app_/' --allow-empty-diff
upd() { local l=$1; shift; php bin/console "$@" > "$out/log" 2>/dev/null; say "$l: exit $?, DROP TABLE of platform tables $(grep -cE 'DROP TABLE .?(ez|ibexa_)' "$out/log")"; }
upd "schema:update --dump-sql" doctrine:schema:update --dump-sql
upd "schema:update --dump-sql --em" doctrine:schema:update --dump-sql --em=default
upd "schema:update --dump-sql --complete --em" doctrine:schema:update --dump-sql --complete --em=default
for a in "" "--em=default" "--em=default --skip-sync"; do php bin/console doctrine:schema:validate $a > "$out/log" 2>&1; say "schema:validate $a: exit $?, $(grep -E '\[(OK|ERROR|CAUTION|FAIL)' "$out/log" | tr -s ' \n' ' ' | cut -c1-220)"; done
platform() { # what the commands of the platform say, without times
    php bin/console ibexa:doctrine:schema:dump-sql --compare 2>/dev/null > "$out/$1.compare"; echo "exit $?" >> "$out/$1.compare"
    touch "$out/m"; sleep 1.1; php bin/console ibexa:doctrine:migrations:diff --no-interaction > "$out/$1.diff" 2>/dev/null; echo "exit $?" >> "$out/$1.diff"
    f=$(find migrations src/Migrations -name 'Version*.php' -newer "$out/m" 2>/dev/null | head -1); [ -n "$f" ] && { cat "$f" >> "$out/$1.diff"; mv "$f" "$out/"; }
    sed -i -E 's/[0-9]{14}/_TIME/g; s/[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]{8}/_TIME/g' "$out/$1.diff"
}
platform without
echo "== the prototype of the cure"
cp "$here/PlatformTablesFilter.php" src/; cp "$here/zz_platform_tables_filter.yaml" config/packages/
php bin/console cache:clear --no-interaction > "$out/log" 2>&1 || { tail -30 "$out/log"; exit 1; }
php bin/console debug:container platform_tables_filter --no-ansi 2>/dev/null | head -20
diffcmd "cure: diff" doctrine:migrations:diff --allow-empty-diff
diffcmd "cure: diff --em" doctrine:migrations:diff --em=default --allow-empty-diff
sed -i 's/missing/other/' src/Entity/Note.php; php bin/console cache:clear > /dev/null 2>&1
diffcmd "cure: changed entity, diff --em" doctrine:migrations:diff --em=default
upd "cure: schema:update --dump-sql --complete" doctrine:schema:update --dump-sql --complete
upd "cure: schema:update --dump-sql --complete --em" doctrine:schema:update --dump-sql --complete --em=default; cat "$out/log" | head -20
platform with
for k in compare diff; do cmp -s "$out/without.$k" "$out/with.$k" && say "cure: platform command $k: same as without ($(wc -l < "$out/with.$k") lines)" || { say "cure: platform command $k: DIFFERENT"; diff "$out/without.$k" "$out/with.$k" | head -20; }; done
MESSENGER_TRANSPORT_DSN='doctrine://default?auto_setup=0' php bin/console messenger:setup-transports --no-interaction > "$out/log" 2>&1; say "cure: messenger:setup-transports: exit $?, $(tail -3 "$out/log" | tr -s ' \n' ' ')"
export MESSENGER_TRANSPORT_DSN='doctrine://default?auto_setup=0'
diffcmd "cure: diff --em with messenger table" doctrine:migrations:diff --em=default --allow-empty-diff
export MESSENGER_TRANSPORT_DSN=sync://
php bin/console exponential:install exponential-oss --no-interaction > "$out/log" 2>&1; say "cure: installer again on the same database: exit $?, $(php "$here/tables.php" "$db"), asked: $(grep -c 'will delete data' "$out/log")"
