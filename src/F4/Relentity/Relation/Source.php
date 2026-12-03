<?php

declare(strict_types=1);

namespace F4\Relentity\Relation;

use InvalidArgumentException;

use F4\DB;
use F4\DB\Fragment;

/**
 * Refers to the current row of the source inside a relation, so that conditions do not spell out
 * the alias of the source. Pass it through a {#::#} placeholder, e.g.
 * ['"timesheet"."date" >= {#::#}' => Source::column('hiredAt')]
 */
final class Source
{
    private const string ALIAS = '___source___'; // unique enough to avoid conflict with actual table names

    private function __construct() {}

    /**
     * A column of the current row of the source, qualified by the alias of the source
     */
    public static function column(string $column): Fragment
    {
        if ($column === '') {
            throw new InvalidArgumentException('Source column must be a non-empty column name');
        }
        return new Fragment('{#::#}.{#::#}', [
            DB::escapeIdentifier(self::ALIAS),
            DB::escapeIdentifier($column),
        ]);
    }

    /**
     * Whether the name is reserved for the source row, see "Reserved names" in the README.
     * A table of this name inside a relation would shadow the source row.
     */
    public static function isReserved(string $name): bool
    {
        return $name === self::ALIAS;
    }

    /**
     * The alias of the source row in the SQL of a relation, for reproducing the generated SQL, e.g. in tests.
     * Conditions refer to the source with column() instead.
     */
    public static function alias(): Fragment
    {
        return DB::escapeIdentifier(self::ALIAS);
    }
}
