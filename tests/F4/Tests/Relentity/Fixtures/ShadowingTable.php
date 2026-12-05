<?php

declare(strict_types=1);

namespace F4\Tests\Relentity\Fixtures;

use F4\DB\Fragment;
use F4\Relentity\AbstractRelentity;
use F4\Relentity\Relation\{Source, Target};

/**
 * An entity whose table has a name that Relentity reserves, whatever its value is:
 * the name of the source row here, and the other reserved names in subclasses.
 * getTableName() is final, so TABLE_NAME refers to constants defined below, which hold
 * the names as Relentity renders them. A class constant is evaluated on first access,
 * after this file has defined them.
 */
class ShadowingTable extends AbstractRelentity
{
    public const string TABLE_NAME = RESERVED_SOURCE_NAME;
    public const string PRIMARY_KEY = 'plainUUID';

    private static function render(Fragment $identifier): string
    {
        return trim(new Fragment('{#::#}', [$identifier])->getPreparedStatement()->query, '"');
    }
    public static function sourceName(): string
    {
        return self::render(Source::alias());
    }
    public static function targetName(): string
    {
        return self::render(Target::alias());
    }
    public static function rowsName(): string
    {
        return self::render(Target::rows());
    }
}

define('F4\\Tests\\Relentity\\Fixtures\\RESERVED_SOURCE_NAME', ShadowingTable::sourceName());
define('F4\\Tests\\Relentity\\Fixtures\\RESERVED_TARGET_NAME', ShadowingTable::targetName());
define('F4\\Tests\\Relentity\\Fixtures\\RESERVED_ROWS_NAME', ShadowingTable::rowsName());
