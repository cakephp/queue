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
namespace Cake\Queue;

use BadMethodCallException;
use Cake\Cache\Cache;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\DispatchResult;
use Cake\Queue\Client\EnqueueClient;
use InvalidArgumentException;
use LogicException;
use Psr\Container\ContainerInterface;

class QueueManager
{
    /**
     * Configuration sets.
     *
     * @var array<string, \Cake\Queue\QueueConfig>
     */
    protected static array $_config = [];

    protected static ?QueueService $service = null;

    /**
     * @param \Cake\Queue\QueueService|null $service Default service for static calls.
     * @return void
     */
    public static function setService(?QueueService $service): void
    {
        static::$service = $service;
    }

    /**
     * @return \Cake\Queue\QueueService
     */
    public static function getService(): QueueService
    {
        return static::$service ??= new QueueService();
    }

    /**
     * This method can be used to define configuration adapters for an application.
     *
     * To change an adapter's configuration at runtime, first drop the adapter and then
     * reconfigure it.
     *
     * Adapters will not be constructed until the first operation is done.
     *
     * ### Usage
     *
     * Assuming that the class' name is `QueueManager` the following scenarios
     * are supported:
     *
     * Setting a queue engine up.
     *
     * ```
     * QueueManager::setConfig('default', $settings);
     * ```
     *
     * Injecting a constructed adapter in:
     *
     * ```
     * QueueManager::setConfig('default', $instance);
     * ```
     *
     * Configure multiple adapters at once:
     *
     * ```
     * QueueManager::setConfig($arrayOfConfig);
     * ```
     *
     * @param array<string, array<string, mixed>>|string $key The name of the configuration, or an array of multiple configs.
     * @param array<string, mixed>|null $config An array of name => configuration data for adapter.
     * @throws \BadMethodCallException When trying to modify an existing config.
     * @throws \LogicException When trying to store an invalid structured config array.
     * @return void
     */
    public static function setConfig(string|array $key, ?array $config = null): void
    {
        if ($config === null) {
            if (!is_array($key)) {
                throw new LogicException('If config is null, key must be an array.');
            }

            foreach ($key as $name => $settings) {
                static::setConfig($name, $settings);
            }

            return;
        }

        if (is_array($key)) {
            throw new LogicException('If config is not null, key must be a string.');
        }

        if (isset(static::$_config[$key])) {
            throw new BadMethodCallException(sprintf('Cannot reconfigure existing key `%s`', $key));
        }

        if (empty($config['url'])) {
            throw new BadMethodCallException('Must specify `url` key.');
        }

        if (!empty($config['queue'])) {
            if (!is_array($config['url'])) {
                $config['url'] = [
                    'transport' => $config['url'],
                    'client' => [
                        'router_topic' => $config['queue'],
                        'router_queue' => $config['queue'],
                        'default_queue' => $config['queue'],
                    ],
                ];
            } else {
                $clientConfig = $config['url']['client'] ?? [];
                $config['url']['client'] = $clientConfig + [
                    'router_topic' => $config['queue'],
                    'router_queue' => $config['queue'],
                    'default_queue' => $config['queue'],
                ];
            }
        }

        if (!empty($config['uniqueCache'])) {
            $cacheDefaults = [
                'duration' => '+24 hours',
            ];

            $cacheConfig = [...$cacheDefaults, ...$config['uniqueCache']];

            $config['uniqueCacheKey'] = 'Cake/Queue.queueUnique.' . $key;

            Cache::setConfig($config['uniqueCacheKey'], $cacheConfig);
        }

        static::$_config[$key] = new QueueConfig($config);
    }

    /**
     * Reads existing configuration.
     *
     * @param string $key The name of the configuration.
     * @return array<string, mixed>|null Configuration data at the named key or null if the key does not exist.
     */
    public static function getConfig(string $key): ?array
    {
        return static::$_config[$key]->settings ?? null;
    }

    /**
     * Get the configured queue keys.
     *
     * @return array<int, string> List of configured queue configuration keys.
     */
    public static function configured(): array
    {
        return array_keys(static::$_config);
    }

    /**
     * Remove a configured queue adapter.
     *
     * @param string $key The config name to drop.
     * @return void
     */
    public static function drop(string $key): void
    {
        unset(static::$_config[$key]);
        BusFactory::reset($key);
    }

    /**
     * @internal
     * @param string $name Queue configuration name.
     * @return \Cake\Queue\QueueConfig
     */
    public static function config(string $name): QueueConfig
    {
        return static::$_config[$name] ?? throw new InvalidArgumentException(sprintf('Queue config `%s` not found.', $name));
    }

    /**
     * @param string $name Queue configuration name.
     * @param \Psr\Container\ContainerInterface|null $container Optional isolated container for this call.
     * @return \Cake\Queue\Client\EnqueueClient
     */
    public static function engine(string $name, ?ContainerInterface $container = null): EnqueueClient
    {
        $service = $container instanceof ContainerInterface ? new QueueService($container) : static::getService();

        return $service->engine($name);
    }

    /**
     * @see \Cake\Queue\QueueService::push()
     * @param array<int, string>|string $className Job class or callable.
     * @param array<string, mixed>|object $data Job data or DTO.
     * @param array<string, mixed> $options Dispatch options.
     * @return \Cake\Queue\Bus\DispatchResult
     */
    public static function push(string|array $className, array|object $data = [], array $options = []): DispatchResult
    {
        return static::getService()->push($className, $data, $options);
    }

    /**
     * @param class-string $class Class name
     * @param string $method Method name
     * @param array<string, mixed> $data Message data
     * @param class-string|null $dtoClass The DTO class the data was dispatched with, if any. Two
     *   dispatches with identical `$data` but different `$dtoClass` are treated as distinct so a
     *   coincidental structural match between unrelated DTOs does not collapse into one dedupe entry.
     */
    public static function getUniqueId(string $class, string $method, array $data, ?string $dtoClass = null): string
    {
        $data = static::sortUniqueValues($data);

        $hashInput = implode('', [
            $class,
            $method,
            $dtoClass ?? '',
            json_encode($data),
        ]);

        return hash('md5', $hashInput);
    }

    /**
     * Recursively sort an array by key
     *
     * @param array<string, mixed> $data The data to sort
     * @return array<string, mixed> The sorted array
     */
    protected static function sortUniqueValues(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = static::sortUniqueValues($value);
            }
        }

        ksort($data);

        return $data;
    }
}
