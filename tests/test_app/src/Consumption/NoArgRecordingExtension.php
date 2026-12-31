<?php
declare(strict_types=1);

namespace TestApp\Consumption;

use Enqueue\Consumption\Context\Start;

class NoArgRecordingExtension extends RecordingExtension
{
    /**
     * @var list<string>
     */
    public static array $started = [];

    /**
     * @param array<string> $calls
     */
    public function __construct(array &$calls = [])
    {
        parent::__construct('stub', $calls);
    }

    public function onStart(Start $context): void
    {
        self::$started[] = 'stub.start';
        parent::onStart($context);
    }
}
