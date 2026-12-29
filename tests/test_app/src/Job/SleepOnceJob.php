<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Log\Log;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

class SleepOnceJob implements JobInterface
{
    public function execute(Message $message): ?string
    {
        $marker = (string)$message->getArgument('marker');
        $done = (string)$message->getArgument('done');

        if (file_exists($marker)) {
            file_put_contents($done, 'ok');
            Log::debug('SleepOnceJob finished');

            return Processor::ACK;
        }

        file_put_contents($marker, 'started');
        Log::debug('SleepOnceJob is sleeping');
        sleep(5);

        return Processor::ACK;
    }
}
