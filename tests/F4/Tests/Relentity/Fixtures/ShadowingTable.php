<?php

declare(strict_types=1);

namespace F4\Tests\Relentity\Fixtures;

use F4\DB\Fragment;
use F4\Relentity\AbstractRelentity;
use F4\Relentity\Relation\{Source, Target};

/**
 * An entity whose table has a name that Relentity reserves, whatever its value is:
 * the name of the source row here, and the other reserved names in subclasses
 */
class ShadowingTable extends AbstractRelentity
{
    public const string TABLE_NAME = 'placeholder';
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
    public static function reservedName(): string
    {
        return self::sourceName();
    }
    public function getTableName(): string
    {
        return static::reservedName();
    }
}
