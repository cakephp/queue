<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Queue\Attribute\MaxAttempts;
use Cake\Queue\Attribute\RejectOnTimeout;
use Cake\Queue\Attribute\ShouldBeUnique;
use Cake\Queue\Attribute\Timeout;

#[MaxAttempts(9)]
#[Timeout(9)]
#[RejectOnTimeout(false)]
#[ShouldBeUnique(false)]
class AttributeChildAttributeMixedJob extends AttributeParentStaticMixedJob
{
}
