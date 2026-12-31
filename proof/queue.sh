#!/usr/bin/env bash
# queue.sh <project> <directory of this file> <DATABASE_URL>: does Doctrine propose anything for the table of the queue?
set -uo pipefail
cd "$1"; here=$2; out=$(mktemp -d); mkdir -p migrations src/Entity
export APP_ENV=dev APP_DEBUG=0 DATABASE_URL="$3" SEARCH_ENGINE=legacy APP_SECRET=0123456789abcdef0123456789abcdef MESSENGER_TRANSPORT_DSN=sync://
[ -f vendor/autoload.php ] || composer update --no-progress > "$out/log" 2>&1 || { tail -40 "$out/log"; exit 1; }
php bin/console exponential:install exponential-oss --no-interaction > "$out/log" 2>&1 || { tail -40 "$out/log"; exit 1; }
cp "$here/Note.php" src/Entity/Note.php
clear() { php bin/console cache:clear --no-interaction > "$out/log" 2>&1 || { tail -30 "$out/log"; exit 1; }; }
clear
say() { echo "RESULT $*"; }
look() { # <label>
    local label=$1 em; shift
    for em in default ibexa_default; do
        for o in "" "--complete"; do
            php bin/console doctrine:schema:update --dump-sql $o --em=$em > "$out/sql" 2>"$out/err"; code=$?
            say "$label, update $o --em=$em: exit $code, statements for the queue $(grep -c ibexa_messenger "$out/sql"), for other platform tables $(grep -vE ibexa_messenger "$out/sql" | grep -cE '^ *(CREATE|DROP|ALTER|INSERT|UPDATE).*\b(ez|ibexa_)[a-z]'), app_note $(grep -c 'app_note' "$out/sql")"
            grep ibexa_messenger "$out/sql" | cut -c1-300 | head -12
        done
        touch "$out/m"; sleep 1.1; php bin/console doctrine:migrations:diff --no-interaction --allow-empty-diff --em=$em > "$out/log" 2>&1; code=$?
        f=$(find migrations src/Migrations -name 'Version*.php' -newer "$out/m" 2>/dev/null | head -1)
        if [ -z "$f" ]; then say "$label, diff --em=$em: exit $code, no migration"; else
            sed -n '/function up(/,/function down(/p' "$f" > "$out/up"; mv "$f" "$out/"
            say "$label, diff --em=$em: exit $code, statements for the queue $(grep -c ibexa_messenger "$out/up"), for other platform tables $(grep -v ibexa_messenger "$out/up" | grep -cE "addSql.*\b(ez|ibexa_)[a-z]"), app_note $(grep -c app_note "$out/up")"
            grep ibexa_messenger "$out/up" | cut -c1-300 | head -12
        fi
    done
}
say "transport: $(php bin/console debug:container --parameter=ibexa.messenger.transport.dsn --format=json 2>/dev/null | tr -d '\n ')"
look "without"
cp "$here/PlatformTablesFilter.php" src/; cp "$here/zz_platform_tables_filter.yaml" config/packages/
f=$(find vendor/se7enxweb vendor/ibexa -path '*Core/Doctrine/SchemaBuilderTablesSchemaListener.php' 2>/dev/null | head -1)
[ -z "$f" ] || { sed -i 's/^        if (\$this->building) {/        if ($this->building || \\App\\PlatformTablesFilter::$active) {/' "$f"; grep -q PlatformTablesFilter "$f" || { echo "::error::the listener is as before"; exit 1; }; }
clear
look "with"
php bin/console doctrine:schema:drop --dump-sql --em=default > "$out/sql" 2>/dev/null; say "with, drop --em=default: exit $?, queue $(grep -c 'DROP TABLE.*ibexa_messenger' "$out/sql"), other platform tables $(grep -v ibexa_messenger "$out/sql" | grep -cE 'DROP TABLE .?(ez|ibexa_)')"
