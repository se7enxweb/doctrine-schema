<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\Database\Resilience;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\API\MySQL\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use Ibexa\Bundle\DoctrineSchema\DependencyInjection\DoctrineSchemaExtension;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceMiddleware;
use Ibexa\DoctrineSchema\Database\Resilience\ResilienceOptions;
use Ibexa\DoctrineSchema\Database\Resilience\ResilientConnection;
use Ibexa\DoctrineSchema\Database\Resilience\ResilientDriver;
use Ibexa\DoctrineSchema\Database\Resilience\ResilientStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(ResilienceMiddleware::class)]
#[CoversClass(ResilientDriver::class)]
#[CoversClass(ResilientConnection::class)]
#[CoversClass(ResilientStatement::class)]
final class ResilientConnectionTest extends TestCase
{
    private const int DEADLOCK = 1213;
    private const int GONE_AWAY = 2006;
    private const int DUPLICATE = 1062;

    private int $connections = 0;

    public function testReadIsSentAgainOnNewConnection(): void
    {
        $lost = $this->createConnection([self::GONE_AWAY]);
        $new = $this->createConnection([null]);

        $this->connect([$lost, $new])->query('SELECT id FROM t');

        self::assertSame(2, $this->connections);
    }

    public function testConnectionIsOpenedAgainOnlyOnce(): void
    {
        $connection = $this->connect([
            $this->createConnection([self::GONE_AWAY]),
            $this->createConnection([self::GONE_AWAY]),
        ]);

        $this->expectExceptionCode(self::GONE_AWAY);
        $connection->query('SELECT id FROM t');
    }

    public function testWriteIsNotSentTwiceWhenConnectionIsLost(): void
    {
        $connection = $this->connect([$this->createConnection([self::GONE_AWAY])]);

        $this->expectExceptionCode(self::GONE_AWAY);
        $connection->exec('INSERT INTO t (id) VALUES (1)');
    }

    public function testLockingReadIsNotSentTwiceWhenConnectionIsLost(): void
    {
        $connection = $this->connect([$this->createConnection([self::GONE_AWAY])]);

        $this->expectExceptionCode(self::GONE_AWAY);
        $connection->query('SELECT id FROM t FOR UPDATE');
    }

    public function testIdleConnectionIsCheckedBeforeWrite(): void
    {
        $lost = $this->createConnection([self::GONE_AWAY]);
        $new = $this->createConnection([null]);

        $connection = $this->connect([$lost, $new], new ResilienceOptions(reconnect: true, idleCheckAfter: 0.0));
        $connection->exec('INSERT INTO t (id) VALUES (1)');

        self::assertSame(2, $this->connections);
    }

    public function testStatementMovesToNewConnectionWithItsValues(): void
    {
        $result = self::createStub(Result::class);

        $oldStatement = $this->createMock(Statement::class);
        $oldStatement->expects(self::once())->method('execute')->willThrowException($this->createError(self::GONE_AWAY));
        $old = $this->createMock(Connection::class);
        $old->method('prepare')->willReturn($oldStatement);

        $newStatement = $this->createMock(Statement::class);
        $newStatement->expects(self::once())->method('bindValue')->with('id', 14, ParameterType::INTEGER);
        $newStatement->expects(self::once())->method('execute')->willReturn($result);
        $new = $this->createMock(Connection::class);
        $new->method('prepare')->willReturn($newStatement);

        $statement = $this->connect([$old, $new])->prepare('SELECT id FROM t WHERE id = :id');
        $statement->bindValue('id', 14, ParameterType::INTEGER);

        self::assertSame($result, $statement->execute());
    }

    public function testStatementIsSentAgainAfterDeadlock(): void
    {
        $connection = $this->connect([$this->createConnection([self::DEADLOCK, self::DEADLOCK, null])]);

        self::assertSame(1, $connection->exec('UPDATE t SET a = 1'));
        self::assertSame(1, $this->connections);
    }

    public function testDeadlockIsReportedWhenTriesAreUsedUp(): void
    {
        $connection = $this->connect([$this->createConnection(array_fill(0, 4, self::DEADLOCK))]);

        $this->expectExceptionCode(self::DEADLOCK);
        $connection->exec('UPDATE t SET a = 1');
    }

    public function testNothingIsRepeatedInsideTransaction(): void
    {
        foreach ([self::DEADLOCK, self::GONE_AWAY] as $code) {
            $connection = $this->connect([$this->createConnection([$code])]);
            $connection->beginTransaction();

            try {
                $connection->query('SELECT id FROM t');
                self::fail('The error has to reach the caller.');
            } catch (Exception $exception) {
                self::assertSame($code, $exception->getCode());
            }
        }
    }

    public function testStatementIsRepeatedAgainAfterTransaction(): void
    {
        $connection = $this->connect([$this->createConnection([self::DEADLOCK, null])]);
        $connection->beginTransaction();
        $connection->rollBack();

        self::assertSame(1, $connection->exec('UPDATE t SET a = 1'));
    }

    public function testOtherErrorsAreNotRepeated(): void
    {
        $connection = $this->connect([$this->createConnection([self::DUPLICATE])]);

        $this->expectExceptionCode(self::DUPLICATE);
        $connection->exec('INSERT INTO t (id) VALUES (1)');
    }

    public function testSlowStatementIsLoggedWithoutValues(): void
    {
        $logger = new class() extends AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $contexts = [];

            public function log(
                $level,
                string|Stringable $message,
                array $context = []
            ): void {
                $this->contexts[] = $context;
            }
        };

        $statement = self::createStub(Statement::class);
        $statement->method('execute')->willReturnCallback(static function (): Result {
            usleep(5000);

            return self::createStub(Result::class);
        });
        $inner = self::createStub(Connection::class);
        $inner->method('prepare')->willReturn($statement);

        $connection = $this->connect([$inner], new ResilienceOptions(slowQueryThreshold: 3), $logger);
        $slow = $connection->prepare('SELECT id FROM t WHERE email = ?');
        $slow->bindValue(1, 'somebody@example.com', ParameterType::STRING);
        $slow->execute();

        self::assertCount(1, $logger->contexts);
        self::assertSame('SELECT id FROM t WHERE email = ?', $logger->contexts[0]['sql']);
        self::assertStringNotContainsString('somebody', (string)json_encode($logger->contexts));
    }

    public function testSwitchedOffTheDriverStaysAsItIs(): void
    {
        $driver = self::createStub(Driver::class);

        self::assertSame($driver, (new ResilienceMiddleware())->wrap($driver));
        self::assertSame($driver, (new ResilienceMiddleware(new ResilienceOptions(idleCheckAfter: 0.0)))->wrap($driver));
    }

    public function testNothingIsRepeatedWhenOnlySlowStatementsAreLogged(): void
    {
        foreach ([self::DEADLOCK, self::GONE_AWAY] as $code) {
            // the connection has one answer only: a check before the statement or a second try would fail
            $connection = $this->connect(
                [$this->createConnection([$code])],
                new ResilienceOptions(slowQueryThreshold: 10_000, idleCheckAfter: 0.0)
            );

            try {
                $connection->query('SELECT id FROM t');
                self::fail('The error has to reach the caller.');
            } catch (Exception $exception) {
                self::assertSame($code, $exception->getCode());
            }
        }
    }

    public function testBundleSwitchesEverythingOffByDefault(): void
    {
        $container = new ContainerBuilder();
        (new DoctrineSchemaExtension())->load([], $container);

        self::assertFalse($container->getParameter('ibexa.database.connection.reconnect'));
        self::assertSame(0, $container->getParameter('ibexa.database.connection.deadlock_retries'));
        self::assertSame(0, $container->getParameter('ibexa.database.connection.slow_query_threshold'));
    }

    /**
     * @param list<Connection> $connections
     */
    private function connect(
        array $connections,
        ResilienceOptions $options = new ResilienceOptions(true, 3, 0),
        ?AbstractLogger $logger = null
    ): Connection {
        $this->connections = 0;
        $driver = self::createStub(Driver::class);
        $driver->method('getExceptionConverter')->willReturn(new ExceptionConverter());
        $driver->method('connect')->willReturnCallback(function () use ($connections): Connection {
            return $connections[$this->connections++];
        });

        $middleware = $logger === null
            ? new ResilienceMiddleware($options)
            : new ResilienceMiddleware($options, $logger);

        return $middleware->wrap($driver)->connect([]);
    }

    /**
     * @param list<int|null> $answers error of each statement in turn, null for none
     */
    private function createConnection(array $answers): Connection
    {
        $next = function () use (&$answers): void {
            self::assertNotEmpty($answers, 'More statements than expected.');
            $code = array_shift($answers);
            if ($code !== null) {
                throw $this->createError($code);
            }
        };

        $connection = self::createStub(Connection::class);
        $connection->method('query')->willReturnCallback(static function () use ($next): Result {
            $next();

            return self::createStub(Result::class);
        });
        $connection->method('exec')->willReturnCallback(static function () use ($next): int {
            $next();

            return 1;
        });

        return $connection;
    }

    private function createError(int $code): AbstractException
    {
        return new class('error ' . $code, null, $code) extends AbstractException {};
    }
}
