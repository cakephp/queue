<?php
declare(strict_types=1);

namespace TestApp\Job;

use Cake\Queue\Attribute\MaxAttempts;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

/**
 * Upload job
 */
#[MaxAttempts(3)]
class UploadJob implements JobInterface
{
    /**
     * Executes logic for UploadJob
     *
     * @param \Cake\Queue\Job\Message $message job message
     */
    public function execute(Message $message): ?string
    {
        return Processor::ACK;
    }
}
