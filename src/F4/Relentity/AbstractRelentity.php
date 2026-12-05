<?php

declare(strict_types=1);

namespace F4\Relentity;

use InvalidArgumentException;
use RuntimeException;
use F4\DB;
use F4\DB\{
    ConditionCollection,
    Fragment,
    FragmentInterface,
    OrderCollection,
    QueryBuilderInterface,
    SelectExpressionCollection,
    Adapter\AdapterInterface,
    Concealment\ConcealmentPath,
};
use F4\Relentity\{
    ActionType,
    RelentityInterface,
    Exception\RelentityException,
    Relation\RelationInterface,
};

use function
array_all,
array_diff,
array_diff_key,
array_flip,
array_is_list,
array_keys,
array_map,
array_reduce,
array_unique,
array_values,
implode,
in_array,
is_array,
is_int,
is_numeric,
is_string
;

abstract class AbstractRelentity implements RelentityInterface
{
    public const array RELATIONS = [];
    public const null|string|array DEFAULT_SELECT = null;
    public const array DEFAULT_WHERE = [];
    public const array DEFAULT_CONCEALING = [];
    public const array DEFAULT_ORDER = [];
    public const ?string DEFAULT_RETURNING = '*';
    public const ?int DEFAULT_LIMIT = 100;
    public const ?string DEFAULT_ADAPTER = null;

    private string|array|SelectExpressionCollection $select = [];
    private array $values = [];
    private array $changes = [];
    private array $joins = [];
    private array $where = [];
    private array $concealing = [];
    private array $revealing = [];
    private array $order = [];
    private array $groups = [];
    private ?string $returning = null;
    private ?int $limit = null;
    private int $offset = 0;
    private array $relations = [];
    private ?AdapterInterface $adapter = null;
    /** @var null|array{key: list<string>, changes: ?array, indexPredicate: ?string, ignore: bool} set by changeIfExists() or ignoreIfExists() */
    private ?array $upsert = null;

    final protected function __construct(private ActionType $actionType, mixed $parameters = null)
    {
        if (static::TABLE_NAME === '') {
            throw new RelentityException(static::class . ' must define TABLE_NAME');
        }
        if (static::PRIMARY_KEY === '' || static::PRIMARY_KEY === []) {
            throw new RelentityException(static::class . ' must define PRIMARY_KEY');
        }
        if (
            is_array(static::PRIMARY_KEY)
            && (
                !array_is_list(static::PRIMARY_KEY)
                || !array_all(static::PRIMARY_KEY, static fn(mixed $column): bool => is_string($column) && $column !== '')
                || array_unique(static::PRIMARY_KEY) !== static::PRIMARY_KEY
            )
        ) {
            throw new RelentityException(static::class . '::PRIMARY_KEY must be a column name, or a list of distinct column names');
        }
        switch ($this->actionType) {
            case ActionType::Add:
                $this->values = ((array) $parameters) or throw new InvalidArgumentException("Missing data for add action");
                break;
            case ActionType::Change:
                $this->changes = ((array) $parameters) or throw new InvalidArgumentException("Missing data for change action");
                break;
            case ActionType::Aggregate:
                $this->select = match ($parameters) {
                    null, '', [] => throw new InvalidArgumentException('Missing expressions for aggregate action'),
                    default => $parameters,
                };
                break;
            case ActionType::Fetch:
                $this->select = $parameters ?? static::DEFAULT_SELECT ?? [];
                break;
        }
        $this->where = static::DEFAULT_WHERE;
        // the ordering and the limit of rows do not apply to aggregates
        $this->order = $this->actionType === ActionType::Aggregate ? [] : static::DEFAULT_ORDER;
        $this->limit = $this->actionType === ActionType::Aggregate ? null : static::DEFAULT_LIMIT;
        $this->returning = static::DEFAULT_RETURNING;
        $this->relations = array_reduce(
            array: static::DEFAULT_RELATIONS,
            callback: fn(array $relations, string $alias) =>
                match (static::RELATIONS[$alias] ?? null) {
                    null => throw new InvalidArgumentException("Relation {$alias} undefined"),
                    default => [
                        ...$relations,
                        ...[
                            $alias => static::RELATIONS[$alias],
                        ],
                    ],
                },
            initial: [],
        );
        if (static::DEFAULT_ADAPTER) {
            $this->adapter = new (static::DEFAULT_ADAPTER)();
        }
    }

    final public static function fetch(null|string|array|SelectExpressionCollection $columns = null): static
    {
        return new static(ActionType::Fetch, $columns);
    }
    final public static function change(array $changes): static
    {
        return new static(ActionType::Change, $changes);
    }
    /**
     * Starts a statement that returns aggregate expressions, e.g. 'sum("hours") AS "hours"',
     * in the same forms as fetch() accepts columns. DEFAULT_ORDER and DEFAULT_LIMIT do not apply.
     */
    final public static function aggregate(string|array|SelectExpressionCollection $expressions): static
    {
        return new static(ActionType::Aggregate, $expressions);
    }
    /**
     * Shorthand for aggregate() of COUNT(*) AS "count"
     */
    final public static function count(): static
    {
        return static::aggregate(new SelectExpressionCollection(new Fragment('COUNT(*) AS {#::#}', [DB::escapeIdentifier(static::COUNT_ALIAS)])));
    }
    final public static function add(array $values): static
    {
        return new static(ActionType::Add, $values);
    }
    final public static function remove(): static
    {
        return new static(ActionType::Remove);
    }
    final public function getActionType(): ActionType
    {
        return $this->actionType;
    }
    final public function getConcealedColumns(): array
    {
        return match ($this->actionType) {
            ActionType::Aggregate => [], // aggregate values are not concealed
            ActionType::Fetch => $this->resolveConcealedColumns($this->buildRelations()),
            default => $this->resolveConcealedColumns([]),
        };
    }
    /**
     * Whether a concealed key missing from the result can only be a mistake, so that
     * Config::DB_STRICT_CONCEAL may reject it: a fetch() must return every column of the
     * table and full rows of every fetch() relation, a write must return every column
     */
    final public function allowsStrictConcealment(): bool
    {
        return match ($this->actionType) {
            ActionType::Aggregate => true, // aggregate values are not concealed
            ActionType::Fetch => $this->fetchesFullRows(null, $this->buildRelations()),
            default => self::returnsAllColumns($this->returning),
        };
    }
    /**
     * @param array<string, RelationInterface> $relations
     */
    private function fetchesFullRows(null|array|string|SelectExpressionCollection $columns, array $relations): bool
    {
        if ($columns !== null || $this->select) {
            return false;
        }
        foreach ($relations as $relation) {
            if (!$relation->allowsStrictConcealment()) {
                return false;
            }
        }
        return true;
    }
    private static function returnsAllColumns(?string $returning): bool
    {
        return in_array($returning, [null, '', '*'], strict: true); // without RETURNING, no rows are returned
    }
    final protected function resolveConcealedColumns(array $relations): array
    {
        $canonical = static fn(string $column): string => ConcealmentPath::fromString($column)->getCanonical();
        $concealed = [];
        foreach (static::DEFAULT_CONCEALING as $column) {
            $concealed[$canonical($column)] = $column;
        }
        foreach ($relations as $alias => $relation) {
            foreach ($relation->getConcealedPaths($alias) as $path) {
                $concealed[$canonical($path)] = $path;
            }
        }
        foreach ($this->revealing as $column) {
            unset($concealed[$canonical($column)]);
        }
        foreach ($this->concealing as $column) {
            $concealed[$canonical($column)] = $column;
        }
        return array_values($concealed);
    }
    final protected function buildRelations(): array
    {
        $relations = [];
        foreach ($this->relations as $alias => $definition) {
            if (!is_string($alias) || $alias === '' || is_numeric($alias)) {
                throw new InvalidArgumentException('Relation alias must be non-empty string');
            }
            if (!is_callable($definition)) {
                throw new InvalidArgumentException('Relation definition must be callable');
            }
            $relations[$alias] = match (($relation = $definition($this)) instanceof RelationInterface) {
                false => throw new RuntimeException('Relation definition must return instance of ' . RelationInterface::class),
                default => $relation->withSource($this),
            };
        }
        return $relations;
    }
    final public function joinedWith(string|array $table, null|string|array|ConditionCollection $condition = null, string $method = 'join'): static
    {
        if (
            !in_array($this->actionType, [
                ActionType::Fetch,
            ], strict: true)
        ) {
            throw new InvalidArgumentException(__FUNCTION__ . "() is not supported for intended action");
        }
        $condition = ($condition === [] || $condition === '') ? null : $condition;
        if (
            !in_array($method, [
                'crossJoin',
                'crossJoinLateral',
                'fullOuterJoin',
                'innerJoin',
                'innerJoinLateral',
                'join',
                'joinLateral',
                'leftJoin',
                'leftJoinLateral',
                'leftOuterJoin',
                'naturalJoin',
                'naturalLeftOuterJoin',
                'naturalRightOuterJoin',
                'rightJoin',
                'rightOuterJoin',
            ], strict: true)
        ) {
            throw new InvalidArgumentException("Unsupported join method {$method}");
        }
        $withoutCondition = [
            'crossJoin', 'crossJoinLateral', 
            'naturalJoin', 'naturalLeftOuterJoin', 'naturalRightOuterJoin'
        ];
        if (in_array($method, $withoutCondition, strict: true) !== ($condition === null)) {
            throw new InvalidArgumentException(match ($condition === null) {
                true => "{$method}() requires a condition",
                default => "{$method}() does not accept a condition",
            });
        }
        $this->joins[] = [
            'table' => $table,
            'condition' => $condition,
            'method' => $method,
        ];
        return $this;
    }
    final public function asQuery(
        null|array|string|SelectExpressionCollection $columns = null,
        ?string $returning = null,
    ): QueryBuilderInterface {
        switch ($this->actionType) {
            case ActionType::Fetch:
                $relations = $this->buildRelations();
                $query = DB::select($columns ?? $this->select ?: ['{#::#}.*' => DB::escapeIdentifier($this->getTableName())]);
                $query->concealing($this->resolveConcealedColumns($relations));
                if (!$this->fetchesFullRows($columns, $relations)) {
                    $query->concealingStrictly(false);
                }
                foreach ($relations as $alias => $relation) {
                    $relation->appendSelectExpression($query, $alias);
                }
                $query->from($this->getTableName());
                if ($this->joins) {
                    foreach ($this->joins as $join) {
                        $method = $join['method'];
                        $query->$method($join['table']);
                        if (is_string($join['condition'])) {
                            $query->using($join['condition']);
                        } elseif (!empty($join['condition'])) {
                            $query->on($join['condition']);
                        }
                    }
                }
                foreach ($relations as $alias => $relation) {
                    $relation->appendJoinExpression($query, $alias);
                }
                break;
            case ActionType::Aggregate:
                $query = new DB();
                $query = $query
                    ->select($this->select)
                    ->from($this->getTableName());
                break;
            case ActionType::Change:
                $query = DB::update($this->getTableName())->set($this->changes);
                break;
            case ActionType::Add:
                $query = DB::insert()->into($this->getTableName())->values($this->values);
                if ($this->upsert !== null) {
                    $query->onConflict(...$this->upsert['key']);
                    if ($this->upsert['indexPredicate'] !== null) {
                        // DEFAULT_WHERE and matching() never apply to add(), so this WHERE belongs to ON CONFLICT
                        $query->where($this->upsert['indexPredicate']);
                    }
                    match ($this->upsert['ignore']) {
                        true => $query->doNothing(),
                        default => $query->doUpdateSet($this->upsert['changes'] ?? $this->excludedAssignments($this->upsert['key'])),
                    };
                }
                break;
            case ActionType::Remove:
                $query = DB::delete()->from($this->getTableName());
                break;
            default:
                throw new InvalidArgumentException('Unknown entity action');
        }
        ;
        if ($this->adapter) {
            $query->useAdapter($this->adapter);
        }
        if ($this->actionType !== ActionType::Add && $this->where) {
            $query->where($this->where);
        }
        if ($this->actionType === ActionType::Aggregate && $this->groups) {
            $query->groupBy(...$this->groups);
        }
        $paginated = in_array($this->actionType, [ActionType::Aggregate, ActionType::Fetch], strict: true);
        if ($paginated && $this->order) {
            $query->order($this->order);
        }
        if ($paginated && $this->limit !== null) {
            $query->limit($this->limit);
        }
        if ($paginated && $this->offset) {
            $query->offset($this->offset);
        }
        if (in_array($this->actionType, [ActionType::Add, ActionType::Change, ActionType::Remove], strict: true) && ($returning ?? $this->returning)) {
            $query->returning($returning ?? $this->returning);
        }
        if (in_array($this->actionType, [ActionType::Add, ActionType::Change, ActionType::Remove], strict: true)) {
            $query->concealing($this->getConcealedColumns());
            if (!self::returnsAllColumns($returning ?? $this->returning)) {
                $query->concealingStrictly(false);
            }
        }
        return $query;
    }
    final public function asRow(): ?array
    {
        return $this->asQuery()->asRow();
    }
    final public function asSQL(): string
    {
        return $this->asQuery()->asSQL();
    }
    final public function asTable(): array
    {
        return $this->asQuery()->asTable();
    }
    final public function asValue(string|int $column = 0): mixed
    {
        return $this->asQuery()->asValue($column);
    }
    final public function concealing(string|array ...$columns): static
    {
        if ($this->actionType === ActionType::Aggregate) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        array_is_list($columns) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        $this->concealing = array_reduce(
            array: $columns,
            callback: fn(array $carry, mixed $column): array => [...$carry, ...(array) $column],
            initial: $this->concealing,
        );
        return $this;
    }
    final public function revealing(string|array ...$columns): static
    {
        if ($this->actionType === ActionType::Aggregate) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        array_is_list($columns) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        $this->revealing = array_reduce(
            array: $columns,
            callback: fn(array $carry, mixed $column): array => [...$carry, ...(array) $column],
            initial: $this->revealing,
        );
        return $this;
    }
    /**
     * The primary key as declared: a column name, or a list of column names of a composite key
     */
    final public function getPrimaryKey(): string|array
    {
        return static::PRIMARY_KEY;
    }
    final public function getTableName(): string
    {
        return static::TABLE_NAME;
    }
    /**
     * Replaces the columns given to fetch(), or DEFAULT_SELECT, instead of adding to them.
     * Only applies to fetch().
     */
    final public function selecting(string|array|SelectExpressionCollection ...$columns): static
    {
        if (!in_array($this->actionType, [ActionType::Fetch], strict: true)) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        array_is_list($columns) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        $this->select = $columns;
        return $this;
    }
    final public function unlimited(): static
    {
        $this->limit = null;
        return $this;
    }
    final public function limitedTo(?int $rows, ?int $skipping = null): static
    {
        if ($this->actionType === ActionType::Remove) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        $this->requireGroupsOfAggregate(__FUNCTION__);
        $this->limit = $rows;
        if ($skipping !== null) {
            $this->offset = $skipping;
        }
        return $this;
    }
    final public function skipping(int $rows): static
    {
        if ($this->actionType === ActionType::Remove) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        $this->requireGroupsOfAggregate(__FUNCTION__);
        $this->offset = $rows;
        return $this;
    }
    /**
     * Groups the rows of an aggregate() by columns or expressions, which replace those of earlier calls.
     * An expression is a Fragment, e.g. new Fragment('date_trunc({#}, "date")', ['month']), rendered
     * with the adapter of the query like the Fragments of matching() and sortedBy().
     * Allows sortedBy(), limitedTo() and skipping() on the groups.
     */
    final public function groupedBy(string|FragmentInterface ...$columns): static
    {
        if ($this->actionType !== ActionType::Aggregate) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        array_is_list($columns) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        if ($columns === [] || in_array('', $columns, strict: true)) {
            throw new InvalidArgumentException(__FUNCTION__ . '() requires non-empty column names or expressions');
        }
        $this->groups = $columns;
        return $this;
    }
    private function requireGroupsOfAggregate(string $method): void
    {
        if ($this->actionType === ActionType::Aggregate && $this->groups === []) {
            throw new InvalidArgumentException("{$method}() is not supported for intended action, an aggregate requires groupedBy() first");
        }
    }
    final public function execute(): void
    {
        $this->asQuery()->commit();
    }
    final public function matching(array|ConditionCollection ...$filters): static
    {
        array_is_list($filters) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        $this->where = [...$this->where, ...$filters];
        return $this;
    }
    final public function sortedBy(array|OrderCollection ...$criteria): static
    {
        $this->requireGroupsOfAggregate(__FUNCTION__);
        array_is_list($criteria) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        $this->order = $criteria;
        return $this;
    }
    /**
     * Turns add() into an upsert: a row that conflicts with an existing one on $key changes that row instead.
     * $key defaults to the primary key, $changes to every inserted column other than $key and the primary key,
     * set to its inserted value; $indexPredicate selects a partial unique index. DEFAULT_WHERE and matching() do not apply.
     */
    final public function changeIfExists(
        string|array|null $key = null,
        ?array $changes = null,
        ?string $indexPredicate = null,
    ): static {
        $key = $this->resolveConflictKey(__FUNCTION__, $key, $indexPredicate);
        if ($changes === []) {
            throw new InvalidArgumentException(__FUNCTION__ . '() requires changes, or null to change every inserted column other than the key');
        }
        if ($changes === null && $this->getChangedColumns($key) === []) {
            throw new InvalidArgumentException(__FUNCTION__ . '() has no inserted columns other than the key and the primary key to change, pass $changes, or use ignoreIfExists()');
        }
        $this->upsert = [
            'key' => $key,
            'changes' => $changes,
            'indexPredicate' => $indexPredicate,
            'ignore' => false,
        ];
        return $this;
    }
    /**
     * Turns add() into an insert that skips a row which conflicts with an existing one on $key, leaving the
     * existing row as it is. $key defaults to the primary key; $indexPredicate selects a partial unique index.
     * Skipped rows are not returned by RETURNING. DEFAULT_WHERE and matching() do not apply.
     */
    final public function ignoreIfExists(
        string|array|null $key = null,
        ?string $indexPredicate = null,
    ): static {
        $this->upsert = [
            'key' => $this->resolveConflictKey(__FUNCTION__, $key, $indexPredicate),
            'changes' => null,
            'indexPredicate' => $indexPredicate,
            'ignore' => true,
        ];
        return $this;
    }
    /**
     * Validates the conflict target of changeIfExists() and ignoreIfExists()
     * @return list<string>
     */
    private function resolveConflictKey(string $method, string|array|null $key, ?string $indexPredicate): array
    {
        if ($this->actionType !== ActionType::Add) {
            throw new InvalidArgumentException("{$method}() is not supported for intended action");
        }
        $key = (array) ($key ?? $this->getPrimaryKey());
        if ($key === [] || !array_is_list($key) || !array_all($key, static fn(mixed $column): bool => is_string($column) && $column !== '')) {
            throw new InvalidArgumentException("{$method}() requires a non-empty list of key columns");
        }
        if (($missing = array_diff($key, $this->getInsertedColumns())) !== []) {
            throw new InvalidArgumentException("{$method}() requires values for the key columns, missing " . implode(', ', $missing));
        }
        if ($indexPredicate === '') {
            throw new InvalidArgumentException("{$method}() requires a non-empty index predicate, or null");
        }
        return $key;
    }
    /**
     * @return list<string> the columns of add(), taken from the first row of a list of rows
     */
    private function getInsertedColumns(): array
    {
        return array_map(
            callback: strval(...),
            array: array_keys(match (array_is_list($this->values) && is_array($this->values[0] ?? null)) {
                true => $this->values[0],
                default => $this->values,
            }),
        );
    }
    /**
     * The primary key identifies the existing row, so it is not changed by default, whatever $key is
     * @param list<string> $key
     * @return list<string>
     */
    private function getChangedColumns(array $key): array
    {
        return array_values(array_diff($this->getInsertedColumns(), $key, (array) $this->getPrimaryKey()));
    }
    /**
     * @param list<string> $key
     * @return list<Fragment> "column" = EXCLUDED."column" for every column of getChangedColumns()
     */
    private function excludedAssignments(array $key): array
    {
        return array_map(
            callback: static fn(string $column): Fragment => new Fragment('{#::#} = EXCLUDED.{#::#}', [DB::escapeIdentifier($column), DB::escapeIdentifier($column)]),
            array: $this->getChangedColumns($key),
        );
    }
    /**
     * @param string|array<int|string, string|callable> ...$relations declared aliases, and arrays that may mix
     *        declared aliases with 'alias' => callable pairs, which define relations for this query only
     */
    final public function with(string|array ...$relations): static
    {
        if (in_array($this->actionType, [ActionType::Add, ActionType::Change, ActionType::Aggregate, ActionType::Remove], strict: true)) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        array_is_list($relations) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        foreach ($relations as $relation) {
            if (!is_array($relation)) {
                $this->includeDeclaredRelation($relation);
                continue;
            }
            foreach ($relation as $alias => $definition) {
                // a list entry has no alias of its own, so it can only name a declared relation
                if (is_int($alias) && is_string($definition)) {
                    $this->includeDeclaredRelation($definition);
                    continue;
                }
                if (!is_string($alias) || $alias === '' || is_numeric($alias)) {
                    throw new InvalidArgumentException('Relation customization must have an alias');
                }
                if (!is_callable($definition)) {
                    throw new InvalidArgumentException('Relation customization must be a callable');
                }
                $this->relations[$alias] = $definition;
            }
        }
        return $this;
    }
    private function includeDeclaredRelation(string $alias): void
    {
        $this->relations[$alias] = static::RELATIONS[$alias]
            ?? throw new InvalidArgumentException("Unknown relation {$alias}");
    }
    final public function without(string ...$relations): static
    {
        if (in_array($this->actionType, [ActionType::Add, ActionType::Change, ActionType::Aggregate, ActionType::Remove], strict: true)) {
            throw new InvalidArgumentException(__FUNCTION__ . '() is not supported for intended action');
        }
        array_is_list($relations) or throw new InvalidArgumentException(__FUNCTION__ . '() does not accept named arguments');
        $this->relations = array_diff_key($this->relations, array_flip($relations));
        return $this;
    }
}
