#!/usr/bin/env bash
# final.sh <project> <directory of this file> <DATABASE_URL> <core with the change>
set -uo pipefail
cd "$1"; here=$2; core=$4; out=$(mktemp -d); mkdir -p migrations src/Entity; bad=0
export APP_ENV=dev APP_DEBUG=0 DATABASE_URL="$3" SEARCH_ENGINE=legacy APP_SECRET=0123456789abcdef0123456789abcdef MESSENGER_TRANSPORT_DSN=sync://
unset COMPOSER_NO_AUDIT COMPOSER_NO_SECURITY_BLOCKING; env | grep -iE '^COMPOSER_.*(AUDIT|SECURITY)' && exit 1
echo "RESULT $(composer --version 2>/dev/null | head -1)"; echo "RESULT exceptions in the project: $(jq -c '{audit: .config.audit, policy: .config.policy}' composer.json)"
composer update --no-progress > "$out/log" 2>&1 || { echo "::error::composer update"; tail -60 "$out/log"; exit 1; }
composer audit --format=json > "$out/audit" 2> "$out/err"; echo "RESULT composer audit: exit $?, advisories $(jq -c '[.advisories|if type=="object" then .[] else empty end|if type=="object" then .[] else .[] end|(.packageName+" "+.advisoryId+" "+(.cve//"-"))]' "$out/audit" 2>/dev/null || head -c 300 "$out/audit"), ignored $(jq -c '[(."ignored-advisories"//{})|if type=="object" then .[] else empty end|.[]|(.packageName+" "+.advisoryId)]' "$out/audit" 2>/dev/null)"
v=$(find -L vendor -path '*/src/bundle/Core/IbexaCoreBundle.php' 2>/dev/null | head -1); v=${v%/src/bundle/*}; [ -n "$v" ] || { echo "::error::no core"; ls vendor vendor/se7enxweb | head -150; exit 1; }
say() { echo "RESULT $*"; }
say "core $(jq -r --arg n "${v#vendor/}" '.packages[]|select(.name==$n)|.version' composer.lock) in $v, replaced by the branch"
cp -r "$core/src/." "$v/src/"; [ -f "$v/src/bundle/Core/Doctrine/PlatformTablesFilter.php" ] || exit 1
composer dump-autoload > "$out/log" 2>&1 || { tail -20 "$out/log"; exit 1; }
php bin/console exponential:install exponential-oss --no-interaction > "$out/log" 2>&1 || { tail -40 "$out/log"; exit 1; }
cp "$here/Note.php" src/Entity/Note.php
clear() { php bin/console cache:clear --no-interaction > "$out/log" 2>&1 || { tail -30 "$out/log"; exit 1; }; }
say() { echo "RESULT $*"; }
fail() { echo "::error::$*"; bad=1; }
names='\b(ez[a-z]|ibexa_)[a-z_]*'
hint() { grep -c 'hide_platform_tables' "$out/err"; }
update() { # <label> <options...>
    local l=$1; shift; php bin/console doctrine:schema:update --dump-sql --complete "$@" > "$out/sql" 2> "$out/err"; code=$?
    p=$(grep -E '^ *(CREATE|DROP|ALTER|INSERT|UPDATE|COMMENT)' "$out/sql" | grep -cE "$names"); n=$(grep -c app_note "$out/sql")
    say "$l, update $*: exit $code, platform $p (queue $(grep -c ibexa_messenger "$out/sql")), app_note $n, warnings $(hint)"
}
diffcmd() { # <label> <options...>
    local l=$1 f; shift; touch "$out/m"; sleep 1.1; php bin/console doctrine:migrations:diff --no-interaction "$@" > "$out/log" 2> "$out/err"; code=$?; p=0; n=0; last=
    f=$(find migrations src/Migrations -name 'Version*.php' -newer "$out/m" 2>/dev/null | head -1)
    if [ -n "$f" ]; then sed -n '/function up(/,/function down(/p' "$f" > "$out/up"; last="$out/$(basename "$f")"; origin=$f; mv "$f" "$last"
        p=$(grep addSql "$out/up" | grep -cE "$names"); n=$(grep -c app_note "$out/up"); fi
    say "$l, diff $*: exit $code, migration ${f:-none}, platform $p (queue $([ -n "$f" ] && grep -c ibexa_messenger "$out/up")), app_note $n, warnings $(hint)"
    [ "$code" = 0 ] || tail -4 "$out/err" "$out/log" | cut -c1-300
}
platform() { php bin/console ibexa:doctrine:schema:dump-sql --compare > "$out/$1.compare" 2>/dev/null; echo "exit $?" >> "$out/$1.compare"; }
clean() { [ "$code" = 0 ] && [ "$p" = 0 ] && [ "$n" -gt 0 ] || { fail "$1"; head -20 "$out/up" "$out/sql" 2>/dev/null | cut -c1-200; }; }

clear; say "default manager $(php bin/console debug:container --parameter=doctrine.default_entity_manager --format=json 2>/dev/null | tr -d '\n '), managers $(php bin/console debug:container --parameter=doctrine.entity_managers --format=json 2>/dev/null | tr -d '\n ')"
platform before
update "off" --em=default; diffcmd "off" --em=default; diffcmd "off"
mkdir -p config/packages; printf 'ibexa:\n    orm:\n        hide_platform_tables: true\n' > config/packages/zz_hide_platform_tables.yaml; clear
update "on" --em=default; clean "update with the setting"
diffcmd "on" --em=default; clean "diff with the setting"
MESSENGER_TRANSPORT_DSN='doctrine://default?auto_setup=0' diffcmd "on, queue in the database" --em=default; clean "diff with a queue in the database"
diffcmd "on, without --em"
printf 'doctrine_migrations:\n    em: default\n' > config/packages/zz_migrations_em.yaml; clear
diffcmd "on, em: default in the settings"; clean "diff without --em, with em: default"
[ -n "$last" ] && mv "$last" "$origin"; clear
php bin/console doctrine:migrations:migrate --no-interaction > "$out/log" 2>&1; code=$?; say "migrate without --em: exit $code"; [ "$code" = 0 ] || { fail migrate; tail -20 "$out/log"; }
diffcmd "after migrate" --allow-empty-diff; [ "$code" = 0 ] && [ "$p$n" = 00 ] || fail "a second diff is not empty"
php bin/console doctrine:schema:validate --em=default > "$out/log" 2>&1; code=$?; say "validate --em=default: exit $code"; [ "$code" = 0 ] || { fail validate; tail -15 "$out/log"; }
platform after
cmp -s "$out/before.compare" "$out/after.compare" && say "platform compare: the same as before" || { fail "platform compare is different"; diff "$out/before.compare" "$out/after.compare" | head -20; }
php bin/console ibexa:doctrine:migrations:diff --no-interaction > "$out/log" 2>&1; say "ibexa:doctrine:migrations:diff: exit $?, $(grep -v '^ *$' "$out/log" | tail -2 | tr -s ' \n' ' ' | cut -c1-200)"
php bin/console doctrine:schema:drop --dump-sql --em=default > "$out/sql" 2> "$out/err"; say "drop --em=default: exit $?, platform $(grep 'DROP TABLE' "$out/sql" | grep -cE "$names"), app_note $(grep -c 'DROP TABLE.*app_note' "$out/sql")"
exit $bad
