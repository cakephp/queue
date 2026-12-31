<?php
declare(strict_types=1);

namespace TestApp\Consumption;

use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\Context\Start;
use Enqueue\Consumption\MessageResultExtensionInterface;
use Enqueue\Consumption\StartExtensionInterface;

class RecordingExtension implements StartExtensionInterface, MessageResultExtensionInterface
{
    /**
     * @param array<string> $calls
     */
    public function __construct(
        private readonly string $name,
        private array &$calls,
    ) {
    }

    public function onStart(Start $context): void
    {
        unset($context);
        $this->calls[] = $this->name . '.start';
    }

    public function onResult(MessageResult $context): void
    {
        $this->calls[] = $this->name . '.result:' . $context->getResult();
    }
}
