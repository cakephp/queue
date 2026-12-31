<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Log\Log;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

class SleepJob implements JobInterface
{
    public function execute(Message $message): ?string
    {
        $seconds = (int)($message->getArgument('sleep') ?? 0);

        Log::debug('SleepJob is sleeping');
        if ($message->getArgument('loop')) {
            while (true) {
                usleep(10000);
            }
        }

        if ($seconds > 0) {
            sleep($seconds);
        }

        Log::debug('SleepJob finished');

        return Processor::ACK;
    }
}
