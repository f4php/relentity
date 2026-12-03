<?php

declare(strict_types=1);

namespace F4\Tests\Relentity\Fixtures;

/**
 * An entity whose table has the reserved name returned by ShadowingTable::targetName()
 */
class ReservedTargetTable extends ShadowingTable
{
    public static function reservedName(): string
    {
        return self::targetName();
    }
}
