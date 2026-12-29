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

use Cake\Event\EventDispatcherTrait;
use Cake\Queue\Job\JobTimeoutException;
use Cake\Queue\Job\Message;
use Enqueue\Consumption\Context\End;
use Enqueue\Consumption\Context\MessageReceived;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\Context\PostMessageReceived;
use Enqueue\Consumption\Context\Start;
use Enqueue\Consumption\EndExtensionInterface;
use Enqueue\Consumption\MessageReceivedExtensionInterface;
use Enqueue\Consumption\MessageResultExtensionInterface;
use Enqueue\Consumption\PostMessageReceivedExtensionInterface;
use Enqueue\Consumption\Result;
use Enqueue\Consumption\StartExtensionInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Enforces per-message execution timeouts during consumption.
 *
 * The extension is inert until a timeout resolves for a message from a
 * `TimeoutStamp`, the job class `Timeout` attribute or `$timeout`
 * static property, or the worker fallback given to the constructor.
 * When armed, expiry of the
 * alarm throws `JobTimeoutException` into the running job; when the
 * resolved decision is reject-on-timeout, the message is rejected
 * instead of requeued.
 */
class TimeoutExtension implements StartExtensionInterface, MessageReceivedExtensionInterface, MessageResultExtensionInterface, PostMessageReceivedExtensionInterface, EndExtensionInterface
{
    use EventDispatcherTrait;

    /**
     * Timer that arms the `SIGALRM` alarm and restores the previous handler.
     */
    protected readonly TimeoutSignalTimer $timer;

    /**
     * Logger captured from the consumption context.
     */
    protected ?LoggerInterface $logger = null;

    /**
     * Whether missing pcntl availability has already been logged.
     */
    protected bool $unavailableLogged = false;

    /**
     * Whether the current message timed out.
     */
    protected bool $timedOut = false;

    /**
     * Timeout in seconds armed for the current message.
     */
    protected ?int $timeoutSeconds = null;

    /**
     * Whether a timeout is terminal for the current message.
     */
    protected bool $rejectOnTimeout = false;

    /**
     * Create the extension with an optional worker-level timeout fallback.
     *
     * @param int|null $workerTimeout Fallback timeout in seconds when neither stamp nor job defines one.
     * @param bool $killOnTimeout Terminate the worker process on timeout instead of unwinding the job.
     */
    public function __construct(
        protected readonly ?int $workerTimeout = null,
        protected readonly bool $killOnTimeout = false,
    ) {
        if ($workerTimeout !== null && $workerTimeout < 1) {
            throw new InvalidArgumentException('Consume `timeout` must be null or a positive integer.');
        }

        $this->timer = new TimeoutSignalTimer(function (): void {
            $this->expireTimeout();
        });
    }

    /**
     * Remember the logger and reset state. The signal handler is
     * registered lazily by the timer when a message first arms it.
     *
     * @param \Enqueue\Consumption\Context\Start $context Context.
     */
    public function onStart(Start $context): void
    {
        $this->logger = $context->getLogger();
        $this->resetState();

        if (!$this->timer->isAvailable()) {
            $this->logUnavailableOnce();
        }
    }

    /**
     * Resolve the timeout for the received message and arm the timer
     * when one resolves from stamp, job attribute/static or worker fallback.
     *
     * @param \Enqueue\Consumption\Context\MessageReceived $context Context.
     */
    public function onMessageReceived(MessageReceived $context): void
    {
        $this->logger = $context->getLogger();
        $this->timer->disarm();
        $this->resetState();

        if (!$this->timer->isAvailable()) {
            $this->logUnavailableOnce();

            return;
        }

        try {
            $jobMessage = new Message($context->getMessage(), $context->getContext());
            $timeout = $jobMessage->getTimeout() ?? $this->workerTimeout;
            $rejectOnTimeout = $jobMessage->getRejectOnTimeout();
        } catch (Throwable) {
            return;
        }

        if ($timeout === null || $timeout < 1) {
            return;
        }

        $this->timeoutSeconds = $timeout;
        $this->rejectOnTimeout = $rejectOnTimeout;
        $this->timer->arm($timeout);
    }

    /**
     * Signal handler entry point: records the timeout, then throws or kills the worker.
     *
     * @param int $signal Signal number.
     */
    public function handleTimeout(int $signal): void
    {
        unset($signal);

        $this->timer->disarm();
        $this->expireTimeout();
    }

    /**
     * Disarm the timer and, for a reject-on-timeout expiry, convert
     * the result to a terminal rejection and dispatch the failed event.
     *
     * @param \Enqueue\Consumption\Context\MessageResult $context Context.
     */
    public function onResult(MessageResult $context): void
    {
        $timedOut = $this->timedOut;
        $timeoutSeconds = $this->timeoutSeconds;
        $rejectOnTimeout = $this->rejectOnTimeout;
        $this->timer->disarm();

        if (!$timedOut || !$rejectOnTimeout) {
            return;
        }

        $message = $context->getMessage();
        $exception = $message->getProperty('jobException');
        if (!$exception instanceof JobTimeoutException) {
            $exception = new JobTimeoutException($timeoutSeconds ?? 0);
            $message->setProperty('jobException', $exception);
        }

        $context->changeResult(
            Result::reject(sprintf('Job timed out after %d seconds.', $timeoutSeconds ?? 0)),
        );

        $this->dispatchEvent(
            'Consumption.TimeoutExtension.failed',
            ['exception' => $exception->getMessage(), 'logger' => $context->getLogger()],
            new Message($message, $context->getContext()),
        );
    }

    /**
     * Disarm any leftover alarm, restore the previous signal handler
     * and reset per-message state.
     *
     * @param \Enqueue\Consumption\Context\PostMessageReceived $context Context.
     */
    public function onPostMessageReceived(PostMessageReceived $context): void
    {
        $this->logger = $context->getLogger();
        $this->timer->disarm();
        $this->resetState();
        $this->timer->restore();
    }

    /**
     * Disarm any leftover alarm and restore the previous signal handler.
     *
     * @param \Enqueue\Consumption\Context\End $context Context.
     */
    public function onEnd(End $context): void
    {
        $this->logger = $context->getLogger();
        $this->timer->disarm();
        $this->resetState();
        $this->timer->restore();
    }

    /**
     * Record the timeout, then throw into the job or kill the worker.
     */
    protected function expireTimeout(): void
    {
        $this->timedOut = true;

        if ($this->logger instanceof LoggerInterface) {
            $this->logger->debug(sprintf(
                '[TimeoutExtension] Job timed out after %d seconds.',
                $this->timeoutSeconds ?? 0,
            ));
        }

        if ($this->killOnTimeout) {
            $this->killWorker();
        }

        throw new JobTimeoutException($this->timeoutSeconds ?? 0);
    }

    /**
     * Reset per-message timeout state.
     */
    protected function resetState(): void
    {
        $this->timedOut = false;
        $this->timeoutSeconds = null;
        $this->rejectOnTimeout = false;
    }

    /**
     * Log once that timeouts are unavailable without pcntl.
     */
    protected function logUnavailableOnce(): void
    {
        if ($this->unavailableLogged || !$this->logger instanceof LoggerInterface) {
            return;
        }

        $this->unavailableLogged = true;
        $this->logger->debug('[TimeoutExtension] pcntl is not available; job timeouts are disabled.');
    }

    /**
     * Terminate this worker process.
     */
    protected function killWorker(): void
    {
        if (function_exists('posix_kill') && function_exists('posix_getpid')) {
            posix_kill(posix_getpid(), 9);
        }

        exit(1);
    }
}
