# Overview

**Relentity** is an entity-focused layer on top of the [f4php/db](https://github.com/f4php/db) query builder, and a core package of [F4](https://github.com/f4php/f4), a lightweight web development framework.

An entity class describes a table: its primary key, default filters, ordering and limit, and its relations to other entities. Every statement built from it compiles to an ordinary f4php/db `QueryBuilderInterface`, so you can execute it, inspect its SQL, extend it, or add it to a transaction.

Relations are compiled into `LEFT JOIN LATERAL` subqueries that return related rows as JSON, so a single query returns each row together with its related data, and joining relations never multiplies the rows of the main entity.

Recipes, and a comparison with Laravel and Symfony, are at [relentity.f4php.org](https://relentity.f4php.org/).

- [Overview](#overview)
  - [Installation](#installation)
  - [Quick start](#quick-start)
  - [Entity defaults](#entity-defaults)
  - [Relations](#relations)
    - [Declaring relations](#declaring-relations)
    - [Values of related rows](#values-of-related-rows)
    - [Join conditions](#join-conditions)
    - [Link tables](#link-tables)
    - [Customizing the target](#customizing-the-target)
    - [Aggregates](#aggregates)
    - [Grouped aggregates](#grouped-aggregates)
    - [Choosing relations per query](#choosing-relations-per-query)
    - [Relations that depend on the source](#relations-that-depend-on-the-source)
    - [Relations of related rows](#relations-of-related-rows)
    - [Completely custom conditions](#completely-custom-conditions)
    - [Internal names of relations](#internal-names-of-relations)
  - [Adding or changing a row](#adding-or-changing-a-row)
    - [Skipping existing rows](#skipping-existing-rows)
  - [Joining tables](#joining-tables)
  - [Concealing columns](#concealing-columns)
    - [Concealing related rows](#concealing-related-rows)
    - [How concealment works](#how-concealment-works)
  - [Choosing an adapter](#choosing-an-adapter)
  - [Supported API](#supported-api)
  - [Limitations](#limitations)
    - [Reserved names](#reserved-names)
  - [Reference](#reference)
    - [Starting a statement](#starting-a-statement)
    - [Shaping a statement](#shaping-a-statement)
    - [Ending a statement](#ending-a-statement)
    - [Relations](#relations-1)

## Installation

```bash
composer require f4php/relentity
```

Relentity requires PHP 8.5.13 or later, and PostgreSQL: relations rely on `LATERAL` joins and `jsonb`. The connection is configured by the constants of an `F4\Config` class, as described in the [configuration of f4php/db](https://github.com/f4php/db#configuration). Within the F4 framework that class already exists. In a standalone project, define it, or make it autoloadable, before the first statement is built: some statements, such as `count()` and `fetch()->asQuery()`, need it before they are executed.

```php
namespace F4;

class Config
{
    public const string DB_ADAPTER_CLASS = \F4\DB\Adapter\PostgresqlAdapter::class;
    public const string DB_HOST = 'localhost';
    public const string DB_PORT = '5432';
    public const string DB_NAME = 'application';
    public const string DB_USERNAME = 'app';
    public const string DB_PASSWORD = 'secret';
    public const string DB_CHARSET = 'UTF8';
    public const string DB_SCHEMA = '';
    public const ?string DB_APP_NAME = null;
    public const bool DB_PERSIST = true;
    public const bool DB_OVERWRITE_DUPLICATE_RESPONSE_COLUMNS = false;
    public const bool DB_STRICT_CONCEAL = true;
    public const bool DEBUG_MODE = false;
    public const string TIMEZONE = '';
}
```

Within the F4 framework, the password can additionally be marked with the framework's `F4\Config\SensitiveParameter` attribute (`use F4\Config\SensitiveParameter;`, then `#[SensitiveParameter]` above the constant). The attribute is not part of Relentity or its dependencies.

## Quick start

An entity needs a table name and a primary key:

```php
use F4\Relentity\AbstractRelentity;

class Employees extends AbstractRelentity
{
    public const string TABLE_NAME = 'employee';
    public const string PRIMARY_KEY = 'employeeUUID';
}
```

A composite primary key is a list of its columns, e.g. for a link table:

```php
class Assignments extends AbstractRelentity
{
    public const string TABLE_NAME = 'employee_project';
    public const array PRIMARY_KEY = ['employeeUUID', 'projectUUID'];
}
```

`getPrimaryKey()` returns the key as declared, a string or a list, and relations compare [every column](#join-conditions) of a composite key.

Every statement starts with a static method, is shaped by chained methods, and ends with a method that executes it:

```php
Employees::fetch()->matching(['email' => $email])->asRow();     // ?array, the first row
Employees::fetch()->matching(['enabled' => true])->asTable();   // array of rows
Employees::count()->matching(['enabled' => true])->asValue();   // int
Employees::aggregate(['min("hiredAt") AS "first"', 'max("hiredAt") AS "last"'])->asRow();   // ['first' => ..., 'last' => ...]

Employees::add(['name' => 'Eve', 'email' => 'eve@example.com'])->asRow();        // the inserted row
Employees::add(['name' => 'Eve', 'email' => 'eve@example.com'])->changeIfExists('email')->asRow();   // inserted, or the existing row changed
Employees::add(['name' => 'Eve', 'email' => 'eve@example.com'])->ignoreIfExists('email')->asRow();   // inserted, or null when it exists
Employees::change(['enabled' => false])->matching(['employeeUUID' => $uuid])->execute();
Employees::remove()->matching(['employeeUUID' => $uuid])->execute();
```

`change()` ignores `limitedTo()`, `skipping()` and `sortedBy()`: it changes **every** row that matches its conditions, so narrow the rows with `matching()`, e.g. by the primary key. See [Shaping a statement](#shaping-a-statement) for the other combinations, and [Adding or changing a row](#adding-or-changing-a-row) for `changeIfExists()` and `ignoreIfExists()`.

Nothing is executed until the last call, and `asQuery()` or `asSQL()` return the statement instead. When a statement is executed, values are bound as parameters. `asSQL()` renders them, escaped, into the SQL for inspection, and the PostgreSQL adapter may open a connection to escape them. To see the SQL with its placeholders, use the prepared statement:

```php
Employees::fetch()->matching(['email' => $email])->asSQL();
// SELECT "employee".* FROM "employee" WHERE "email" = '...' LIMIT 100

Employees::fetch()->matching(['email' => $email])->asQuery()->getPreparedStatement()->query;
// SELECT "employee".* FROM "employee" WHERE "email" = $1 LIMIT 100
```

`asQuery()` returns the f4php/db query builder, which can be extended before it is executed. Relentity's method names, such as `matching()` and `sortedBy()`, intentionally differ from those of the query builder, such as `where()` and `orderBy()`, so it is clear which one a call belongs to; the [reference](#shaping-a-statement) lists where similar methods behave differently. Note that Relentity's `with()` includes a relation, while the builder's `with()` introduces a common table expression (`WITH ... AS`).

Prefer `matching()` for entity filters. After `asQuery()`, `where()` can extend an existing `WHERE`, including one that comes from `matching()` or `DEFAULT_WHERE`. Otherwise, a new `WHERE` is appended in call order, which is invalid SQL after `ORDER BY` or `LIMIT`:

```php
Employees::fetch()->matching(['enabled' => true])->asQuery()->where(['"name" ILIKE {#}' => $pattern])->asTable();
// SELECT "employee".* FROM "employee" WHERE "enabled" = TRUE AND "name" ILIKE '...' LIMIT 100
```

`matching()` accepts filter arrays and `ConditionCollection` objects: `['column' => $value]`, a list for `IN`, `null` for `IS NULL`, an expression with a placeholder such as `['"date" >= {#}' => $since]`. Each call adds to the previous ones with `AND`.

An expression without parameters can be passed to `ConditionCollection::of()` as a plain string. A `Fragment` is needed only when the expression has parameters, and in a filter array a parameterized expression is simply a key with a placeholder, as above:

```php
Employees::fetch()->matching(ConditionCollection::of('"hiredAt" > now() - interval \'1 year\''));
```

A `ConditionCollection` joins its conditions with `AND`, and an `AnyConditionCollection` joins them with `OR`. They can be nested, and short aliases make nested conditions easier to read:

```php
use F4\DB\{
    AnyConditionCollection as any,
    ConditionCollection as all,
};

Employees::fetch()->matching(all::of([
    'enabled' => true,
    any::of([
        'role' => 'admin',
        '"hiredAt" >= {#}' => $since,
    ]),
]));
// SELECT "employee".* FROM "employee" WHERE ("enabled" = TRUE AND ("role" = 'admin' OR "hiredAt" >= '...')) LIMIT 100
```

Chained methods change the statement they are called on and return it, so a statement that is reused must be cloned before it is changed further:

```php
$enabled = Employees::fetch()->matching(['enabled' => true]);

$newest = (clone $enabled)->sortedBy(['hiredAt' => 'desc'])->limitedTo(10);   // $enabled is unchanged
$named = (clone $enabled)->matching(['name' => $name]);

$enabled->limitedTo(10);   // without clone: changes $enabled itself
```

## Entity defaults

Optional constants define how every statement of an entity is built:

```php
class Employees extends AbstractRelentity
{
    public const string TABLE_NAME = 'employee';
    public const string PRIMARY_KEY = 'employeeUUID';

    public const array DEFAULT_SELECT = ['employeeUUID', 'name', 'email', 'departmentUUID', 'managerUUID'];
    public const array DEFAULT_WHERE = ['deleted' => false];
    public const array DEFAULT_ORDER = ['name' => 'asc'];
    public const ?int DEFAULT_LIMIT = 50;

    // a custom filter, reusable in any chain
    public function enabled(): static
    {
        return $this->matching(['enabled' => true]);
    }
}

Employees::fetch()->enabled()->asSQL();
// SELECT "employeeUUID", "name", "email", "departmentUUID", "managerUUID" FROM "employee"
//   WHERE "deleted" = FALSE AND "enabled" = TRUE ORDER BY "name" ASC LIMIT 50
```

| Constant | Default | Applies to | Overridden by |
|---|---|---|---|
| `DEFAULT_SELECT` | all columns of the table | `fetch()` | `fetch($columns)`, `selecting()` |
| `DEFAULT_WHERE` | none | `fetch()`, `aggregate()`, `change()`, `remove()` | extended by `matching()` |
| `DEFAULT_ORDER` | none | `fetch()` | `sortedBy()` replaces it, `sortedBy()` without arguments removes it |
| `DEFAULT_LIMIT` | `100` | `fetch()` | `limitedTo()`, `unlimited()`; `null` means no limit |
| `DEFAULT_RETURNING` | `'*'` | `add()`, `change()`, `remove()` | `asQuery(returning: ...)`; a `null` constant means no `RETURNING`, while `asQuery(returning: null)` keeps the constant |
| `DEFAULT_RELATIONS` | none | `fetch()` | extended by `with()`, reduced by `without()` |
| `DEFAULT_CONCEALING` | none | `fetch()`, and `RETURNING` of `add()`, `change()`, `remove()` | extended by `concealing()`, reduced by `revealing()`, see [Concealing columns](#concealing-columns) |
| `DEFAULT_ADAPTER` | `DB_ADAPTER_CLASS` of `F4\Config` | all | a class name implementing `F4\DB\Adapter\AdapterInterface`, instantiated without arguments for every statement; `asQuery()->useAdapter()`, see [Choosing an adapter](#choosing-an-adapter) |

`DEFAULT_WHERE` also applies to `change()` and `remove()`, so with the definition above `Employees::remove()` never touches rows that are marked as deleted.

When an entity is the target of a relation, its defaults apply to the related rows as well, with an exception for `DEFAULT_RELATIONS`, see [Relations of related rows](#relations-of-related-rows). An `aggregate()` target follows the defaults of [aggregates](#aggregates) instead.

## Relations

### Declaring relations

Relations are declared in `RELATIONS`, keyed by an alias, which is also the name of the result column that holds the related data. Each value is a closure returning a relation:

| Relation | Value | Without related rows |
|---|---|---|
| `One::of($target)` | the related row | `null` |
| `Many::of($target)` | a list of related rows | `null`, not an empty list: iterate over `$row['timesheets'] ?? []` |
| `One::of(Related::aggregate(...))` | a row of aggregate values, see [Aggregates](#aggregates) | a row of `null` values, `0` for `count()`; `null` when [grouped](#grouped-aggregates) |
| `Many::of(Related::aggregate(...)->groupedBy(...))` | a list of group rows, see [Grouped aggregates](#grouped-aggregates) | `null` |
| `Value::of(Related::count())` | a single aggregate value, see [Aggregates](#aggregates) | `0` for `count()`, `null` for most other aggregates |

`ManyToMany` is an alias of `Many`, for readability of relations [through a link table](#link-tables).

```php
use F4\Relentity\AbstractRelentity;
use F4\Relentity\Relation\{Many, One, RelationInterface};

class Employees extends AbstractRelentity
{
    public const string TABLE_NAME = 'employee';
    public const string PRIMARY_KEY = 'employeeUUID';

    public const array RELATIONS = [
        // employee.departmentUUID = department.departmentUUID
        'department' => static function (): RelationInterface {
            return One::of(Departments::class);
        },
        // employee.employeeUUID = timesheet.employeeUUID
        'timesheets' => static function (): RelationInterface {
            return Many::of(Timesheets::class);
        },
        // through the employee_project table, see "Link tables" below
        'projects' => static function (): RelationInterface {
            return Many::of(Projects::class)->via('employee_project');
        },
    ];
}

$employees = Employees::fetch()->with('department', 'timesheets', 'projects')->asTable();
```

Every row then contains one additional key per relation, already decoded from JSON:

```php
[
    'employeeUUID' => 'e2',
    'name' => 'Bob',
    // ...
    'department' => ['departmentUUID' => 'd1', 'name' => 'R&D'],
    'timesheets' => [
        ['timesheetUUID' => 't2', 'date' => '2026-11-02', 'hours' => 6, /* ... */],
        ['timesheetUUID' => 't1', 'date' => '2026-11-01', 'hours' => 8, /* ... */],
    ],
    'projects' => [
        ['projectUUID' => 'p1', 'name' => 'Apollo', /* ... */],
        ['projectUUID' => 'p2', 'name' => 'Gemini', /* ... */],
    ],
]
```

Each relation adds one column, named after its alias, to the selected columns. Without `DEFAULT_SELECT`, an entity selects all columns of its own table, `"employee".*`. Avoid a bare `*` together with relations: it also selects the internal column that carries the related rows out of each relation, so every row gets an additional key, named as listed under [Reserved names](#reserved-names), which must not be read. With more than one relation, these columns share a name, and f4php/db rejects the result with a `DuplicateColumnException` (`Duplicate result column name`), unless `DB_OVERWRITE_DUPLICATE_RESPONSE_COLUMNS` is enabled. Select the columns of the table, such as `"employee".*`, instead.

The entity that declares a relation is its **source**, the related entity is its **target**. The closure is called with the source statement whenever the relation is used, so a relation is built anew for every query, and can [depend on the source](#relations-that-depend-on-the-source). PHP does not allow arrow functions (`fn`) in constants, so use `static function` or a [first-class callable](#customizing-the-target).

The `DEFAULT_LIMIT` of the target, `100` unless redefined, limits **each** list of related rows. An employee with 150 timesheets therefore gets up to 100 of them, while a [`count()` relation](#aggregates) of the same timesheets returns 150. Which 100 depends on the ordering of the target, its `DEFAULT_ORDER` or `sortedBy()`; without one, PostgreSQL picks any. Lift or change the limit on the target, and sort it when the subset matters:

```php
'timesheets' => static function (): RelationInterface {
    return Many::of(Timesheets::fetch()->unlimited());   // all of them
},
'latestTimesheets' => static function (): RelationInterface {
    return Many::of(Timesheets::fetch()->sortedBy(['date' => 'desc'])->limitedTo(10));
},
```

### Values of related rows

Related rows are built by PostgreSQL as JSON and decoded by PHP, so some values have a different type or format than the same column fetched directly:

| Column type | Fetched directly | In related rows |
|---|---|---|
| `integer`, `bigint` | `int` | `int` |
| `numeric` | exact `string`, e.g. `'1234567890.123456789'` | `int` for an integer that fits PHP's integer range, such as `5`; otherwise `float`, which may be rounded: `5.0`, `1234567890.1234567`, and `9223372036854775808` on 64-bit PHP |
| `boolean` | `bool` | `bool` |
| `timestamp` | `'2026-11-01 10:00:00'` | `'2026-11-01T10:00:00'` |
| `timestamptz` | `'2026-11-01 10:00:00+02'` | `'2026-11-01T10:00:00+02:00'` |
| `bytea` | binary `string` | hexadecimal `string`, e.g. `'\x0102'` |
| `json`, `jsonb` | decoded value: `array`, scalar or `null` | decoded value: `array`, scalar or `null` |

When exact decimals matter in related rows, select the needed columns in the target and cast the decimal to text under the name that the code reads:

```php
'timesheets' => static function (): RelationInterface {
    return Many::of(Timesheets::fetch()->selecting(['timesheetUUID', 'date', '"amount"::text AS "amount"']));
},
// 'amount' => '1234567890.123456789'
```

### Join conditions

Without a condition, a relation follows the naming convention of the primary keys:

| Relation | Default condition | Typical meaning |
|---|---|---|
| `One::of(Related::class)` | `source.<target key> = target.<target key>` | the source "belongs to" the target |
| `Many::of(Related::class)` | `source.<source key> = target.<source key>` | the source "has many" targets |
| `One::of(Related::aggregate(...))`, `Value::of(...)` | `source.<source key> = target.<source key>` | a summary of the targets of the source |

With a composite primary key, the condition compares each of its columns, joined with `AND`: `source.employeeUUID = target.employeeUUID AND source.projectUUID = target.projectUUID`.

The second argument of `of()` changes the columns:

```php
// a column of the same name on both sides
'department' => static function (): RelationInterface {
    return One::of(Departments::class, 'departmentId');      // employee.departmentId = department.departmentId
},

// differently named columns: ['source column' => 'target column']
'manager' => static function (): RelationInterface {
    return One::of(Employees::class, ['managerUUID' => 'employeeUUID']);   // employee.managerUUID = manager.employeeUUID
},
'reports' => static function (): RelationInterface {
    return Many::of(Employees::class, ['employeeUUID' => 'managerUUID']);  // employee.employeeUUID = report.managerUUID
},
```

In the array form the key is always the column of the source and the value is the column of the target. As `manager` and `reports` show, the source and the target may be the same table. Several pairs compare several columns, joined with `AND`, e.g. for a composite foreign key:

```php
'assignment' => static function (): RelationInterface {
    return One::of(Assignments::class, ['employeeUUID' => 'employeeUUID', 'assignedProjectUUID' => 'projectUUID']);
},
```

With the common schema convention of an `id` primary key and `<table>_id` foreign keys, every relation names its columns:

```php
class Departments extends AbstractRelentity
{
    public const string TABLE_NAME = 'department';
    public const string PRIMARY_KEY = 'id';
    public const array RELATIONS = [
        'employees' => static function (): RelationInterface {
            return Many::of(Employees::class, ['id' => 'department_id']);   // department.id = employee.department_id
        },
    ];
}

class Employees extends AbstractRelentity
{
    public const string TABLE_NAME = 'employee';
    public const string PRIMARY_KEY = 'id';
    public const array RELATIONS = [
        'department' => static function (): RelationInterface {
            return One::of(Departments::class, ['department_id' => 'id']);  // employee.department_id = department.id
        },
        'projects' => static function (): RelationInterface {
            return ManyToMany::of(Projects::class)->via(
                'employee_project',
                ['id' => 'employee_id'],                                     // employee.id = employee_project.employee_id
                ['project_id' => 'id'],                                      // employee_project.project_id = project.id
            );
        },
    ];
}
```

A [`ConditionCollection`](#completely-custom-conditions) replaces the condition completely.

### Link tables

`via()` relates the source to the target through a link table, and works the same for every relation:

```php
// employee.employeeUUID = employee_project.employeeUUID AND employee_project.projectUUID = project.projectUUID
'projects' => static function (): RelationInterface {
    return ManyToMany::of(Projects::class)->via('employee_project');
},
```

With `via()`, the condition passed to `of()` is ignored: the second and the third arguments of `via()` are the conditions for each side of the link table, in the same forms as [above](#join-conditions). In each array, the key is the column of the side that is closer to the source:

```php
// employee.employeeUUID = employee_skill.employeeId AND employee_skill.skillId = skill.skillUUID
'skills' => static function (): RelationInterface {
    return ManyToMany::of(Skills::class)->via(
        'employee_skill',
        ['employeeUUID' => 'employeeId'],    // source => link table
        ['skillId' => 'skillUUID'],          // link table => target
    );
},
```

If the link table has columns of its own, pass an entity instead of a table name: its `DEFAULT_WHERE` and its `matching()` conditions then filter the links. The primary key of a link entity is not used by `via()`, which compares the keys of the source and of the target, so it may be a [composite key](#quick-start) of both.

```php
'verifiedSkills' => static function (): RelationInterface {
    return ManyToMany::of(Skills::class)->via(
        EmployeeSkills::fetch()->matching(['verified' => true]),
        ['employeeUUID' => 'employeeId'],
        ['skillId' => 'skillUUID'],
    );
},
```

A link table name may carry an alias, e.g. `via('employee_project ep')`: the generated conditions then refer to the link table as `"ep"`, and so must a [custom condition](#completely-custom-conditions) of `via()`.

A link table is used in an `EXISTS` condition, not joined, so duplicate links never duplicate the related rows. With `One`, it returns the first linked row according to the ordering of the target:

```php
'latestProject' => static function (): RelationInterface {
    return One::of(Projects::fetch()->sortedBy(['startedAt' => 'desc']))->via('employee_project');
},
```

### Customizing the target

`of()` accepts an entity class, or a statement started with `fetch()`, which can be shaped by the same methods as any other query. A statement started with `aggregate()` or `count()` is described in [Aggregates](#aggregates).

```php
class Timesheets extends AbstractRelentity
{
    public const string TABLE_NAME = 'timesheet';
    public const string PRIMARY_KEY = 'timesheetUUID';
    public const array DEFAULT_ORDER = ['date' => 'desc'];

    public static function approved(): static
    {
        return static::fetch()->matching(['approved' => true]);
    }
}

class Employees extends AbstractRelentity
{
    // ...
    public const array RELATIONS = [
        // filtered, sorted by DEFAULT_ORDER of Timesheets, and limited
        'recentTimesheets' => static function (): RelationInterface {
            return Many::of(Timesheets::approved()->limitedTo(5));
        },
    ];
}
```

A relation can also be a first-class callable to a static method, which is convenient when the same relation is declared by several entities:

```php
class Timesheets extends AbstractRelentity
{
    // ...
    public static function ofEmployee(): RelationInterface
    {
        return Many::of(static::approved(), 'employeeUUID');
    }
}

class Employees extends AbstractRelentity
{
    // ...
    public const array RELATIONS = [
        'approvedTimesheets' => Timesheets::ofEmployee(...),
    ];
}
```

With a `fetch()` target, `One` returns the first row according to the ordering of the target. A target can have relations of its own, see [Relations of related rows](#relations-of-related-rows).

### Aggregates

`aggregate()` starts a statement of aggregate expressions, in the same forms as `fetch()` accepts columns. Give every expression its own output name with `AS`: unnamed expressions get names from PostgreSQL, such as `sum` for every `sum()`, and in a relation only the last value of a repeated name survives. `count()` is a shorthand for `aggregate('COUNT(*) AS "count"')`.

Of the entity defaults, only `DEFAULT_WHERE`, extended by `matching()`, and `DEFAULT_ADAPTER` apply. `DEFAULT_SELECT`, `DEFAULT_ORDER`, `DEFAULT_LIMIT`, `DEFAULT_RELATIONS` and `DEFAULT_CONCEALING` do not, and `selecting()`, `with()`, `without()`, `joinedWith()`, `concealing()` and `revealing()` throw an `InvalidArgumentException`. So do `sortedBy()`, `limitedTo()` and `skipping()`, until the aggregate is [grouped](#grouped-aggregates). Aggregate values are never concealed, so an aggregate over a concealed column returns its result.

```php
// with a numeric "hours" column, the sum is an exact string
Timesheets::aggregate(['sum("hours") AS "hours"', 'max("date") AS "lastDate"'])->matching(['approved' => true])->asRow();
// ['hours' => '412.5', 'lastDate' => '2026-11-20']
```

As the target of a relation, an aggregate summarizes the rows that belong to the source, so by default it uses the condition of `Many`, `source.<source key> = target.<source key>`. `One` returns all of its values as a row, and `Value` returns the single value of a target with exactly one column. Both require the target to return at most one row:

```php
use F4\Relentity\Relation\{One, RelationInterface, Value};

class Employees extends AbstractRelentity
{
    // ...
    public const array RELATIONS = [
        // ['hours' => 412.5, 'lastDate' => '2026-11-20'], through JSON
        'timesheetTotals' => static function (): RelationInterface {
            return One::of(Timesheets::aggregate(['sum("hours") AS "hours"', 'max("date") AS "lastDate"']));
        },
        // 61
        'timesheetCount' => static function (): RelationInterface {
            return Value::of(Timesheets::count());
        },
        // through a link table
        'projectCount' => static function (): RelationInterface {
            return Value::of(Projects::count())->via('employee_project');
        },
        'projectTotals' => static function (): RelationInterface {
            return One::of(Projects::aggregate(['sum("budget") AS "budget"']))->via('employee_project');
        },
    ];
}
```

An ordinary aggregate, without `GROUP BY`, returns one row even without matching rows: `count()` is `0`, while `sum()`, `max()` and most other aggregates are `null`, so use e.g. `COALESCE(sum("hours"), 0)` when a number is expected. A target that returns no rows at all makes `One` and `Value` `null`.

`One` and `Value` place an aggregate target in a scalar subquery, so a relation never duplicates the rows of the source. PostgreSQL throws instead (`more than one row returned by a subquery used as an expression`) for a target that returns several rows, such as one with a window function or `unnest()`. For `Value`, it also throws for a target with more than one column (`subquery must return only one column`).

`Value` keeps the column type, so a `numeric` sum is an exact string, as when fetched directly. `One` returns its row through JSON, with the types of [related rows](#values-of-related-rows). `Value` supports `aggregate()` targets only, and `Many` supports `fetch()` targets, and `aggregate()` targets, which are useful when [grouped](#grouped-aggregates).

### Grouped aggregates

`groupedBy()` groups the rows of an aggregate by columns, or by expressions given as a `Fragment`, which replace those of earlier calls. Only then can `sortedBy()`, `limitedTo()` and `skipping()` be used, on the groups; `DEFAULT_ORDER` and `DEFAULT_LIMIT` still do not apply, so a grouped aggregate returns all groups in no particular order unless told otherwise. Select the grouped columns in `aggregate()` to see them in the result:

```php
Timesheets::aggregate(['"employeeUUID"', 'sum("hours") AS "hours"'])
    ->matching(['approved' => true])
    ->groupedBy('employeeUUID')
    ->sortedBy(['hours' => 'desc'])
    ->limitedTo(10)
    ->asTable();
// SELECT "employeeUUID", sum("hours") AS "hours" FROM "timesheet" WHERE "approved" = TRUE
//   GROUP BY ("employeeUUID") ORDER BY "hours" DESC LIMIT 10
```

As the target of `Many`, a grouped aggregate returns a list of group rows, in the order of the target. `One` and `Value` accept a grouped target when it returns at most one row, e.g. limited to the top group:

```php
class Employees extends AbstractRelentity
{
    // ...
    public const array RELATIONS = [
        // [['projectUUID' => 'p1', 'hours' => 11], ['projectUUID' => 'p2', 'hours' => 6.5]]
        'hoursPerProject' => static function (): RelationInterface {
            return Many::of(Timesheets::aggregate(['"projectUUID"', 'sum("hours") AS "hours"'])
                ->groupedBy('projectUUID')
                ->sortedBy(['hours' => 'desc']));
        },
        // ['projectUUID' => 'p1', 'hours' => 11]
        'topProject' => static function (): RelationInterface {
            return One::of(Timesheets::aggregate(['"projectUUID"', 'sum("hours") AS "hours"'])
                ->groupedBy('projectUUID')
                ->sortedBy(['hours' => 'desc'])
                ->limitedTo(1));
        },
    ];
}
```

An expression is passed as a `Fragment`, rendered by the adapter of the query like the `Fragment`s of `matching()` and `sortedBy()`. To group by an expression that is also selected, name it in `aggregate()` and group by that name: PostgreSQL matches a grouped expression to a selected one only when both are written identically, and the parameters of the two are separate placeholders, `$1` and `$2`, which it does not consider identical:

```php
Timesheets::aggregate([new Fragment('date_trunc({#}, "date") AS "month"', ['month']), 'sum("hours") AS "hours"'])
    ->groupedBy('month')                                          // GROUP BY ("month"), the selected expression
    ->asTable();

Timesheets::aggregate(['count(*) AS "days"'])
    ->groupedBy(new Fragment('"hours" > {#}', [8]))               // GROUP BY ("hours" > $1), not selected
    ->asTable();
```

A source without related rows has no groups, so `hoursPerProject` and `topProject` are `null`, unlike an ungrouped aggregate, which always returns a row. `Many` of an ungrouped aggregate returns a list with that single row, e.g. `[['count' => 7]]`; use `One` or `Value` for it instead. Without a limit, a grouped target of `One` or `Value` fails as soon as a source has more than one group.

### Choosing relations per query

Relations are included with `with()`, in addition to those listed in `DEFAULT_RELATIONS`, and excluded with `without()`:

```php
class Employees extends AbstractRelentity
{
    // ...
    public const array DEFAULT_RELATIONS = ['department'];
}

Employees::fetch()->asTable();                                   // with department
Employees::fetch()->with('timesheets', 'projects')->asTable();   // with department, timesheets and projects
Employees::fetch()->without('department')->asTable();            // without any relations
```

`with()` also accepts an array. Its plain values name declared relations, like separate string arguments, and its `'alias' => closure` pairs define a relation for a single query: a declared alias is replaced, a new alias is added. Arrow functions are allowed here:

```php
// replace the declared timesheets relation for this query only
Employees::fetch()->with(['timesheets' => fn() => Many::of(Timesheets::approved())]);

// include a declared relation and add one that is not declared in RELATIONS
Employees::fetch()->with([
    'projects',
    'timesheetsSince' => fn() => Many::of(Timesheets::fetch()->matching(['"date" >= {#}' => $since])),
]);
```

Entries apply in order, so a later entry for the same alias wins, as with separate arguments.

The closure also receives the source statement, see [Relations that depend on the source](#relations-that-depend-on-the-source).

### Relations that depend on the source

Every relation closure, declared in `RELATIONS` or passed to `with()`, receives the source statement as its argument. The target can therefore use public properties and methods of the source, such as a period chosen for the query:

```php
class Employees extends AbstractRelentity
{
    // ...
    public private(set) ?string $from = null;
    public private(set) ?string $to = null;

    public const array RELATIONS = [
        'timesheets' => static function (Employees $employees): RelationInterface {
            $timesheets = Timesheets::fetch();
            if ($employees->from !== null && $employees->to !== null) {
                $timesheets->matching(
                    ['"date" >= {#}::date' => $employees->from],
                    ['"date" <= {#}::date' => $employees->to],
                );
            }
            return Many::of($timesheets);
        },
    ];

    public function inPeriod(string $from, string $to): static
    {
        $this->from = $from;
        $this->to = $to;
        return $this;
    }
}

Employees::fetch()->with('timesheets')->inPeriod('2026-11-01', '2026-11-30')->asTable();
// each employee with their timesheets of November only
```

The closure is called when the statement is built, by `asQuery()` or by the method that executes it, so the order of `with()` and `inPeriod()` does not matter, and a [cloned](#quick-start) statement keeps the property. Relations of a target statement, such as `Many::of(Employees::fetch()->with('timesheets'))`, receive that target statement, or a copy of it with the same properties, as their source. Their closures may be called more than once while a statement is built, so they should only read the source, not change it.

The source statement is the same for all rows, so values taken from it apply to every row alike. To compare with the columns of each source row, use [`Source::column()`](#completely-custom-conditions) in a condition instead.

### Relations of related rows

`DEFAULT_RELATIONS` apply to every statement started with `fetch()`, including a target started with `fetch()`, but not to a target given as a class. A relation such as `One::of(Employees::class)` therefore returns related rows without the default relations of that class, so a relation to the entity's own table can be listed in `DEFAULT_RELATIONS`:

```php
class Employees extends AbstractRelentity
{
    // ...
    public const array DEFAULT_RELATIONS = ['manager'];
    public const array RELATIONS = [
        'manager' => static function (): RelationInterface {
            return One::of(Employees::class, ['managerUUID' => 'employeeUUID']);
        },
    ];
}

Employees::fetch()->asTable();   // each employee with their manager, the manager without a manager of their own
```

To include relations in related rows, start the target with `fetch()`: it then has its default relations, and any relations added with `with()`:

```php
'projectsWithClients' => static function (): RelationInterface {
    return ManyToMany::of(Projects::fetch()->with('client'))->via('employee_project');
},
```

Such targets are built as declared, so planning them is up to you: a target started with `fetch()` whose default relations lead back to the same relation recurses until PHP runs out of stack. Exclude the relation on the target to stop it, e.g. `One::of(Employees::fetch()->without('manager'), ...)`.

### Completely custom conditions

`Source::column()` refers to a column of the current row of the source, in any condition of a relation, and in the selected columns, the ordering and the grouping of its target. It is a `Fragment`, so it is passed through a `{#::#}` placeholder, not `{#}`, which binds a value:

```php
use F4\Relentity\Relation\Source;

['"timesheet"."date" >= {#::#}' => Source::column('hiredAt')]   // "timesheet"."date" >= <the hiredAt of the source row>
```

The row contains **all** columns of the source table, not only those that are selected. Columns of tables added with [`joinedWith()`](#joining-tables) are not part of it, and are referred to by their table name. The target is referred to by its table name, and so is a link table in the conditions of `via()`.

A rule that only adds to the default condition belongs to the target, whose `matching()` accepts `Source::column()` as well. The default condition still relates the rows:

```php
// timesheets of the employee, from the hiring date on
'timesheetsSinceHiring' => static function (): RelationInterface {
    return Many::of(Timesheets::fetch()->matching([
        '"timesheet"."date" >= {#::#}' => Source::column('hiredAt'),
    ]));
},
// timesheet.date >= employee.hiredAt, in addition to the default employee.employeeUUID = timesheet.employeeUUID
```

The selected columns, the ordering and the grouping of the target accept it the same way, e.g. to add a value of the source to each related row, to sort related rows by their distance from it, or to group them by weeks since hiring with `groupedBy(new Fragment('("timesheet"."date" - {#::#}) / 7', [Source::column('hiredAt')]))`:

```php
use F4\DB\{Fragment, SelectExpressionCollection};

// each timesheet with the name of its employee, the ones closest to the hiring date first
'timesheetsFromHiring' => static function (): RelationInterface {
    return Many::of(Timesheets::fetch()
        ->selecting('timesheet.*', new SelectExpressionCollection(
            new Fragment('{#::#} AS "employeeName"', [Source::column('name')]),
        ))
        ->sortedBy(['abs("timesheet"."date" - {#::#})' => Source::column('hiredAt')]));
},
```

A selected value of the source repeats in every related row, so it is usually better read from the source row itself; ordering by it is the more common use.

A `ConditionCollection` replaces the generated condition completely, as the condition of a relation or as either condition of `via()`, and may contain any SQL that is valid in a `WHERE` clause. Qualify every column, with `Source::column()` or a table name: an unqualified column may bind to the target, or, in the conditions of `via()`, to the link table.

```php
use F4\DB\{ConditionCollection, Fragment};

class Employees extends AbstractRelentity
{
    // ...
    public const array RELATIONS = [
        // timesheets within the employment period only
        'contractTimesheets' => static function (): RelationInterface {
            return Many::of(Timesheets::class, ConditionCollection::of(
                ['"timesheet"."employeeUUID" = {#::#}' => Source::column('employeeUUID')],
                new Fragment('"timesheet"."date" BETWEEN {#::#} AND COALESCE({#::#}, CURRENT_DATE)', [
                    Source::column('hiredAt'),
                    Source::column('leftAt'),
                ]),
            ));
        },
        // other employees of the same department, which is the same table as the source
        'colleagues' => static function (): RelationInterface {
            return Many::of(Employees::class, ConditionCollection::of(
                ['"employee"."departmentUUID" = {#::#}' => Source::column('departmentUUID')],
                ['"employee"."employeeUUID" <> {#::#}' => Source::column('employeeUUID')],
            ));
        },
    ];
}
```

The source and the target of `colleagues` are the same table: `Source::column()` refers to the source row, and `"employee"` to the target rows. It renders the alias of the source row, escaped by the adapter of the query, so the alias never needs to be spelled out.

A filter on the target alone needs neither, and is passed to `with()` for a single query. Values go into placeholders, so they are bound as parameters when the statement is executed:

```php
Employees::fetch()->with([
    'longDays' => fn() => Many::of(Timesheets::fetch()->matching(['"timesheet"."hours" >= {#}' => $minimumHours])),
]);
```

A statement that uses `Source::column()` is meant to be the target of a relation. Executed on its own, it has no source row, and PostgreSQL rejects it with "missing FROM-clause entry".

### Internal names of relations

A relation is compiled into SQL that uses a few internal names: the alias of the source row, the alias of the wrapper around the target query, and the column that carries the related rows out of the join. Their values are listed under [Reserved names](#reserved-names), so that tables avoid them, but code should not spell them out: refer to them through the methods below, which keep working if a release changes the values. Refer to them the same way as to a column of the source, through a `{#::#}` placeholder:

| Method | Refers to |
|---|---|
| `Source::column('employeeUUID')` | a column of the source row |
| `Source::alias()` | the source row itself, e.g. `to_jsonb({#::#}.*)` for the whole row, or `AS {#::#}` in the generated SQL |
| `Target::rows('timesheetCount')` | the result of a relation, as the source selects it: available in the `matching()` and `sortedBy()` of the source |
| `Target::rows()` | the same column inside the join, unqualified, as in the generated SQL |
| `Target::alias()` | the internal wrapper of the target query, as in `to_jsonb({#::#}.*)` in the generated SQL; see below |

Refer to a single column of the source with `Source::column()`, not with `Source::alias()` followed by a column name.

`Target::alias()` names a wrapper that Relentity creates around the target query of `One` and `Many`, a joined subquery, or, for `One` of an `aggregate()`, a scalar subquery. `Value` places its target in the join as is, without a wrapper, so its SQL does not contain `Target::alias()`. The wrapper exists only in the generated SQL, so the method is useful for reproducing it, e.g. in [tests](#testing-the-sql-of-relations).

#### Filtering and sorting by a relation

`Target::rows()` with the alias of a relation refers to the result of that relation in the query of the source, so the source can filter and sort its rows by it. The relation must be included, by `with()` or `DEFAULT_RELATIONS`, or PostgreSQL rejects the query with "missing FROM-clause entry":

```php
use F4\DB\{ConditionCollection, Fragment, OrderCollection};
use F4\Relentity\Relation\Target;

// employees with at least $minimum timesheets, the busiest first
Employees::fetch()
    ->with('timesheetCount')
    ->matching(ConditionCollection::of(new Fragment('{#::#} >= {#}', [Target::rows('timesheetCount'), $minimum])))
    ->sortedBy(new OrderCollection(new Fragment('{#::#} DESC', [Target::rows('timesheetCount')])), ['name' => 'asc']);

// employees without timesheets
Employees::fetch()->with('timesheets')->matching(['{#::#} IS NULL' => Target::rows('timesheets')]);
```

The value is the one the relation returns before PHP decodes it: a `Value` keeps the column type of its aggregate, while `One` and `Many` are `jsonb`, so a value inside them is read with the JSON operators of PostgreSQL, e.g. `({#::#}->>'hours')::numeric`. `Many` is `null`, not an empty list, without related rows.

#### The whole source row

`Source::alias()` refers to the source row as a whole, e.g. to add it to each related row as JSON:

```php
use F4\DB\{Fragment, SelectExpressionCollection};
use F4\Relentity\Relation\Source;

'timesheetsWithEmployee' => static function (): RelationInterface {
    return Many::of(Timesheets::fetch()->selecting('timesheet.*', new SelectExpressionCollection(
        new Fragment('to_jsonb({#::#}.*) AS "employee"', [Source::alias()]),
    )));
},
```

The row contains **every** column of the source table, including those that the source conceals, which is a value of the related row, not a column of the source, so `DEFAULT_CONCEALING` of the source does not remove it. Conceal it with a path into the related rows, e.g. `concealing('$.timesheetsWithEmployee.employee.passwordHash')`, or build the value from the columns that are needed, e.g. `jsonb_build_object('name', {#::#})` with `Source::column('name')`.

#### Testing the SQL of relations

A unit test that asserts the complete SQL of a relation writes the internal names with the same methods. Build the expected SQL as a `Fragment`, and render it with `getPreparedStatement()`, which substitutes the placeholders, escaped by the adapter, just like the query itself:

```php
use F4\DB\Fragment;
use F4\Relentity\Relation\{Source, Target};

// Timesheets declares 'employee' => One::of(Employees::class), and neither entity has other defaults
public function testEmployeeOfATimesheet(): void
{
    $expected = new Fragment(
        'SELECT "timesheet".*, {#::#} AS "employee" FROM "timesheet" '
        . 'LEFT JOIN LATERAL (SELECT to_jsonb({#::#}.*) AS {#::#} FROM (SELECT "timesheet".*) AS {#::#} '
        . 'CROSS JOIN LATERAL (SELECT "employee".* FROM "employee" WHERE ({#::#} = "employee"."employeeUUID") LIMIT 1) AS {#::#}) '
        . 'AS "employee" ON true LIMIT 100',
        [Target::rows('employee'), Target::alias(), Target::rows(), Source::alias(), Source::column('employeeUUID'), Target::alias()],
    );

    $this->assertSame(
        $expected->getPreparedStatement()->query,
        Timesheets::fetch()->with('employee')->asQuery()->getPreparedStatement()->query,
    );
}
```

The rest of the SQL, such as `LEFT JOIN LATERAL` and `to_jsonb()`, is ordinary generated SQL: a release that changes it lists the change. A small helper per kind of relation, e.g. `one($alias, $sourceTable, $targetQuery)`, keeps such tests short. A `Fragment` renders without parameters only when it has no `{#}` placeholders, so write the expected values of a parameterized query as `$1`, `$2`, as the prepared statement does.

## Adding or changing a row

`changeIfExists()` turns `add()` into an upsert: a row whose key already exists changes the existing row instead of failing. It renders PostgreSQL's `ON CONFLICT ... DO UPDATE`, so the key must be covered by a unique index or constraint:

```php
public function changeIfExists(string|array|null $key = null, ?array $changes = null, ?string $indexPredicate = null): static
```

By default, the key is the primary key, and every other inserted column is changed to its inserted value:

```php
Employees::add(['employeeUUID' => $uuid, 'name' => 'Eve', 'email' => 'eve@example.com'])->changeIfExists()->asRow();
// INSERT INTO "employee" ("employeeUUID", "name", "email") VALUES ($1, $2, $3)
// ON CONFLICT ("employeeUUID") DO UPDATE SET "name" = EXCLUDED."name", "email" = EXCLUDED."email" RETURNING *
```

`$key` names other unique columns, one or a list. The primary key is still left unchanged, since it identifies the existing row:

```php
Employees::add(['employeeUUID' => $uuid, 'name' => 'Eve', 'email' => 'eve@example.com'])->changeIfExists('email')->asRow();
// ... ON CONFLICT ("email") DO UPDATE SET "name" = EXCLUDED."name" RETURNING *
```

`$changes` replaces the default changes, in the same forms as `change()` accepts. `EXCLUDED` refers to the row proposed for insertion, and the table name to the existing row:

```php
Employees::add(['email' => $email, 'name' => $name])->changeIfExists('email', [
    '"name" = EXCLUDED."name"',
    '"visits" = "employee"."visits" + 1',
])->asRow();
```

`$indexPredicate` selects a partial unique index, such as `CREATE UNIQUE INDEX ... ON employee (email) WHERE NOT deleted`. It is SQL without parameters, rendered as is, and must match the predicate of the index, or PostgreSQL finds no index for the key:

```php
Employees::add(['email' => $email, 'name' => $name])->changeIfExists('email', indexPredicate: 'NOT "deleted"')->asRow();
// ... ON CONFLICT ("email") WHERE NOT "deleted" DO UPDATE SET "name" = EXCLUDED."name" RETURNING *
```

`RETURNING` returns the inserted and the changed rows alike, and concealment applies as for `add()`. Like `add()`, the statement ignores `DEFAULT_WHERE` and `matching()`, so an existing row is changed even when `DEFAULT_WHERE` hides it from `fetch()` and `change()`, e.g. a row marked as deleted.

Every key column must be among the inserted columns, `$changes` must not be empty, and when `$changes` is `null` there must be inserted columns other than the key and the primary key; `changeIfExists()` throws an `InvalidArgumentException` otherwise. With several rows, `add([[...], [...]])`, the default changes are taken from the columns of the first row, and PostgreSQL rejects the statement when two of its rows have the same key.

### Skipping existing rows

`ignoreIfExists()` inserts only the rows whose key does not exist yet, and leaves the existing rows as they are. It renders `ON CONFLICT ... DO NOTHING`, and takes the same `$key` and `$indexPredicate` as `changeIfExists()`:

```php
public function ignoreIfExists(string|array|null $key = null, ?string $indexPredicate = null): static
```

It suits link tables, whose rows consist of the key alone, so there is nothing to change:

```php
Assignments::add(['employeeUUID' => $employee, 'projectUUID' => $project])->ignoreIfExists()->asRow();
// INSERT INTO "employee_project" ("employeeUUID", "projectUUID") VALUES ($1, $2)
// ON CONFLICT ("employeeUUID", "projectUUID") DO NOTHING RETURNING *
```

`RETURNING` returns only the inserted rows, so `asRow()` returns `null` when the row already exists, and `asTable()` returns fewer rows than were added. Unlike `changeIfExists()`, several rows with the same key in one statement are accepted, and only the first of them is inserted. As with `changeIfExists()`, every key column must be among the inserted columns, or it throws an `InvalidArgumentException`. The last call of `changeIfExists()` or `ignoreIfExists()` wins.

## Joining tables

Relations add data to each row without filtering the rows. To filter the rows of an entity by another table, join it with `joinedWith()`, which is supported by `fetch()` only. A string condition is a column of the same name in both tables (`USING`), anything else is an `ON` condition:

```php
// employees assigned to a project
Employees::fetch()
    ->joinedWith('employee_project', 'employeeUUID')
    ->matching(['employee_project.projectUUID' => $projectUUID]);
// SELECT ... FROM "employee" JOIN "employee_project" USING ("employeeUUID")
//   WHERE "deleted" = FALSE AND "employee_project"."projectUUID" = '...' ...

// employees of a department, by its name
Employees::fetch()
    ->selecting('employee.*')
    ->joinedWith('department', [new Fragment('"department"."departmentUUID" = "employee"."departmentUUID"')])
    ->matching(['department.name' => 'R&D']);
```

For methods that require a condition, `null`, an empty array, or an empty string counts as missing and throws `InvalidArgumentException`. Methods that take no condition accept those values:

| Methods | Condition |
|---|---|
| `join`, `innerJoin`, `leftJoin`, `leftOuterJoin`, `rightJoin`, `rightOuterJoin`, `fullOuterJoin`, `joinLateral`, `innerJoinLateral`, `leftJoinLateral` | required |
| `crossJoin`, `crossJoinLateral`, `naturalJoin`, `naturalLeftOuterJoin`, `naturalRightOuterJoin` | not allowed |

An empty `ConditionCollection` is not detected, and produces a join without `ON` or `USING`. Pass the method by name when there is no condition:

```php
Employees::fetch()->joinedWith('employee_project', method: 'naturalJoin');
// SELECT ... FROM "employee" NATURAL JOIN "employee_project" ...
```

A natural join uses every column that both tables have in common, so it silently changes when a column is added to either table. Prefer an explicit condition.

The lateral methods join a subquery, which can refer to the columns of the entity. Pass it with its alias as the key:

```php
// employees with at least one timesheet, with the date of the latest one
Employees::fetch()
    ->selecting('employee.*', 'latest.date')
    ->joinedWith([
        'latest' => DB::select('date')
            ->from('timesheet')
            ->where([new Fragment('"timesheet"."employeeUUID" = "employee"."employeeUUID"')])
            ->order(['date' => 'desc'])
            ->limit(1),
    ], method: 'crossJoinLateral');
// SELECT employee.*, "latest"."date" FROM "employee" CROSS JOIN LATERAL (
//   SELECT "date" FROM "timesheet" WHERE "timesheet"."employeeUUID" = "employee"."employeeUUID" ORDER BY "date" DESC LIMIT 1
// ) AS "latest" ...
```

`crossJoinLateral` drops the employees for whom the subquery returns no row. To keep them, use `leftJoinLateral`, which requires a condition: `[new Fragment('true')]` joins every row, as `ON true`.

Joined tables share the namespace of the query, so a column that exists in several tables must be qualified, in `selecting()`, `matching()` and `sortedBy()` as well as in `DEFAULT_SELECT` and `DEFAULT_WHERE`. That is why the second example selects `employee.*`: both tables have a `name` column. Joined rows multiply the rows of the entity when they are not unique for each of them.

## Concealing columns

`DEFAULT_CONCEALING` lists keys that are removed from every result row, `concealing()` removes more keys, and `revealing()` restores keys that are concealed by default. A key is either a column name, or a path into a JSON value such as `$.settings.secret`.

```php
class Employees extends AbstractRelentity
{
    // ...
    public const array DEFAULT_CONCEALING = ['passwordHash'];
}

Employees::fetch()->asTable();                              // without passwordHash
Employees::fetch()->revealing('passwordHash')->asTable();   // with passwordHash
Employees::fetch()->concealing('email')->asTable();         // without passwordHash and email
```

Each of the following overrides the ones before it, whatever the order of the calls: `DEFAULT_CONCEALING`, `revealing()`, `concealing()`. So `revealing()` undoes a default, and `concealing()` always wins.

Concealment applies to the rows returned by `fetch()`, and to the rows returned by `add()`, `change()` and `remove()` through `RETURNING`. It does not apply to `aggregate()` and `count()`, which reject `concealing()` and `revealing()`.

### Concealing related rows

The concealment of an entity applies wherever it returns rows through `fetch()`, including the related rows of relations at any depth. It does not apply to aggregate values:

```php
Employees::fetch()->with('manager', 'reports')->asTable();
// passwordHash is removed from each employee, from their manager, and from each of their reports
```

The source of a relation can override the concealment of the related rows for a single query, using paths that start with the relation alias:

```php
Employees::fetch()
    ->with('manager', 'reports')
    ->revealing('$.manager.passwordHash')     // revealed for the manager only
    ->concealing('$.reports.email');          // concealed for each of the reports
```

A path into a list of related rows, such as `$.reports.email`, applies to each of them. The same paths conceal a value of a `One` aggregate relation, e.g. `concealing('$.timesheetTotals.hours')`, since the aggregate itself is never concealed. Relations declared with a customized target follow that target, so `Many::of(Employees::fetch()->revealing('passwordHash'))` returns related rows with `passwordHash`.

`getConcealedColumns()` returns the resolved configuration, relation paths included, which is applied when a `fetch()` or a write statement is executed. It is empty for `aggregate()`:

```php
Employees::fetch()->with('manager', 'reports')->getConcealedColumns();
// ['passwordHash', '$.manager.passwordHash', '$.reports.passwordHash']
```

### How concealment works

Concealed keys are removed by f4php/db from the results of executed `fetch()` statements, and from the `RETURNING` rows of executed writes, before any hook observes the result. Concealed values are therefore still selected and transferred from the database, but they never reach the code that receives the result.

This includes statements executed in a `DBTransaction`, where each statement keeps its own concealment. All statements of a transaction run through the adapter of the transaction, not through the `DEFAULT_ADAPTER` of their entities:

```php
use F4\DBTransaction;

[$changed] = DBTransaction::add(
    Employees::change(['enabled' => false])->matching(['employeeUUID' => $uuid])->asQuery(),
)->commit();
// $changed holds the RETURNING rows, without passwordHash
```

With `DB_STRICT_CONCEAL` enabled, a concealed key that is missing from a row that should contain it throws a `ConcealedColumnNotFoundException`, so a misspelled key is reported instead of silently exposing the column. Related rows that are `null`, and empty lists of related rows, are skipped.

Only a statement that returns full rows is checked: a `fetch()` of every column, with full rows of every related `fetch()` target at any depth, or a write with the default `RETURNING *`. A statement that returns only some of the columns, with `fetch($columns)`, `selecting()`, `DEFAULT_SELECT`, the `$columns` of `asQuery()`, a custom `RETURNING`, or a related target narrowed in one of these ways, conceals the keys it returns and skips the ones it does not, so it does not need to reveal them:

```php
Employees::fetch()->selecting(['employeeUUID', 'name'])->asTable();   // no passwordHash to conceal, no exception
```

A misspelled key is therefore reported by any statement of full rows, such as a plain `fetch()` in a test, and not by narrowed ones. `allowsStrictConcealment()` tells which kind a statement is, without the arguments of `asQuery()`, which it cannot see. With `DB_STRICT_CONCEAL` disabled, no statement throws.

For `add()`, `change()` and `remove()`, the exception is thrown after the statement is executed. Outside of a transaction, the change is then already saved, and only its result is lost. In a `DBTransaction`, the exception rolls the whole transaction back:

```php
// the misspelled key is not in the RETURNING row: the row is updated, then the exception is thrown
Employees::change(['enabled' => false])->matching(['employeeUUID' => $uuid])->concealing('passwrdHash')->asRow();
```

Concealed keys are removed before `asValue()` picks its value, so pass it a column name rather than an index: with an index, the position of every column after a concealed one shifts by one.

## Choosing an adapter

Every statement runs through an f4php/db adapter, which connects to the database, quotes identifiers and executes the statement. By default it is the `DB_ADAPTER_CLASS` of `F4\Config`. An entity can name another class in `DEFAULT_ADAPTER`, which is then instantiated without arguments for every statement of that entity:

```php
class AuditLog extends AbstractRelentity
{
    public const string TABLE_NAME = 'audit_log';
    public const string PRIMARY_KEY = 'auditLogUUID';
    public const ?string DEFAULT_ADAPTER = AuditDatabaseAdapter::class;
}
```

To run a single statement through a specific adapter instance, such as one with its own connection string, call `useAdapter()` on the query builder returned by `asQuery()`, and execute the statement there:

```php
use F4\DB\Adapter\PostgresqlAdapter;

$replica = new PostgresqlAdapter('host=replica.internal dbname=application user=reporting');

Employees::fetch()->with('department')->asQuery()->useAdapter($replica)->asTable();
```

The adapter given to `useAdapter()` replaces the `DEFAULT_ADAPTER` of the entity for the whole statement, relation subqueries included, and the concealment of the statement still applies. Relentity itself has no `useAdapter()`: the adapter is chosen after `asQuery()`, so the statement is executed with the methods of the query builder, `asTable()`, `asRow()`, `asValue()` or `commit()`.

A `DBTransaction` runs every statement added to it through the adapter of the transaction, whatever `DEFAULT_ADAPTER` or `useAdapter()` chose, see [How concealment works](#how-concealment-works).

## Supported API

The methods documented here are the only supported and guaranteed contract of Relentity: the methods that start, shape and end a statement, the relations with `via()`, `Source` and `Target`, and the methods that describe a statement, such as `getTableName()` and `getPrimaryKey()`.

The methods of `RelentityInterface` are `final` in `AbstractRelentity`, so an entity cannot override them. A helper method of an entity, such as `enabled()` under [Entity defaults](#entity-defaults), needs a name of its own; one that redeclares a method of the interface, such as `count()` or `with()`, stops the class from loading. To change what a statement does by default, use the `DEFAULT_` constants instead.

Constants are not part of that contract, apart from those that an entity declares to configure itself: `TABLE_NAME`, `PRIMARY_KEY`, `RELATIONS` and the `DEFAULT_` constants. Those that have a method, `TABLE_NAME` and `PRIMARY_KEY`, are better read through it, e.g. `$entity->getPrimaryKey()` rather than `Employees::PRIMARY_KEY`, since the methods are the supported accessors. The other public constants of Relentity's classes are implementation details. Their names, values and visibility are ephemeral, and may change in any release without notice, so code that reads them, or spells their values out in SQL, can break on any update. Use the documented methods instead, e.g. `Source::column()` to refer to the source row, and [`Source` and `Target`](#internal-names-of-relations) to refer to the internal names of relations, whose values are documented only so that tables can [avoid them](#reserved-names).

What a method documents about its result is part of the contract, even when a constant also describes it: the `count` column returned by `count()` is guaranteed, while the constant that holds its name is not.

## Limitations

Relations refer to tables by their names, so a few combinations of names produce invalid or wrong SQL:

- **Schema-qualified table names** are not supported: `TABLE_NAME = 'hr.employee'` is quoted as a single name. Select the schema with `DB_SCHEMA` of `F4\Config` instead.
- **A relation alias** must differ from the table name of the entity, from tables added with `joinedWith()`, and from the selected columns. Otherwise PostgreSQL rejects the query (`table name "employee" specified more than once`), or f4php/db rejects the result (`Duplicate result column name`).
- **A link table** of `via()` must differ from the table of the target. A table that links its own rows, such as a `node` table with a `parentId` column, is related with a plain condition, e.g. `Many::of(Nodes::class, ['nodeId' => 'parentId'])`.
- **[Reserved names](#reserved-names)** must not be used for tables that take part in relations, see below.

### Reserved names

Relentity reserves these names for the SQL it generates for relations:

| Name | Used for | Method |
|---|---|---|
| `___source___` | the alias of the current source row | `Source::alias()` |
| `___subquery___` | the alias of the wrapper of the target query | `Target::alias()` |
| `___relation_rows___` | the column that carries the related rows out of a relation | `Target::rows()` |

**Do not give these names to tables, or to aliases of tables, that take part in relations.** A real table with a reserved name does not work as expected: inside a relation, a table named like the source row shadows it, so the conditions of the relation compare the table with itself and silently return wrong rows.

Relentity rejects the plain names it knows before any SQL is generated: a relation whose target table, or link table of `via()`, has a reserved name throws an `InvalidArgumentException` that names the relation, the name and its role, e.g.:

```
Relation projects cannot use ___source___ as its link table name. That name shadows the internal alias for the current source row, so the relation cannot safely correlate its rows.
```

Everything else is the responsibility of the developer, as for any SQL that f4php/db builds without parsing it: a reserved name as a table or alias added with `joinedWith()`, as the alias of a relation, as a column, or anywhere in raw SQL is not detected. `Source::isReserved($name)` and `Target::isReserved($name)` tell whether a name is reserved.

The same name is valid outside of relations, e.g. in a plain `fetch()` of an entity. A release that changes a reserved name lists the change; code that refers to the internal names through the methods keeps working.

## Reference

### Starting a statement

| Method | Statement |
|---|---|
| `fetch($columns = null)` | `SELECT`; `$columns` replace `DEFAULT_SELECT` |
| `aggregate($expressions)` | `SELECT` of aggregate expressions, see [Aggregates](#aggregates) |
| `count()` | `SELECT COUNT(*) AS "count"`, a shorthand for `aggregate()` |
| `add(array $values)` | `INSERT` |
| `change(array $changes)` | `UPDATE` |
| `remove()` | `DELETE` |

### Shaping a statement

All of them mutate and return the entity. Remember to create cloned copies of Relentity objects if used as a template.

| Method | Takes effect for | Description |
|---|---|---|
| `matching(...$filters)` | all except `add()` | adds conditions to `DEFAULT_WHERE` and to earlier calls |
| `selecting(...$columns)` | `fetch()` | replaces the selected columns |
| `sortedBy(...$criteria)` | `fetch()`, grouped `aggregate()` | replaces the ordering; removes it without arguments |
| `limitedTo(?int $rows, ?int $skipping = null)` | `fetch()`, grouped `aggregate()` | replaces the limit, `null` removes it; optionally sets the offset |
| `unlimited()` | `fetch()`, grouped `aggregate()` | removes the limit |
| `skipping(int $rows)` | `fetch()`, grouped `aggregate()` | sets the offset |
| `groupedBy(...$columns)` | `aggregate()` | replaces the grouping columns or `Fragment` expressions, see [Grouped aggregates](#grouped-aggregates) |
| `changeIfExists($key = null, $changes = null, $indexPredicate = null)` | `add()` | changes the existing row when `$key` conflicts, see [Adding or changing a row](#adding-or-changing-a-row) |
| `ignoreIfExists($key = null, $indexPredicate = null)` | `add()` | skips a row when `$key` conflicts, see [Skipping existing rows](#skipping-existing-rows) |
| `with(...$relations)` | `fetch()` | includes declared relations by alias, and defines relations for this query with `['alias' => callable]`; an array may contain both |
| `without(...$relations)` | `fetch()` | excludes relations by alias, default ones included |
| `joinedWith($table, $condition = null, $method = 'join')` | `fetch()` | joins a table or a subquery, see [Joining tables](#joining-tables) |
| `concealing(...$columns)` | all except `aggregate()`, which throws | conceals result keys or paths, `$.alias.column` for related rows |
| `revealing(...$columns)` | all except `aggregate()`, which throws | reveals keys or paths concealed by default |

`selecting()`, `with()`, `without()` and `joinedWith()` throw an `InvalidArgumentException` for any other statement, and so do `groupedBy()` for any statement other than `aggregate()`, `changeIfExists()` and `ignoreIfExists()` for any statement other than `add()`, `concealing()` and `revealing()` for `aggregate()`, `sortedBy()`, `limitedTo()` and `skipping()` for an `aggregate()` that is not grouped, and `limitedTo()` and `skipping()` for `remove()`.

The other combinations are accepted, but have no effect: `change()` ignores `sortedBy()`, `limitedTo()` and `skipping()`, `remove()` ignores `sortedBy()`, `add()` ignores `matching()`, `sortedBy()`, `limitedTo()` and `skipping()`, and `unlimited()` has no effect on statements other than `fetch()` and grouped `aggregate()`. See the [warning about `change()`](#quick-start).

Methods of the query builder returned by `asQuery()` that resemble these behave differently in places: `select()` adds to the selected columns while `selecting()` replaces them, `where()` also accepts a bare `Fragment` while `matching()` does not, and the builder applies `concealing()` and `revealing()` in the order of the calls, while for an entity `concealing()` always wins.

`matching()`, `selecting()`, `sortedBy()`, `groupedBy()`, `with()`, `without()`, `concealing()` and `revealing()` reject named arguments, since PHP would otherwise accept any name: `matching(status: [...])` would silently filter by a `status` column.

### Ending a statement

| Method | Returns | Description |
|---|---|---|
| `asTable()` | `array` | executes the statement and returns all rows |
| `asRow()` | `?array` | executes the statement and returns the first row |
| `asValue(string\|int $column = 0)` | `mixed` | executes the statement and returns one value of the first row |
| `execute()` | `void` | executes the statement and discards the result |
| `asQuery($columns = null, ?string $returning = null)` | `QueryBuilderInterface` | builds the statement without executing it; `$columns` replace the selected columns of `fetch()`, `$returning` replaces `DEFAULT_RETURNING` of `add()`, `change()` and `remove()`, and `null` keeps either |
| `asSQL()` | `string` | builds the statement and returns its SQL |
| `getConcealedColumns()` | `list<string>` | the resolved concealment configuration, relation paths included, empty for `aggregate()`; applied only to the rows of executed `fetch()` and write statements |
| `getTableName()` | `string` | `TABLE_NAME` as declared |
| `getPrimaryKey()` | `string\|array` | `PRIMARY_KEY` as declared: a column name, or the list of columns of a composite key |
| `getActionType()` | `ActionType` | the kind of statement: `Fetch`, `Aggregate`, `Add`, `Change` or `Remove` |
| `allowsStrictConcealment()` | `bool` | whether the statement returns full rows, so that `DB_STRICT_CONCEAL` rejects a missing concealed key; `false` when it, or a related `fetch()` target at any depth, selects only some of the columns, or a write has a custom `DEFAULT_RETURNING`; the `$columns` and `$returning` of `asQuery()` are not taken into account |

### Relations

| Method | Description |
|---|---|
| `One::of($target, $condition = null)` | a single related row; `$target` is a class, a `fetch()` statement, which is limited to its first row, or an `aggregate()` statement, which must return at most one row |
| `Many::of($target, $condition = null)` | a list of related rows; `$target` is a class, a `fetch()` statement, or an `aggregate()` statement, usually grouped |
| `ManyToMany::of($target, $condition = null)` | same as `Many` |
| `Value::of($target, $condition = null)` | a single value; `$target` is an `aggregate()` statement with exactly one column and at most one row, e.g. `count()` |
| `->via($table, $sourceCondition = null, $targetCondition = null)` | relates through a link table name, or a `fetch()` statement of a link entity |

A condition is one of:

| Condition | Meaning |
|---|---|
| `null` | the [default](#join-conditions) |
| `'column'` | the same column on both sides, a non-empty name |
| `['sourceColumn' => 'targetColumn', ...]` | differently named columns, the source side first, both non-empty names; several pairs are joined with `AND` |
| `ConditionCollection` | a [custom condition](#completely-custom-conditions), used as is |

`Source::column(string $column)` returns a `Fragment` that refers to a column of the current row of the source, for a `{#::#}` placeholder in a custom condition, or in the `matching()`, `selecting()`, `sortedBy()` or `groupedBy()` of a target, see [Completely custom conditions](#completely-custom-conditions).

`Source::alias()`, `Target::alias()` and `Target::rows(?string $relation = null)` return `Fragment`s of the internal names of a relation: the source row as a whole, the internal wrapper of the target query, which `Value` does not create, and the result of a relation, which `Target::rows('alias')` makes available to the `matching()` and `sortedBy()` of the source. See [Internal names of relations](#internal-names-of-relations).

`Source::isReserved(string $name)` and `Target::isReserved(string $name)` return whether a name is reserved for the source row, or for the target query and the related rows, see [Reserved names](#reserved-names).
