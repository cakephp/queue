<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Queue\Attribute\MaxAttempts;
use Cake\Queue\Attribute\RejectOnTimeout;
use Cake\Queue\Attribute\Timeout;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

#[MaxAttempts(9)]
#[Timeout(9)]
#[RejectOnTimeout]
class AttributeStaticMixJob implements JobInterface
{
    public static $maxAttempts = 3;

    public static $timeout = 3;

    public static $rejectOnTimeout = false;

    public function execute(Message $message): ?string
    {
        return Processor::ACK;
    }
}
