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
            DB::escapeIdentifier(AbstractRelation::SOURCE_ALIAS),
            DB::escapeIdentifier($column),
        ]);
    }
}
