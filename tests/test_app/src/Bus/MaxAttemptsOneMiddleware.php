<?php
declare(strict_types=1);

namespace TestApp\Bus;

use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\BusStackInterface;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;

/**
 * Tags every envelope with a one-attempt budget. Declared with a
 * no-argument constructor so it can be referenced by class name from
 * queue config.
 */
class MaxAttemptsOneMiddleware implements BusMiddlewareInterface
{
    public function handle(Envelope $envelope, BusStackInterface $stack): Envelope
    {
        return $stack->next()->handle($envelope->withStamp(new MaxAttemptsStamp(1)), $stack);
    }
}
