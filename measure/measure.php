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
ini_set('memory_limit', '8G');

define('ITEMS', (int)(getenv('ITEMS') ?: 50000));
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
$counts = array_fill_keys(array_keys($tables), 0);
foreach ($tables as $table => $columns) {
    $pg->exec("CREATE TABLE $table (" . implode(', ', $columns) . ')');
}
$store = static function (int $atLeast) use (&$rows, &$counts, $tables, $mongo, $pg): void {
    foreach ($tables as $table => $columns) {
        if (count($rows[$table]) < $atLeast || $rows[$table] === []) {
            continue;
        }
        $names = array_map(static fn (string $c): string => strtok($c, ' '), $columns);
        $mongo->insertMany($table, array_map(static fn (array $r): array => array_combine($names, $r), $rows[$table]));
        $values = implode(',', array_map(static fn (array $r): string => '(' . implode(',', array_map(static fn ($v): string => $v === null ? 'NULL' : (is_int($v) ? (string)$v : $pg->quote((string)$v)), $r)) . ')', $rows[$table]));
        $pg->exec("INSERT INTO $table VALUES $values");
        $counts[$table] += count($rows[$table]);
        $rows[$table] = [];
    }
};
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
    $store(2000);
}
$store(1);

foreach ($tables as $table => $columns) {
    foreach ($indexes[$table] as $i => $fields) {
        $mongo->createIndexes($table, [['key' => array_fill_keys($fields, 1), 'name' => "i$i"]]);
        $list = implode(', ', array_map(static fn (string $f): string => $f . (in_array($f, ['path_string'], true) ? ' text_pattern_ops' : ''), $fields));
        $pg->exec("CREATE INDEX {$table}_$i ON $table ($list)");
    }
    printf("%-28s %7d rows\n", $table, $counts[$table]);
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

// Indexes that hold everything the walk needs besides the subtree
foreach (['name', 'published'] as $sort) {
    $mongo->createIndexes('ezcontentobject', [['key' => [$sort => 1, 'id' => 1, 'status' => 1, 'section_id' => 1, 'owner_id' => 1, 'language_mask' => 1], 'name' => "walk_$sort"]]);
}
$manager = new MongoDB\Driver\Manager((string)getenv('MONGODB_URL'));

$editors = [
    'editor who may read most' => ['sections' => [1, 2, 3, 4], 'states' => [1], 'area' => $areas[3], 'owner' => 20],
    'editor of own items' => ['sections' => [0], 'states' => [0], 'area' => $small, 'owner' => 20],
    'editor of one small area' => ['sections' => [0], 'states' => [0], 'area' => $small, 'owner' => 9999],
];
$own = ['status' => 1, 'language_mask' => ['$bitsAnySet' => 7]];

$ids = static fn (string $collection, array $filter): array => array_column(
    $mongo->find($collection, $filter, ['projection' => ['contentobject_id' => 1]]),
    'contentobject_id'
);

// C: id lists read first, then one plain query
$lists = static function (string $prefix, array $e) use ($ids, $own, $paths): array {
    return ['$and' => [$own, ['id' => ['$in' => $ids('ezcontentobject_tree', path($prefix))]], ['$or' => [
        ['section_id' => ['$in' => $e['sections']], 'id' => ['$nin' => $ids('ezcobj_state_link', ['contentobject_state_id' => ['$nin' => $e['states']]])]],
        ['id' => ['$in' => $ids('ezcontentobject_tree', path($paths[$e['area']]))]],
        ['owner_id' => $e['owner']],
    ]]]];
};

// which of these items may be seen: asked for one portion at a time
$allowed = static function (array $rows, string $prefix, array $e) use ($ids, $paths): array {
    $in = ['contentobject_id' => ['$in' => array_column($rows, 'id')]];
    $below = array_flip($ids('ezcontentobject_tree', path($prefix) + $in));
    $free = array_flip($ids('ezcontentobject_tree', path($paths[$e['area']]) + $in));
    $state = array_flip($ids('ezcobj_state_link', ['contentobject_state_id' => ['$in' => $e['states']]] + $in));
    $found = [];
    foreach ($rows as $row) {
        $id = $row['id'];
        if (isset($below[$id]) && (isset($free[$id]) || $row['owner_id'] === $e['owner'] || (isset($state[$id]) && in_array($row['section_id'], $e['sections'], true)))) {
            $found[] = $id;
        }
    }

    return $found;
};

// D: walk the index in the order of the list, check portions of 200, stop after 25 hits or after $most items
$walk = static function (string $prefix, array $e, string $sort, int $most = PHP_INT_MAX) use ($manager, $own, $allowed): ?array {
    $cursor = $manager->executeQuery('measure.ezcontentobject', new MongoDB\Driver\Query($own, [
        'sort' => [$sort => 1, 'id' => 1], 'hint' => "walk_$sort", 'batchSize' => 200,
        'projection' => ['_id' => 0, 'id' => 1, 'section_id' => 1, 'owner_id' => 1],
    ]));
    $cursor->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
    $found = $portion = [];
    $seen = 0;
    foreach ($cursor as $row) {
        $portion[] = $row;
        if (count($portion) === 200) {
            array_push($found, ...$allowed($portion, $prefix, $e));
            $seen += 200;
            $portion = [];
            if (count($found) >= 25) {
                return array_slice($found, 0, 25);
            }
            if ($seen >= $most) {
                return null;
            }
        }
    }
    if ($portion !== []) {
        array_push($found, ...$allowed($portion, $prefix, $e));
    }

    return array_slice($found, 0, 25);
};

// E: a small subtree by lists, else walk 2,000 items, else start with what the permissions allow when that is little
$adaptive = static function (string $prefix, array $e, string $sort) use ($mongo, $walk, $lists, $own, $ids, $paths, $allowed): array {
    $order = [$sort => 1, 'id' => 1];
    $fields = ['id' => 1, 'section_id' => 1, 'owner_id' => 1, $sort => 1];
    $below = $mongo->find('ezcontentobject_tree', path($prefix), ['limit' => 2001, 'projection' => ['contentobject_id' => 1]]);
    if (count($below) <= 2000) {
        $rows = $mongo->find('ezcontentobject', $own + ['id' => ['$in' => array_column($below, 'contentobject_id')]], ['sort' => $order, 'projection' => $fields]);

        return $rows === [] ? [] : array_slice($allowed($rows, $prefix, $e), 0, 25);
    }
    $found = $walk($prefix, $e, $sort, 2000);
    if ($found !== null) {
        return $found;
    }
    $candidates = $mongo->find('ezcontentobject', $own + ['$or' => [
        ['owner_id' => $e['owner']], ['section_id' => ['$in' => $e['sections']]], ['id' => ['$in' => $ids('ezcontentobject_tree', path($paths[$e['area']]))]],
    ]], ['limit' => 20001, 'projection' => $fields]);
    if (count($candidates) <= 20000) {
        usort($candidates, static fn (array $a, array $b): int => [$a[$sort], $a['id']] <=> [$b[$sort], $b['id']]);
        $found = [];
        foreach (array_chunk($candidates, 1000) as $portion) {
            array_push($found, ...$allowed($portion, $prefix, $e));
            if (count($found) >= 25) {
                break;
            }
        }

        return array_slice($found, 0, 25);
    }

    return array_column($mongo->find('ezcontentobject', $lists($prefix, $e), ['sort' => $order, 'limit' => 25]), 'id');
};

// F: a compact search collection, one document per item; "src" are the documents it was made from
$entries = static function (array $contentIds) use ($manager): array {
    $read = static function (string $collection, array $filter, array $fields) use ($manager): array {
        $cursor = $manager->executeQuery('measure.' . $collection, new MongoDB\Driver\Query($filter, ['projection' => array_fill_keys($fields, 1)]));
        $cursor->setTypeMap(['root' => 'array']);

        return $cursor->toArray();
    };
    $documents = [];
    foreach ($read('ezcontentobject', ['id' => ['$in' => $contentIds], 'status' => 1], ['id', 'name', 'published', 'section_id', 'owner_id', 'language_mask']) as $c) {
        $documents[$c['id']] = ['_id' => $c['id'], 'name' => $c['name'], 'published' => $c['published'], 'section' => $c['section_id'], 'owner' => $c['owner_id'], 'languages' => $c['language_mask'], 'states' => [], 'path' => [], 'src' => [$c['_id']]];
    }
    foreach ($read('ezcontentobject_tree', ['contentobject_id' => ['$in' => $contentIds]], ['contentobject_id', 'path_string']) as $t) {
        $id = $t['contentobject_id'];
        if (isset($documents[$id])) {
            $nodes = array_map('intval', explode('/', trim($t['path_string'], '/')));
            $documents[$id]['path'] = array_values(array_unique(array_merge($documents[$id]['path'], $nodes)));
            $documents[$id]['src'][] = $t['_id'];
        }
    }
    foreach ($read('ezcobj_state_link', ['contentobject_id' => ['$in' => $contentIds]], ['contentobject_id', 'contentobject_state_id']) as $l) {
        if (isset($documents[$l['contentobject_id']])) {
            $documents[$l['contentobject_id']]['states'][] = $l['contentobject_state_id'];
            $documents[$l['contentobject_id']]['src'][] = $l['_id'];
        }
    }

    return $documents;
};
$refresh = static function (array $contentIds) use ($entries, $manager): void {
    foreach (array_chunk($contentIds, 1000) as $part) {
        $new = $entries($part);
        $bulk = new MongoDB\Driver\BulkWrite(['ordered' => false]);
        foreach ($part as $id) {
            isset($new[$id]) ? $bulk->update(['_id' => $id], $new[$id], ['upsert' => true]) : $bulk->delete(['_id' => $id]);
        }
        $manager->executeBulkWrite('measure.search_index', $bulk, ['writeConcern' => new MongoDB\Driver\WriteConcern('majority')]);
    }
};

$session = $manager->startSession();
$manager->executeCommand('measure', new MongoDB\Driver\Command(['ping' => 1]), ['session' => $session]);
$position = ['startAtOperationTime' => $session->getOperationTime()];
$start = hrtime(true);
$refresh(array_column($mongo->find('ezcontentobject', [], ['projection' => ['id' => 1]]), 'id'));
foreach (['name', 'published'] as $sort) {
    $mongo->createIndexes('search_index', [['key' => ['path' => 1, $sort => 1, '_id' => 1], 'name' => $sort]]);
}
$mongo->createIndexes('search_index', [['key' => ['owner' => 1], 'name' => 'owner'], ['key' => ['src' => 1], 'name' => 'src']]);
printf("\nCompact search collection built in %.1f s\n", (hrtime(true) - $start) / 1e9);
foreach (array_merge(array_keys($tables), ['search_index']) as $collection) {
    $stats = $mongo->aggregate($collection, [['$collStats' => ['storageStats' => (object)[]]]])[0]['storageStats'];
    printf("  %-28s data %7.1f MB   on disk %7.1f MB   indexes %7.1f MB\n", $collection, $stats['size'] / 1e6, $stats['storageSize'] / 1e6, $stats['totalIndexSize'] / 1e6);
}

$compact = static fn (string $prefix, array $e): array => ['path' => (int)basename($prefix), 'languages' => ['$bitsAnySet' => 7], '$or' => [
    ['section' => ['$in' => $e['sections']], 'states' => ['$in' => $e['states']]], ['path' => $e['area']], ['owner' => $e['owner']],
]];
$compactIds = static function (string $prefix, array $e, array $options) use ($manager, $compact): array {
    $cursor = $manager->executeQuery('measure.search_index', new MongoDB\Driver\Query($compact($prefix, $e), $options + ['projection' => ['_id' => 1]]));
    $cursor->setTypeMap(['root' => 'array']);

    return array_column($cursor->toArray(), '_id');
};

// --- 1. lists and totals
foreach ($editors as $who => $e) {
    $sqlWhere = "c.status = 1 AND v.status = 1
        AND c.id IN (SELECT contentobject_id FROM ezcontentobject_tree WHERE path_string LIKE :path)
        AND ((c.section_id IN (" . implode(',', $e['sections']) . ") AND c.id IN (SELECT contentobject_id FROM ezcobj_state_link WHERE contentobject_state_id IN (" . implode(',', $e['states']) . ")))
            OR c.id IN (SELECT contentobject_id FROM ezcontentobject_tree WHERE path_string LIKE '{$paths[$e['area']]}%')
            OR c.owner_id = {$e['owner']})
        AND (c.language_mask & 7) > 0";
    $sqlFrom = 'FROM ezcontentobject c INNER JOIN ezcontentobject_version v ON c.id = v.contentobject_id
        LEFT JOIN ezcontentobject_tree m ON m.contentobject_id = c.id AND m.main_node_id = m.node_id';
    foreach (['smallest area' => $paths[$small], 'large area' => $paths[$big], 'whole site' => '/1/2/'] as $scope => $prefix) {
        echo "\n== $who, $scope, ", $mongo->count('ezcontentobject_tree', path($prefix)), " locations\n";
        foreach (['name', 'published'] as $sort) {
            $statement = $pg->prepare("SELECT DISTINCT c.*, m.main_node_id, c.$sort AS s $sqlFrom WHERE $sqlWhere ORDER BY s, c.id LIMIT 25");
            report("PostgreSQL, list by $sort", $a = timed(static function () use ($statement, $prefix): array {
                $statement->execute(['path' => $prefix . '%']);

                return array_column($statement->fetchAll(), 'id');
            }), count($a[2] ?? []) . ' items');
            $order = ['sort' => [$sort => 1, 'id' => 1], 'limit' => 25];
            $check = static function (string $what, callable $f) use (&$a, $sort): void {
                $b = timed($f, 5);
                report("MongoDB $what, by $sort", $b, $b[2] === $a[2] ? 'same items' : 'OTHER ITEMS');
            };
            $check('C, id lists', static fn (): array => array_column($mongo->find('ezcontentobject', $lists($prefix, $e), $order), 'id'));
            $known = $lists($prefix, $e);
            $check('C, id lists kept', static fn (): array => array_column($mongo->find('ezcontentobject', $known, $order), 'id'));
            $check('C, id lists kept, index forced', static fn (): array => array_column($mongo->find('ezcontentobject', $known, $order + ['hint' => "walk_$sort"]), 'id'));
            $check('D, walk in portions of 200', static fn (): array => $walk($prefix, $e, $sort));
            $check('E, choice by size', static fn (): array => $adaptive($prefix, $e, $sort));
            $check('F, compact collection', static fn (): array => $compactIds($prefix, $e, ['sort' => [$sort => 1, '_id' => 1], 'limit' => 25]));
        }
        $statement = $pg->prepare("SELECT COUNT(DISTINCT c.id) $sqlFrom WHERE $sqlWhere");
        report('PostgreSQL, total', $a = timed(static function () use ($statement, $prefix): int {
            $statement->execute(['path' => $prefix . '%']);

            return (int)$statement->fetchColumn();
        }, 5), (string)$a[2]);
        report('MongoDB C, total', $b = timed(static fn (): int => $mongo->count('ezcontentobject', $lists($prefix, $e)), 5), (string)$b[2]);
        report('MongoDB F, total', $b = timed(static fn (): int => $mongo->count('search_index', $compact($prefix, $e)), 5), (string)$b[2]);
        report('MongoDB F, total up to 1,000', $b = timed(static fn (): int => count($compactIds($prefix, $e, ['limit' => 1000])), 5), (string)$b[2]);
    }
}

// --- 2. how the compact collection learns of changes another program made
$catchUp = static function () use ($manager, &$position, $refresh): int {
    $contentOf = static function (string $collection, string $field, string $by, array $keys) use ($manager): array {
        $cursor = $manager->executeQuery('measure.' . $collection, new MongoDB\Driver\Query([$by => ['$in' => $keys]], ['projection' => [$field => 1]]));
        $cursor->setTypeMap(['root' => 'array']);

        return array_column($cursor->toArray(), $field);
    };
    $command = new MongoDB\Driver\Command([
        'aggregate' => 1,
        'pipeline' => [
            ['$changeStream' => (object)$position],
            ['$match' => ['ns.coll' => ['$in' => ['ezcontentobject', 'ezcontentobject_tree', 'ezcobj_state_link']]]],
            ['$project' => ['documentKey' => 1, 'ns' => 1, 'operationType' => 1]],
        ],
        'cursor' => (object)[],
    ], ['maxAwaitTimeMS' => 10]);
    $cursor = $manager->executeReadCommand('measure', $command);
    $cursor->setTypeMap(['root' => 'array', 'document' => 'array']);
    $changed = [];
    $empty = 0;
    for ($cursor->rewind(); $empty < 2; $cursor->next()) {
        $event = $cursor->current();
        if ($event === null) {
            ++$empty;
            continue;
        }
        $empty = 0;
        $position = ['resumeAfter' => $event['_id']];
        $changed[$event['ns']['coll']][] = $event['documentKey']['_id'];
    }
    $contentIds = [];
    foreach ($changed as $collection => $keys) {
        foreach (array_chunk($keys, 5000) as $part) {
            array_push($contentIds, ...$contentOf($collection, $collection === 'ezcontentobject' ? 'id' : 'contentobject_id', '_id', $part));
            array_push($contentIds, ...$contentOf('search_index', '_id', 'src', $part));
        }
    }
    $contentIds = array_values(array_unique($contentIds));
    $refresh($contentIds);

    return count($contentIds);
};
echo "\n== Learning of changes through a change stream, asked before a search\n";
$step = static function (string $what) use ($catchUp): void {
    $start = hrtime(true);
    $n = $catchUp();
    printf("%-50s %6d items renewed in %8.1f ms\n", $what, $n, (hrtime(true) - $start) / 1e6);
};
$step('since the build');
$mongo->update('ezcontentobject', ['id' => 500], ['$set' => ['section_id' => 77]]);
$step('one item changed');
echo '  seen: ', $mongo->count('search_index', ['section' => 77]) === 1 ? 'yes' : 'NO', "\n";
$step('no change');
$mongo->delete('ezcobj_state_link', ['contentobject_id' => 501]);
$step('one state removed');
echo '  seen: ', $mongo->count('search_index', ['src' => ['$size' => 2]]) === 1 ? 'yes' : 'NO', "\n";

// --- 3. large changes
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

echo "\n== Large changes\n";
$n = 0;
$target = $areas[4] === $big ? $areas[5] : $areas[4];
$seconds = transaction($mongo, static function () use ($mongo, $big, $paths, $target, &$n): void {
    $old = $paths[$big];
    $new = $paths[$target] . $big . '/';
    $updates = [];
    foreach ($mongo->find('ezcontentobject_tree', path($old)) as $row) {
        $set = ['path_string' => $new . substr($row['path_string'], strlen($old)), 'depth' => $row['depth'] + 1];
        $updates[] = [['node_id' => $row['node_id']], ['$set' => $row['node_id'] === $big ? $set + ['parent_node_id' => $target] : $set]];
    }
    $n = count($updates);
    $mongo->updateEach('ezcontentobject_tree', $updates);
});
printf("Move %d locations, one transaction: %.2f s\n", $n, $seconds);
$step('  the compact collection afterwards');

// Deepest locations first: whatever is left after a part is a complete, smaller subtree
$area = $areas[6] === $big ? $areas[7] : $areas[6];
$locations = $mongo->find('ezcontentobject_tree', path($paths[$area]), ['sort' => ['depth' => -1], 'projection' => ['contentobject_id' => 1, 'depth' => 1]]);
$longest = $total = 0.0;
foreach (array_chunk(array_column($locations, 'contentobject_id'), 500) as $portion) {
    $seconds = transaction($mongo, static function () use ($mongo, $portion): void {
        $in = ['contentobject_id' => ['$in' => $portion]];
        $mongo->find('ezcontentobject', ['id' => ['$in' => $portion]]);
        $mongo->find('ezcontentobject_attribute', $in);
        foreach (['ezcontentobject_attribute', 'ezcontentobject_name', 'ezcontentobject_version', 'ezcobj_state_link', 'ezcontentobject_tree'] as $collection) {
            $mongo->delete($collection, $in);
        }
        $mongo->delete('ezcontentobject', ['id' => ['$in' => $portion]]);
    });
    $total += $seconds;
    $longest = max($longest, $seconds);
    $nodes = $mongo->find('ezcontentobject_tree', path($paths[$area]), ['projection' => ['node_id' => 1, 'parent_node_id' => 1]]);
    $orphans = array_diff(array_column($nodes, 'parent_node_id'), array_column($nodes, 'node_id'), [2]);
    if ($orphans !== []) {
        echo "  LOCATIONS WITHOUT PARENT\n";
    }
}
printf("Delete %d items in parts of 500: %.2f s, longest transaction %.2f s\n", count($locations), $total, $longest);
$step('  the compact collection afterwards');
echo '  left in the compact collection: ', $mongo->count('search_index', ['path' => $area]), "\n";
