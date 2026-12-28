<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\Database\Resilience;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceMiddleware;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceOptions;
use Ibexa\DoctrineSchema\Database\Resilience\ResilientConnection;
use Ibexa\DoctrineSchema\Database\Sqlite\SqliteSettings;
use Ibexa\DoctrineSchema\Driver\Sqlite\Driver;
use Ibexa\Tests\DoctrineSchema\Driver\Sqlite\TemporaryDirectoryTrait;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * The errors come from the database itself, not from a test double.
 */
#[CoversClass(ResilientConnection::class)]
final class RealDatabaseTest extends TestCase
{
    use TemporaryDirectoryTrait;

    /** @var list<string> */
    private array $messages = [];

    public function testReadGoesOnAfterMySqlClosedTheConnection(): void
    {
        $connection = $this->connectToMySql();
        $before = $this->closeFromOutside($connection);

        self::assertNotSame($before, (int)$connection->fetchOne('SELECT CONNECTION_ID()'));
        self::assertCount(1, $this->messages);
    }

    public function testStatementWithValuesGoesOnAfterMySqlClosedTheConnection(): void
    {
        $connection = $this->connectToMySql();
        $statement = $connection->prepare('SELECT CONCAT(?, CONNECTION_ID())');
        $statement->bindValue(1, 'id ');
        $before = $this->closeFromOutside($connection);

        $answer = $statement->executeQuery()->fetchOne();
        self::assertIsString($answer);
        self::assertMatchesRegularExpression('/^id \d+$/', $answer);
        self::assertNotSame('id ' . $before, $answer);
    }

    public function testWriteIsReportedAfterMySqlClosedTheConnection(): void
    {
        $connection = $this->connectToMySql();
        $connection->executeStatement('DROP TABLE IF EXISTS resilience_write');
        $connection->executeStatement('CREATE TABLE resilience_write (id INT PRIMARY KEY)');
        $this->closeFromOutside($connection);

        try {
            $connection->executeStatement('INSERT INTO resilience_write (id) VALUES (1)');
            self::fail('Whether the write arrived is not known, so the caller has to hear of it.');
        } catch (DriverException) {
            // the next read opens the connection again
            self::assertSame(0, (int)$connection->fetchOne('SELECT COUNT(*) FROM resilience_write'));
        } finally {
            $this->connectToMySql()->executeStatement('DROP TABLE resilience_write');
        }
    }

    public function testBusySqliteIsReportedAtOnce(): void
    {
        $path = $this->createTemporaryDirectory() . '/data.db';
        $middleware = $this->createMiddleware();
        $configuration = new Configuration();
        $connection = new Connection(
            ['driver' => 'pdo_sqlite', 'path' => $path],
            $middleware->wrap(new Driver(new SqliteSettings(true, 'on', '', 1, 1, 100, 100))),
            $configuration
        );
        $connection->executeStatement('CREATE TABLE saved (id INTEGER PRIMARY KEY)');

        $holder = new PDO('sqlite:' . $path);
        $holder->exec('BEGIN IMMEDIATE');
        try {
            $connection->insert('saved', ['id' => 1]);
            self::fail('The write lock was free.');
        } catch (LockWaitTimeoutException) {
            self::assertSame([], $this->messages, 'The driver has waited already, so nothing is sent again.');
        }

        $holder->exec('ROLLBACK');
        $connection->insert('saved', ['id' => 1]);
        self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM saved'));
    }

    private function closeFromOutside(Connection $connection): int
    {
        $id = (int)$connection->fetchOne('SELECT CONNECTION_ID()');
        $this->connectToMySql()->executeStatement('KILL ' . $id);
        // the server ends the connection a moment after it has answered
        usleep(200_000);

        return $id;
    }

    private function connectToMySql(): Connection
    {
        $url = getenv('MYSQL_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('MYSQL_DATABASE_URL is not set.');
        }

        $configuration = new Configuration();
        $configuration->setMiddlewares([$this->createMiddleware()]);

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url), $configuration);
    }

    private function createMiddleware(): ResilienceMiddleware
    {
        $log = function (string $message): void {
            $this->messages[] = $message;
        };

        return new ResilienceMiddleware(
            new ResilienceOptions(deadlockRetryWait: 0),
            new class($log) extends AbstractLogger {
                /** @param Closure(string): void $log */
                public function __construct(private readonly Closure $log) {}

                public function log($level, string|Stringable $message, array $context = []): void
                {
                    ($this->log)((string)$message);
                }
            }
        );
    }
}
