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
 * @since         3.0.0
 * @license       https://opensource.org/licenses/MIT MIT License
 */
namespace Cake\Queue;

use Cake\Container\ContainerInterface as CakeContainerInterface;
use Cake\Core\App;
use Cake\Log\Log;
use Cake\Queue\Attribute\JobAttributeReader;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\Dispatch;
use Cake\Queue\Bus\DispatchResult;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\NonSendableStampInterface;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\Stamp\RejectOnTimeoutStamp;
use Cake\Queue\Bus\Stamp\TimeoutStamp;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\Client\EnqueueClient;
use Cake\Queue\Dto\DtoManager;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use WeakMap;

/**
 * Dispatches jobs and reuses transport clients within one application.
 */
class QueueService
{
    /**
     * Dropping a configuration releases its client in every service.
     *
     * @var \WeakMap<\Cake\Queue\QueueConfig, \Cake\Queue\Client\EnqueueClient>
     */
    private WeakMap $clients;

    /**
     * Share clients for containers without a registered queue service.
     * Caching the service itself would keep the weak key alive via its container.
     *
     * @var \WeakMap<\Psr\Container\ContainerInterface, \WeakMap<\Cake\Queue\QueueConfig, \Cake\Queue\Client\EnqueueClient>>|null
     */
    private static ?WeakMap $fallbackClients = null;

    /**
     * @param \Psr\Container\ContainerInterface|null $container Application services.
     */
    public function __construct(private readonly ?ContainerInterface $container = null)
    {
        $this->clients = new WeakMap();
    }

    /**
     * Resolve one service for both middleware and transport.
     *
     * @param \Psr\Container\ContainerInterface|null $container Application services.
     * @param \Cake\Queue\QueueService|null $queue Explicit service.
     * @return self
     */
    public static function resolve(?ContainerInterface $container = null, ?self $queue = null): self
    {
        if (!$container instanceof ContainerInterface) {
            return $queue ?? QueueManager::getService();
        }

        // On a Cake container `has()` also matches autowirable unregistered
        // classes, which would lose the shared fallback clients below, so
        // only an explicit registration counts there.
        $hasService = $container instanceof CakeContainerInterface
            ? $container->hasDefinition(self::class)
            : $container->has(self::class);
        if (!$queue instanceof self && $hasService) {
            $queue = $container->get(self::class);
            if (!$queue instanceof self) {
                throw new InvalidArgumentException('The registered queue service must be a QueueService.');
            }
        }

        if ($queue instanceof self) {
            if ($queue->container !== $container) {
                throw new InvalidArgumentException('The queue service and container must belong to the same application.');
            }

            return $queue;
        }

        self::$fallbackClients ??= new WeakMap();
        $queue = new self($container);
        $clients = self::$fallbackClients[$container] ?? null;
        if ($clients instanceof WeakMap) {
            $queue->clients = $clients;
        } else {
            self::$fallbackClients[$container] = $queue->clients;
        }

        return $queue;
    }

    /**
     * @return \Cake\Container\ContainerInterface|null
     */
    public function getCakeContainer(): ?CakeContainerInterface
    {
        return $this->container instanceof CakeContainerInterface ? $this->container : null;
    }

    /**
     * @param string $name Queue configuration name.
     * @return \Cake\Queue\Client\EnqueueClient
     */
    public function engine(string $name): EnqueueClient
    {
        $adapter = QueueManager::config($name);
        $cached = $this->clients[$adapter] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $config = $adapter->settings;
        $config += [
            'logger' => null,
            'receiveTimeout' => null,
            'clientClass' => EnqueueClient::class,
        ];

        $logger = $config['logger'] ? Log::engine($config['logger']) : null;

        $clientClass = $config['clientClass'];
        if (!is_string($clientClass) || !class_exists($clientClass)) {
            throw new InvalidArgumentException(sprintf('Client class `%s` not found.', is_string($clientClass) ? $clientClass : gettype($clientClass)));
        }

        if (!is_a($clientClass, EnqueueClient::class, true)) {
            throw new InvalidArgumentException(sprintf('Client class `%s` must extend `%s`.', $clientClass, EnqueueClient::class));
        }

        $client = new $clientClass($config['url'], $logger, $this->container);
        $client->setupBroker();

        if ($config['receiveTimeout'] !== null) {
            $client->getQueueConsumer()->setReceiveTimeout($config['receiveTimeout']);
        }

        $this->clients[$adapter] = $client;

        return $client;
    }

    /**
     * Push a single job onto the queue.
     *
     * @param array<int, string>|string $className The classname of a job that implements the
     *   \Cake\Queue\Job\JobInterface. The class will be constructed through the
     *   container when available (or directly otherwise) and the job
     *   dispatched through the dispatch bus.
     * @param array<string, mixed>|object $data An array of data or a DTO object that will
     *   be passed to the job. When a DTO object is given it is serialized and the class
     *   name is stored as message metadata (uniqueness / debugging). Jobs must still
     *   pass the expected class to `Message::getDto()`.
     * @param array<string, mixed> $options An array of options for publishing the job:
     *   - `config` - A queue config name. Defaults to the `Config` attribute value,
     *      then 'default'.
     *   - `delay` - Time (in integer seconds) to delay message, after which it
     *      will be processed. Not all message brokers accept this. Defaults to the
     *      `Delay` attribute value, then `null`.
     *   - `dtoClass` - Optional DTO class metadata recorded on the message body.
     *     Only needed when `$data` is an array. Ignored when `$data` is already a DTO
     *     object. Does not control hydration. The job passes the expected class to
     *     `Message::getDto()`. Default `null`.
     *   - `expires` - Time (in integer seconds) after which the message expires.
     *     The message will be removed from the queue if this time is exceeded
     *     and it has not been consumed. Defaults to the `Expires` attribute value,
     *     then `null`.
     *   - `metadata` - Optional envelope data recorded on the message body next
     *     to `data` (e.g. `tags`, `_uniqueId`, `batch_id`). Unlike `data` it is
     *     never passed to the job or hydrated into a DTO. Omitted from the body
     *     when empty or not an array. The `stamps` key is reserved for the bus
     *     and must not be set here; use the `stamps` option instead. Default `[]`.
     *   - `stamps` - Optional list of `Cake\Queue\Bus\StampInterface` carried by
     *     the dispatch envelope and written to the `metadata.stamps` list.
     *     In-memory machinery stamps (`NonSendableStampInterface`,
     *     `ReceivedStamp`) are rejected. The `metadata` passes through
     *     verbatim, except for the reserved `stamps` key. Default `[]`.
     *   - `priority` - Valid values:
     *      - `\Enqueue\Client\MessagePriority::VERY_LOW`
     *      - `\Enqueue\Client\MessagePriority::LOW`
     *      - `\Enqueue\Client\MessagePriority::NORMAL`
     *      - `\Enqueue\Client\MessagePriority::HIGH`
     *      - `\Enqueue\Client\MessagePriority::VERY_HIGH`
     *   - `queue` - The name of a queue to use, from the `Queue` attribute value,
     *     then queue `config` array or string 'default' if empty.
     *     Defaults to the `Priority` attribute value, then `null`.
     *   - `timeout` - Per-message execution timeout in integer seconds, carried
     *      as a `TimeoutStamp`. Overrides the `stamps` option for the same
     *      message. Default `null`.
     *   - `rejectOnTimeout` - Whether a timeout rejects the message instead of
     *      requeueing it, carried as a `RejectOnTimeoutStamp`. Overrides the
     *      `stamps` option for the same message. Default `null`.
     * Job classes may declare additive defaults via `Cake\Queue\Attribute\*`
     * attributes. Explicit `$options` values always win over attributes, and
     * the nearest declaration in the class hierarchy wins, and at the same
     * level attributes win over static properties (`$maxAttempts`,
     * `$shouldBeUnique`, `$timeout`, `$rejectOnTimeout`).
     * @return \Cake\Queue\Bus\DispatchResult Dispatch outcome: transport message
     *   identity (null when the transport assigns none) and whether the dispatch
     *   was skipped as a duplicate unique job.
     * @throws \LogicException When the dispatch pipeline is short-circuited without sending.
     */
    public function push(string|array $className, array|object $data = [], array $options = []): DispatchResult
    {
        [$job, $method] = is_array($className) ? $className : [$className, 'execute'];

        $class = App::className($job, 'Job', 'Job');
        if (is_null($class)) {
            throw new InvalidArgumentException(sprintf('`%s` class does not exist.', $job));
        }

        $dtoClass = null;
        if (is_object($data)) {
            $dtoClass = $data::class;
            $data = DtoManager::serialize($data);
        } elseif (!empty($options['dtoClass'])) {
            $dtoClass = $options['dtoClass'];
            $data = DtoManager::serialize($data);
        }

        $name = $options['config'] ?? JobAttributeReader::getConfig($class) ?? 'default';

        $config = QueueManager::getConfig($name);
        if ($config === null) {
            throw new InvalidArgumentException(sprintf('Queue config `%s` not found.', $name));
        }

        $config += [
            'logger' => null,
        ];

        $queue = $options['queue'] ?? JobAttributeReader::getQueue($class) ?? $config['queue'] ?? 'default';

        $stamps = $options['stamps'] ?? [];
        if (!is_array($stamps)) {
            throw new InvalidArgumentException('The `stamps` option must be a list of `StampInterface`.');
        }

        foreach ($stamps as $stamp) {
            if (!$stamp instanceof StampInterface) {
                throw new InvalidArgumentException(sprintf(
                    'The `stamps` option must be a list of `StampInterface`, `%s` given.',
                    get_debug_type($stamp),
                ));
            }

            if ($stamp instanceof ReceivedStamp) {
                throw new InvalidArgumentException(
                    'The `stamps` option must not contain `ReceivedStamp`: it marks consumed envelopes.',
                );
            }

            if ($stamp instanceof NonSendableStampInterface) {
                throw new InvalidArgumentException(sprintf(
                    'The `stamps` option must not contain `%s`: it never leaves the process.',
                    $stamp::class,
                ));
            }
        }

        $timeout = $options['timeout'] ?? null;
        if ($timeout !== null) {
            if (!is_int($timeout) || $timeout < 1) {
                throw new InvalidArgumentException('The `timeout` option must be a positive integer.');
            }

            $stamps[] = new TimeoutStamp($timeout);
        }

        $rejectOnTimeout = $options['rejectOnTimeout'] ?? null;
        if ($rejectOnTimeout !== null) {
            if (!is_bool($rejectOnTimeout)) {
                throw new InvalidArgumentException('The `rejectOnTimeout` option must be a boolean.');
            }

            $stamps[] = new RejectOnTimeoutStamp($rejectOnTimeout);
        }

        $metadata = $options['metadata'] ?? null;
        if ($metadata !== null && !is_array($metadata)) {
            throw new InvalidArgumentException('The `metadata` option must be an array or null.');
        }

        if (!is_array($metadata)) {
            $metadata = [];
        }

        if (array_key_exists('stamps', $metadata)) {
            throw new InvalidArgumentException(
                'The `metadata` option must not contain a `stamps` key: ' .
                'it is reserved for the bus. Use the `stamps` option instead.',
            );
        }

        $dispatch = new Dispatch(
            $class,
            $method,
            $data,
            $dtoClass,
            $queue,
            $name,
            $options['delay'] ?? JobAttributeReader::getDelay($class),
            $options['expires'] ?? JobAttributeReader::getExpires($class),
            $options['priority'] ?? JobAttributeReader::getPriority($class),
            $metadata,
        );
        $envelope = new Envelope($dispatch, $stamps);
        $finished = BusFactory::dispatchBus($name, queue: $this)->handle($envelope);

        return DispatchResult::fromEnvelope($finished);
    }
}
