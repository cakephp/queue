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

namespace Cake\Queue\Test\TestCase\Bus;

use Cake\Cache\Cache;
use Cake\Container\Container;
use Cake\Container\ContainerInterface;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\Dispatch;
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Consumption\LimitConsumedMessagesExtension;
use Cake\Queue\Consumption\TimeoutExtension;
use Cake\Queue\Job\Message;
use Cake\Queue\QueueManager;
use Cake\Queue\QueueService;
use Cake\Queue\Test\TestCase\QueueTestTrait;
use Cake\TestSuite\TestCase;
use Enqueue\Consumption\ChainExtension;
use Enqueue\Consumption\Context\InitLogger;
use Enqueue\Consumption\Context\MessageResult;
use Enqueue\Consumption\Context\PostConsume;
use Enqueue\Consumption\Context\PreConsume;
use Enqueue\Consumption\Context\Start;
use Enqueue\Consumption\Result;
use Enqueue\Null\NullConnectionFactory;
use Enqueue\Null\NullMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Context;
use Interop\Queue\Message as QueueMessage;
use Interop\Queue\Processor as InteropProcessor;
use Interop\Queue\SubscriptionConsumer as InteropSubscriptionConsumer;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use TestApp\Bus\CountingMiddleware;
use TestApp\Bus\CustomBusProcessor;
use TestApp\Bus\NoArgRecordingMiddleware;
use TestApp\Bus\PrivateConstructorMiddleware;
use TestApp\Bus\RecordingListener;
use TestApp\Bus\RecordingMiddleware;
use TestApp\Bus\TenantStamp;
use TestApp\Consumption\NoArgRecordingExtension;
use TestApp\Consumption\PrivateConstructorExtension;
use TestApp\Consumption\RecordingExtension;
use TestApp\Job\LogToDebugJob;
use TestApp\Job\UniqueJob;
use TestApp\Queue\TestCustomProcessor;

class BusFactoryTest extends TestCase
{
    use QueueTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        BusFactory::reset();
    }

    protected function tearDown(): void
    {
        BusFactory::reset();
        parent::tearDown();
    }

    public function testDispatchBusIsRebuiltPerCall(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);
        QueueManager::setConfig('bus-b', ['url' => 'null:']);

        $this->assertNotSame(BusFactory::dispatchBus('bus-a'), BusFactory::dispatchBus('bus-a'));
        $this->assertNotSame(BusFactory::dispatchBus('bus-a'), BusFactory::dispatchBus('bus-b'));
    }

    public function testResetIsHarmlessNoOp(): void
    {
        $this->assertNull(BusFactory::reset('bus-a'));
        $this->assertNull(BusFactory::reset());

        QueueManager::setConfig('bus-a', ['url' => 'null:']);
        $this->assertNull(BusFactory::reset('bus-a'));
        $this->assertInstanceOf(MessageBus::class, BusFactory::dispatchBus('bus-a'));
    }

    public function testConsumeBusIgnoresNullEventManager(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $processor = new class implements InteropProcessor {
            public function process(QueueMessage $message, Context $context): string
            {
                return InteropProcessor::ACK;
            }

            public function getEventManager()
            {
                return null;
            }
        };

        $bus = BusFactory::consumeBus(
            'bus-a',
            ['processor' => $processor, 'listener' => new RecordingListener()],
        );

        $this->assertInstanceOf(MessageBus::class, $bus);
    }

    public function testConsumeBusIgnoresNonPublicEventManager(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $processor = new class implements InteropProcessor {
            public function process(QueueMessage $message, Context $context): string
            {
                return InteropProcessor::ACK;
            }

            protected function getEventManager()
            {
                throw new RuntimeException('Must not be called.');
            }
        };

        $bus = BusFactory::consumeBus(
            'bus-a',
            ['processor' => $processor, 'listener' => new RecordingListener()],
        );

        $this->assertInstanceOf(MessageBus::class, $bus);
    }

    public function testResetAll(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $dispatch = BusFactory::dispatchBus('bus-a');
        $consume = BusFactory::consumeBus('bus-a');
        BusFactory::reset();

        $this->assertNotSame($dispatch, BusFactory::dispatchBus('bus-a'));
        $this->assertNotSame($consume, BusFactory::consumeBus('bus-a'));
    }

    public function testConsumeBusRejectsInvalidProcessor(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        BusFactory::consumeBus('bus-a', ['processor' => new stdClass()]);
    }

    public function testConsumeBusRejectsInvalidLogger(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        BusFactory::consumeBus('bus-a', ['logger' => 'not-a-logger']);
    }

    public function testConsumeExtensionsRejectNegativeLimits(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        try {
            BusFactory::consumeExtensions('bus-a', new NullLogger(), null, -1);
            $this->fail('Negative maxJobs must throw.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('maxJobs', $invalidArgumentException->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxRuntime');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), null, null, -5);
    }

    public function testConsumeExtensionsRejectsNonPositiveTimeout(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('timeout');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), null, null, null, 0);
    }

    public function testConsumeExtensionsRunsTimeoutBeforeLimitAttempts(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger(), 3, null, null, 30);

        $property = new ReflectionProperty($extension, 'messageResultExtensions');
        /** @var array<int, object> $resultExtensions */
        $resultExtensions = $property->getValue($extension);

        $timeoutAt = null;
        $attemptsAt = null;
        foreach ($resultExtensions as $index => $resultExtension) {
            if ($resultExtension instanceof TimeoutExtension) {
                $timeoutAt = $index;
            }

            if ($resultExtension instanceof LimitAttemptsExtension) {
                $attemptsAt = $index;
            }
        }

        $this->assertNotNull($timeoutAt);
        $this->assertNotNull($attemptsAt);
        $this->assertLessThan($attemptsAt, $timeoutAt);
        $this->assertCount(1, array_filter($resultExtensions, static fn($item) => $item instanceof TimeoutExtension));
    }

    public function testConsumeExtensionsRejectsUserTimeoutExtensionDuplicatingBuiltIn(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [new TimeoutExtension(99)],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates a built-in');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), 3, null, null, 30);
    }

    public function testConsumeExtensionsRejectsTimeoutExtensionClassStringDuplicatingBuiltIn(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [TimeoutExtension::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates a built-in');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), 3, null, null, 30);
    }

    public function testConsumeExtensionsRejectsUserLimitAttemptsDuplicatingBuiltIn(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [new LimitAttemptsExtension(7)],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates a built-in');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), 3);
    }

    public function testConsumeExtensionsAppendsExtensionWhoseBuiltInIsAbsent(): void
    {
        $userLimit = new LimitConsumedMessagesExtension(5);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [$userLimit],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger());

        $preConsumeExtensions = (new ReflectionProperty($extension, 'preConsumeExtensions'))->getValue($extension);
        $this->assertSame([$userLimit], $preConsumeExtensions);
    }

    public function testConsumeExtensionsRejectsExtensionWhoseBuiltInIsPresent(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [new LimitConsumedMessagesExtension(5)],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates a built-in');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), null, 5);
    }

    public function testPrebuiltMiddlewareIsSharedWhileClassNamesResolveFresh(): void
    {
        $shared = new CountingMiddleware();
        CountingMiddleware::$constructed = 0;
        QueueManager::setConfig('bus-shared', [
            'url' => 'null:',
            BusFactory::DISPATCH_MIDDLEWARE => [$shared, CountingMiddleware::class],
        ]);

        BusFactory::dispatchBus('bus-shared');
        BusFactory::dispatchBus('bus-shared');

        $this->assertSame(2, CountingMiddleware::$constructed);

        $envelope = new Envelope(new Dispatch(LogToDebugJob::class, 'execute', [], null, 'default', 'bus-shared'));
        BusFactory::dispatchBus('bus-shared')->handle($envelope);
        BusFactory::dispatchBus('bus-shared')->handle($envelope);

        $this->assertSame(2, $shared->calls);
    }

    public function testInvalidUserMiddlewareThrows(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::DISPATCH_MIDDLEWARE => ['NonExistentMiddleware'],
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::dispatchBus('bus-a');
    }

    public function testNonMiddlewareInstanceThrows(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_MIDDLEWARE => [new stdClass()],
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::consumeBus('bus-a');
    }

    public function testConsumeBusRunsUserMiddlewareAroundHandler(): void
    {
        $calls = [];
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_MIDDLEWARE => [new RecordingMiddleware('user', $calls)],
        ]);

        $bus = BusFactory::consumeBus('bus-a');
        $finished = $bus->handle($this->envelope());

        $this->assertSame(['user.enter', 'user.exit'], $calls);
        $handled = $finished->getLastStamp(HandledStamp::class);
        $this->assertNotNull($handled);
        $this->assertSame(InteropProcessor::ACK, $handled->getResult());
    }

    public function testConsumeBusResolvesMiddlewareClassNames(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_MIDDLEWARE => [NoArgRecordingMiddleware::class],
        ]);

        $bus = BusFactory::consumeBus('bus-a');
        $finished = $bus->handle($this->envelope());

        $handled = $finished->getLastStamp(HandledStamp::class);
        $this->assertNotNull($handled);
        $this->assertSame(InteropProcessor::ACK, $handled->getResult());
    }

    public function testConsumeBusSupportsFactoryClosures(): void
    {
        $calls = [];
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_MIDDLEWARE => [
                static function () use (&$calls): RecordingMiddleware {
                    return new RecordingMiddleware('factory', $calls);
                },
            ],
        ]);

        $bus = BusFactory::consumeBus('bus-a');
        $bus->handle($this->envelope());

        $this->assertSame(['factory.enter', 'factory.exit'], $calls);
    }

    public function testConsumeBusResolvesClassNameReturnedByFactoryClosure(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_MIDDLEWARE => [
                static fn(): string => NoArgRecordingMiddleware::class,
            ],
        ]);

        $bus = BusFactory::consumeBus('bus-a');
        $finished = $bus->handle($this->envelope());

        $handled = $finished->getLastStamp(HandledStamp::class);
        $this->assertNotNull($handled);
        $this->assertSame(InteropProcessor::ACK, $handled->getResult());
    }

    public function testConsumeBusRejectsFactoryResult(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_MIDDLEWARE => [
                static fn(): object => new stdClass(),
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::consumeBus('bus-a');
    }

    /**
     * Repro for the factory finding: a middleware class with required
     * constructor args that is not container-registered must fail with a
     * clear `InvalidArgumentException`, not a raw engine `ArgumentCountError`.
     */
    public function testUnregisteredMiddlewareWithDependenciesThrowsInvalidArgumentException(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::DISPATCH_MIDDLEWARE => [RecordingMiddleware::class],
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::dispatchBus('bus-a');
    }

    public function testDispatchBusesReuseTransportForContainer(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => ['transport' => ['dsn' => 'null:', 'connection_factory_class' => NullConnectionFactory::class]],
        ]);
        $container = new Container();
        $calls = 0;
        $container->add(NullConnectionFactory::class, static function () use (&$calls): NullConnectionFactory {
            $calls++;

            return new NullConnectionFactory();
        });
        $envelope = new Envelope(new Dispatch(LogToDebugJob::class, 'execute', [], null, 'default', 'bus-a'));
        BusFactory::dispatchBus('bus-a', $container)->handle($envelope);
        BusFactory::dispatchBus('bus-a', $container)->handle($envelope);
        QueueManager::engine('bus-a', $container);

        $this->assertSame(1, $calls);
    }

    public function testDispatchBusUsesRegisteredService(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);
        $container = new Container();
        $queue = new QueueService($container);
        $container->add(QueueService::class, $queue);
        $client = $queue->engine('bus-a');
        $this->assertSame($client, QueueManager::engine('bus-a', $container));
        $sent = false;
        $client->getEventManager()->on('Queue.produce.success', static function () use (&$sent): void {
            $sent = true;
        });

        $envelope = new Envelope(new Dispatch(LogToDebugJob::class, 'execute', [], null, 'default', 'bus-a'));
        BusFactory::dispatchBus('bus-a', $container)->handle($envelope);
        $this->assertTrue($sent);
    }

    public function testDispatchBusRejectsMismatchedContainer(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BusFactory::dispatchBus('bus-a', new Container(), new QueueService(new Container()));
    }

    public function testNonClassMiddlewareIdResolvesFromContainer(): void
    {
        $middleware = new CountingMiddleware();
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnMap([[QueueService::class, false], ['mailer.transport', true]]);
        $container->method('get')->willReturnMap([['mailer.transport', $middleware]]);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::DISPATCH_MIDDLEWARE => ['mailer.transport'],
        ]);

        $envelope = new Envelope(new Dispatch(LogToDebugJob::class, 'execute', [], null, 'default', 'bus-a'));
        BusFactory::dispatchBus('bus-a', container: $container)->handle($envelope);

        $this->assertSame(1, $middleware->calls);
    }

    public function testFailingContainerGetAbortsCleanly(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnMap([[QueueService::class, false], [NoArgRecordingMiddleware::class, true]]);
        $container->method('get')->willThrowException(new RuntimeException('Wiring failure.'));
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::DISPATCH_MIDDLEWARE => [NoArgRecordingMiddleware::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be resolved');

        BusFactory::dispatchBus('bus-a', container: $container);
    }

    public function testMiddlewareWithPrivateConstructorThrowsInvalidArgumentException(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::DISPATCH_MIDDLEWARE => [PrivateConstructorMiddleware::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be resolved');

        BusFactory::dispatchBus('bus-a');
    }

    /**
     * Repro for the factory finding: a `listener` option value that is not
     * an `EventListenerInterface` must fail loudly instead of being
     * silently ignored.
     */
    public function testConsumeBusRejectsInvalidListener(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::consumeBus('bus-a', ['listener' => new stdClass()]);
    }

    public function testConsumeBusWithCustomProcessor(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $processor = new CustomBusProcessor();
        $bus = BusFactory::consumeBus('bus-a', ['processor' => $processor]);
        $finished = $bus->handle($this->envelope());

        $handled = $finished->getLastStamp(HandledStamp::class);
        $this->assertNotNull($handled);
        $this->assertSame('custom', $handled->getResult());
        $this->assertTrue($processor->processed);
    }

    public function testConsumeBusIsRebuiltPerCall(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $processor = new CustomBusProcessor();
        $custom = BusFactory::consumeBus('bus-a', ['processor' => $processor]);
        $customResult = $custom->handle($this->envelope())->getLastStamp(HandledStamp::class);
        $this->assertNotNull($customResult);
        $this->assertSame('custom', $customResult->getResult());

        $default = BusFactory::consumeBus('bus-a');
        $defaultResult = $default->handle($this->envelope())->getLastStamp(HandledStamp::class);
        $this->assertNotNull($defaultResult);
        $this->assertSame(InteropProcessor::ACK, $defaultResult->getResult());
        $this->assertNotSame($custom, $default);
    }

    public function testConsumeBusListenerOptionAppliesPerCall(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        BusFactory::consumeBus('bus-a');

        $listener = new RecordingListener();
        $bus = BusFactory::consumeBus('bus-a', ['listener' => $listener]);
        $bus->handle($this->envelope());

        $this->assertContains('Processor.message.success', $listener->events);
    }

    public function testListenerAttachedOnDefaultPath(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $listener = new RecordingListener();
        $bus = BusFactory::consumeBus('bus-a', ['listener' => $listener]);
        $bus->handle($this->envelope());

        $this->assertContains('Processor.message.success', $listener->events);
    }

    public function testListenerAttachedOnCustomProcessorPath(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $processor = new TestCustomProcessor();
        $listener = new RecordingListener();
        $bus = BusFactory::consumeBus('bus-a', ['processor' => $processor, 'listener' => $listener]);
        $finished = $bus->handle($this->envelope());

        $handled = $finished->getLastStamp(HandledStamp::class);
        $this->assertNotNull($handled);
        $this->assertSame(InteropProcessor::ACK, $handled->getResult());
        $this->assertContains('Processor.message.seen', $listener->events);
        $this->assertContains('Processor.message.start', $listener->events);
        $this->assertContains('Processor.message.success', $listener->events);
    }

    public function testListenerHearsNothingWithoutProcessorEventManager(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $processor = new class implements InteropProcessor {
            public function process(
                QueueMessage $message,
                Context $context,
            ): string {
                return InteropProcessor::ACK;
            }
        };
        $listener = new RecordingListener();
        $bus = BusFactory::consumeBus('bus-a', ['processor' => $processor, 'listener' => $listener]);
        $finished = $bus->handle($this->envelope());

        $handled = $finished->getLastStamp(HandledStamp::class);
        $this->assertNotNull($handled);
        $this->assertSame(InteropProcessor::ACK, $handled->getResult());
        $this->assertSame([], $listener->events);
    }

    public function testConsumeExtensions(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'uniqueCache' => ['engine' => 'File'],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger(), 3, 10, 60);

        $this->assertInstanceOf(ChainExtension::class, $extension);
    }

    public function testConsumeExtensionsKeepsBuiltInChainWithoutUserExtensions(): void
    {
        Cache::setConfig('testunique', ['className' => 'Array']);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'uniqueCacheKey' => 'testunique',
        ]);

        try {
            $workerLogger = new NullLogger();
            $extension = BusFactory::consumeExtensions('bus-a', $workerLogger, 3, 10, 60);

            $initLogger = new InitLogger(new NullLogger());
            $extension->onInitLogger($initLogger);
            $this->assertSame($workerLogger, $initLogger->getLogger());

            $preConsume = $this->preConsumeContext();
            $extension->onPreConsume($preConsume);
            $this->assertFalse($preConsume->isExecutionInterrupted());

            $postConsume = $this->postConsumeContext();
            $extension->onPostConsume($postConsume);
            $this->assertFalse($postConsume->isExecutionInterrupted());

            $attemptsMessage = $this->queueMessage(LogToDebugJob::class);
            $attemptsMessage->setProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY, 2);
            $attemptsContext = $this->messageResultContext($attemptsMessage, Result::requeue());
            $extension->onResult($attemptsContext);
            $this->assertSame(Result::REJECT, (string)$attemptsContext->getResult());

            $uniqueId = QueueManager::getUniqueId(UniqueJob::class, 'execute', ['id' => 1], null);
            Cache::write($uniqueId, true, 'testunique');
            $uniqueContext = $this->messageResultContext($this->queueMessage(UniqueJob::class, ['id' => 1]), Result::ack());
            $extension->onResult($uniqueContext);
            $this->assertNull(Cache::read($uniqueId, 'testunique'));

            $byJobs = BusFactory::consumeExtensions('bus-a', new NullLogger(), null, 0, null);
            $jobsPreConsume = $this->preConsumeContext();
            $byJobs->onPreConsume($jobsPreConsume);
            $this->assertTrue($jobsPreConsume->isExecutionInterrupted());
            $jobsPostConsume = $this->postConsumeContext();
            $byJobs->onPostConsume($jobsPostConsume);
            $this->assertTrue($jobsPostConsume->isExecutionInterrupted());

            $byTime = BusFactory::consumeExtensions('bus-a', new NullLogger(), null, null, 0);
            $timePreConsume = $this->preConsumeContext();
            $byTime->onPreConsume($timePreConsume);
            $this->assertTrue($timePreConsume->isExecutionInterrupted());
            $timePostConsume = $this->postConsumeContext();
            $byTime->onPostConsume($timePostConsume);
            $this->assertTrue($timePostConsume->isExecutionInterrupted());
        } finally {
            Cache::drop('testunique');
        }
    }

    public function testConsumeExtensionsUsesPrebuiltInstanceAsIs(): void
    {
        $calls = [];
        $prebuilt = new RecordingExtension('prebuilt', $calls);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [$prebuilt],
        ]);

        $this->assertSame([$prebuilt], QueueManager::getConfig('bus-a')[BusFactory::CONSUME_EXTENSIONS]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger());
        $extension->onStart($this->startContext());

        $this->assertSame(['prebuilt.start'], $calls);
    }

    public function testConsumeExtensionsResolvesClassStringFromContainer(): void
    {
        $calls = [];
        $prepared = new RecordingExtension('container', $calls);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnMap([[RecordingExtension::class, true]]);
        $container->method('get')->willReturnMap([[RecordingExtension::class, $prepared]]);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [RecordingExtension::class],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger(), container: $container);
        $extension->onStart($this->startContext());

        $this->assertSame(['container.start'], $calls);
    }

    public function testConsumeExtensionsInstantiatesNoArgClassString(): void
    {
        NoArgRecordingExtension::$started = [];
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [NoArgRecordingExtension::class],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger());
        $extension->onStart($this->startContext());

        $this->assertSame(['stub.start'], NoArgRecordingExtension::$started);
    }

    public function testConsumeExtensionsClosureReceivesContainerConfigAndLogger(): void
    {
        $calls = [];
        $returned = new RecordingExtension('closure', $calls);
        $container = $this->createStub(ContainerInterface::class);
        $logger = new NullLogger();
        $seen = [];
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [
                static function (?ContainerInterface $seenContainer, string $configName, LoggerInterface $seenLogger) use (&$seen, $returned): RecordingExtension {
                    $seen = [$seenContainer, $configName, $seenLogger];

                    return $returned;
                },
            ],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', $logger, container: $container);
        $extension->onStart($this->startContext());

        $this->assertSame([$container, 'bus-a', $logger], $seen);
        $this->assertSame(['closure.start'], $calls);
    }

    public function testConsumeExtensionsClosureMayReturnClassString(): void
    {
        NoArgRecordingExtension::$started = [];
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [
                static fn(): string => NoArgRecordingExtension::class,
            ],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger());
        $extension->onStart($this->startContext());

        $this->assertSame(['stub.start'], NoArgRecordingExtension::$started);
    }

    public function testConsumeExtensionsAppendsUserExtensionsAfterBuiltInsInConfigOrder(): void
    {
        $calls = [];
        $first = new RecordingExtension('first', $calls);
        $second = new RecordingExtension('second', $calls);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [$first, $second],
        ]);

        $extension = BusFactory::consumeExtensions('bus-a', new NullLogger(), 1);

        $message = $this->queueMessage(LogToDebugJob::class);
        $message->setProperty(LimitAttemptsExtension::ATTEMPTS_PROPERTY, 0);
        $resultContext = $this->messageResultContext($message, Result::requeue());
        $extension->onResult($resultContext);

        $this->assertSame(Result::REJECT, (string)$resultContext->getResult());

        $extension->onStart($this->startContext());

        $this->assertSame(
            [
                'first.result:' . Result::REJECT,
                'second.result:' . Result::REJECT,
                'first.start',
                'second.start',
            ],
            $calls,
        );
    }

    public function testConsumeExtensionsRejectsNonArrayConfig(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => 'nope',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a list of consumption extensions');

        BusFactory::consumeExtensions('bus-a', new NullLogger());
    }

    public function testConsumeExtensionsRejectsUnknownClass(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => ['NonExistentExtension'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be resolved');

        BusFactory::consumeExtensions('bus-a', new NullLogger());
    }

    public function testConsumeExtensionsRejectsClassWithRequiredArguments(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [RecordingExtension::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be resolved');

        BusFactory::consumeExtensions('bus-a', new NullLogger());
    }

    public function testConsumeExtensionsRejectsPrivateConstructorClass(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [PrivateConstructorExtension::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be resolved');

        BusFactory::consumeExtensions('bus-a', new NullLogger());
    }

    public function testConsumeExtensionsRejectsNonExtensionInstance(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [new stdClass()],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        BusFactory::consumeExtensions('bus-a', new NullLogger());
    }

    public function testConsumeExtensionsRejectsNonExtensionClassString(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [stdClass::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        BusFactory::consumeExtensions('bus-a', new NullLogger());
    }

    public function testConsumeExtensionsAbortsCleanlyWhenContainerGetFails(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnMap([[NoArgRecordingExtension::class, true]]);
        $container->method('get')->willThrowException(new RuntimeException('Wiring failure.'));
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            BusFactory::CONSUME_EXTENSIONS => [NoArgRecordingExtension::class],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be resolved');

        BusFactory::consumeExtensions('bus-a', new NullLogger(), container: $container);
    }

    public function testStampTypesMergesCoreAndCustom(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'stampTypes' => ['TenantStamp' => TenantStamp::class],
        ]);

        $types = BusFactory::stampTypes('bus-a');

        $this->assertSame(ReceivedStamp::class, $types['ReceivedStamp']);
        $this->assertSame(HandledStamp::class, $types['HandledStamp']);
        $this->assertSame(TenantStamp::class, $types['TenantStamp']);
    }

    public function testStampTypesDefaultsToCore(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $this->assertSame(Envelope::coreStampTypes(), BusFactory::stampTypes('bus-a'));
    }

    public function testStampTypesRejectsCollision(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'stampTypes' => ['ReceivedStamp' => TenantStamp::class],
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::stampTypes('bus-a');
    }

    public function testStampTypesRejectsNonStampClass(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'stampTypes' => ['Whatever' => stdClass::class],
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::stampTypes('bus-a');
    }

    public function testStampTypesRejectsNonArray(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'stampTypes' => 'nope',
        ]);

        $this->expectException(InvalidArgumentException::class);

        BusFactory::stampTypes('bus-a');
    }

    protected function startContext(): Start
    {
        $context = (new NullConnectionFactory())->createContext();

        return new Start($context, new NullLogger(), [], 0, 0);
    }

    protected function preConsumeContext(): PreConsume
    {
        $context = (new NullConnectionFactory())->createContext();

        return new PreConsume($context, $this->createStub(InteropSubscriptionConsumer::class), new NullLogger(), 0, 0, 0);
    }

    protected function postConsumeContext(): PostConsume
    {
        $context = (new NullConnectionFactory())->createContext();

        return new PostConsume($context, $this->createStub(InteropSubscriptionConsumer::class), 1, 0, 0, new NullLogger());
    }

    protected function messageResultContext(QueueMessage $message, mixed $result): MessageResult
    {
        $context = (new NullConnectionFactory())->createContext();

        return new MessageResult($context, $this->createStub(Consumer::class), $message, $result, 0, new NullLogger());
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function queueMessage(string $class, array $data = []): NullMessage
    {
        return new NullMessage((string)json_encode([
            'class' => [$class, 'execute'],
            'data' => $data,
            'requeueOptions' => ['config' => 'bus-a', 'priority' => null, 'queue' => 'default'],
        ]));
    }

    protected function envelope(): Envelope
    {
        $context = (new NullConnectionFactory())->createContext();
        $body = (string)json_encode([
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => [],
        ]);
        $message = new Message(new NullMessage($body), $context);

        return (new Envelope(new stdClass()))->withStamp(
            new ReceivedStamp('default'),
            new JobMessageStamp($message),
        );
    }
}
