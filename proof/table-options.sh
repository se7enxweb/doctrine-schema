#!/usr/bin/env bash
# table-options.sh <project> <directory with DefaultTableOptions.php> <client command of the database server>
set -euo pipefail
project=$1; change=$2; client=$3
out=$PWD/result; mkdir -p "$out"
cd "$project"
schema=vendor/se7enxweb/doctrine-schema
fail=0

sql() { $client -N -B -e "$1"; }
options() { php bin/console debug:container --parameter=ibexa.schema.default_table_options --format=json --no-ansi; }
collations() { sql "SELECT table_collation, COUNT(*) FROM information_schema.tables WHERE table_schema='$1' GROUP BY 1 ORDER BY 1"; }
run() { # <state> <name> <command...>: output and generated files, without the time in the name
    local state=$1 name=$2 code=0; shift 2
    mkdir -p migrations "$out/$state"; touch "$out/marker"; sleep 1
    php bin/console "$@" --no-interaction --no-ansi > "$out/$state/$name.txt" 2> "$out/$name.err" || code=$?
    echo "exit code $code" >> "$out/$state/$name.txt"
    while IFS= read -r file; do
        echo "--- generated file" >> "$out/$state/$name.txt"; cat "$file" >> "$out/$state/$name.txt"
        mv "$file" "$out/used-$state-$name-$(basename "$file")"
    done < <(find . -name 'Version*.php' -newer "$out/marker" -not -path './vendor/*' -not -path './var/*' | sort)
    sed -i -E 's/Version[0-9]{14}/Version_TIME/g; s/[0-9]{14}/_TIME/g; s/[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}/_TIME/g' "$out/$state/$name.txt"
    if [ "$code" != 0 ]; then echo "::error::$state: $* ended with $code"; tail -n 15 "$out/$name.err"; fail=1; fi
}
state() {
    run "$1" schema-update doctrine:schema:update --dump-sql --em=default
    run "$1" schema-update-complete doctrine:schema:update --dump-sql --complete --em=default
    run "$1" dump-sql-compare ibexa:doctrine:schema:dump-sql --compare
    run "$1" platform-migrations-diff ibexa:doctrine:migrations:diff --allow-empty-diff
    run "$1" migrations-diff doctrine:migrations:diff --allow-empty-diff --em=default
}

echo "== a project without the section of the table options"
cat config/packages/ibexa_doctrine_schema.yaml
printf 'parameters:\n    database_charset: "%%env(DATABASE_CHARSET)%%"\n    database_collation: "%%env(DATABASE_COLLATION)%%"\n' > config/packages/ibexa_doctrine_schema.yaml
mkdir -p src/Entity
# notes: the table exists in "utf8" and lacks a column, so that the commands have something to say about it
cat > src/Entity/Note.php <<'PHP'
<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity
 * @ORM\Table(name="app_note")
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_note')]
class Note
{
    /**
     * @ORM\Id
     * @ORM\Column(type="integer")
     */
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    /**
     * @ORM\Column(type="string", length=255)
     */
    #[ORM\Column(type: 'string', length: 255)]
    public string $title = '';

    /**
     * @ORM\Column(type="integer")
     */
    #[ORM\Column(type: 'integer')]
    public int $missing = 0;
}
PHP
php bin/console cache:clear --no-interaction
options | tee "$out/options-before.json"
php bin/console "${INSTALL_COMMAND}" exponential-oss --no-interaction
sql "CREATE TABLE $DB.app_note (id INT NOT NULL, title VARCHAR(255) NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8 COLLATE utf8_unicode_ci ENGINE = InnoDB"
echo "== tables of the site"; collations "$DB" | tee "$out/collations-before.txt"
grep -qE '^utf8(mb3)?_unicode_ci' "$out/collations-before.txt" || { echo "::error::no table in utf8, the case is not there"; exit 1; }

echo "== foreign keys on columns that are not numbers"
sql "SELECT COUNT(*) FROM information_schema.key_column_usage WHERE table_schema='$DB' AND referenced_table_name IS NOT NULL"
sql "SELECT k.table_name, k.column_name, k.referenced_table_name, c.column_type FROM information_schema.key_column_usage k JOIN information_schema.columns c ON c.table_schema=k.table_schema AND c.table_name=k.table_name AND c.column_name=k.column_name WHERE k.table_schema='$DB' AND k.referenced_table_name IS NOT NULL AND c.character_set_name IS NOT NULL" | tee "$out/text-foreign-keys.txt"

echo "== which entities Doctrine knows"
php bin/console debug:container --parameter=doctrine.default_entity_manager --no-ansi 2>/dev/null || true
php bin/console doctrine:mapping:info --no-ansi 2>&1 | grep -v Deprecated | head -30 || true
php bin/console debug:config doctrine orm --no-ansi 2>/dev/null | head -60 || true
cat config/packages/doctrine.yaml | head -40
ls -la src/Entity
state control
state before
echo "== the change"
mkdir -p $schema/src/contracts/Database
cp "$change/DefaultTableOptions.php" $schema/src/contracts/Database/
sed -i 's|ibexa.schema.default_table_options: \[\]|ibexa.schema.default_table_options: !php/const Ibexa\\Contracts\\DoctrineSchema\\Database\\DefaultTableOptions::AS_ARRAY|' $schema/src/bundle/Resources/config/services.yaml
head -3 $schema/src/bundle/Resources/config/services.yaml
php bin/console cache:clear --no-interaction
options | tee "$out/options-after.json"
grep -q utf8mb4 "$out/options-after.json" || { echo "::error::the change is not active"; exit 1; }
state after
for n in schema-update migrations-diff; do
    grep -q 'app_note.*missing' "$out/before/$n.txt" || { echo "::error::$n did not look at the table of the project, its result proves nothing"; fail=1; }
done

for f in "$out"/before/*.txt; do
    n=$(basename "$f"); echo "== $n: $(wc -l < "$f") lines before, $(wc -l < "$out/after/$n") after"; head -c 1500 "$f"; echo
    grep -inE 'utf8|charset|character set|collat' "$f" | cut -c1-200 | head -5 || true
    diff "$out/control/$n" "$f" > /dev/null && echo "order without the change: the same twice" || echo "order without the change: differs by itself"
    diff "$f" "$out/after/$n" > /dev/null && echo "order with the change: the same" || echo "order with the change: differs"
done
python3 -I "$change/../norm.py" "$out" | tee "$out/statements.txt"
if grep -q "NOT EQUAL" "$out/statements.txt"; then echo "::error::other statements"; fail=1; fi
echo "== the tables are as they were"; collations "$DB" | diff "$out/collations-before.txt" - && echo SAME

echo "== a new installation with the change"
sql "CREATE DATABASE second_site"
DATABASE_URL="${DATABASE_URL/\/$DB?//second_site?}" php bin/console "${INSTALL_COMMAND}" exponential-oss --no-interaction
collations second_site
exit $fail
