<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Log\Log;
use Cake\Queue\Job\Message;
use Interop\Queue\Processor;
use Throwable;

class CatchTimeoutSleepJob extends SleepJob
{
    public function execute(Message $message): ?string
    {
        $seconds = (int)($message->getArgument('sleep') ?? 0);

        Log::debug('CatchTimeoutSleepJob is sleeping');
        try {
            if ($seconds > 0) {
                sleep($seconds);
            }
        } catch (Throwable) {
            Log::debug('CatchTimeoutSleepJob caught timeout');

            return Processor::ACK;
        }

        Log::debug('CatchTimeoutSleepJob finished');

        return Processor::ACK;
    }
}
