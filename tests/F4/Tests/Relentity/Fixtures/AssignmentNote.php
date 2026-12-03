<?php

declare(strict_types=1);

namespace F4\Tests\Relentity\Fixtures;

use F4\Relentity\AbstractRelentity;
use F4\Relentity\Relation\{One, RelationInterface};

/**
 * A row that belongs to an entity with a composite primary key
 */
class AssignmentNote extends AbstractRelentity
{
    public const string TABLE_NAME = 'assignment_note';
    public const string PRIMARY_KEY = 'noteUUID';
    public const array RELATIONS = [
        'assignment' => static function (): RelationInterface {
            return One::of(Assignment::class);
        },
    ];
}
