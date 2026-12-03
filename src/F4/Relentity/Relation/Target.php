<?php

declare(strict_types=1);

namespace F4\Relentity\Relation;

use InvalidArgumentException;

use F4\DB;
use F4\DB\Fragment;

/**
 * Refers to the target query inside the SQL of a relation, for reproducing the generated SQL, e.g. in tests.
 * Pass it through a {#::#} placeholder, e.g. new Fragment('to_jsonb({#::#}.*)', [Target::alias()])
 */
final class Target
{
    private const string ALIAS = '___subquery___'; // unique enough to avoid conflict with actual table names
    private const string ROWS = '___relation_rows___'; // unique enough to avoid conflict with actual column names

    private function __construct() {}

    /**
     * Whether the name is reserved for the target query or the related rows, see "Reserved names" in the README
     */
    public static function isReserved(string $name): bool
    {
        return $name === self::ALIAS || $name === self::ROWS;
    }

    /**
     * The alias of the target query inside the join of a relation
     */
    public static function alias(): Fragment
    {
        return DB::escapeIdentifier(self::ALIAS);
    }

    /**
     * The column that carries the related rows out of the join of a relation,
     * qualified by the relation alias when one is given
     */
    public static function rows(?string $relation = null): Fragment
    {
        if ($relation === '') {
            throw new InvalidArgumentException('Relation alias must be a non-empty name, or null');
        }
        return match ($relation) {
            null => DB::escapeIdentifier(self::ROWS),
            default => new Fragment('{#::#}.{#::#}', [
                DB::escapeIdentifier($relation),
                DB::escapeIdentifier(self::ROWS),
            ]),
        };
    }
}
