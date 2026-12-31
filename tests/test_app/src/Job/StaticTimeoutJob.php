<?php
declare(strict_types=1);

namespace TestApp\Job;

class StaticTimeoutJob extends SleepJob
{
    public static $timeout = 1;

    public static $rejectOnTimeout = true;
}
