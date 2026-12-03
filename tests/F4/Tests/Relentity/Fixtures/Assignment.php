<?php

declare(strict_types=1);

namespace F4\Tests\Relentity\Fixtures;

use F4\Relentity\AbstractRelentity;
use F4\Relentity\Relation\{Many, ManyToMany, One, RelationInterface};

/**
 * A link table identified by a composite primary key
 */
class Assignment extends AbstractRelentity
{
    public const string TABLE_NAME = 'assignment';
    public const array PRIMARY_KEY = ['employeeUUID', 'projectUUID'];
    public const array RELATIONS = [
        'employee' => static function (): RelationInterface {
            return One::of(Employee::class);
        },
        'notes' => static function (): RelationInterface {
            return Many::of(AssignmentNote::class);
        },
        'skills' => static function (): RelationInterface {
            return ManyToMany::of(Skill::class)->via('assignment_skill');
        },
    ];
}
