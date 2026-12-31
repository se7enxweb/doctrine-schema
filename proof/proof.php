<?php

// Which collation do the tables get with the options of the recipe, and what follows from it?
declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\DoctrineSchema\DependencyInjection\DoctrineSchemaExtension;
use Ibexa\Contracts\DoctrineSchema\SchemaBuilderEvents;
use Ibexa\DoctrineSchema\Builder\SchemaBuilder;
use Ibexa\DoctrineSchema\Importer\SchemaImporter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../vendor/autoload.php';

const WANTED = 'utf8mb4_unicode_520_ci';

$params = ['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'user' => 'root', 'password' => 'root', 'charset' => 'utf8mb4'];
$admin = DriverManager::getConnection($params);
$admin->executeStatement('DROP DATABASE IF EXISTS proof');
// as the installation guides say
$admin->executeStatement('CREATE DATABASE proof CHARACTER SET utf8mb4 COLLATE ' . WANTED);
$db = DriverManager::getConnection($params + ['dbname' => 'proof']);
$platform = $db->getDatabasePlatform();
echo 'server: ', $db->fetchOne('SELECT VERSION()'), PHP_EOL;

// null: no configuration, the default of the package
$cases = [
    'recipe' => ['charset' => 'utf8mb4', 'collate' => WANTED],
    'collation' => ['charset' => 'utf8mb4', 'collation' => WANTED],
    'package' => null,
];
$schemas = $found = [];
foreach ($cases as $name => $options) {
    // through the configuration of the bundle, as in a project
    $container = new ContainerBuilder();
    (new DoctrineSchemaExtension())->load($options === null ? [] : [['tables' => ['options' => $options]]], $container);
    $parameter = $container->getParameter('ibexa.schema.default_table_options');

    $file = tempnam(sys_get_temp_dir(), 'schema');
    file_put_contents($file, str_replace('TABLE', 't_' . $name, (string)file_get_contents(__DIR__ . '/schema.yaml')));
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(
        SchemaBuilderEvents::BUILD_SCHEMA,
        static function ($event) use ($file): void { $event->getSchemaBuilder()->importSchemaFromFile($file); }
    );
    $schemas[$name] = (new SchemaBuilder($dispatcher, new SchemaImporter(), $parameter))->buildSchema();
    foreach ($schemas[$name]->toSql($platform) as $sql) {
        echo "[$name] $sql", PHP_EOL;
        $db->executeStatement($sql);
    }
    $found[$name] = $db->fetchAssociative(
        'SELECT t.TABLE_COLLATION AS of_table, c.COLLATION_NAME AS of_column, t.ENGINE AS engine FROM information_schema.TABLES t'
        . ' JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME'
        . " WHERE t.TABLE_SCHEMA = 'proof' AND t.TABLE_NAME = ? AND c.COLUMN_NAME = 'name'",
        ['t_' . $name]
    );
    echo "[$name] ", json_encode($found[$name]), PHP_EOL;
}

$try = static function (string $title, callable $do): void {
    try {
        $result = $do();
        echo "$title: works ", json_encode($result), PHP_EOL;
    } catch (Throwable $e) {
        echo "$title: FAILS ", $e->getMessage(), PHP_EOL;
    }
};
foreach (['t_recipe', 't_package'] as $table) {
    $db->executeStatement("INSERT INTO $table (name) VALUES ('Folder')");
}
echo '-- a table of each kind in one database', PHP_EOL;
$try('join on a text column', static fn () => $db->fetchOne('SELECT COUNT(*) FROM t_recipe a JOIN t_package b ON a.name = b.name'));
$try('the same on two tables of one kind', static fn () => $db->fetchOne('SELECT COUNT(*) FROM t_collation a JOIN t_package b ON a.name = b.name'));
$try('union of both', static fn () => $db->fetchFirstColumn('SELECT name FROM t_recipe UNION SELECT name FROM t_package'));
$try('comparison with a value', static fn () => $db->fetchOne("SELECT COUNT(*) FROM t_recipe WHERE name = 'FOLDER'"));
$db->executeStatement('CREATE UNIQUE INDEX u_name ON t_package (name)');
$try('foreign key on a text column', static fn () => $db->executeStatement('ALTER TABLE t_recipe ADD CONSTRAINT f_name FOREIGN KEY (name) REFERENCES t_package (name)'));

echo '-- what Doctrine proposes for a table that is there with the other collation', PHP_EOL;
$manager = $db->createSchemaManager();
foreach (['t_recipe' => ['collation' => WANTED], 't_package' => ['collate' => WANTED]] as $table => $options) {
    $there = $manager->introspectTable($table);
    $target = $there->edit()->setOptions(['charset' => 'utf8mb4'] + $options)
        ->setColumns(...array_map(
            static fn ($c) => $c->edit()->setCharset(null)->setCollation(null)->create(),
            $there->getColumns()
        ))->create();
    $diff = $manager->createComparator()->compareTables($there, $target);
    echo $table, ' with ', json_encode($options), ': ', json_encode($diff->isEmpty() ? [] : $platform->getAlterTableSQL($diff)), PHP_EOL;
}

echo '-- how the sort orders differ', PHP_EOL;
$pairs = ['two emoji' => ["\u{1F600}", "\u{1F601}"], 'space at the end' => ['a', 'a '], 'ss and sharp s' => ['ss', "\u{DF}"], 'o and o with stroke' => ['o', "\u{F8}"], 'case' => ['a', 'A']];
foreach (array_unique([WANTED, $found['recipe']['of_table']]) as $collation) {
    foreach ($pairs as $title => [$a, $b]) {
        $equal = $db->fetchOne(sprintf("SELECT '%s' COLLATE %s = '%s'", $a, $collation, $b));
        echo $collation, ' ', $title, ': ', $equal ? 'equal' : 'different', PHP_EOL;
    }
}

$ok = $found['collation']['of_table'] === WANTED && $found['package']['of_table'] === WANTED;
echo 'RESULT recipe=', $found['recipe']['of_table'], ' wanted=', WANTED, ' ', $found['recipe']['of_table'] === WANTED ? 'SAME' : 'DIFFERENT', PHP_EOL;
exit($ok ? 0 : 1);
