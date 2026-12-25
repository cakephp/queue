<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Log\Log;
use Cake\Queue\Attribute\MaxAttempts;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use RuntimeException;

#[MaxAttempts(3)]
class AttributeMaxAttemptsJob implements JobInterface
{
    public function execute(Message $message): ?string
    {
        Log::debug('AttributeMaxAttemptsJob is requeueing');

        throw new RuntimeException('example AttributeMaxAttemptsJob exception message');
    }
}
