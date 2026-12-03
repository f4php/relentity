<?php

declare(strict_types=1);

namespace F4\Tests\Relentity\Fixtures;

use F4\Relentity\AbstractRelentity;

class EmptyColumnPrimaryKey extends AbstractRelentity
{
    public const string TABLE_NAME = 'invalid_primary_key';
    public const array PRIMARY_KEY = ['a', ''];
}
