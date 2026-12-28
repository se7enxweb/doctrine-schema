<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(IdGenerator::class)]
final class IdGeneratorTest extends BaseMongoDbTestCase
{
    public function testFirstIdFollowsTheHighestExistingOne(): void
    {
        // Exponential's installer can leave text in a number field; it must not count as the highest id
        $this->connection->insertMany('ezsection', [['id' => 7], ['id' => 41], ['id' => 'text']]);
        $generator = new IdGenerator($this->connection);

        self::assertSame(42, $generator->next('ezsection'));
        self::assertSame(43, $generator->next('ezsection'));
        self::assertSame([44, 45, 46], $generator->reserve('ezsection', 'id', 3));
        self::assertSame(1, $generator->next('ezcontentobject_tree', 'node_id'), 'An empty collection starts at 1');
    }

    public function testCounterOfExponentialIsContinued(): void
    {
        $this->connection->insert('ezsection', ['id' => 5]);
        $this->connection->insert('ezsequence', ['_id' => 'ezsection.id', 'seq' => 80]);

        self::assertSame(81, (new IdGenerator($this->connection))->next('ezsection'));
        self::assertSame(['seq' => 81], $this->connection->findOne('ezsequence', ['_id' => 'ezsection.id']));
    }

    public function testCounterThatIsTooLowIsRaised(): void
    {
        $this->connection->insert('ezkeyword', ['id' => 300]);
        $this->connection->insert('ezsequence', ['_id' => 'ezkeyword', 'seq' => 2]);

        self::assertSame(301, (new IdGenerator($this->connection))->next('ezkeyword'));
    }

    public function testIdChosenElsewhereIsNotGivenOutAgain(): void
    {
        $generator = new IdGenerator($this->connection);
        $first = $generator->next('ezsection');

        $generator->notice('ezsection', 'id', $first + 10);
        $generator->notice('ezsection', 'id', $first + 5);

        self::assertSame($first + 11, $generator->next('ezsection'));
        self::assertSame($first + 12, (new IdGenerator($this->connection))->next('ezsection'));
    }

    public function testNamesOfTheCountersAreThoseOfExponential(): void
    {
        $generator = new IdGenerator($this->connection);

        self::assertSame('ezcontentobject.id', $generator->getCounterName('ezcontentobject'));
        self::assertSame('ezcontentobject_tree.node_id', $generator->getCounterName('ezcontentobject_tree', 'node_id'));
        self::assertSame('ezurlalias_ml', $generator->getCounterName('ezurlalias_ml'));
        self::assertSame('ezkeyword', $generator->getCounterName('ezkeyword'));
        self::assertSame('ezpreferences', $generator->getCounterName('ezpreferences'));
    }

    public function testRolledBackTransactionLeavesAGapAndNoDuplicate(): void
    {
        $generator = new IdGenerator($this->connection);
        $this->connection->beginTransaction();
        $id = $generator->next('ezsection');
        $this->connection->insert('ezsection', ['id' => $id]);
        $this->connection->rollBack();

        self::assertSame($id + 1, $generator->next('ezsection'));
    }

    public function testCountersOfARestoredDatabaseAreFoundAgain(): void
    {
        $generator = new IdGenerator($this->connection);
        $this->connection->insert('ezsection', ['id' => 40]);
        self::assertSame(41, $generator->next('ezsection'));

        $this->connection->delete('ezsequence', []);
        self::assertSame([41, 42], $generator->reserve('ezsection', 'id', 2));

        $this->connection->insert('ezsection', ['id' => 90]);
        $this->connection->delete('ezsequence', []);
        self::assertSame(91, $generator->next('ezsection'));
    }

    public function testManyProcessesNeverGetTheSameId(): void
    {
        $processes = [];
        for ($number = 0; $number < 8; ++$number) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/_fixtures/take_ids.php', $this->url, '100'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $ids = [];
        foreach ($processes as [$process, $pipes]) {
            $output = (string)stream_get_contents($pipes[1]);
            $errors = (string)stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $errors);
            $ids = array_merge($ids, array_map('intval', explode("\n", trim($output))));
        }

        sort($ids);
        self::assertSame(range(1, 800), $ids);
    }
}
