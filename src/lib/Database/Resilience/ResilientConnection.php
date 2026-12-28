<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Resilience;

use Closure;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DeadlockException;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final class ResilientConnection implements Connection
{
    /** Errors that say the connection is gone and that Doctrine takes for something else. */
    private const array LOST_SQL_STATES = ['57P01', '57P02', '57P03', '57P05', '08000', '08003', '08006', '08S01'];

    private const string LOST_MESSAGE = '/server has gone away|Lost connection to|no connection to the server'
        . '|SSL SYSCALL error|could not (?:receive data from|send data to) server|SSL connection has been closed/i';

    private const string READ_STATEMENT = '/^[\s(]*(?:--[^\n]*\n\s*)*SELECT\b(?!.*\b(?:FOR\s+(?:NO\s+KEY\s+)?UPDATE|FOR\s+(?:KEY\s+)?SHARE'
        . '|INTO|NEXTVAL|SETVAL|GET_LOCK|PG_(?:TRY_)?ADVISORY\w*)\b)/is';

    private Connection $connection;

    /** Grows with every new connection: statements prepared on an older one have to be prepared again. */
    private int $generation = 0;

    private bool $isInTransaction = false;

    private float $lastUse;

    /**
     * @param Closure(): Connection $connect
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly ExceptionConverter $exceptionConverter,
        private readonly ResilienceOptions $options,
        private readonly LoggerInterface $logger
    ) {
        $this->connection = ($this->connect)();
        $this->lastUse = microtime(true);
    }

    public function prepare(string $sql): Statement
    {
        return new ResilientStatement($this, $sql, $this->run($sql, fn (): Statement => $this->connection->prepare($sql), true));
    }

    public function query(string $sql): Result
    {
        return $this->run($sql, fn (): Result => $this->connection->query($sql));
    }

    public function exec(string $sql): int|string
    {
        $result = $this->run($sql, fn (): int|string => $this->connection->exec($sql));

        // a transaction somebody opens or ends with a statement of their own
        if (preg_match('/^\s*(?:BEGIN|START\s+TRANSACTION)\b/i', $sql) === 1) {
            $this->isInTransaction = true;
        } elseif (preg_match('/^\s*(?:COMMIT|ROLLBACK(?!\s+(?:WORK\s+|TRAN\w*\s+)?TO\b))\b/i', $sql) === 1) {
            $this->isInTransaction = false;
        }

        return $result;
    }

    public function quote(string $value): string
    {
        return $this->connection->quote($value);
    }

    public function lastInsertId(): int|string
    {
        return $this->connection->lastInsertId();
    }

    public function beginTransaction(): void
    {
        // nothing has been written yet, so this can always be sent again
        $this->run('BEGIN', function (): void {
            $this->connection->beginTransaction();
        }, true);
        $this->isInTransaction = true;
    }

    public function commit(): void
    {
        try {
            $this->connection->commit();
        } finally {
            $this->isInTransaction = false;
            $this->lastUse = microtime(true);
        }
    }

    public function rollBack(): void
    {
        try {
            $this->connection->rollBack();
        } finally {
            $this->isInTransaction = false;
            $this->lastUse = microtime(true);
        }
    }

    public function getServerVersion(): string
    {
        return $this->connection->getServerVersion();
    }

    /**
     * @return resource|object
     */
    public function getNativeConnection()
    {
        return $this->connection->getNativeConnection();
    }

    public function getGeneration(): int
    {
        return $this->generation;
    }

    public function prepareAgain(string $sql): Statement
    {
        return $this->connection->prepare($sql);
    }

    /**
     * Sends a statement, and sends it again when that is safe:
     *
     * - after a deadlock, because the database has taken the statement back,
     * - after a lost connection only when it changes nothing. Whether a change arrived before the connection broke
     *   nobody can know; that is why a connection that was idle is checked before the statement is sent.
     *
     * @template T
     *
     * @param Closure(): T $send
     *
     * @return T
     *
     * @throws Exception
     */
    public function run(
        string $sql,
        Closure $send,
        bool $changesNothing = false
    ): mixed {
        $this->reconnectWhenIdleConnectionIsLost();

        $deadlocks = 0;
        $isReconnected = false;
        while (true) {
            $start = hrtime(true);
            try {
                $result = $send();
                $this->logWhenSlow($sql, $start);

                return $result;
            } catch (Exception $exception) {
                $this->logWhenSlow($sql, $start);
                if ($this->isInTransaction) {
                    throw $exception;
                }

                if ($this->isConnectionLost($exception)) {
                    if (
                        !$this->options->reconnect
                        || $isReconnected
                        || (!$changesNothing && preg_match(self::READ_STATEMENT, $sql) !== 1)
                    ) {
                        throw $exception;
                    }
                    $this->reconnect($exception);
                    $isReconnected = true;
                } elseif (
                    $deadlocks < $this->options->deadlockRetries
                    && $this->exceptionConverter->convert($exception, null) instanceof DeadlockException
                ) {
                    ++$deadlocks;
                    $this->logger->notice(
                        'A statement lost a deadlock and is sent again ({try} of {tries}).',
                        ['try' => $deadlocks, 'tries' => $this->options->deadlockRetries, 'sql' => $sql]
                    );
                    usleep($this->options->deadlockRetryWait * 1000);
                } else {
                    throw $exception;
                }
            } finally {
                $this->lastUse = microtime(true);
            }
        }
    }

    private function reconnectWhenIdleConnectionIsLost(): void
    {
        if (
            !$this->options->reconnect
            || $this->isInTransaction
            || microtime(true) - $this->lastUse < $this->options->idleCheckAfter
        ) {
            return;
        }

        try {
            $this->connection->query('SELECT 1');
        } catch (Exception $exception) {
            if ($this->isConnectionLost($exception)) {
                $this->reconnect($exception);
            }
        }
    }

    /**
     * @throws Exception
     */
    private function reconnect(Exception $reason): void
    {
        $this->logger->notice(
            'The connection to the database was lost and is opened again: {reason}',
            ['reason' => $reason->getMessage()]
        );
        $this->connection = ($this->connect)();
        ++$this->generation;
    }

    private function isConnectionLost(Exception $exception): bool
    {
        return in_array($exception->getSQLState(), self::LOST_SQL_STATES, true)
            || preg_match(self::LOST_MESSAGE, $exception->getMessage()) === 1
            || $this->exceptionConverter->convert($exception, null) instanceof ConnectionLost;
    }

    /**
     * The values of a statement are left out: they can be personal.
     */
    private function logWhenSlow(
        string $sql,
        int $start
    ): void {
        if ($this->options->slowQueryThreshold <= 0) {
            return;
        }

        $milliseconds = (int)((hrtime(true) - $start) / 1_000_000);
        if ($milliseconds >= $this->options->slowQueryThreshold) {
            $this->logger->warning('Slow database statement: {milliseconds} ms', [
                'milliseconds' => $milliseconds,
                'sql' => $sql,
            ]);
        }
    }
}
