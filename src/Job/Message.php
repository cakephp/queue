<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @since         0.1.0
 * @license       https://opensource.org/licenses/MIT MIT License
 */
namespace Cake\Queue\Job;

use ArrayAccess;
use Cake\Container\ContainerInterface;
use Cake\Queue\Attribute\JobAttributeReader;
use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;
use Cake\Queue\Bus\Stamp\RejectOnTimeoutStamp;
use Cake\Queue\Bus\Stamp\TimeoutStamp;
use Cake\Queue\Bus\StampParser;
use Cake\Queue\Dto\DtoManager;
use Cake\Utility\Hash;
use Closure;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use InvalidArgumentException;
use JsonSerializable;
use RuntimeException;

class Message implements JsonSerializable
{
    /**
     * @var array<string, mixed>
     */
    protected array $parsedBody;

    protected ?Closure $callable = null;

    protected ?object $dto = null;

    /**
     * @var class-string|null
     */
    protected ?string $dtoHydratedAs = null;

    /**
     * A body that does not decode to an array (corrupt transport payload) is
     * treated as empty: such messages fail callable resolution downstream
     * and are rejected as invalid instead of crashing the worker.
     *
     * @param \Interop\Queue\Message $originalMessage Queue message.
     * @param \Interop\Queue\Context $context Context.
     * @param \Cake\Container\ContainerInterface|null $container DI container instance
     */
    public function __construct(
        protected readonly QueueMessage $originalMessage,
        protected readonly Context $context,
        protected readonly ?ContainerInterface $container = null,
    ) {
        $parsed = json_decode($originalMessage->getBody(), true);
        $this->parsedBody = is_array($parsed) ? $parsed : [];
    }

    /**
     * Re-read the transport body into the parsed cache.
     *
     * A `Processor.message.seen` listener may rewrite the raw queue message
     * (for example to normalize a legacy payload) after this message was
     * constructed. Call this after dispatching `seen` so callable resolution
     * and job arguments observe the rewritten body.
     *
     * @return void
     */
    public function refreshParsedBody(): void
    {
        $parsed = json_decode($this->originalMessage->getBody(), true);
        $this->parsedBody = is_array($parsed) ? $parsed : [];
        $this->callable = null;
        $this->dto = null;
        $this->dtoHydratedAs = null;
    }

    /**
     * Get the queue context.
     *
     * @return \Interop\Queue\Context
     */
    public function getContext(): Context
    {
        return $this->context;
    }

    /**
     * Get the original queue message.
     *
     * @return \Interop\Queue\Message
     */
    public function getOriginalMessage(): QueueMessage
    {
        return $this->originalMessage;
    }

    /**
     * Get the parsed message body.
     *
     * @return array<string, mixed>
     */
    public function getParsedBody(): array
    {
        return $this->parsedBody;
    }

    /**
     * Get a closure containing the callable in the job.
     *
     * Supported callables include:
     * - array of [class, method]. The class will be constructed with no constructor parameters.
     *
     * @return \Closure
     */
    public function getCallable(): Closure
    {
        if ($this->callable instanceof Closure) {
            return $this->callable;
        }

        $target = $this->getTarget();
        if ($this->container instanceof ContainerInterface && $this->container->has($target[0])) {
            $object = $this->container->get($target[0]);
        } else {
            $object = new $target[0]();
        }

        $callable = [$object, $target[1]];
        if (!is_callable($callable)) {
            throw new RuntimeException(sprintf(
                'Message callable `%s::%s` is not callable.',
                $target[0],
                $target[1],
            ));
        }

        $this->callable = Closure::fromCallable($callable);

        return $this->callable;
    }

    /**
     * Get the target class and method.
     *
     * @return array{class-string, string}
     */
    public function getTarget(): array
    {
        /** @var array{class-string, string}|null $target */
        $target = $this->parsedBody['class'] ?? null;

        if (!is_array($target) || count($target) !== 2) {
            throw new RuntimeException(sprintf(
                'Message class should be in the form `[class, method]` got `%s`',
                (string)json_encode($target),
            ));
        }

        return $target;
    }

    /**
     * @param mixed $key Key
     * @param mixed $default Default value.
     */
    public function getArgument(mixed $key = null, mixed $default = null): mixed
    {
        // support old jobs that still use args key
        if (array_key_exists('data', $this->parsedBody)) {
            $data = $this->parsedBody['data'];
        } else {
            // support old jobs that still use args key
            $data = $this->parsedBody['args'][0] ?? null;
        }

        if ($key === null) {
            return $data;
        }

        if (!is_array($data) && !$data instanceof ArrayAccess) {
            return $default;
        }

        return Hash::get($data, $key, $default);
    }

    /**
     * Get the DTO class name recorded on the message body at dispatch time, if any.
     *
     * This value is metadata for uniqueness hashing and debugging. It is never used
     * as the hydration target, pass the expected class to `getDto()` instead.
     *
     * @return class-string|null
     */
    public function getDtoClass(): ?string
    {
        $dtoClass = $this->parsedBody['dtoClass'] ?? null;
        if (!is_string($dtoClass) || !class_exists($dtoClass)) {
            return null;
        }

        return $dtoClass;
    }

    /**
     * Hydrate the message data into the expected DTO class.
     *
     * The class name must come from application code, not from the message body.
     * That keeps queue consumers safe if a message is tampered with: only the type
     * the job asks for is ever instantiated.
     *
     * @template T of object
     * @param class-string<T> $dtoClass The DTO class the job expects.
     * @return T
     * @throws \InvalidArgumentException When `$dtoClass` does not exist or cannot be hydrated.
     */
    public function getDto(string $dtoClass): object
    {
        if ($this->dto !== null && $this->dtoHydratedAs === $dtoClass) {
            assert($this->dto instanceof $dtoClass);

            return $this->dto;
        }

        if (!class_exists($dtoClass)) {
            throw new InvalidArgumentException(sprintf('DTO class `%s` does not exist.', $dtoClass));
        }

        $dto = DtoManager::deserialize($this->getArgument(), $dtoClass);
        assert($dto instanceof $dtoClass);

        $this->dto = $dto;
        $this->dtoHydratedAs = $dtoClass;

        return $dto;
    }

    /**
     * Get the envelope metadata recorded on the message body at dispatch time.
     *
     * Metadata carries bookkeeping fields that belong next to the payload,
     * not inside it, so `data` stays pure for DTO hydration.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        $metadata = $this->parsedBody['metadata'] ?? [];

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * The maximum number of attempts allowed for this message.
     * A stamped budget wins over the job class declaration.
     *
     * Resolves the stamp first, then the `MaxAttempts` attribute or the
     * static `$maxAttempts` property through `JobAttributeReader`.
     */
    public function getMaxAttempts(): ?int
    {
        $target = $this->getTarget();

        $stamp = StampParser::lastFromBody($this->parsedBody, MaxAttemptsStamp::class);
        if ($stamp instanceof MaxAttemptsStamp) {
            return $stamp->getMaxAttempts();
        }

        $class = $target[0];

        return JobAttributeReader::getMaxAttempts($class);
    }

    /**
     * The execution timeout in seconds for this message, if any.
     * A stamped timeout wins over the job class declaration.
     *
     * Resolves the stamp first, then the `Timeout` attribute or the
     * static `$timeout` property through `JobAttributeReader`.
     */
    public function getTimeout(): ?int
    {
        $target = $this->getTarget();

        $stamp = StampParser::lastFromBody($this->parsedBody, TimeoutStamp::class);
        if ($stamp instanceof TimeoutStamp) {
            return $stamp->getTimeout();
        }

        $class = $target[0];

        return JobAttributeReader::getTimeout($class);
    }

    /**
     * Whether a timeout is terminal for this message.
     * A stamped decision wins over the job class declaration.
     *
     * Resolves the stamp first, then the `RejectOnTimeout` attribute or
     * the static `$rejectOnTimeout` property through `JobAttributeReader`.
     */
    public function getRejectOnTimeout(): bool
    {
        $target = $this->getTarget();

        $stamp = StampParser::lastFromBody($this->parsedBody, RejectOnTimeoutStamp::class);
        if ($stamp instanceof RejectOnTimeoutStamp) {
            return $stamp->isRejectOnTimeout();
        }

        $class = $target[0];

        return JobAttributeReader::isRejectOnTimeout($class);
    }

    /**
     * Convert the message to a string representation.
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string)json_encode($this);
    }

    /**
     * Serialize the message to JSON.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->parsedBody;
    }
}
