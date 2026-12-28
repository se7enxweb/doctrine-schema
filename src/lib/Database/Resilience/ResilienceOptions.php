<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Resilience;

/**
 * @internal
 */
final readonly class ResilienceOptions
{
    /**
     * @param bool $reconnect whether a lost connection is opened again
     * @param int $deadlockRetries how often a single statement is sent again after a deadlock
     * @param int $deadlockRetryWait milliseconds between two tries
     * @param int $slowQueryThreshold milliseconds from which on a statement is logged, 0 logs none
     * @param float $idleCheckAfter seconds without a statement after which the connection is asked whether it still lives
     */
    public function __construct(
        public bool $reconnect = true,
        public int $deadlockRetries = 3,
        public int $deadlockRetryWait = 50,
        public int $slowQueryThreshold = 0,
        public float $idleCheckAfter = 5.0
    ) {}
}
