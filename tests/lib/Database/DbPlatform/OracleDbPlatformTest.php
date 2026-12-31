<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\DoctrineSchema\Database\DbPlatform;

use Ibexa\DoctrineSchema\Database\DbPlatform\OracleDbPlatform;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OracleDbPlatform::class)]
final class OracleDbPlatformTest extends TestCase
{
    /**
     * Schema tools and migrations of a project use it. It must not take the foreign keys of other tables with it.
     */
    public function testDropsATableWithItsCounter(): void
    {
        self::assertSame('DROP TABLE t PURGE', (new OracleDbPlatform())->getDropTableSQL('t'));
    }

    public function testDropsATableForAReinstallation(): void
    {
        self::assertSame(
            'DROP TABLE t CASCADE CONSTRAINTS PURGE',
            (new OracleDbPlatform())->getDropTableForReinstallationSQL('t')
        );
    }
}
