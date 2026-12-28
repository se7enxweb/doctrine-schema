<?php
/**
 * Early measurement: does content in flat MongoDB collections stand search with permissions and large tree changes?
 * Not part of the package. Compares MongoDB with PostgreSQL on the same machine and the same generated data.
 */
declare(strict_types=1);

use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ibexa\\DoctrineSchema\\MongoDb\\';
    if (strpos($class, $prefix) === 0) {
        require dirname(__DIR__) . '/src/lib/MongoDb/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
ini_set('memory_limit', '4G');

const ITEMS = 50000;
const SECTIONS = 10;

$mongo = new Connection(ConnectionSettings::fromUrl((string)getenv('MONGODB_URL')));
$pg = new PDO((string)getenv('PG_DSN'), 'postgres', 'postgres', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$tables = [
    'ezcontentobject' => ['id int primary key', 'contentclass_id int', 'current_version int', 'initial_language_id bigint', 'language_mask bigint', 'modified int', 'name text', 'owner_id int', 'published int', 'remote_id text', 'section_id int', 'status int'],
    'ezcontentobject_version' => ['id int primary key', 'contentobject_id int', 'version int', 'status int', 'creator_id int', 'language_mask bigint', 'initial_language_id bigint', 'created int', 'modified int'],
    'ezcontentobject_tree' => ['node_id int primary key', 'contentobject_id int', 'contentobject_version int', 'parent_node_id int', 'main_node_id int', 'depth int', 'path_string text', 'path_identification_string text', 'is_hidden int', 'is_invisible int', 'priority int', 'sort_field int', 'sort_order int', 'modified_subnode int', 'remote_id text'],
    'ezcontentobject_attribute' => ['id int', 'version int', 'contentobject_id int', 'contentclassattribute_id int', 'data_int int', 'data_float double precision', 'data_text text', 'data_type_string text', 'language_code text', 'language_id bigint', 'sort_key_int int', 'sort_key_string text'],
    'ezcontentobject_name' => ['contentobject_id int', 'content_version int', 'content_translation text', 'real_translation text', 'language_id bigint', 'name text'],
    'ezcobj_state_link' => ['contentobject_id int', 'contentobject_state_id int'],
];
$indexes = [
    'ezcontentobject' => [['id'], ['section_id'], ['owner_id'], ['contentclass_id'], ['status'], ['name'], ['published']],
    'ezcontentobject_version' => [['contentobject_id', 'status'], ['contentobject_id', 'version'], ['creator_id', 'status']],
    'ezcontentobject_tree' => [['node_id'], ['parent_node_id'], ['contentobject_id'], ['path_string', 'contentobject_id']],
    'ezcontentobject_attribute' => [['id', 'version'], ['contentobject_id', 'version', 'language_code'], ['contentclassattribute_id'], ['sort_key_int'], ['sort_key_string']],
    'ezcontentobject_name' => [['contentobject_id', 'content_version', 'content_translation']],
    'ezcobj_state_link' => [['contentobject_id', 'contentobject_state_id'], ['contentobject_state_id']],
];

// --- data: 10 areas of 1 to 10,000 locations each, below the root /1/2/
mt_srand(7);
$words = ['Aare', 'Berg', 'Chronik', 'Dorf', 'Energie', 'Fluss', 'Garten', 'Haus', 'Insel', 'Jahr', 'Kultur', 'Licht', 'Markt', 'Natur', 'Orgel', 'Preis', 'Quelle', 'Reise', 'Schule', 'Theater', 'Umwelt', 'Verein', 'Wetter', 'Zeitung'];
$rows = array_fill_keys(array_keys($tables), []);
$attributeId = 0;
$paths = [2 => '/1/2/'];
$areaSizes = [100, 1000, 5000, 5000, 5000, 5000, 5000, 5000, 5000, 5000];
$areas = [];
for ($id = 10; $id < ITEMS + 10; ++$id) {
    $node = $id + 100;
    $number = $id - 10;
    if ($number < 10) {
        $parent = 2;
        $areas[] = $node;
    } else {
        // area by number, then a folder of about 50 below it
        $area = $areas[$number % 1000 === 11 ? 1 : ($number % 500 === 12 ? 0 : 2 + $number % 8)];
        $parent = $area;
        if ($number > 2000 && isset($folders[$area])) {
            $parent = $folders[$area][array_rand($folders[$area])];
        } elseif ($number > 10) {
            $folders[$area][] = $node;
        }
    }
    $path = $paths[$parent] . $node . '/';
    $paths[$node] = $path;
    $name = $words[mt_rand(0, 23)] . ' ' . $words[mt_rand(0, 23)] . ' ' . $id;
    $time = 1700000000 + mt_rand(0, 60000000);
    $owner = 14 + mt_rand(0, 40);
    $rows['ezcontentobject'][] = [$id, mt_rand(1, 20), 2, 2, 7, $time, $name, $owner, $time, md5('o' . $id), mt_rand(1, SECTIONS), 1];
    $rows['ezcontentobject_version'][] = [2 * $id, $id, 1, 3, $owner, 3, 2, $time, $time];
    $rows['ezcontentobject_version'][] = [2 * $id + 1, $id, 2, 1, $owner, 7, 2, $time, $time];
    $rows['ezcontentobject_tree'][] = [$node, $id, 2, $parent, $node, substr_count($path, '/') - 1, $path, 'path/' . $id, 0, 0, 0, 1, 1, $time, md5('n' . $id)];
    foreach ([2 => 'eng-GB', 4 => 'ger-DE'] as $language => $code) {
        $rows['ezcontentobject_name'][] = [$id, 2, $code, $code, $language, $name];
        for ($field = 1; $field <= 5; ++$field) {
            $number = mt_rand(0, 100000);
            $rows['ezcontentobject_attribute'][] = [++$attributeId, 2, $id, $field, $number, null, $field === 2 ? str_repeat($name . ' ', 40) : $name, 'ezstring', $code, $language, $number, strtolower($name)];
        }
    }
    $rows['ezcobj_state_link'][] = [$id, mt_rand(1, 10) < 9 ? 1 : 2];
}

foreach ($tables as $table => $columns) {
    $names = array_map(static fn (string $c): string => strtok($c, ' '), $columns);
    $pg->exec("CREATE TABLE $table (" . implode(', ', $columns) . ')');
    foreach (array_chunk($rows[$table], 2000) as $chunk) {
        $mongo->insertMany($table, array_map(static fn (array $r): array => array_combine($names, $r), $chunk));
        $values = implode(',', array_map(static fn (array $r): string => '(' . implode(',', array_map(static fn ($v): string => $v === null ? 'NULL' : (is_int($v) ? (string)$v : $pg->quote((string)$v)), $r)) . ')', $chunk));
        $pg->exec("INSERT INTO $table VALUES $values");
    }
    foreach ($indexes[$table] as $i => $fields) {
        $mongo->createIndexes($table, [['key' => array_fill_keys($fields, 1), 'name' => "i$i"]]);
        $list = implode(', ', array_map(static fn (string $f): string => $f . (in_array($f, ['path_string'], true) ? ' text_pattern_ops' : ''), $fields));
        $pg->exec("CREATE INDEX {$table}_$i ON $table ($list)");
    }
    printf("%-28s %7d rows\n", $table, count($rows[$table]));
}
unset($rows);
$pg->exec('ANALYZE');

$sizes = [];
foreach ($areas as $area) {
    $sizes[$area] = $mongo->count('ezcontentobject_tree', path($paths[$area]));
}
arsort($sizes);
$big = array_key_first($sizes);
asort($sizes);
$small = array_key_first($sizes);
echo "Areas: ", implode(', ', $sizes), "\n\n";

function path(string $prefix): array
{
    return ['path_string' => ['$gte' => $prefix, '$lt' => substr($prefix, 0, -1) . '0']];
}

/** @return array{float, float, mixed} median and 95th percentile in ms, last result */
function timed(callable $f, int $runs = 15): array
{
    $f();
    $times = [];
    for ($i = 0; $i < $runs; ++$i) {
        $start = hrtime(true);
        $result = $f();
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);

    return [$times[intdiv($runs, 2)], $times[(int)ceil($runs * 0.95) - 1], $result];
}

function report(string $what, array $timed, string $extra = ''): void
{
    printf("%-62s median %8.1f ms   p95 %8.1f ms   %s\n", $what, $timed[0], $timed[1], $extra);
}

// --- 1. list with the permissions of an editor
// The editor may read: (section 1 to 4, state 1) or (everything below one area) or (own content)
$editor = 20;
$allowedPath = $paths[$areas[3]];
$sqlWhere = "c.status = 1 AND v.status = 1
    AND c.id IN (SELECT contentobject_id FROM ezcontentobject_tree WHERE path_string LIKE :path)
    AND ((c.section_id IN (1,2,3,4) AND c.id IN (SELECT contentobject_id FROM ezcobj_state_link WHERE contentobject_state_id IN (1)))
        OR c.id IN (SELECT contentobject_id FROM ezcontentobject_tree WHERE path_string LIKE '$allowedPath%')
        OR c.owner_id = $editor)
    AND (c.language_mask & 7) > 0";
$sqlFrom = 'FROM ezcontentobject c INNER JOIN ezcontentobject_version v ON c.id = v.contentobject_id
    LEFT JOIN ezcontentobject_tree m ON m.contentobject_id = c.id AND m.main_node_id = m.node_id';

$inSubtree = static fn (string $prefix, string $as): array => ['$lookup' => [
    'from' => 'ezcontentobject_tree', 'localField' => 'id', 'foreignField' => 'contentobject_id',
    'pipeline' => [['$match' => path($prefix)], ['$limit' => 1], ['$project' => ['_id' => 1]]], 'as' => $as,
]];
$states = ['$lookup' => [
    'from' => 'ezcobj_state_link', 'localField' => 'id', 'foreignField' => 'contentobject_id',
    'pipeline' => [['$match' => ['contentobject_state_id' => ['$in' => [1]]]], ['$limit' => 1], ['$project' => ['_id' => 1]]], 'as' => '_s',
]];
$version = ['$lookup' => [
    'from' => 'ezcontentobject_version', 'localField' => 'id', 'foreignField' => 'contentobject_id',
    'pipeline' => [['$match' => ['status' => 1]], ['$limit' => 1], ['$project' => ['_id' => 1]]], 'as' => '_v',
]];
$own = ['status' => 1, 'language_mask' => ['$bitsAnySet' => 7]];
$allowed = ['$or' => [
    ['section_id' => ['$in' => [1, 2, 3, 4]], '_s' => ['$ne' => []]],
    ['_a' => ['$ne' => []]],
    ['owner_id' => $editor],
]];

$ids = static fn (string $collection, array $filter): array => array_column(
    $mongo->find($collection, $filter, ['projection' => ['contentobject_id' => 1]]),
    'contentobject_id'
);

foreach (['smallest area' => $paths[$small], 'large area' => $paths[$big], 'whole site' => '/1/2/'] as $scope => $prefix) {
    echo "== $scope, ", $mongo->count('ezcontentobject_tree', path($prefix)), " locations\n";
    foreach (['name' => 'c.name', 'published' => 'c.published'] as $sort => $sqlSort) {
        $statement = $pg->prepare("SELECT DISTINCT c.*, m.main_node_id, $sqlSort AS s $sqlFrom WHERE $sqlWhere ORDER BY s, c.id LIMIT 25");
        report("PostgreSQL, list by $sort", $a = timed(static function () use ($statement, $prefix): array {
            $statement->execute(['path' => $prefix . '%']);

            return array_column($statement->fetchAll(), 'id');
        }), count($a[2] ?? []) . ' items');

        $order = [$sort => 1, 'id' => 1];
        // A: checks while walking through the content in the order of the list, stops after 25
        $pipelineA = [['$match' => $own], ['$sort' => $order], $inSubtree($prefix, '_t'), ['$match' => ['_t' => ['$ne' => []]]],
            $states, $inSubtree($allowedPath, '_a'), ['$match' => $allowed], $version, ['$match' => ['_v' => ['$ne' => []]]], ['$limit' => 25], ['$project' => ['_id' => 0]]];
        report("MongoDB A, content first, list by $sort", $b = timed(static fn (): array => array_column($mongo->aggregate('ezcontentobject', $pipelineA, ['allowDiskUse' => true]), 'id'), 5),
            $b[2] === $a[2] ? 'same items' : 'OTHER ITEMS');
        // B: the locations of the subtree first
        $pipelineB = [['$match' => path($prefix)], ['$group' => ['_id' => '$contentobject_id']],
            ['$lookup' => ['from' => 'ezcontentobject', 'localField' => '_id', 'foreignField' => 'id', 'as' => 'c']], ['$unwind' => '$c'], ['$replaceRoot' => ['newRoot' => '$c']],
            ['$match' => $own], $states, $inSubtree($allowedPath, '_a'), ['$match' => $allowed], $version, ['$match' => ['_v' => ['$ne' => []]]], ['$sort' => $order], ['$limit' => 25], ['$project' => ['_id' => 0]]];
        report("MongoDB B, subtree first, list by $sort", $b = timed(static fn (): array => array_column($mongo->aggregate('ezcontentobject_tree', $pipelineB, ['allowDiskUse' => true]), 'id'), 5),
            $b[2] === $a[2] ? 'same items' : 'OTHER ITEMS');
        // C: id lists read first, then one plain find
        $filterC = static function () use ($ids, $prefix, $own, $allowedPath, $editor): array {
            return ['$and' => [$own, ['id' => ['$in' => $ids('ezcontentobject_tree', path($prefix))]], ['$or' => [
                ['section_id' => ['$in' => [1, 2, 3, 4]], 'id' => ['$nin' => $ids('ezcobj_state_link', ['contentobject_state_id' => ['$nin' => [1]]])]],
                ['id' => ['$in' => $ids('ezcontentobject_tree', path($allowedPath))]],
                ['owner_id' => $editor],
            ]]]];
        };
        report("MongoDB C, id lists, list by $sort", $b = timed(static fn (): array => array_column($mongo->find('ezcontentobject', $filterC(), ['sort' => $order, 'limit' => 25]), 'id'), 5),
            $b[2] === $a[2] ? 'same items' : 'OTHER ITEMS');
    }
    $statement = $pg->prepare("SELECT COUNT(DISTINCT c.id) $sqlFrom WHERE $sqlWhere");
    report('PostgreSQL, count', $a = timed(static function () use ($statement, $prefix): int {
        $statement->execute(['path' => $prefix . '%']);

        return (int)$statement->fetchColumn();
    }), (string)$a[2]);
    $countB = array_merge(array_slice($pipelineB, 0, -3), [['$count' => 'n']]);
    report('MongoDB B, count', $b = timed(static fn (): int => (int)($mongo->aggregate('ezcontentobject_tree', $countB, ['allowDiskUse' => true])[0]['n'] ?? 0), 5), (string)$b[2]);
    report('MongoDB C, count', $b = timed(static fn (): int => $mongo->count('ezcontentobject', $filterC()), 5), (string)$b[2]);
    echo "\n";
}

// --- 2. large changes in one transaction
function transaction(Connection $mongo, callable $f): float
{
    $start = hrtime(true);
    $mongo->beginTransaction();
    try {
        $f();
        $mongo->commit();
    } catch (Throwable $e) {
        $mongo->rollBack();
        echo 'FAILED after ', round((hrtime(true) - $start) / 1e9, 1), ' s: ', $e->getMessage(), "\n";

        return -1.0;
    }

    return (hrtime(true) - $start) / 1e9;
}

$move = static function (int $area, string $target, bool $single) use ($mongo): int {
    $source = $mongo->findOne('ezcontentobject_tree', ['node_id' => $area]);
    $old = $source['path_string'];
    $new = $target . $area . '/';
    $updates = [];
    foreach ($mongo->find('ezcontentobject_tree', path($old)) as $row) {
        $set = ['path_string' => $new . substr($row['path_string'], strlen($old)), 'depth' => $row['depth'] + substr_count($new, '/') - substr_count($old, '/')];
        if ($row['node_id'] === $area) {
            $set['parent_node_id'] = (int)basename($target);
        }
        $updates[] = [['node_id' => $row['node_id']], ['$set' => $set]];
    }
    foreach ($single ? array_chunk($updates, 1) : [$updates] as $part) {
        $mongo->updateEach('ezcontentobject_tree', $part);
    }

    return count($updates);
};
echo "== Large changes in one transaction\n";
$target = $paths[$areas[4]];
foreach ([true, false] as $i => $single) {
    $n = 0;
    $seconds = transaction($mongo, static function () use ($move, $big, $target, $single, &$n): void {
        $n = $move($big, $single ? $target : '/1/2/', $single);
    });
    printf("MongoDB, move %d locations, %s: %.2f s\n", $n, $single ? 'one update after the other' : 'all updates in one call', $seconds);
}
$start = hrtime(true);
$pg->beginTransaction();
$nodes = $pg->query("SELECT node_id, path_string FROM ezcontentobject_tree WHERE path_string LIKE '{$paths[$big]}%'")->fetchAll();
$update = $pg->prepare('UPDATE ezcontentobject_tree SET path_string = ? WHERE node_id = ?');
foreach ($nodes as $row) {
    $update->execute([$target . $big . '/' . substr($row['path_string'], strlen($paths[$big])), $row['node_id']]);
}
$pg->commit();
printf("PostgreSQL, move %d locations, one update after the other: %.2f s\n", count($nodes), (hrtime(true) - $start) / 1e9);

// every step of the Platform when a subtree is deleted: per content its fields, names, versions, states ...
$perContent = ['ezcontentobject_attribute', 'ezcontentobject_name', 'ezcontentobject_version', 'ezcobj_state_link', 'ezcontentobject_tree'];
$area = $areas[5];
$count = 0;
$seconds = transaction($mongo, static function () use ($mongo, $paths, $area, $perContent, &$count): void {
    foreach ($mongo->find('ezcontentobject_tree', path($paths[$area])) as $row) {
        ++$count;
        $mongo->findOne('ezcontentobject', ['id' => $row['contentobject_id']]);
        $mongo->find('ezcontentobject_attribute', ['contentobject_id' => $row['contentobject_id']]);
        $mongo->count('ezcontentobject_tree', ['contentobject_id' => $row['contentobject_id']]);
        foreach ($perContent as $collection) {
            $mongo->delete($collection, ['contentobject_id' => $row['contentobject_id']]);
        }
        $mongo->delete('ezcontentobject', ['id' => $row['contentobject_id']]);
    }
});
printf("MongoDB, delete %d content items one after the other: %.2f s\n", $count, $seconds);
