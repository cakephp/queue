<?php
declare(strict_types=1);

namespace Cake\Queue\Test\TestCase\Job;

use Cake\Event\EventList;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\HandlerMiddleware;
use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;
use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Consumption\LimitConsumedMessagesExtension;
use Cake\Queue\QueueManager;
use Cake\Queue\Test\TestCase\QueueTestTrait;
use Cake\TestSuite\TestCase;
use Enqueue\Consumption\ChainExtension;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\BeforeClass;
use Psr\Log\NullLogger;
use TestApp\Bus\MaxAttemptsOneMiddleware;
use TestApp\Job\AttributeMaxAttemptsJob;
use TestApp\Job\MaxAttemptsIsThreeJob;
use TestApp\Job\RequeueJob;
use TestApp\Queue\TestCustomProcessor;

class LimitAttemptsExtensionTest extends TestCase
{
    use QueueTestTrait;

    public function setUp(): void
    {
        parent::setUp();

        EventManager::instance()->setEventList(new EventList());
    }

    #[BeforeClass, After]
    public static function dropConfigs()
    {
        Log::drop('debug');
        QueueManager::drop('default');
    }

    public function testMessageShouldBeRequeuedIfMaxAttemptsIsNotSet()
    {
        $consume = $this->setupQueue();

        QueueManager::push(RequeueJob::class);

        $consume();

        $count = $this->debugLogCount('RequeueJob is requeueing');
        $this->assertGreaterThanOrEqual(10, $count);
    }

    public function testFailedEventIsFiredWhenMaxAttemptsIsExceeded()
    {
        $consume = $this->setupQueue();

        QueueManager::push(MaxAttemptsIsThreeJob::class, []);

        $consume();

        $this->assertEventFired('Consumption.LimitAttemptsExtension.failed');
    }

    public function testMessageShouldBeRequeuedUntilMaxAttemptsIsReached()
    {
        $consume = $this->setupQueue();

        QueueManager::push(MaxAttemptsIsThreeJob::class, []);

        $consume();

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 3);
    }

    public function testMessageShouldBeRequeuedUntilAttributeMaxAttemptsIsReached()
    {
        $consume = $this->setupQueue();

        QueueManager::push(AttributeMaxAttemptsJob::class, []);

        $consume();

        $this->assertDebugLogContainsExactly('AttributeMaxAttemptsJob is requeueing', 3);
        $this->assertEventFired('Consumption.LimitAttemptsExtension.failed');
    }

    public function testMessageShouldBeRequeuedIfGlobalMaxAttemptsIsNotSet()
    {
        $consume = $this->setupQueue();

        QueueManager::push(RequeueJob::class);

        $consume();

        $count = $this->debugLogCount('RequeueJob is requeueing');
        $this->assertGreaterThanOrEqual(10, $count);
    }

    public function testMessageShouldBeRequeuedUntilGlobalMaxAttemptsIsReached()
    {
        $consume = $this->setupQueue([3]);

        QueueManager::push(MaxAttemptsIsThreeJob::class, ['succeedAt' => 10]);

        $consume();

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 3);
    }

    public function testStampedMaxAttemptsOverridesJobStaticLimit()
    {
        $consume = $this->setupQueue();

        QueueManager::push(MaxAttemptsIsThreeJob::class, [], [
            'stamps' => [new MaxAttemptsStamp(1)],
        ]);

        $consume();

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 1);
        $this->assertEventFired('Consumption.LimitAttemptsExtension.failed');
    }

    public function testStampedMaxAttemptsOverridesJobAndWorkerLimits()
    {
        $consume = $this->setupQueue([2]);

        QueueManager::push(MaxAttemptsIsThreeJob::class, ['succeedAt' => 4], [
            'stamps' => [new MaxAttemptsStamp(5)],
        ]);

        $consume();

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 3);
        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob was run', 1);
    }

    public function testJobStaticLimitStillOverridesWorkerLimitWithoutStamp()
    {
        $consume = $this->setupQueue([10]);

        QueueManager::push(MaxAttemptsIsThreeJob::class, ['succeedAt' => 10]);

        $consume();

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 3);
        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob was run', 0);
    }

    public function testStampFromDispatchMiddlewareOverridesJobStaticLimit()
    {
        $consume = $this->setupQueue([], [
            'dispatchMiddleware' => [MaxAttemptsOneMiddleware::class],
        ]);

        QueueManager::push(MaxAttemptsIsThreeJob::class, []);

        $consume();

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 1);
        $this->assertEventFired('Consumption.LimitAttemptsExtension.failed');
    }

    public function testStampedMaxAttemptsAppliesOnCustomProcessorPathThroughBusFactory()
    {
        Log::setConfig('debug', [
            'className' => 'Array',
            'levels' => ['debug'],
        ]);

        QueueManager::setConfig('default', [
            'url' => 'file:///' . TMP . DS . uniqid('queue'),
            'receiveTimeout' => 100,
        ]);

        $client = QueueManager::engine('default');

        $bus = BusFactory::consumeBus('default', [
            'processor' => new TestCustomProcessor(new NullLogger()),
        ]);
        $processor = new BusProcessor(
            $bus,
            null,
            'default',
            BusFactory::stampTypes('default'),
            new NullLogger(),
        );
        $client->bindTopic('default', $processor);

        $extension = new ChainExtension([
            new LimitConsumedMessagesExtension(1),
            BusFactory::consumeExtensions('default', new NullLogger(), 2),
        ]);

        QueueManager::push(MaxAttemptsIsThreeJob::class, ['succeedAt' => 4], [
            'stamps' => [new MaxAttemptsStamp(5)],
        ]);

        $client->consume($extension);

        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob is requeueing', 3);
        $this->assertDebugLogContainsExactly('MaxAttemptsIsThreeJob was run', 1);
    }

    protected function setupQueue($extensionArgs = [], array $configExtra = [])
    {
        Log::setConfig('debug', [
            'className' => 'Array',
            'levels' => ['debug'],
        ]);

        QueueManager::setConfig('default', array_merge([
            'url' => 'file:///' . TMP . DS . uniqid('queue'),
            'receiveTimeout' => 100,
        ], $configExtra));

        $client = QueueManager::engine('default');

        $processor = new BusProcessor(new MessageBus([new HandlerMiddleware(new NullLogger())]));
        $client->bindTopic('default', $processor);

        $extension = new ChainExtension([
            new LimitConsumedMessagesExtension(1),
            new LimitAttemptsExtension(...$extensionArgs),
        ]);

        return function () use ($client, $extension) {
            $client->consume($extension);
        };
    }
}
