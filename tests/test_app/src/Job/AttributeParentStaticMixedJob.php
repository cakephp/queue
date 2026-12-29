<?php
declare(strict_types=1);

namespace TestApp\Job;

class AttributeParentStaticMixedJob extends AttributeBaseJob
{
    public static $maxAttempts = 3;

    public static $shouldBeUnique = true;

    public static $timeout = 3;

    public static $rejectOnTimeout = true;
}
