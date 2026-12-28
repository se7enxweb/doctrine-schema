<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\DoctrineSchema\Doctrine;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as PdoSqliteDriver;
use Doctrine\DBAL\Driver\PDOSqlite\Driver as LegacyPdoSqliteDriver;
use Ibexa\DoctrineSchema\Database\Sqlite\LockFiles;
use Ibexa\DoctrineSchema\Database\Sqlite\SqliteSettings;
use Ibexa\DoctrineSchema\Driver\Sqlite\DbalConnection;
use Ibexa\DoctrineSchema\Driver\Sqlite\Driver;

/**
 * Gives every connection to a SQLite file the driver made for several processes that save at the same time.
 *
 * It decorates DoctrineBundle's factory, so a project changes nothing. A connection to any other database, one in
 * memory, or one with a driver of the project's own is returned exactly as the decorated factory made it.
 */
final class SqliteConnectionFactory extends ConnectionFactory
{
    /** @var \Doctrine\Bundle\DoctrineBundle\ConnectionFactory */
    private $innerFactory;

    /** @var \Ibexa\DoctrineSchema\Database\Sqlite\SqliteSettings */
    private $settings;

    public function __construct(ConnectionFactory $innerFactory, SqliteSettings $settings)
    {
        parent::__construct([]);

        $this->innerFactory = $innerFactory;
        $this->settings = $settings;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $mappingTypes
     *
     * @return \Doctrine\DBAL\Connection
     */
    public function createConnection(
        array $params,
        ?Configuration $config = null,
        ?EventManager $eventManager = null,
        array $mappingTypes = []
    ) {
        $connection = $this->innerFactory->createConnection($params, $config, $eventManager, $mappingTypes);
        if (!$this->settings->isEnabled() || !$this->isPlainSqliteFile($connection)) {
            return $connection;
        }

        $class = get_class($connection);
        if ($class === Connection::class) {
            $class = DbalConnection::class;
        }

        $connection = new $class(
            $connection->getParams(),
            new Driver($this->settings),
            $connection->getConfiguration(),
            $connection->getEventManager()
        );
        foreach ($mappingTypes as $databaseType => $doctrineType) {
            $connection->getDatabasePlatform()->registerDoctrineTypeMapping($databaseType, $doctrineType);
        }

        return $connection;
    }

    private function isPlainSqliteFile(Connection $connection): bool
    {
        if (!in_array(get_class($connection->getDriver()), [PdoSqliteDriver::class, LegacyPdoSqliteDriver::class], true)) {
            return false;
        }

        $params = $connection->getParams();

        return !isset($params['pdo'])
            && isset($params['path'])
            && LockFiles::resolve((string)$params['path']) !== ''
            // without autocommit Doctrine keeps a transaction open all the time, so every process would hold the lock
            && $connection->isAutoCommit();
    }
}
