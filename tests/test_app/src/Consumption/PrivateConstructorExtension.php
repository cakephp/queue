<?php
declare(strict_types=1);

namespace TestApp\Consumption;

use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\MessageResultExtensionInterface;

/**
 * Extension with a private constructor: unresolvable without the container.
 */
class PrivateConstructorExtension implements MessageResultExtensionInterface
{
    private function __construct()
    {
    }

    public function onResult(MessageResult $context): void
    {
        unset($context);
    }
}
