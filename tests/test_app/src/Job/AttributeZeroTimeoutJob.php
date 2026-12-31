<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Queue\Attribute\Timeout;

#[Timeout(0)]
class AttributeZeroTimeoutJob extends AttributeBaseJob
{
}
