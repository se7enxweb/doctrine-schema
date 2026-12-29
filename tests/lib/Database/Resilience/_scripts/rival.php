<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

/*
 * The other side of a deadlock. It holds row 2, waits until the test holds row 1 and then asks for row 1.
 *
 * It changes many more rows than the test, and starts to wait later: so MySQL and PostgreSQL both end the test's
 * statement, not this one. The address of the database is in TEST_DATABASE_URL.
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;

require __DIR__ . '/../../../../../vendor/autoload.php';

$parser = new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql']);
$parameters = $parser->parse((string)getenv('TEST_DATABASE_URL'));
$rival = DriverManager::getConnection($parameters);
$probe = DriverManager::getConnection($parameters);

$rival->beginTransaction();
$rival->executeStatement('UPDATE resilience SET total = total + 10 WHERE id >= 2');
echo "ready\n";

$isRowOneHeld = false;
for ($i = 0; $i < 2000 && !$isRowOneHeld; ++$i) {
    try {
        $probe->fetchOne('SELECT id FROM resilience WHERE id = 1 FOR UPDATE NOWAIT');
        usleep(5000);
    } catch (DriverException) {
        $isRowOneHeld = true;
    }
}
if (!$isRowOneHeld) {
    fwrite(STDERR, 'The test never asked for row 1.');
    exit(1);
}

// the test now waits for row 2
usleep(300_000);
$rival->executeStatement('UPDATE resilience SET total = total + 10 WHERE id = 1');
$rival->commit();
