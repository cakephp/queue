<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Queue\Attribute\MaxAttempts;
use Cake\Queue\Attribute\ShouldBeUnique;

#[MaxAttempts(9)]
#[ShouldBeUnique]
class AttributeParentMixedJob extends AttributeBaseJob
{
}
