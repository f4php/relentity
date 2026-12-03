<?php

declare(strict_types=1);

namespace F4\Relentity\Relation;

use InvalidArgumentException,
    RuntimeException;

use Composer\Pcre\Regex;

use F4\DB;
use F4\DB\{
    ConditionCollection,
    Fragment,
    QueryBuilderInterface,
    Concealment\ConcealmentPath,
    Reference\TableReferenceWithAlias,
};
use F4\Relentity\{
    ActionType,
    RelentityInterface,
    Relation\RelationInterface,
};

use function
array_all,
array_combine,
array_keys,
array_map,
array_values,
in_array,
is_array,
mb_trim,
is_string,
is_subclass_of
;

abstract class AbstractRelation implements RelationInterface
{
    protected const array SUPPORTED_ACTIONS = [
        ActionType::Fetch,
    ];

    protected RelentityInterface $source;
    protected RelentityInterface $target;
    protected null|string|array|ConditionCollection $relationCondition;
    protected string|RelentityInterface $viaEntity;
    protected null|string|array|ConditionCollection $viaSourceCondition;
    protected null|string|array|ConditionCollection $viaTargetCondition;
    final protected function __construct(string|RelentityInterface $entity, null|string|array|ConditionCollection $condition = null)
    {
        $target = match ($entity instanceof RelentityInterface) {
            true => $entity,
            default => match (is_subclass_of($entity, RelentityInterface::class)) {
                false => throw new InvalidArgumentException("Relation must be a " . RelentityInterface::class . ' class'),
                default => $entity::fetch()->without(...$entity::DEFAULT_RELATIONS), // prevent recursion
            },
        };
        if (!in_array($actionType = $target->getActionType(), static::SUPPORTED_ACTIONS, strict: true)) {
            throw new InvalidArgumentException(static::class . " does not support {$actionType->name} action");
        }
        $this->target = $target;
        $this->relationCondition = $condition;
    }
    public static function of(string|RelentityInterface $target, null|string|array|ConditionCollection $condition = null): static
    {
        return new static($target, $condition);
    }
    public function allowsStrictConcealment(): bool
    {
        // aggregate() targets are not concealed
        return $this->target->getActionType() !== ActionType::Fetch || $this->target->allowsStrictConcealment();
    }
    public function getConcealedPaths(string $alias): array
    {
        return match($this->target->getActionType() !== ActionType::Fetch) {
            true => [], // aggregate() targets are not concealed
            default => array_map(
                callback: static fn(string $column): string => ConcealmentPath::render([$alias, ...ConcealmentPath::fromString($column)->getSegments()]),
                array: $this->target->getConcealedColumns(),
            ),
        };
    }
    /**
     * Relates the source to the target through a link table. Replaces the condition passed to of().
     * @param string|RelentityInterface $table a link table name, or a fetch() statement of a link entity
     */
    public function via(string|RelentityInterface $table, null|string|array|ConditionCollection $sourceCondition = null, null|string|array|ConditionCollection $targetCondition = null): static
    {
        if ($table instanceof RelentityInterface && $table->getActionType() !== ActionType::Fetch) {
            throw new InvalidArgumentException(__FUNCTION__ . '() requires Relentity objects to have Fetch action type');
        }
        $this->viaEntity = $table;
        $this->viaSourceCondition = $sourceCondition;
        $this->viaTargetCondition = $targetCondition;
        return $this;
    }
    public function withSource(RelentityInterface $relentity): static
    {
        $this->source = $relentity;
        return $this;
    }
    /**
     * The columns compared on both sides when of() has no condition: by default the primary key
     * of the source, i.e. the target rows belong to the source
     * @return list<string>
     */
    protected function getDefaultConditionColumns(RelentityInterface $target): array
    {
        return (array) $this->source->getPrimaryKey();
    }
    /**
     * A copy of the target, filtered by the relation condition, or by the conditions of via()
     */
    final protected function buildTarget(string $alias): RelentityInterface
    {
        if (empty($this->source)) {
            throw new RuntimeException('Cannot determine source relentity, a withSource() call on relation instance is required');
        }
        $this->rejectReservedNames($alias);
        $target = clone ($this->target);
        if (!empty($this->viaEntity)) {
            // the conditions refer to the link table by its visible name: the alias of 'employee_project ep'
            $viaTable = match ($this->viaEntity instanceof RelentityInterface) {
                true => $this->viaEntity->getTableName(),
                default => self::resolveLinkTable($this->viaEntity),
            };
            $linkCondition = ConditionCollection::of(
                static::buildJoinCondition(                        // source.col = link.col
                    condition: $this->viaSourceCondition,
                    defaultColumns: (array) $this->source->getPrimaryKey(),
                    fromSourceRow: true,
                    targetAlias: $viaTable,
                ),
                static::buildJoinCondition(                        // link.col = target.col
                    condition: $this->viaTargetCondition,
                    defaultColumns: (array) $target->getPrimaryKey(),
                    sourceAlias: $viaTable,
                    targetAlias: $target->getTableName(),
                ),
            );
            $target->matching(['EXISTS({#::#})' => match ($this->viaEntity instanceof RelentityInterface) {
                true => (clone $this->viaEntity)->unlimited()->matching($linkCondition)->asQuery('1'),
                default => DB::select(1)->from($this->viaEntity)->where($linkCondition),
            }]);
        } else {
            $target->matching(static::buildJoinCondition(
                condition: $this->relationCondition,
                defaultColumns: $this->getDefaultConditionColumns($target),
                fromSourceRow: true,
                targetAlias: $target->getTableName(),
            ));
        }
        return $target;
    }
    abstract public function appendJoinExpression(QueryBuilderInterface $query, string $alias): QueryBuilderInterface;
    public function appendSelectExpression(QueryBuilderInterface $query, string $alias): QueryBuilderInterface
    {
        return $query->select(
            new Fragment('{#::#} AS {#::#}', [
                Target::rows($alias),
                $query->escapeIdentifier($alias),
            ]),
        );
    }
    /**
     * Rejects a target table or a link table whose name is reserved by Relentity, see "Reserved names" in the README.
     * Only these plain names are checked: names that joins, relations or raw SQL introduce are the responsibility of the user.
     */
    private function rejectReservedNames(string $alias): void
    {
        $names = ['target table name' => $this->target->getTableName()];
        if (!empty($this->viaEntity)) {
            $names['link table name'] = match ($this->viaEntity instanceof RelentityInterface) {
                true => $this->viaEntity->getTableName(),
                default => self::resolveLinkTable($this->viaEntity),
            };
        }
        foreach ($names as $role => $name) {
            $reason = match (true) {
                Source::isReserved($name) => 'That name shadows the internal alias for the current source row, so the relation cannot safely correlate its rows.',
                Target::isReserved($name) => 'That name is reserved for the internal names of relations, so the relation cannot be built safely.',
                default => null,
            };
            if ($reason !== null) {
                throw new InvalidArgumentException("Relation {$alias} cannot use {$name} as its {$role}. {$reason}");
            }
        }
    }
    /**
     * The name under which a link table given as a string is visible: the alias of 'employee_project ep',
     * parsed the way f4php/db parses a table reference, or the string itself
     */
    private static function resolveLinkTable(string $table): string
    {
        $match = Regex::match('/' . TableReferenceWithAlias::IDENTIFIER_PATTERN . '$/Anu', mb_trim($table));
        return match ($match->matched) {
            false => $table,
            default => ($match->matches['alias'] ?? '') !== '' ? $match->matches['alias'] : $match->matches['table'],
        };
    }
    /**
     * Compares columns of the source with columns of the target: a column of the same name on both sides,
     * an array that maps source columns to target columns, or by default each of $defaultColumns.
     * The source side is the current row of the source with $fromSourceRow, otherwise $sourceAlias.
     * @param list<string> $defaultColumns
     */
    final protected static function buildJoinCondition(
        null|string|array|ConditionCollection $condition,
        array $defaultColumns,
        ?string $sourceAlias = null,
        ?string $targetAlias = null,
        bool $fromSourceRow = false,
    ): ConditionCollection {
        if ($condition instanceof ConditionCollection) {
            return $condition;
        }
        if (
            is_array($condition)
            && (
                $condition === []
                || !array_all(
                    $condition,
                    static fn(mixed $target, int|string $source): bool => is_string($source) && $source !== '' && is_string($target) && $target !== '',
                )
            )
        ) {
            throw new InvalidArgumentException('Condition as array must map non-empty source column names to non-empty target column names');
        }
        if ($condition === '') {
            throw new InvalidArgumentException('Condition as string must be a non-empty column name');
        }
        $pairs = match (true) {
            is_array($condition) => $condition,
            $condition === null => array_combine($defaultColumns, $defaultColumns),
            default => [$condition => $condition],
        };
        $columnFn = fn(string $column, ?string $alias): Fragment => match (empty($alias)) {
            true => new Fragment('{#::#}', [DB::escapeIdentifier($column)]),
            default => new Fragment('{#::#}.{#::#}', [DB::escapeIdentifier($alias), DB::escapeIdentifier($column)]),
        };
        return ConditionCollection::of(...array_map(
            static fn(string $sourceColumn, string $targetColumn): Fragment => new Fragment('{#::#} = {#::#}', [
                $fromSourceRow ? Source::column($sourceColumn) : $columnFn($sourceColumn, $sourceAlias),
                $columnFn($targetColumn, $targetAlias),
            ]),
            array_keys($pairs),
            array_values($pairs),
        ));
    }

    final protected static function buildJoinLateralQuery(
        QueryBuilderInterface $query,
        string $sourceTableName,
        string $alias,
        Fragment $rows,
        ?QueryBuilderInterface $targetQuery = null, // null when $rows contains the target itself
    ): QueryBuilderInterface {
        $rowsQuery = DB::select($rows)
            ->from(new Fragment('({#::#}) AS {#::#}', [
                DB::select(new Fragment('{#::#}.*', [
                    DB::escapeIdentifier($sourceTableName),
                ])),
                Source::alias(),
            ]));
        if ($targetQuery !== null) {
            $rowsQuery->crossJoinLateral(new Fragment('({#::#}) AS {#::#}', [
                $targetQuery,
                Target::alias(),
            ]));
        }
        return $query
            ->leftJoinLateral(new Fragment('({#::#}) AS {#::#}', [
                $rowsQuery,
                DB::escapeIdentifier($alias),
            ]))
            ->on('true');
    }
}
