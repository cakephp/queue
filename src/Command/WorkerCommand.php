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
namespace Cake\Queue\Command;

use Cake\Command\Command;
use Cake\Console\CommandFactoryInterface;
use Cake\Console\ConsoleOptionParser;
use Cake\Container\ContainerInterface;
use Cake\Core\Configure;
use Cake\Event\EventListenerInterface;
use Cake\Log\Log;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\QueueManager;
use Cake\Queue\QueueService;
use Enqueue\Consumption\ExtensionInterface;
use Interop\Queue\Processor as InteropProcessor;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Worker command.
 */
class WorkerCommand extends Command
{
    protected readonly ?ContainerInterface $container;

    protected readonly QueueService $queue;

    /**
     * @param \Cake\Console\CommandFactoryInterface|null $factory Command factory.
     * @param \Cake\Container\ContainerInterface|null $container DI container instance
     * @param \Cake\Queue\QueueService|null $queue Queue service.
     */
    public function __construct(
        ?CommandFactoryInterface $factory = null,
        ?ContainerInterface $container = null,
        ?QueueService $queue = null,
    ) {
        parent::__construct($factory);
        $this->queue = QueueService::resolve($container, $queue);
        $this->container = $this->queue->getCakeContainer();
    }

    /**
     * Get the command name.
     *
     * @return string
     */
    public static function defaultName(): string
    {
        return 'queue worker';
    }

    /**
     * Gets the option parser instance and configures it.
     *
     * @return \Cake\Console\ConsoleOptionParser
     */
    public function getOptionParser(): ConsoleOptionParser
    {
        $parser = parent::getOptionParser();

        $parser->addOption('config', [
            'default' => 'default',
            'help' => 'Name of a queue config to use',
            'short' => 'c',
        ]);
        $parser->addOption('queue', [
            'help' => 'Name of queue to bind to. Defaults to the queue config (--config).',
            'short' => 'Q',
        ]);
        $parser->addOption('processor', [
            'help' => 'Name of processor to bind to',
            'default' => null,
            'short' => 'p',
        ]);
        $parser->addOption('logger', [
            'help' => 'Name of a configured logger',
            'default' => 'stdout',
            'short' => 'l',
        ]);
        $parser->addOption('max-jobs', [
            'help' => 'Maximum number of jobs to process. Worker will exit after limit is reached.',
            'default' => null,
            'short' => 'i',
        ]);
        $parser->addOption('max-runtime', [
            'help' => 'Maximum number of seconds worker will run. Worker will exit after limit is reached.',
            'default' => null,
            'short' => 'r',
        ]);
        $parser->addOption('max-attempts', [
            'help' => 'Maximum number of times each job will be attempted.'
                . ' A per-message MaxAttemptsStamp and maximum attempts defined on a job will override this value.',
            'default' => null,
            'short' => 'a',
        ]);
        $parser->addOption('job-timeout', [
            'help' => 'Maximum number of seconds a job may run. Disabled when not set.'
                . ' A per-message TimeoutStamp and timeout defined on a job will override this value.',
            'default' => null,
        ]);
        $parser->setDescription(
            'Runs a queue worker that consumes from the named queue.',
        );

        return $parser;
    }

    /**
     * Creates and returns a QueueExtension object
     *
     * The assembly lives in `BusFactory::consumeExtensions()`; this method
     * maps console options onto it so subclasses overriding it keep working.
     *
     * @param \Psr\Log\LoggerInterface $logger Logger instance.
     * @return \Enqueue\Consumption\ExtensionInterface
     */
    protected function getQueueExtension(LoggerInterface $logger): ExtensionInterface
    {
        return BusFactory::consumeExtensions(
            (string)$this->args->getOption('config'),
            $logger,
            (int)$this->args->getOption('max-attempts') ?: null,
            ($maxJobs = $this->args->getOption('max-jobs')) !== null ? (int)$maxJobs : null,
            ($maxRuntime = $this->args->getOption('max-runtime')) !== null ? (int)$maxRuntime : null,
            ($timeout = $this->args->getOption('job-timeout')) !== null ? (int)$timeout : null,
            container: $this->container,
        );
    }

    /**
     * Creates and returns a LoggerInterface object
     *
     * @return \Psr\Log\LoggerInterface
     */
    protected function getLogger(): LoggerInterface
    {
        $verbose = $this->args->getOption('verbose');
        $quiet = in_array($verbose, ['', '0'], true) || $verbose === false || $verbose === null;
        if (!$quiet) {
            return Log::engine((string)$this->args->getOption('logger')) ?? new NullLogger();
        }

        return new NullLogger();
    }

    /**
     * Creates and returns a Processor object
     *
     * Always returns an `Interop\Queue\Processor` ready to bind to the
     * transport. Without a custom `processor` config this is a bus-backed
     * `BusProcessor` (consume bus with `HandlerMiddleware` as the terminal);
     * with one, the configured class resolved from the container when
     * registered there, instantiated directly otherwise.
     *
     * @param \Psr\Log\LoggerInterface $logger Logger instance
     * @return \Interop\Queue\Processor
     */
    protected function getProcessor(LoggerInterface $logger): InteropProcessor
    {
        $configKey = (string)$this->args->getOption('config');
        $config = QueueManager::getConfig($configKey) ?? [];

        $processorClass = $config['processor'] ?? null;
        if ($processorClass === null) {
            $bus = BusFactory::consumeBus($configKey, [
                'logger' => $logger,
                'listener' => $this->getListener(),
            ], $this->container);

            return new BusProcessor($bus, $this->container, $configKey, BusFactory::stampTypes($configKey), $logger);
        }

        if (!is_string($processorClass) || !class_exists($processorClass)) {
            $this->io->error(sprintf(
                'Processor class %s not found',
                is_string($processorClass) ? $processorClass : get_debug_type($processorClass),
            ));
            $this->abort();
        }

        if (!is_subclass_of($processorClass, InteropProcessor::class)) {
            $this->io->error(sprintf('Processor class %s must implement %s', $processorClass, InteropProcessor::class));
            $this->abort();
        }

        // `hasDefinition()`, not `has()`: on CakePHP 6 `has()` also matches
        // autowirable unregistered classes, which would lose the worker logger.
        if ($this->container instanceof ContainerInterface && $this->container->hasDefinition($processorClass)) {
            try {
                $processor = $this->container->get($processorClass);
            } catch (Throwable $processorError) {
                $this->io->error(sprintf(
                    'Processor class %s could not be resolved: %s',
                    $processorClass,
                    $processorError->getMessage(),
                ));
                $this->abort();
            }

            if (!$processor instanceof InteropProcessor) {
                $this->io->error(sprintf('Processor class %s must implement %s', $processorClass, InteropProcessor::class));
                $this->abort();
            }

            return $processor;
        }

        $reflection = new ReflectionClass($processorClass);
        $constructor = $reflection->getConstructor();
        if (!$reflection->isInstantiable() || ($constructor instanceof ReflectionMethod && !$constructor->isPublic())) {
            $this->io->error(sprintf(
                'Processor class %s could not be resolved: register it in the container.',
                $processorClass,
            ));
            $this->abort();
        }

        try {
            return $this->newProcessorInstance($processorClass, $logger);
        } catch (Throwable $throwable) {
            $this->io->error(sprintf(
                'Processor class %s could not be resolved: %s',
                $processorClass,
                $throwable->getMessage(),
            ));
            $this->abort();
        }
    }

    /**
     * Instantiate a custom processor with the worker logger and container.
     *
     * Constructors can fail with any throwable (missing arguments, type
     * mismatches, wiring failures in the body); the caller converts that
     * into a clean abort. The `@throws` documents the throw point that
     * `new` on a class-string does not expose to static analysis.
     *
     * @param class-string<\Interop\Queue\Processor> $class Processor class name.
     * @param \Psr\Log\LoggerInterface $logger Logger instance.
     * @return \Interop\Queue\Processor
     * @throws \Throwable When instantiation fails.
     */
    protected function newProcessorInstance(string $class, LoggerInterface $logger): InteropProcessor
    {
        return new $class($logger, $this->container);
    }

    /**
     * Creates and returns a listener object
     *
     * Resolves the `Queue.<config>.listener` setting the same way jobs are
     * built: a prebuilt instance is used as is, a class name is taken from
     * the container when registered there and instantiated directly
     * otherwise. Returns null when no listener is configured.
     */
    protected function getListener(): ?EventListenerInterface
    {
        $config = (string)$this->args->getOption('config');
        if (!Configure::check(sprintf('Queue.%s.listener', $config))) {
            return null;
        }

        $listener = Configure::read(sprintf('Queue.%s.listener', $config));
        if ($listener instanceof EventListenerInterface) {
            return $listener;
        }

        $listenerClass = $listener;
        if (!is_string($listenerClass) || !class_exists($listenerClass)) {
            $this->io->error(sprintf(
                'Listener class %s not found',
                is_string($listenerClass) ? $listenerClass : get_debug_type($listenerClass),
            ));
            $this->abort();
        }

        if (!is_subclass_of($listenerClass, EventListenerInterface::class)) {
            $this->io->error(sprintf(
                'Listener class %s must implement %s',
                $listenerClass,
                EventListenerInterface::class,
            ));
            $this->abort();
        }

        $container = $this->container;
        if ($container instanceof ContainerInterface && $container->hasDefinition($listenerClass)) {
            try {
                $listener = $container->get($listenerClass);
            } catch (Throwable $listenerError) {
                $this->io->error(sprintf(
                    'Listener class %s could not be resolved: %s',
                    $listenerClass,
                    $listenerError->getMessage(),
                ));
                $this->abort();
            }
        } else {
            if (!BusFactory::canInstantiateWithoutArguments($listenerClass)) {
                $this->io->error(sprintf(
                    'Listener class %s could not be resolved: register it in the container.',
                    $listenerClass,
                ));
                $this->abort();
            }

            $listener = new $listenerClass();
        }

        if (!$listener instanceof EventListenerInterface) {
            $this->io->error(sprintf(
                'Listener class %s must implement %s',
                $listenerClass,
                EventListenerInterface::class,
            ));
            $this->abort();
        }

        return $listener;
    }

    /**
     * @return int
     */
    public function execute(): int
    {
        $config = (string)$this->args->getOption('config');
        if (!Configure::check(sprintf('Queue.%s', $config))) {
            $this->io->error(sprintf('Configuration key "%s" was not found', $config));
            $this->abort();
        }

        $logger = $this->getLogger();
        $processor = $this->getProcessor($logger);
        try {
            $extension = $this->getQueueExtension($logger);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->io->error($invalidArgumentException->getMessage());
            $this->abort();
        }

        if (!$processor instanceof BusProcessor) {
            $bus = BusFactory::consumeBus($config, [
                'logger' => $logger,
                'processor' => $processor,
                'listener' => $this->getListener(),
            ], $this->container);
            $processor = new BusProcessor($bus, $this->container, $config, BusFactory::stampTypes($config), $logger);
        }

        $client = $this->queue->engine($config);
        $queue = $this->args->getOption('queue')
            ? (string)$this->args->getOption('queue')
            : Configure::read(sprintf('Queue.%s.queue', $config), 'default');
        $processorName = $this->args->getOption('processor') ? (string)$this->args->getOption('processor') : 'default';

        $client->bindTopic(
            $queue,
            $processor,
            $processorName,
        );
        $client->consume($extension);

        return self::CODE_SUCCESS;
    }
}
