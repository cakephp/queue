<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 *
 * Licensed under The MIT License
 * Wikipedia: https://en.wikipedia.org/wiki/MIT_License
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 * @license MIT License
 * @since 3.0.0
 * @link https://cakephp.org
 */
namespace Cake\Queue\Consumption;

use Closure;

use const SIG_DFL;
use const SIGALRM;

/**
 * Arms and disarms the single per-process `SIGALRM` timer.
 *
 * The signal handler is registered lazily on the first arm and the
 * previously registered handler and async-signals mode are restored
 * when the timer is released.
 *
 * @internal
 */
final class TimeoutSignalTimer
{
    /**
     * Callback invoked when the alarm expires.
     */
    private readonly Closure $onExpire;

    /**
     * Whether the `SIGALRM` handler has been registered.
     */
    private bool $handlerRegistered = false;

    /**
     * Handler that was registered for `SIGALRM` before this timer, restored afterwards.
     */
    private mixed $previousHandler = null;

    /**
     * Async-signals mode that was active before this timer enabled it.
     */
    private bool $previousAsyncSignals = false;

    /**
     * Whether an alarm is currently armed.
     */
    private bool $armed = false;

    /**
     * Create the timer with the callback invoked on expiry.
     *
     * @param \Closure $onExpire Callback invoked when the alarm expires. It may throw or terminate the process.
     */
    public function __construct(Closure $onExpire)
    {
        $this->onExpire = $onExpire;
    }

    /**
     * Whether pcntl signal functions are available.
     */
    public function isAvailable(): bool
    {
        return extension_loaded('pcntl')
            && function_exists('pcntl_alarm')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_signal_get_handler')
            && function_exists('pcntl_async_signals');
    }

    /**
     * Arm the timer to expire after the given number of seconds.
     *
     * @param int $seconds Seconds until expiry.
     */
    public function arm(int $seconds): void
    {
        $this->ensureHandler();
        pcntl_alarm($seconds);
        $this->armed = true;
    }

    /**
     * Cancel any armed alarm.
     */
    public function disarm(): void
    {
        if ($this->armed && $this->isAvailable()) {
            pcntl_alarm(0);
        }

        $this->armed = false;
    }

    /**
     * Disarm the timer and restore the previous signal handler.
     */
    public function restore(): void
    {
        if (!$this->handlerRegistered) {
            return;
        }

        $this->disarm();
        if ($this->isAvailable()) {
            pcntl_signal(SIGALRM, $this->previousHandler ?? SIG_DFL);
            pcntl_async_signals($this->previousAsyncSignals);
        }

        $this->handlerRegistered = false;
        $this->previousHandler = null;
    }

    /**
     * Signal handler entry point registered with pcntl.
     *
     * @param int $signal Signal number.
     */
    public function handleSignal(int $signal): void
    {
        unset($signal);

        $this->armed = false;
        ($this->onExpire)();
    }

    /**
     * Register the `SIGALRM` handler once, capturing the previous one.
     */
    private function ensureHandler(): void
    {
        if ($this->handlerRegistered) {
            return;
        }

        $this->previousHandler = pcntl_signal_get_handler(SIGALRM);
        $this->previousAsyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, [$this, 'handleSignal']);
        $this->handlerRegistered = true;
    }
}
