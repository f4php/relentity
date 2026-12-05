<?php

declare(strict_types=1);

namespace F4\Tests\Relentity;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use PHPUnit\Framework\Attributes\{DataProvider, Group};
use PHPUnit\Framework\TestCase;

use F4\DB;
use F4\DB\Adapter\AdapterInterface;
use F4\DB\{ConditionCollection, Fragment, OrderCollection, SelectExpressionCollection};
use F4\Relentity\RelentityInterface;
use F4\Tests\DB\BacktickAdapter;
use F4\Relentity\Relation\{Many, ManyToMany, One, RelationInterface, Source, Target, Value};
use F4\Tests\Relentity\Fixtures\{
    Account,
    Assignment,
    AssignmentNote,
    BareEmployee,
    CycleA,
    DefaultRelationEmployee,
    Employee,
    InvalidRelations,
    PeriodEmployee,
    Plain,
    Project,
    ReservedRowsTable,
    ReservedTargetTable,
    SelfReferencingDefault,
    ShadowingTable,
    Timesheet,
};

final class RelationTest extends TestCase
{
    /**
     * Renders expected SQL whose {#::#} placeholders refer to the source row and the target of a relation,
     * through Source and Target, the way the README recommends
     */
    private static function sql(string $template, array $fragments, ?AdapterInterface $adapter = null): string
    {
        return new Fragment($template, $fragments)->getPreparedStatement(adapter: $adapter)->query;
    }
    /**
     * The SQL of a single relation, joined to a source table under an alias
     */
    private static function join(string $rows, string $alias, string $sourceTable, string $targetQuery): string
    {
        return sprintf(
            self::sql('LEFT JOIN LATERAL (SELECT %s AS {#::#} FROM (SELECT "%s".*) AS {#::#} CROSS JOIN LATERAL (%s) AS {#::#}) AS "%s" ON true', [
                Target::rows(),
                Source::alias(),
                Target::alias(),
            ]),
            $rows,
            $sourceTable,
            $targetQuery,
            $alias,
        );
    }
    private static function one(string $alias, string $sourceTable, string $targetQuery): string
    {
        return self::join(self::sql('to_jsonb({#::#}.*)', [Target::alias()]), $alias, $sourceTable, $targetQuery);
    }
    private static function many(string $alias, string $sourceTable, string $targetQuery): string
    {
        return self::join(self::sql('jsonb_agg(to_jsonb({#::#}.*))', [Target::alias()]), $alias, $sourceTable, $targetQuery);
    }
    private static function aggregated(string $alias, string $sourceTable, string $targetQuery): string
    {
        return self::valued($alias, $sourceTable, sprintf(self::sql('SELECT to_jsonb({#::#}.*) FROM (%s) AS {#::#}', [Target::alias(), Target::alias()]), $targetQuery));
    }
    private static function valued(string $alias, string $sourceTable, string $targetQuery): string
    {
        return sprintf(
            self::sql('LEFT JOIN LATERAL (SELECT (%s) AS {#::#} FROM (SELECT "%s".*) AS {#::#}) AS "%s" ON true', [
                Target::rows(),
                Source::alias(),
            ]),
            $targetQuery,
            $sourceTable,
            $alias,
        );
    }
    /**
     * The select expression of a relation
     */
    private static function rows(string $alias): string
    {
        return sprintf(self::sql('{#::#} AS "%s"', [Target::rows($alias)]), $alias);
    }
    /**
     * A BareEmployee query with a single relation
     */
    private static function employeeWith(string $alias, string $join): string
    {
        return sprintf('SELECT "employeeUUID", %s FROM "employee" %s', self::rows($alias), $join);
    }

    private const string EMPLOYEE_TARGET = 'SELECT "employeeUUID", "name" FROM "employee" WHERE "deleted" = FALSE AND %s ORDER BY "name" ASC LIMIT %d';

    public static function relationProvider(): array
    {
        return [
            'One by default links the primary key of the target' => [
                'department',
                self::one('department', 'employee', self::sql('SELECT "department".* FROM "department" WHERE ({#::#} = "department"."departmentUUID") LIMIT 1', [Source::column('departmentUUID')])),
            ],
            'One with a column of the same name on both sides' => [
                'departmentById',
                self::one('departmentById', 'employee', self::sql('SELECT "department".* FROM "department" WHERE ({#::#} = "department"."departmentId") LIMIT 1', [Source::column('departmentId')])),
            ],
            'One to the same table, with differently named columns and the defaults of the target' => [
                'manager',
                self::one('manager', 'employee', sprintf(self::EMPLOYEE_TARGET, self::sql('({#::#} = "employee"."employeeUUID")', [Source::column('managerUUID')]), 1)),
            ],
            'Many by default links the primary key of the source' => [
                'timesheets',
                self::many('timesheets', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID')])),
            ],
            'Many to the same table' => [
                'reports',
                self::many('reports', 'employee', sprintf(self::EMPLOYEE_TARGET, self::sql('({#::#} = "employee"."managerUUID")', [Source::column('employeeUUID')]), 50)),
            ],
            'Many with a customized target' => [
                'recentTimesheets',
                self::many('recentTimesheets', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE "approved" = TRUE AND ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 5', [Source::column('employeeUUID')])),
            ],
            'Many declared as a first-class callable' => [
                'approvedTimesheets',
                self::many('approvedTimesheets', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE "approved" = TRUE AND ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID')])),
            ],
            'One of an aggregate() target, with the condition of Many' => [
                'timesheetTotals',
                self::aggregated('timesheetTotals', 'employee', self::sql('SELECT sum("hours") AS "hours", max("date") AS "lastDate" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID")', [Source::column('employeeUUID')])),
            ],
            'Value of a count() target' => [
                'timesheetCount',
                self::valued('timesheetCount', 'employee', self::sql('SELECT COUNT(*) AS "count" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID")', [Source::column('employeeUUID')])),
            ],
            'Many with a custom ConditionCollection, used as is' => [
                'colleagues',
                self::many('colleagues', 'employee', sprintf(self::EMPLOYEE_TARGET, self::sql('("employee"."departmentUUID" = {#::#} AND "employee"."enabled" = TRUE)', [Source::column('departmentUUID')]), 50)),
            ],
            'via a link table with the default columns' => [
                'projects',
                self::many('projects', 'employee', self::sql('SELECT "project".* FROM "project" WHERE EXISTS(SELECT 1 FROM "employee_project" WHERE (({#::#} = "employee_project"."employeeUUID") AND ("employee_project"."projectUUID" = "project"."projectUUID"))) LIMIT 100', [Source::column('employeeUUID')])),
            ],
            'via a link table with differently named columns' => [
                'skills',
                self::many('skills', 'employee', self::sql('SELECT "skill".* FROM "skill" WHERE EXISTS(SELECT 1 FROM "employee_skill" WHERE (({#::#} = "employee_skill"."employeeId") AND ("employee_skill"."skillId" = "skill"."skillUUID"))) LIMIT 100', [Source::column('employeeUUID')])),
            ],
            'via a link entity applies its conditions and drops its limit' => [
                'verifiedSkills',
                self::many('verifiedSkills', 'employee', self::sql('SELECT "skill".* FROM "skill" WHERE EXISTS(SELECT 1 FROM "employee_skill" WHERE "revoked" = FALSE AND "verified" = TRUE AND (({#::#} = "employee_skill"."employeeId") AND ("employee_skill"."skillId" = "skill"."skillUUID"))) LIMIT 100', [Source::column('employeeUUID')])),
            ],
            'via with custom ConditionCollections' => [
                'linkedColleagues',
                self::many('linkedColleagues', 'employee', sprintf(self::EMPLOYEE_TARGET, self::sql('EXISTS(SELECT 1 FROM "employee_colleague" WHERE (("employee_colleague"."a" = {#::#}) AND ("employee_colleague"."b" = "employee"."employeeUUID")))', [Source::column('employeeUUID')]), 50)),
            ],
            'One via a link table, limited to the first row' => [
                'latestProject',
                self::one('latestProject', 'employee', self::sql('SELECT "project".* FROM "project" WHERE EXISTS(SELECT 1 FROM "employee_project" WHERE (({#::#} = "employee_project"."employeeUUID") AND ("employee_project"."projectUUID" = "project"."projectUUID"))) ORDER BY "startedAt" DESC LIMIT 1', [Source::column('employeeUUID')])),
            ],
            'One of an aggregate() target via a link table' => [
                'projectTotals',
                self::aggregated('projectTotals', 'employee', self::sql('SELECT sum("budget") AS "budget", max("startedAt") AS "lastStartedAt" FROM "project" WHERE EXISTS(SELECT 1 FROM "employee_project" WHERE (({#::#} = "employee_project"."employeeUUID") AND ("employee_project"."projectUUID" = "project"."projectUUID")))', [Source::column('employeeUUID')])),
            ],
            'Many of a grouped aggregate() target' => [
                'hoursPerProject',
                self::many('hoursPerProject', 'employee', self::sql('SELECT "projectUUID", sum("hours") AS "hours" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") GROUP BY ("projectUUID") ORDER BY "hours" DESC', [Source::column('employeeUUID')])),
            ],
            'One of a grouped aggregate() target limited to one group' => [
                'topProject',
                self::aggregated('topProject', 'employee', self::sql('SELECT "projectUUID", sum("hours") AS "hours" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") GROUP BY ("projectUUID") ORDER BY "hours" DESC LIMIT 1', [Source::column('employeeUUID')])),
            ],
            'Value via a link table' => [
                'projectCount',
                self::valued('projectCount', 'employee', self::sql('SELECT COUNT(*) AS "count" FROM "project" WHERE EXISTS(SELECT 1 FROM "employee_project" WHERE (({#::#} = "employee_project"."employeeUUID") AND ("employee_project"."projectUUID" = "project"."projectUUID")))', [Source::column('employeeUUID')])),
            ],
            'nested relations of the target' => [
                'projectsWithClients',
                self::many('projectsWithClients', 'employee', sprintf(
                    self::sql('SELECT "project".*, {#::#} AS "client" FROM "project" %s WHERE EXISTS(SELECT 1 FROM "employee_project" WHERE (({#::#} = "employee_project"."employeeUUID") AND ("employee_project"."projectUUID" = "project"."projectUUID"))) LIMIT 100', [Target::rows('client'), Source::column('employeeUUID')]),
                    self::one('client', 'project', self::sql('SELECT "client".* FROM "client" WHERE ({#::#} = "client"."clientUUID") LIMIT 1', [Source::column('clientUUID')])),
                )),
            ],
        ];
    }

    #[DataProvider('relationProvider')]
    public function testRelation(string $alias, string $join): void
    {
        $this->assertSame(self::employeeWith($alias, $join), BareEmployee::fetch()->with($alias)->asSQL());
    }

    public function testRelationsAreAddedAfterTheColumnsAndBeforeTheConditions(): void
    {
        $this->assertSame(
            sprintf(
                self::sql('SELECT "employeeUUID", "name", {#::#} AS "department", {#::#} AS "timesheetCount" FROM "employee" %s %s WHERE "deleted" = FALSE ORDER BY "name" ASC LIMIT 50', [Target::rows('department'), Target::rows('timesheetCount')]),
                self::one('department', 'employee', self::sql('SELECT "department".* FROM "department" WHERE ({#::#} = "department"."departmentUUID") LIMIT 1', [Source::column('departmentUUID')])),
                self::valued('timesheetCount', 'employee', self::sql('SELECT COUNT(*) AS "count" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID")', [Source::column('employeeUUID')])),
            ),
            Employee::fetch()->with('department', 'timesheetCount')->asSQL(),
        );
    }

    public function testRelationsFollowJoinedTables(): void
    {
        $this->assertSame(
            sprintf(
                self::sql('SELECT "employeeUUID", {#::#} AS "department" FROM "employee" JOIN "employee_project" USING ("employeeUUID") %s', [Target::rows('department')]),
                self::one('department', 'employee', self::sql('SELECT "department".* FROM "department" WHERE ({#::#} = "department"."departmentUUID") LIMIT 1', [Source::column('departmentUUID')])),
            ),
            BareEmployee::fetch()->joinedWith('employee_project', 'employeeUUID')->with('department')->asSQL(),
        );
    }

    public function testManyToManyIsMany(): void
    {
        $this->assertSame(
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class)->via('link')])->asSQL(),
            BareEmployee::fetch()->with(['x' => fn() => ManyToMany::of(Plain::class)->via('link')])->asSQL(),
        );
    }

    public function testDefaultRelations(): void
    {
        $sql = DefaultRelationEmployee::fetch()->asSQL();
        $this->assertStringContainsString(self::sql('{#::#} AS "department"', [Target::rows('department')]), $sql);
        $this->assertStringContainsString(self::sql('{#::#} AS "timesheetCount"', [Target::rows('timesheetCount')]), $sql);
    }

    public function testTargetGivenAsAClassExcludesItsDefaultRelations(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT "employeeUUID" FROM "employee" WHERE ({#::#} = "employee"."employeeUUID")', [Source::column('employeeUUID')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(DefaultRelationEmployee::class)])->asSQL(),
        );
    }

    public function testTargetGivenAsAStatementKeepsItsDefaultRelations(): void
    {
        $sql = BareEmployee::fetch()->with(['x' => fn() => Many::of(DefaultRelationEmployee::fetch())])->asSQL();

        $this->assertStringContainsString(self::sql('{#::#} AS "department"', [Target::rows('department')]), $sql);
        $this->assertStringContainsString(self::sql('{#::#} AS "timesheetCount"', [Target::rows('timesheetCount')]), $sql);
    }

    public function testTargetGivenAsAStatementKeepsRelationsAddedWithWith(): void
    {
        $this->assertStringContainsString(
            self::sql('{#::#} AS "manager"', [Target::rows('manager')]),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Employee::fetch()->with('manager'))])->asSQL(),
        );
    }

    public function testDefaultRelationToTheSameTableIsIncludedOnce(): void
    {
        $this->assertSame(
            sprintf(
                self::sql('SELECT "person".*, {#::#} AS "manager" FROM "person" %s', [Target::rows('manager')]),
                self::one('manager', 'person', self::sql('SELECT "person".* FROM "person" WHERE ({#::#} = "person"."personUUID") LIMIT 1', [Source::column('managerUUID')])),
            ),
            SelfReferencingDefault::fetch()->asSQL(),
        );
    }

    public function testDefaultRelationsOfEntitiesReferringToEachOtherAreIncludedOnce(): void
    {
        $this->assertSame(
            sprintf(
                self::sql('SELECT "cycle_a".*, {#::#} AS "b" FROM "cycle_a" %s', [Target::rows('b')]),
                self::one('b', 'cycle_a', self::sql('SELECT "cycle_b".* FROM "cycle_b" WHERE ({#::#} = "cycle_b"."bUUID") LIMIT 1', [Source::column('bUUID')])),
            ),
            CycleA::fetch()->asSQL(),
        );
    }

    public function testConcealedColumnsOfADefaultRelationToTheSameTable(): void
    {
        $this->assertSame([], SelfReferencingDefault::fetch()->getConcealedColumns());
    }

    public function testWithoutExcludesDefaultRelations(): void
    {
        $this->assertSame(
            self::employeeWith('timesheetCount', self::valued('timesheetCount', 'employee', self::sql('SELECT COUNT(*) AS "count" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID")', [Source::column('employeeUUID')]))),
            DefaultRelationEmployee::fetch()->without('department')->asSQL(),
        );
        $this->assertSame('SELECT "employeeUUID" FROM "employee"', DefaultRelationEmployee::fetch()->without('department', 'timesheetCount')->asSQL());
    }

    public function testWithoutExcludesRelationsAddedWithWith(): void
    {
        $this->assertSame('SELECT "employeeUUID" FROM "employee"', BareEmployee::fetch()->with('manager')->without('manager')->asSQL());
    }

    public function testWithoutAnUnknownRelationIsIgnored(): void
    {
        $this->assertSame('SELECT "employeeUUID" FROM "employee"', BareEmployee::fetch()->without('unknown')->asSQL());
    }

    public function testWithTheSameRelationTwiceIncludesItOnce(): void
    {
        $this->assertSame(BareEmployee::fetch()->with('manager')->asSQL(), BareEmployee::fetch()->with('manager')->with('manager')->asSQL());
    }

    public function testWithReplacesADeclaredRelation(): void
    {
        $this->assertSame(
            self::employeeWith('timesheets', self::many('timesheets', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE "approved" = TRUE AND ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID')]))),
            BareEmployee::fetch()->with(['timesheets' => fn() => Many::of(Timesheet::approved())])->asSQL(),
        );
    }

    public function testWithAddsAnUndeclaredRelation(): void
    {
        $this->assertSame(
            self::employeeWith('since', self::many('since', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE "date" >= \'2026-11-01\' AND ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID')]))),
            BareEmployee::fetch()->with(['since' => fn() => Many::of(Timesheet::fetch()->matching(['"date" >= {#}' => '2026-11-01']))])->asSQL(),
        );
    }

    public function testWithMixesDeclaredAliasesAndClosuresInOneArray(): void
    {
        $since = fn() => Many::of(Timesheet::fetch()->matching(['"date" >= {#}' => '2026-11-01']));

        $this->assertSame(
            BareEmployee::fetch()->with('manager', ['since' => $since])->asSQL(),
            BareEmployee::fetch()->with(['manager', 'since' => $since])->asSQL(),
        );
    }

    public function testWithStillAcceptsDeclaredAliasesAsSeparateArguments(): void
    {
        $sql = BareEmployee::fetch()->with('manager', 'reports', ['x' => fn() => Many::of(Plain::class)])->asSQL();

        foreach (['manager', 'reports', 'x'] as $alias) {
            $this->assertStringContainsString(" AS \"{$alias}\"", $sql);
        }
    }

    public function testLaterEntriesOfWithWin(): void
    {
        $approved = fn() => Many::of(Timesheet::approved());
        $declared = BareEmployee::fetch()->with('timesheets')->asSQL();
        $customized = BareEmployee::fetch()->with(['timesheets' => $approved])->asSQL();

        $this->assertNotSame($declared, $customized);
        $this->assertSame($customized, BareEmployee::fetch()->with(['timesheets', 'timesheets' => $approved])->asSQL());
        $this->assertSame($declared, BareEmployee::fetch()->with(['timesheets' => $approved, 'timesheets'])->asSQL());
        $this->assertSame($declared, BareEmployee::fetch()->with(['timesheets' => $approved], 'timesheets')->asSQL());
    }

    public function testWithIncludesDeclaredAliasesOfAnArrayAsSeparateArgumentsDo(): void
    {
        $this->assertSame(
            Account::fetch()->with('owner')->getConcealedColumns(),
            Account::fetch()->with(['owner'])->getConcealedColumns(),
        );
    }

    private static function periodTimesheets(): string
    {
        return self::sql('SELECT "timesheet".* FROM "timesheet" WHERE "date" >= \'2026-11-01\' AND "date" <= \'2026-11-30\' AND ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID')]);
    }

    public function testRelationDependsOnThePropertiesOfTheSource(): void
    {
        $this->assertSame(
            self::employeeWith('timesheets', self::many('timesheets', 'employee', self::periodTimesheets())),
            PeriodEmployee::fetch()->inPeriod('2026-11-01', '2026-11-30')->with('timesheets')->asSQL(),
        );
    }

    public function testSourcePropertiesSetAfterWithApply(): void
    {
        $this->assertSame(
            PeriodEmployee::fetch()->inPeriod('2026-11-01', '2026-11-30')->with('timesheets')->asSQL(),
            PeriodEmployee::fetch()->with('timesheets')->inPeriod('2026-11-01', '2026-11-30')->asSQL(),
        );
    }

    public function testRelationWithoutSourcePropertiesIsUnfiltered(): void
    {
        $this->assertSame(
            self::employeeWith('timesheets', self::many('timesheets', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID')]))),
            PeriodEmployee::fetch()->with('timesheets')->asSQL(),
        );
    }

    public function testClonedSourceKeepsItsProperties(): void
    {
        $employees = PeriodEmployee::fetch()->with('timesheets')->inPeriod('2026-11-01', '2026-11-30');

        $this->assertStringContainsString(self::periodTimesheets(), (clone $employees)->limitedTo(10)->asSQL());
    }

    public function testNestedRelationReceivesItsOwnSource(): void
    {
        $received = [];
        $target = PeriodEmployee::fetch()->inPeriod('2026-11-01', '2026-11-30')->with(['nested' => function (RelentityInterface $source) use (&$received): RelationInterface {
            $received[] = $source;
            return Many::of(Plain::class);
        }]);
        $top = BareEmployee::fetch()->with(['x' => fn() => Many::of($target)]);
        $top->asQuery();

        $this->assertNotEmpty($received);
        foreach ($received as $source) {
            $this->assertInstanceOf(PeriodEmployee::class, $source);
            $this->assertNotSame($top, $source);
            $this->assertSame(['2026-11-01', '2026-11-30'], [$source->from, $source->to]);
        }
    }

    public function testRelationDefinitionReceivesTheSource(): void
    {
        $received = null;
        $employees = BareEmployee::fetch();
        $employees->with(['x' => function (RelentityInterface $source) use (&$received): RelationInterface {
            $received = $source;
            return Many::of(Plain::class);
        }])->asQuery();

        $this->assertSame($employees, $received);
    }

    public function testRelationDefinitionsAreCalledOncePerQuery(): void
    {
        $calls = 0;
        BareEmployee::fetch()->with(['x' => function () use (&$calls): RelationInterface {
            $calls++;
            return Many::of(Plain::class);
        }])->asQuery();

        $this->assertSame(1, $calls);
    }

    public function testRelationsAreBuiltAnewForEveryQuery(): void
    {
        $calls = 0;
        $employees = BareEmployee::fetch()->with(['x' => function () use (&$calls): RelationInterface {
            $calls++;
            return Many::of(Plain::class);
        }]);
        $employees->asQuery();
        $employees->asQuery();

        $this->assertSame(2, $calls);
    }

    public function testRelationsAreNotBuiltForOtherStatements(): void
    {
        $this->assertSame('SELECT COUNT(*) AS "count" FROM "employee"', DefaultRelationEmployee::count()->asSQL());
    }

    public function testRelationUsesTheAdapterOfTheQuery(): void
    {
        $query = BareEmployee::fetch()->with('department')->asQuery();
        $query->useAdapter(new BacktickAdapter());

        $this->assertSame(
            self::sql(
                'SELECT `employeeUUID`, {#::#} AS `department` FROM `employee` LEFT JOIN LATERAL (SELECT to_jsonb({#::#}.*) AS {#::#} FROM (SELECT `employee`.*) AS {#::#} CROSS JOIN LATERAL (SELECT `department`.* FROM `department` WHERE ({#::#} = `department`.`departmentUUID`) LIMIT 1) AS {#::#}) AS `department` ON true',
                [Target::rows('department'), Target::alias(), Target::rows(), Source::alias(), Source::column('departmentUUID'), Target::alias()],
                new BacktickAdapter(),
            ),
            $query->asSQL(),
        );
    }

    public function testSourceColumnInTheMatchingOfTheTargetKeepsTheDefaultCondition(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE "timesheet"."date" >= {#::#} AND ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('hiredAt'), Source::column('employeeUUID')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::fetch()->matching(['"timesheet"."date" >= {#::#}' => Source::column('hiredAt')]))])->asSQL(),
        );
    }

    public function testSourceColumnInTheSelectedColumnsOfTheTarget(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT timesheet.*, {#::#} AS "employeeName" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100', [Source::column('name'), Source::column('employeeUUID')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::fetch()->selecting(
                'timesheet.*',
                new SelectExpressionCollection(new Fragment('{#::#} AS "employeeName"', [Source::column('name')])),
            ))])->asSQL(),
        );
    }

    public static function sourceColumnOrderProvider(): array
    {
        return [
            'an array' => [static fn() => ['abs("timesheet"."date" - {#::#})' => Source::column('hiredAt')]],
            'an OrderCollection' => [static fn() => new OrderCollection(new Fragment('abs("timesheet"."date" - {#::#})', [Source::column('hiredAt')]))],
        ];
    }

    #[DataProvider('sourceColumnOrderProvider')]
    public function testSourceColumnInTheOrderingOfTheTarget(Closure $criteria): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") ORDER BY abs("timesheet"."date" - {#::#}) LIMIT 100', [Source::column('employeeUUID'), Source::column('hiredAt')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::fetch()->sortedBy($criteria()))])->asSQL(),
        );
    }

    public function testSourceColumnsInACustomCondition(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT "timesheet".* FROM "timesheet" WHERE ("timesheet"."employeeUUID" = {#::#} AND "timesheet"."date" BETWEEN {#::#} AND COALESCE({#::#}, CURRENT_DATE) AND "timesheet"."hours" >= $1) ORDER BY "date" DESC LIMIT 100', [Source::column('employeeUUID'), Source::column('hiredAt'), Source::column('leftAt')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::class, ConditionCollection::of(
                ['"timesheet"."employeeUUID" = {#::#}' => Source::column('employeeUUID')],
                new Fragment('"timesheet"."date" BETWEEN {#::#} AND COALESCE({#::#}, CURRENT_DATE)', [Source::column('hiredAt'), Source::column('leftAt')]),
                ['"timesheet"."hours" >= {#}' => 8],
            ))])->asQuery()->getPreparedStatement()->query,
        );
    }

    private static function weeksSinceHiring(): RelationInterface
    {
        return Many::of(Timesheet::aggregate(['count(*) AS "days"'])->groupedBy(new Fragment('("timesheet"."date" - {#::#}) / 7', [Source::column('hiredAt')])));
    }

    public function testSourceColumnInTheGroupingOfTheTarget(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql(
                'SELECT count(*) AS "days" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") GROUP BY (("timesheet"."date" - {#::#}) / 7)',
                [Source::column('employeeUUID'), Source::column('hiredAt')],
            ))),
            BareEmployee::fetch()->with(['x' => self::weeksSinceHiring(...)])->asSQL(),
        );
    }

    /**
     * A grouping expression is rendered with the adapter of the query, even when the adapter is chosen after asQuery()
     */
    public function testSourceColumnInTheGroupingOfTheTargetFollowsTheAdapterOfTheQuery(): void
    {
        $query = BareEmployee::fetch()->with(['x' => self::weeksSinceHiring(...)])->asQuery();
        $query->useAdapter(new BacktickAdapter());

        $this->assertStringContainsString(
            self::sql('GROUP BY (("timesheet"."date" - {#::#}) / 7)', [Source::column('hiredAt')], new BacktickAdapter()),
            $query->asSQL(),
        );
        $this->assertStringContainsString(self::sql('WHERE ({#::#} = `timesheet`.`employeeUUID`)', [Source::column('employeeUUID')], new BacktickAdapter()), $query->asSQL());
    }

    public function testSourceColumnFollowsTheAdapterOfTheQuery(): void
    {
        $query = BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::fetch()->matching(['`timesheet`.`date` >= {#::#}' => Source::column('hiredAt')]))])->asQuery();
        $query->useAdapter(new BacktickAdapter());

        $this->assertStringContainsString(self::sql('WHERE `timesheet`.`date` >= {#::#} AND', [Source::column('hiredAt')], new BacktickAdapter()), $query->asSQL());
    }

    public function testSourceColumnIsQualifiedByTheAliasOfTheSource(): void
    {
        $this->assertSame(
            DB::select('1')->where(['{#::#} IS NOT NULL' => new Fragment('{#::#}.{#::#}', [Source::alias(), DB::escapeIdentifier('a')])])->asSQL(),
            DB::select('1')->where(['{#::#} IS NOT NULL' => Source::column('a')])->asSQL(),
        );
    }

    public static function internalNameProvider(): array
    {
        return [
            'the alias of the source' => [Source::class, 'ALIAS'],
            'the alias of the target' => [Target::class, 'ALIAS'],
            'the rows of the target' => [Target::class, 'ROWS'],
        ];
    }

    /**
     * Internal names are reachable only through Source and Target, so their values may change in any release
     */
    #[DataProvider('internalNameProvider')]
    public function testInternalNamesArePrivate(string $class, string $constant): void
    {
        $this->assertTrue(new \ReflectionClassConstant($class, $constant)->isPrivate());
    }

    public function testRelationsDeclareNoConstantsOfInternalNames(): void
    {
        foreach ([Many::class, ManyToMany::class, One::class, Value::class] as $relation) {
            $this->assertSame([], array_keys(array_filter(
                new \ReflectionClass($relation)->getConstants(),
                static fn(string $name): bool => $name !== 'SUPPORTED_ACTIONS',
                ARRAY_FILTER_USE_KEY,
            )), $relation);
        }
    }

    /**
     * Tests follow the README: they refer to internal names through Source and Target, never by value
     */
    public function testTestsNeverSpellOutInternalNames(): void
    {
        $names = array_map(
            static fn(array $case): string => new \ReflectionClassConstant(...$case)->getValue(),
            self::internalNameProvider(),
        );
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        foreach ($files as $file) {
            $contents = file_get_contents($file);
            foreach ($names as $name) {
                $this->assertStringNotContainsString($name, $contents, $file);
            }
        }
    }

    /**
     * The README lists every reserved name with its current value. Excluded from the run with other internal names.
     */
    #[Group('reserved-names')]
    #[DataProvider('internalNameProvider')]
    public function testReadmeDocumentsReservedName(string $class, string $constant): void
    {
        $readme = file_get_contents(dirname(__DIR__, 4) . '/README.md');
        $section = substr($readme, (int) strpos($readme, '### Reserved names'), 2000);

        $this->assertStringContainsString('`' . new \ReflectionClassConstant($class, $constant)->getValue() . '`', $section);
    }

    public static function accessorProvider(): array
    {
        return [
            'Source::alias()' => [static fn() => Source::alias(), '"%s"', [Source::class, 'ALIAS']],
            'Source::column()' => [static fn() => Source::column('hiredAt'), '"%s"."hiredAt"', [Source::class, 'ALIAS']],
            'Target::alias()' => [static fn() => Target::alias(), '"%s"', [Target::class, 'ALIAS']],
            'Target::rows()' => [static fn() => Target::rows(), '"%s"', [Target::class, 'ROWS']],
            'Target::rows() of a relation' => [static fn() => Target::rows('department'), '"department"."%s"', [Target::class, 'ROWS']],
        ];
    }

    #[DataProvider('accessorProvider')]
    public function testAccessorRendersTheInternalName(Closure $accessor, string $expected, array $constant): void
    {
        $name = new \ReflectionClassConstant(...$constant)->getValue();

        $this->assertSame(sprintf($expected, $name), self::sql('{#::#}', [$accessor()]));
        $this->assertSame(str_replace('"', '`', sprintf($expected, $name)), self::sql('{#::#}', [$accessor()], new BacktickAdapter()));
    }

    public function testTargetRowsOfARelationInTheConditionsAndOrderingOfTheSource(): void
    {
        $statement = BareEmployee::fetch()
            ->with('timesheetCount')
            ->matching(ConditionCollection::of(new Fragment('{#::#} >= {#}', [Target::rows('timesheetCount'), 2])))
            ->sortedBy(['{#::#}' => Target::rows('timesheetCount')])
            ->asQuery()
            ->getPreparedStatement();

        $this->assertSame(
            sprintf(
                '%s WHERE (%s >= $1) ORDER BY %s',
                self::employeeWith('timesheetCount', self::valued('timesheetCount', 'employee', self::sql('SELECT COUNT(*) AS "count" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID")', [Source::column('employeeUUID')]))),
                self::sql('{#::#}', [Target::rows('timesheetCount')]),
                self::sql('{#::#}', [Target::rows('timesheetCount')]),
            ),
            $statement->query,
        );
        $this->assertSame([2], $statement->parameters);
    }

    public function testValueCreatesNoWrapperOfItsTarget(): void
    {
        $wrapper = self::sql('{#::#}', [Target::alias()]);

        $this->assertStringNotContainsString($wrapper, BareEmployee::fetch()->with('timesheetCount')->asSQL());
        $this->assertStringContainsString($wrapper, BareEmployee::fetch()->with('timesheetTotals')->asSQL());
        $this->assertStringContainsString($wrapper, BareEmployee::fetch()->with('department')->asSQL());
        $this->assertStringContainsString($wrapper, BareEmployee::fetch()->with('timesheets')->asSQL());
    }

    public function testSourceAliasRefersToTheWholeSourceRow(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql(
                'SELECT timesheet.*, to_jsonb({#::#}.*) AS "employee" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID") ORDER BY "date" DESC LIMIT 100',
                [Source::alias(), Source::column('employeeUUID')],
            ))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::fetch()->selecting(
                'timesheet.*',
                new SelectExpressionCollection(new Fragment('to_jsonb({#::#}.*) AS "employee"', [Source::alias()])),
            ))])->asSQL(),
        );
    }

    private const string SHADOWS = 'That name shadows the internal alias for the current source row, so the relation cannot safely correlate its rows.';
    private const string RESERVED = 'That name is reserved for the internal names of relations, so the relation cannot be built safely.';

    public static function reservedNameProvider(): array
    {
        $source = static fn(): string => ShadowingTable::sourceName();
        return [
            'the target table' => [
                static fn() => Many::of(ShadowingTable::class),
                static fn() => sprintf('cannot use %s as its target table name. %s', ShadowingTable::sourceName(), self::SHADOWS),
            ],
            'the link table' => [
                static fn() => Many::of(Plain::class)->via($source()),
                static fn() => sprintf('cannot use %s as its link table name. %s', ShadowingTable::sourceName(), self::SHADOWS),
            ],
            'the alias of the link table' => [
                static fn() => Many::of(Plain::class)->via("link {$source()}"),
                static fn() => sprintf('cannot use %s as its link table name. %s', ShadowingTable::sourceName(), self::SHADOWS),
            ],
            'the table of a link entity' => [
                static fn() => Many::of(Plain::class)->via(ShadowingTable::fetch()),
                static fn() => sprintf('cannot use %s as its link table name. %s', ShadowingTable::sourceName(), self::SHADOWS),
            ],
            'One' => [
                static fn() => One::of(ShadowingTable::class),
                static fn() => sprintf('cannot use %s as its target table name. %s', ShadowingTable::sourceName(), self::SHADOWS),
            ],
            'Value' => [
                static fn() => Value::of(ShadowingTable::count()),
                static fn() => sprintf('cannot use %s as its target table name. %s', ShadowingTable::sourceName(), self::SHADOWS),
            ],
            'the name of the target query' => [
                static fn() => Many::of(ReservedTargetTable::class),
                static fn() => sprintf('cannot use %s as its target table name. %s', ShadowingTable::targetName(), self::RESERVED),
            ],
            'the name of the related rows' => [
                static fn() => Many::of(Plain::class)->via(ReservedRowsTable::fetch()),
                static fn() => sprintf('cannot use %s as its link table name. %s', ShadowingTable::rowsName(), self::RESERVED),
            ],
        ];
    }

    /**
     * A target or link table with a reserved name is rejected before any SQL is generated:
     * the name of the source row would make the conditions compare the inner table with itself
     */
    #[DataProvider('reservedNameProvider')]
    public function testReservedNameIsRejected(Closure $relation, Closure $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Relation x ' . $message());
        BareEmployee::fetch()->with(['x' => $relation])->asQuery();
    }

    public function testReservedNameIsRejectedInNestedRelations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Relation inner cannot use %s as its target table name.', ShadowingTable::sourceName()));
        BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::fetch()->with(['inner' => fn() => Many::of(ShadowingTable::class, 'plainUUID')]))])->asQuery();
    }

    public function testNamesThatJoinsIntroduceAreTheResponsibilityOfTheUser(): void
    {
        $this->assertStringContainsString(
            sprintf('JOIN "project" AS "%s"', ShadowingTable::sourceName()),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::fetch()->joinedWith('project ' . ShadowingTable::sourceName(), 'plainUUID'))])->asSQL(),
        );
    }

    public function testAliasOfALinkTableQualifiesItsConditions(): void
    {
        $this->assertSame(
            self::employeeWith('projects', self::many('projects', 'employee', self::sql(
                'SELECT "project".* FROM "project" WHERE EXISTS(SELECT 1 FROM "employee_project" AS "ep" WHERE (({#::#} = "ep"."employeeUUID") AND ("ep"."projectUUID" = "project"."projectUUID"))) LIMIT 100',
                [Source::column('employeeUUID')],
            ))),
            BareEmployee::fetch()->with(['projects' => fn() => Many::of(Project::class)->via('employee_project ep')])->asSQL(),
        );
    }

    public function testFixturesHaveTheReservedNames(): void
    {
        // getTableName() is final, so the fixtures take their names from constants: they must be the reserved ones
        $this->assertSame(ShadowingTable::sourceName(), ShadowingTable::fetch()->getTableName());
        $this->assertSame(ShadowingTable::targetName(), ReservedTargetTable::fetch()->getTableName());
        $this->assertSame(ShadowingTable::rowsName(), ReservedRowsTable::fetch()->getTableName());
        $this->assertTrue(Source::isReserved(ShadowingTable::fetch()->getTableName()));
        $this->assertTrue(Target::isReserved(ReservedTargetTable::fetch()->getTableName()));
        $this->assertTrue(Target::isReserved(ReservedRowsTable::fetch()->getTableName()));
    }

    public function testNameOfTheSourceRowIsValidOutsideOfRelations(): void
    {
        $this->assertSame(sprintf('SELECT "%1$s".* FROM "%1$s" LIMIT 100', ShadowingTable::sourceName()), ShadowingTable::fetch()->asSQL());
    }

    public function testSourceMayHaveTheNameOfTheSourceRow(): void
    {
        $this->assertStringContainsString(
            sprintf('FROM (SELECT "%s".*) AS', ShadowingTable::sourceName()),
            ShadowingTable::fetch()->with(['x' => fn() => Many::of(Plain::class, 'plainUUID')])->asSQL(),
        );
    }

    public function testTargetRowsRequireANonEmptyRelationAlias(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Relation alias must be a non-empty name, or null');
        Target::rows('');
    }

    public static function relationKindProvider(): array
    {
        return [
            'One of a fetch() target' => ['department'],
            'One of an aggregate() target' => ['timesheetTotals'],
            'Many' => ['timesheets'],
            'Value' => ['timesheetCount'],
            'via() a table' => ['projects'],
            'via() an entity' => ['verifiedSkills'],
        ];
    }

    /**
     * Every internal name in the SQL of every kind of relation is produced by Source or Target
     */
    #[DataProvider('relationKindProvider')]
    public function testInternalNamesComeOnlyFromSourceAndTarget(string $relation): void
    {
        $sql = Employee::fetch()->with($relation)->asSQL();
        $nested = BareEmployee::fetch()->with(['x' => fn() => Many::of(Employee::fetch()->with($relation))])->asSQL();
        $internal = [
            self::sql('{#::#}', [Source::alias()]),
            self::sql('{#::#}', [Target::alias()]),
            self::sql('{#::#}', [Target::rows()]),
        ];
        foreach ([$sql, $nested] as $query) {
            $this->assertStringContainsString(self::rows($relation), $query);
            $stripped = str_replace($internal, '', $query);
            foreach ($internal as $name) {
                $this->assertStringNotContainsString(trim($name, '"'), $stripped); // no internal name outside of its accessor
            }
        }
    }

    public function testSourceColumnRequiresAColumnName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Source column must be a non-empty column name');
        Source::column('');
    }

    public function testManyOfAnUngroupedAggregateIsAListOfItsSingleRow(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT COUNT(*) AS "count" FROM "timesheet" WHERE ({#::#} = "timesheet"."employeeUUID")', [Source::column('employeeUUID')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Timesheet::count())])->asSQL(),
        );
    }

    public static function invalidRelationProvider(): array
    {
        return [
            'Value of a fetch() target' => [
                static fn() => Value::of(Timesheet::fetch('hours')),
                InvalidArgumentException::class,
                'F4\Relentity\Relation\Value does not support Fetch action',
            ],
            'Value of a class, which is a fetch() target' => [
                static fn() => Value::of(Timesheet::class),
                InvalidArgumentException::class,
                'F4\Relentity\Relation\Value does not support Fetch action',
            ],
            'Many of an add() target' => [
                static fn() => Many::of(Plain::add(['a' => 1])),
                InvalidArgumentException::class,
                'F4\Relentity\Relation\Many does not support Add action',
            ],
            'Many of a remove() target' => [
                static fn() => Many::of(Plain::remove()),
                InvalidArgumentException::class,
                'F4\Relentity\Relation\Many does not support Remove action',
            ],
            'a class that is not an entity' => [
                static fn() => Many::of(stdClass::class),
                InvalidArgumentException::class,
                'Relation must be a F4\Relentity\RelentityInterface class',
            ],
            'a class that does not exist' => [
                static fn() => One::of('Missing\Entity'),
                InvalidArgumentException::class,
                'Relation must be a F4\Relentity\RelentityInterface class',
            ],
            'via a count() entity' => [
                static fn() => Many::of(Plain::class)->via(Plain::count()),
                InvalidArgumentException::class,
                'via() requires Relentity objects to have Fetch action type',
            ],
        ];
    }

    #[DataProvider('invalidRelationProvider')]
    public function testInvalidRelation(Closure $build, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $build();
    }

    public static function invalidConditionProvider(): array
    {
        return [
            'a list' => [['a', 'b']],
            'an empty array' => [[]],
            'a value that is not a string' => [['a' => 1]],
            'a numeric key' => [[2 => 'id']],
            'an empty key' => [['' => 'id']],
            'an empty value' => [['id' => '']],
        ];
    }

    public function testEmptyStringCondition(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Condition as string must be a non-empty column name');
        BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class, '')])->asQuery();
    }

    public function testViaAcceptsTheTableAsANamedArgument(): void
    {
        $this->assertSame(
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class)->via('link')])->asSQL(),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class)->via(table: 'link')])->asSQL(),
        );
    }

    #[DataProvider('invalidConditionProvider')]
    public function testInvalidCondition(array $condition): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Condition as array must map non-empty source column names to non-empty target column names');
        BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class, $condition)])->asQuery();
    }

    #[DataProvider('invalidConditionProvider')]
    public function testInvalidViaCondition(array $condition): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Condition as array must map non-empty source column names to non-empty target column names');
        BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class)->via('link', null, $condition)])->asQuery();
    }

    private static function assignmentKey(string $table): string
    {
        return sprintf(
            self::sql('{#::#} = "%1$s"."employeeUUID" AND {#::#} = "%1$s"."projectUUID"', [Source::column('employeeUUID'), Source::column('projectUUID')]),
            $table,
        );
    }

    private static function assignmentWith(string $alias, string $join): string
    {
        return sprintf('SELECT "assignment".*, %s FROM "assignment" %s LIMIT 100', self::rows($alias), $join);
    }

    public function testCompositePrimaryKeyOfTheSourceComparesEveryColumn(): void
    {
        $this->assertSame(
            self::assignmentWith('notes', self::many('notes', 'assignment', sprintf('SELECT "assignment_note".* FROM "assignment_note" WHERE (%s) LIMIT 100', self::assignmentKey('assignment_note')))),
            Assignment::fetch()->with('notes')->asSQL(),
        );
    }

    public function testCompositePrimaryKeyOfTheTargetComparesEveryColumn(): void
    {
        $this->assertSame(
            sprintf(
                self::sql('SELECT "assignment_note".*, {#::#} AS "assignment" FROM "assignment_note" %s LIMIT 100', [Target::rows('assignment')]),
                self::one('assignment', 'assignment_note', sprintf('SELECT "assignment".* FROM "assignment" WHERE (%s) LIMIT 1', self::assignmentKey('assignment'))),
            ),
            AssignmentNote::fetch()->with('assignment')->asSQL(),
        );
    }

    public function testCompositePrimaryKeyOfTheSourceThroughALinkTable(): void
    {
        $this->assertSame(
            self::assignmentWith('skills', self::many('skills', 'assignment', sprintf(
                'SELECT "skill".* FROM "skill" WHERE EXISTS(SELECT 1 FROM "assignment_skill" WHERE ((%s) AND ("assignment_skill"."skillUUID" = "skill"."skillUUID"))) LIMIT 100',
                self::assignmentKey('assignment_skill'),
            ))),
            Assignment::fetch()->with('skills')->asSQL(),
        );
    }

    public function testSingleColumnPrimaryKeyOfATargetRelatedToACompositeSource(): void
    {
        $this->assertSame(
            self::assignmentWith('employee', self::one('employee', 'assignment', sprintf(self::EMPLOYEE_TARGET, self::sql('({#::#} = "employee"."employeeUUID")', [Source::column('employeeUUID')]), 1))),
            Assignment::fetch()->with('employee')->asSQL(),
        );
    }

    public function testConditionMapsSeveralColumns(): void
    {
        $this->assertSame(
            self::employeeWith('x', self::many('x', 'employee', self::sql('SELECT "assignment_note".* FROM "assignment_note" WHERE ({#::#} = "assignment_note"."authorUUID" AND {#::#} = "assignment_note"."authorName") LIMIT 100', [Source::column('employeeUUID'), Source::column('name')]))),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(AssignmentNote::class, ['employeeUUID' => 'authorUUID', 'name' => 'authorName'])])->asSQL(),
        );
    }

    public function testViaConditionMapsSeveralColumns(): void
    {
        $this->assertStringContainsString(
            self::sql('EXISTS(SELECT 1 FROM "link" WHERE (({#::#} = "link"."employeeUUID") AND ("link"."a" = "plain"."a" AND "link"."b" = "plain"."b")))', [Source::column('employeeUUID')]),
            BareEmployee::fetch()->with(['x' => fn() => Many::of(Plain::class)->via('link', null, ['a' => 'a', 'b' => 'b'])])->asSQL(),
        );
    }

    public static function invalidDeclarationProvider(): array
    {
        return [
            'an unknown alias' => [
                static fn() => BareEmployee::fetch()->with('unknown'),
                InvalidArgumentException::class,
                'Unknown relation unknown',
            ],
            'a definition that is not callable' => [
                static fn() => InvalidRelations::fetch()->with('notCallable')->asQuery(),
                InvalidArgumentException::class,
                'Relation definition must be callable',
            ],
            'a definition that does not return a relation' => [
                static fn() => InvalidRelations::fetch()->with('notARelation')->asQuery(),
                RuntimeException::class,
                'Relation definition must return instance of F4\Relentity\Relation\RelationInterface',
            ],
            'a customization that is not callable' => [
                static fn() => BareEmployee::fetch()->with(['x' => 'not callable']),
                InvalidArgumentException::class,
                'Relation customization must be a callable',
            ],
            'a customization without an alias' => [
                static fn() => BareEmployee::fetch()->with([fn() => Many::of(Plain::class)]),
                InvalidArgumentException::class,
                'Relation customization must have an alias',
            ],
            'a customization with a numeric alias' => [
                static fn() => BareEmployee::fetch()->with(['1' => fn() => Many::of(Plain::class)]),
                InvalidArgumentException::class,
                'Relation customization must have an alias',
            ],
            'an unknown alias in an array' => [
                static fn() => BareEmployee::fetch()->with(['manager', 'nope']),
                InvalidArgumentException::class,
                'Unknown relation nope',
            ],
            'an empty alias in an array' => [
                static fn() => BareEmployee::fetch()->with(['']),
                InvalidArgumentException::class,
                'Unknown relation ',
            ],
            'a nested array' => [
                static fn() => BareEmployee::fetch()->with([['x' => fn() => Many::of(Plain::class)]]), // @phpstan-ignore argument.type (invalid on purpose)
                InvalidArgumentException::class,
                'Relation customization must have an alias',
            ],
            'a customization with an empty alias' => [
                static fn() => BareEmployee::fetch()->with(['' => fn() => Many::of(Plain::class)]),
                InvalidArgumentException::class,
                'Relation customization must have an alias',
            ],
        ];
    }

    #[DataProvider('invalidDeclarationProvider')]
    public function testInvalidDeclaration(Closure $build, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $build();
    }

    public function testJoinRequiresASource(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot determine source relentity');
        Many::of(Plain::class)->appendJoinExpression(DB::select('*')->from('plain'), 'x');
    }

    public function testSelectExpression(): void
    {
        $this->assertSame(
            self::sql('SELECT *, {#::#} AS "alias" FROM "plain"', [Target::rows('alias')]),
            One::of(Plain::class)->appendSelectExpression(DB::select('*'), 'alias')->from('plain')->asSQL(),
        );
    }
}
