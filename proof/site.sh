#!/usr/bin/env bash
# site.sh <project> <directory of this file>: a released installation whose tables have other collations
set -uo pipefail
cd "$1"; here=$2
composer update --no-progress || exit 1
mkdir -p src; cp "$here/ProofCommand.php" src/
f=vendor/se7enxweb/exponential-platform-dxp-core/src/lib/Persistence/Legacy/Content/Language/ExtraLanguage/Gateway/DoctrineDatabase.php
[ -f "$f" ] || { echo "no $f"; exit 1; }
cp "$f" "$RUNNER_TEMP/released.php"
diff "$f" "$here/Gateway.php"
jq -r '.packages[]|select(.name|test("exponential-platform-dxp-core$|doctrine-schema$|doctrine-migrations$|doctrine/dbal$"))|"RESULT "+.name+" "+.version' composer.lock
c() { php bin/console "$@" --no-interaction; }
c exponential:install exponential-oss || exit 1
c cache:clear > /dev/null || exit 1
for collation in utf8mb4_unicode_520_ci utf8mb4_general_ci utf8mb4_unicode_ci default; do
    c proof:run tables "$collation" || exit 1
    c ibexa:doctrine:migrations:migrate 2>&1 | grep -v '^ *$' | tail -4
    c proof:run rows || exit 1
    c proof:run state off
    echo "RESULT -- released version, further languages switched off"; c proof:run check
    c proof:run state on
    echo "RESULT -- released version, further languages switched on"; c proof:run check
    cp "$here/Gateway.php" "$f"
    echo "RESULT -- with the correction, switched on"; c proof:run check
    c proof:run explain
    c proof:run state off
    echo "RESULT -- with the correction, switched off"; c proof:run check
    cp "$RUNNER_TEMP/released.php" "$f"
done
