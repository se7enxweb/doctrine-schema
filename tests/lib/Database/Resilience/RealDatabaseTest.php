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
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceMiddleware;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceOptions;
use Ibexa\DoctrineSchema\Database\Resilience\ResilientConnection;
use Ibexa\DoctrineSchema\Database\Sqlite\SqliteSettings;
use Ibexa\DoctrineSchema\Driver\Sqlite\Driver;
use Ibexa\Tests\DoctrineSchema\Driver\Sqlite\TemporaryDirectoryTrait;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * The errors come from the database itself, not from a test double.
 *
 * The server is the one of MYSQL_DATABASE_URL or POSTGRES_DATABASE_URL.
 */
#[CoversClass(ResilientConnection::class)]
#[CoversClass(ResilienceMiddleware::class)]
#[Group('resilience')]
final class RealDatabaseTest extends TestCase
{
    use TemporaryDirectoryTrait;

    /** @var list<string> */
    private array $messages = [];

    public function testReadGoesOnAfterTheServerCutTheConnection(): void
    {
        $connection = $this->connectToServer($this->switchedOn());
        $before = $this->cut($connection);

        self::assertNotSame($before, $this->getConnectionId($connection));
        self::assertCount(1, $this->messages);
    }

    public function testStatementWithValuesGoesOnAfterTheServerCutTheConnection(): void
    {
        $connection = $this->connectToServer($this->switchedOn());
        $this->createTable($connection);
        $statement = $connection->prepare('SELECT total FROM resilience WHERE id = ?');
        $statement->bindValue(1, 7);
        $this->cut($connection);

        self::assertSame(0, (int)$statement->executeQuery()->fetchOne());
        self::assertCount(1, $this->messages);
    }

    public function testWriteIsReportedAndNotSentAgainAfterTheServerCutTheConnection(): void
    {
        $connection = $this->connectToServer($this->switchedOn());
        $this->createTable($connection);
        $this->cut($connection);

        try {
            $connection->executeStatement('UPDATE resilience SET total = total + 1 WHERE id = 1');
            self::fail('Whether the write arrived is not known, so the caller has to hear of it.');
        } catch (DriverException) {
            self::assertSame([], $this->messages);
        }

        self::assertSame(0, $this->getTotal(1));
    }

    public function testNothingInsideATransactionIsSentAgainAfterTheServerCutTheConnection(): void
    {
        foreach (['SELECT total FROM resilience WHERE id = 1', 'UPDATE resilience SET total = 5 WHERE id = 1'] as $sql) {
            $connection = $this->connectToServer($this->switchedOn());
            $this->createTable($connection);
            $connection->beginTransaction();
            $connection->executeStatement('UPDATE resilience SET total = total + 1 WHERE id = 1');
            $this->cut($connection);

            try {
                $connection->executeQuery($sql);
                self::fail('The first write of the transaction is gone, so the caller has to hear of it.');
            } catch (DriverException) {
                self::assertSame([], $this->messages);
            }

            self::assertSame(0, $this->getTotal(1));
        }
    }

    public function testLostConnectionIsReportedAsBeforeWhenSwitchedOff(): void
    {
        $connection = $this->connectToServer(new ResilienceOptions());
        $this->cut($connection);

        $this->expectException(DriverException::class);
        $this->getConnectionId($connection);
    }

    public function testStatementOfADeadlockGoesThroughExactlyOnce(): void
    {
        $connection = $this->connectToServer($this->switchedOn());
        $this->createTable($connection);

        $this->runIntoDeadlock($connection);

        self::assertNotSame([], $this->messages, 'There was no deadlock.');
        // 10 of the rival and 1 of this statement
        self::assertSame([11, 11], [$this->getTotal(1), $this->getTotal(2)]);
    }

    public function testSeveralStatementsAreNotSentAgainAfterADeadlockInTheSecond(): void
    {
        $connection = $this->connectToServer($this->switchedOn());
        $this->createTable($connection);
        $connection->executeStatement('INSERT INTO resilience (id, total) VALUES (0, 0)');

        try {
            $this->runIntoDeadlock(
                $connection,
                'UPDATE resilience SET total = total + 1 WHERE id = 0;'
                . ' UPDATE resilience SET total = total + 1 WHERE id IN (1, 2)'
            );
            self::fail('The deadlock has to reach the caller.');
        } catch (DeadlockException) {
            self::assertSame([], $this->messages);
        }

        // MySQL has saved the first statement on its own, PostgreSQL takes back both
        self::assertSame(
            [$this->isPostgreSql($connection) ? 0 : 1, 10, 10],
            [$this->getTotal(0), $this->getTotal(1), $this->getTotal(2)]
        );
    }

    public function testNothingIsSentAgainInATransactionOpenedByAStatement(): void
    {
        $ways = [
            static fn (Connection $connection, string $sql): mixed => $connection->executeStatement($sql),
            static fn (Connection $connection, string $sql): mixed => $connection->executeQuery($sql),
            static fn (Connection $connection, string $sql): mixed => $connection->prepare($sql)->executeStatement(),
        ];
        $openings = ['/* opened by hand */ BEGIN', 'START TRANSACTION'];
        if (!$this->isPostgreSql($this->connectToServer(new ResilienceOptions()))) {
            $openings[] = 'SET autocommit = 0';
        }

        foreach ($openings as $sql) {
            foreach ($ways as $send) {
                $this->messages = [];
                $connection = $this->connectToServer($this->switchedOn());
                $this->createTable($connection);
                $send($connection, $sql);
                $connection->executeStatement('UPDATE resilience SET total = total + 1 WHERE id = 1');
                $this->cut($connection);

                try {
                    $connection->fetchOne('SELECT total FROM resilience WHERE id = 1');
                    self::fail('The first write of the transaction is gone, so the caller has to hear of it: ' . $sql);
                } catch (DriverException) {
                    self::assertSame([], $this->messages);
                }

                self::assertSame(0, $this->getTotal(1));
            }
        }
    }

    public function testDeadlockIsReportedAsBeforeWhenSwitchedOff(): void
    {
        $connection = $this->connectToServer(new ResilienceOptions());
        $this->createTable($connection);

        try {
            $this->runIntoDeadlock($connection);
            self::fail('The deadlock has to reach the caller.');
        } catch (DeadlockException) {
            self::assertSame([], $this->messages);
        }

        self::assertSame([10, 10], [$this->getTotal(1), $this->getTotal(2)]);
    }

    public function testSwitchedOffTheServerGetsTheSameStatements(): void
    {
        $this->assertSameStatements($this->getServerParameters());
    }

    public function testSwitchedOffSqliteGetsTheSameStatements(): void
    {
        $this->assertSameStatements([
            'driver' => 'pdo_sqlite',
            'path' => $this->createTemporaryDirectory() . '/data.db',
        ]);
    }

    public function testBusySqliteIsReportedAtOnce(): void
    {
        $path = $this->createTemporaryDirectory() . '/data.db';
        $connection = new Connection(
            ['driver' => 'pdo_sqlite', 'path' => $path],
            $this->createMiddleware($this->switchedOn())->wrap(new Driver(new SqliteSettings(true, 'on', '', 1, 1, 100, 100)))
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

    /**
     * @param array<string, mixed> $parameters
     */
    private function assertSameStatements(array $parameters): void
    {
        $without = $this->recordStatements($parameters, false);
        $with = $this->recordStatements($parameters, true);

        self::assertGreaterThan(8, count($without));
        self::assertSame($without, $with);
    }

    /**
     * What reaches the driver, with or without the middleware above it. The idle check would come before every
     * statement if it were on.
     *
     * @param array<string, mixed> $parameters
     *
     * @return list<string>
     */
    private function recordStatements(
        array $parameters,
        bool $isMiddlewareUsed
    ): array {
        $this->messages = [];
        $recorder = new LoggingMiddleware($this->createLogger(
            static fn (string $message, array $context): string => $message . ' ' . ($context['sql'] ?? '')
        ));
        $configuration = new Configuration();
        $configuration->setMiddlewares(
            $isMiddlewareUsed ? [$recorder, $this->createMiddleware(new ResilienceOptions(idleCheckAfter: 0.0))] : [$recorder]
        );
        $connection = DriverManager::getConnection($parameters, $configuration);

        $this->createTable($connection);
        $connection->fetchAllAssociative('SELECT id, total FROM resilience WHERE id < ?', [3]);
        $connection->beginTransaction();
        $connection->update('resilience', ['total' => 4], ['id' => 3]);
        $connection->rollBack();
        $connection->beginTransaction();
        $connection->delete('resilience', ['id' => 4]);
        $connection->commit();
        try {
            $connection->executeQuery('SELECT missing FROM resilience');
            self::fail('The column does not exist.');
        } catch (DriverException) {
            $connection->fetchOne('SELECT COUNT(*) FROM resilience');
        }
        $connection->close();

        return $this->messages;
    }

    private function createTable(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS resilience');
        $connection->executeStatement('CREATE TABLE resilience (id INTEGER NOT NULL PRIMARY KEY, total INTEGER NOT NULL)');
        $connection->executeStatement(
            'INSERT INTO resilience (id, total) VALUES '
            . implode(', ', array_map(static fn (int $id): string => sprintf('(%d, 0)', $id), range(1, 100)))
        );
    }

    /**
     * The total as another connection sees it, so only what is really saved.
     */
    private function getTotal(int $id): int
    {
        return (int)DriverManager::getConnection($this->getServerParameters())
            ->fetchOne('SELECT total FROM resilience WHERE id = ?', [$id]);
    }

    private function runIntoDeadlock(
        Connection $connection,
        string $sql = 'UPDATE resilience SET total = total + 1 WHERE id IN (1, 2)'
    ): void {
        $errors = $this->createTemporaryDirectory() . '/errors';
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/_scripts/rival.php'],
            [1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']],
            $pipes,
            null,
            ['TEST_DATABASE_URL' => $this->getServerUrl()] + getenv()
        );
        self::assertIsResource($process);

        try {
            self::assertSame("ready\n", fgets($pipes[1]), (string)file_get_contents($errors));
            // takes row 1, then waits for row 2
            $connection->executeStatement($sql);
        } finally {
            fclose($pipes[1]);
            $exitCode = proc_close($process);
        }

        self::assertSame(0, $exitCode, (string)file_get_contents($errors));
    }

    private function cut(Connection $connection): int
    {
        $id = $this->getConnectionId($connection);
        $other = DriverManager::getConnection($this->getServerParameters());
        if ($this->isPostgreSql($connection)) {
            $other->fetchOne('SELECT pg_terminate_backend(' . $id . ')');
        } else {
            $other->executeStatement('KILL ' . $id);
        }
        // the server ends the connection a moment after it has answered
        usleep(300_000);

        return $id;
    }

    private function getConnectionId(Connection $connection): int
    {
        return (int)$connection->fetchOne(
            $this->isPostgreSql($connection) ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'
        );
    }

    private function isPostgreSql(Connection $connection): bool
    {
        return $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    private function connectToServer(ResilienceOptions $options): Connection
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([$this->createMiddleware($options)]);

        return DriverManager::getConnection($this->getServerParameters(), $configuration);
    }

    private function getServerUrl(): string
    {
        foreach (['MYSQL_DATABASE_URL', 'POSTGRES_DATABASE_URL'] as $name) {
            $url = getenv($name);
            if ($url !== false && $url !== '') {
                return $url;
            }
        }

        self::markTestSkipped('Neither MYSQL_DATABASE_URL nor POSTGRES_DATABASE_URL is set.');
    }

    /**
     * @phpstan-return array{driver?: 'pdo_mysql'|'pdo_pgsql'}
     */
    private function getServerParameters(): array
    {
        /** @phpstan-ignore return.type */
        return (new DsnParser(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql']))->parse($this->getServerUrl());
    }

    private function switchedOn(): ResilienceOptions
    {
        return new ResilienceOptions(true, 3, 50);
    }

    private function createMiddleware(ResilienceOptions $options): ResilienceMiddleware
    {
        return new ResilienceMiddleware($options, $this->createLogger(static fn (string $message): string => $message));
    }

    /**
     * @param Closure(string, array<mixed>): string $format
     */
    private function createLogger(Closure $format): AbstractLogger
    {
        $write = function (
            string $message,
            array $context
        ) use ($format): void {
            $this->messages[] = $format($message, $context);
        };

        return new class($write) extends AbstractLogger {
            /**
             * @param Closure(string, array<mixed>): void $write
             */
            public function __construct(
                private readonly Closure $write
            ) {}

            public function log(
                $level,
                string|Stringable $message,
                array $context = []
            ): void {
                ($this->write)((string)$message, $context);
            }
        };
    }
}
