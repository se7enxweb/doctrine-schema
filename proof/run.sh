#!/usr/bin/env bash
set -uo pipefail
if [ -n "$TEST_URL" ]; then export DATABASE_URL="$TEST_URL" DATABASE="$TEST_URL"; fi
fresh() {
    case "$TEST_URL" in
        '') find var -maxdepth 1 -name 'test-bootstrapper.db*' -print -exec truncate -s 0 {} \; 2>/dev/null ;;
        mysql*) docker exec db sh -c '$(command -v mysql || command -v mariadb) -uroot -proot -e "DROP DATABASE testdb; CREATE DATABASE testdb"' ;;
        pgsql*) docker exec db psql -q -U postgres -c 'DROP DATABASE testdb WITH (FORCE)' -c 'CREATE DATABASE testdb' ;;
    esac
}
D="--display-warnings --display-deprecations"; [ "${LINE:-6}" = 6 ] || D=
suite() { vendor/bin/phpunit -c phpunit-integration.xml --filter "$1" "${@:2}"; }
case $1 in
    tests) fresh; suite 'PlatformTablesCommandsTest|SchemaBuilderTablesSchemaListenerTest' --testdox --fail-on-skipped $D ;;
    mutants)
        bad=0; L=src/bundle/Core/EventListener/PlatformTablesCommandListener.php;
        mutant() { # <name> <file> <expression>
            cp "$2" "$RUNNER_TEMP/original"; sed -i "$3" "$2"; cmp -s "$2" "$RUNNER_TEMP/original" && { echo "::error::$1 changes nothing"; bad=1; }
            php -l "$2" > /dev/null || bad=1
            fresh > /dev/null 2>&1; suite PlatformTablesCommandsTest > "$RUNNER_TEMP/log" 2>&1; code=$?
            echo "RESULT without $1: exit $code, $(grep -E '^(Tests:|OK)' "$RUNNER_TEMP/log"); $(grep -E '^[0-9]+\) ' "$RUNNER_TEMP/log" | sed 's/.*:://' | tr '\n' ';')"
            [[ "${TEST_URL:-sqlite}" != ${4:-*} ]] || [ "$code" -ne 0 ] && grep -qE '^(Tests:|OK \()' "$RUNNER_TEMP/log" || { echo "::error::without $1 no test failed, or none ran"; tail -15 "$RUNNER_TEMP/log"; bad=1; }
            [ "$1" != 'only the tables of the platform' ] || echo "REBUILT without the change: $(grep -oE 'DROP TABLE __temp__(ibexa|ez)\w+' "$RUNNER_TEMP/log" | sort -u | sed 's/.*__temp__//' | tr '\n' ' ')"
            cp "$RUNNER_TEMP/original" "$2"
        }
        mutant 'the filter' $L 's/\$this->filter->hide(.*/\$x = 1;/'
        mutant 'the tables of entities' $L 's/if (in_array(\$tableName, \$ignoredTables, true))/if (false)/'
        mutant 'the end of the filter' $L 's/\$this->filter->showAll();//'
        mutant 'the listener for tables others add' src/bundle/Core/Doctrine/HiddenTablesSchemaListener.php 's/if (!\$this->filter->isActive())/if (true)/'
        mutant 'the other connections' src/bundle/Core/DependencyInjection/Compiler/HidePlatformTablesPass.php 's/array_keys(\$connections)/["default"]/'
        mutant 'only the tables of the platform' $L 's/\$this->filter->showOnly(.*/\$x = 1;/'
        mutant 'the filter without the setting' src/bundle/Core/DependencyInjection/Compiler/HidePlatformTablesPass.php "s/if (!\\\$container->hasParameter('doctrine.connections'))/if (\\\$container->getParameter('ibexa.orm.hide_platform_tables') !== true || !\\\$container->hasParameter('doctrine.connections'))/"
        mutant 'the tables of the file' $L 's/\$names = array_merge(.*/\$x = 1;/'
        [ "${LINE:-6}" = 6 ] || mutant 'a builder of its own' $L 's/(clone \$schemaBuilder)/$schemaBuilder/'
        mutant 'the names of sequences' $L "s/_%s_seq'/_%s_other'/" 'pgsql*'
        exit $bad ;;
    drop)
        fresh; suite 'PlatformTablesCommandsTest|SchemaBuilderTablesSchemaListenerTest|SharedDatabaseCommands' --testdox --display-warnings; r=$?
        F=src/bundle/Core/EventListener/PlatformTablesCommandListener.php; cp $F "$RUNNER_TEMP/original"
        sed -i 's/\$this->filter->hide(\[\]);/$x = 1;/' $F; cmp -s $F "$RUNNER_TEMP/original" && r=1
        fresh > /dev/null 2>&1; suite PlatformTablesCommandsTest > "$RUNNER_TEMP/log" 2>&1; code=$?
        echo "RESULT without the change for drop: exit $code, $(grep -E '^(Tests:|OK)' "$RUNNER_TEMP/log"); $(grep -E '^[0-9]+\) ' "$RUNNER_TEMP/log" | sed 's/.*:://' | tr '\n' ';')"
        [ "$code" -ne 0 ] && grep -q '^Tests:' "$RUNNER_TEMP/log" || r=1
        cp "$RUNNER_TEMP/original" $F; exit $r ;;
    static)
        r=0
        F=src/bundle/Core/EventListener/PlatformTablesCommandListener.php; cp $F "$RUNNER_TEMP/original"
        sed -i '/If it can read the file/{n;s/return;/$x = 1;/}' $F; cmp -s $F "$RUNNER_TEMP/original" && r=1
        vendor/bin/phpunit -c phpunit.xml --filter PlatformTablesCommandListenerTest > "$RUNNER_TEMP/log" 2>&1; code=$?
        echo "RESULT without the end for a missing importer: exit $code, $(grep -E '^(Tests:|OK)' "$RUNNER_TEMP/log"); $(grep -E '^[0-9]+\) ' "$RUNNER_TEMP/log")"
        [ "$code" -ne 0 ] && grep -q '^Tests:' "$RUNNER_TEMP/log" || r=1
        cp "$RUNNER_TEMP/original" $F
        vendor/bin/phpunit -c phpunit.xml --filter 'IbexaCoreExtensionTest|IbexaCoreBundle|CommandListenerTest|CommandConnection|InjectEntityManagerMapping|HidePlatformTablesPassTest|HiddenTablesSchemaListenerTest' || r=1
        vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php --dry-run --diff -- $(git status --short -uall | grep -v proof-files | awk '{print $2}' | grep '\.php$') || r=1
        composer run-script phpstan || r=1
        [ -x vendor/bin/deptrac ] && { vendor/bin/deptrac analyse --no-progress || r=1; }
        exit $r ;;
esac
