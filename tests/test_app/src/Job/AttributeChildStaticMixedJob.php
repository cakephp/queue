<?php
declare(strict_types=1);

namespace TestApp\Job;

class AttributeChildStaticMixedJob extends AttributeParentMixedJob
{
    public static $maxAttempts = 3;

    public static $shouldBeUnique = false;
}
