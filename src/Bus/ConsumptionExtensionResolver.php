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
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 * @license MIT License
 * @since 3.0.0
 * @link https://cakephp.org
 */
namespace Cake\Queue\Bus;

use Cake\Container\ContainerInterface;
use Cake\Queue\QueueManager;
use Closure;
use Enqueue\Consumption\EndExtensionInterface;
use Enqueue\Consumption\InitLoggerExtensionInterface;
use Enqueue\Consumption\MessageReceivedExtensionInterface;
use Enqueue\Consumption\MessageResultExtensionInterface;
use Enqueue\Consumption\PostConsumeExtensionInterface;
use Enqueue\Consumption\PostMessageReceivedExtensionInterface;
use Enqueue\Consumption\PreConsumeExtensionInterface;
use Enqueue\Consumption\PreSubscribeExtensionInterface;
use Enqueue\Consumption\ProcessorExceptionExtensionInterface;
use Enqueue\Consumption\StartExtensionInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolve user consumption extensions declared in queue config.
 *
 * @internal
 */
final class ConsumptionExtensionResolver
{
    /**
     * Resolve user consumption extensions declared in queue config.
     *
     * Accepts prebuilt instances, class names and factory closures (invoked
     * once with the container, which may be null, the config name and the
     * logger). A closure may also return a class name, resolved the same
     * way. Class names resolve from the container when registered there,
     * exactly like middleware, and are instantiated directly otherwise.
     * Entries must implement at least one Enqueue consumption phase
     * interface. Classes needing constructor arguments must be registered
     * in the container or wrapped in a factory closure.
     *
     * @param string $configName Queue config name.
     * @param string $key Config key holding the extension list.
     * @param \Psr\Log\LoggerInterface $logger Logger instance.
     * @param \Cake\Container\ContainerInterface|null $container Application container.
     * @return list<object>
     */
    public static function resolveUserExtensions(
        string $configName,
        string $key,
        LoggerInterface $logger,
        ?ContainerInterface $container = null,
    ): array {
        $config = QueueManager::getConfig($configName) ?? [];
        $list = $config[$key] ?? [];
        if (!is_array($list)) {
            throw new InvalidArgumentException(
                sprintf('Queue config `%s.%s` must be a list of consumption extensions.', $configName, $key),
            );
        }

        $resolved = [];
        foreach ($list as $extension) {
            if ($extension instanceof Closure) {
                $extension = $extension($container, $configName, $logger);
            }

            if (is_string($extension)) {
                $extensionId = $extension;
                $resolvedFromContainer = false;
                if ($container instanceof ContainerInterface) {
                    try {
                        if ($container->has($extensionId)) {
                            $extension = $container->get($extensionId);
                            $resolvedFromContainer = true;
                        }
                    } catch (Throwable $containerError) {
                        throw new InvalidArgumentException(
                            sprintf(
                                'Consumption extension `%s` could not be resolved: %s',
                                $extensionId,
                                $containerError->getMessage(),
                            ),
                            (int)$containerError->getCode(),
                            $containerError,
                        );
                    }
                }

                if (!$resolvedFromContainer) {
                    if (!class_exists($extensionId)) {
                        throw new InvalidArgumentException(sprintf(
                            'Consumption extension `%s` could not be resolved: '
                            . 'register it in the container or use a factory closure.',
                            $extensionId,
                        ));
                    }

                    $extension = self::resolveClass($extensionId);
                }
            }

            if (!is_object($extension) || !self::isConsumptionExtension($extension)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Consumption extension must implement an Enqueue consumption extension interface, `%s` given.',
                        get_debug_type($extension),
                    ),
                );
            }

            $resolved[] = $extension;
        }

        return $resolved;
    }

    /**
     * Instantiate one consumption extension class name directly.
     *
     * Only called for class names the container does not have (the caller
     * owns the container lookup), so instantiation is allowed only when
     * the class can be built without constructor arguments.
     *
     * @param class-string $class Extension class name.
     * @return mixed Resolved extension instance.
     */
    private static function resolveClass(string $class): mixed
    {
        if (!InstantiabilityChecker::canInstantiateWithoutArguments($class)) {
            throw new InvalidArgumentException(sprintf(
                'Consumption extension `%s` could not be resolved: '
                . 'register it in the container or use a factory closure.',
                $class,
            ));
        }

        return new $class();
    }

    /**
     * Check whether an object participates in at least one consumption phase.
     *
     * Enqueue extensions implement only the phase interfaces they use;
     * the full `ExtensionInterface` (all phases) is accepted implicitly.
     *
     * @param object $extension Candidate extension instance.
     */
    private static function isConsumptionExtension(object $extension): bool
    {
        return $extension instanceof InitLoggerExtensionInterface
            || $extension instanceof StartExtensionInterface
            || $extension instanceof PreSubscribeExtensionInterface
            || $extension instanceof PreConsumeExtensionInterface
            || $extension instanceof MessageReceivedExtensionInterface
            || $extension instanceof MessageResultExtensionInterface
            || $extension instanceof ProcessorExceptionExtensionInterface
            || $extension instanceof PostMessageReceivedExtensionInterface
            || $extension instanceof PostConsumeExtensionInterface
            || $extension instanceof EndExtensionInterface;
    }
}
