<?php
declare(strict_types=1);

namespace Cake\Queue\Test\TestCase\Consumption;

use Cake\Event\EventList;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Bus\MessageBus;
use Cake\Queue\Bus\Middleware\HandlerMiddleware;
use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;
use Cake\Queue\Bus\Stamp\RejectOnTimeoutStamp;
use Cake\Queue\Bus\Stamp\TimeoutStamp;
use Cake\Queue\Consumption\LimitAttemptsExtension;
use Cake\Queue\Consumption\LimitConsumedMessagesExtension;
use Cake\Queue\Consumption\TimeoutExtension;
use Cake\Queue\Job\JobTimeoutException;
use Cake\Queue\QueueManager;
use Cake\Queue\Test\TestCase\QueueTestTrait;
use Cake\TestSuite\TestCase;
use Closure;
use Enqueue\Consumption\ChainExtension;
use Enqueue\Consumption\Context\MessageReceived;
use Enqueue\Consumption\Context\Start;
use Enqueue\Null\NullConnectionFactory;
use Enqueue\Null\NullMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Processor as InteropProcessor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\BeforeClass;
use Psr\Log\NullLogger;
use ReflectionMethod;
use ReflectionProperty;
use TestApp\Job\CatchTimeoutSleepJob;
use TestApp\Job\SleepJob;
use TestApp\Job\SleepOnceJob;
use TestApp\Job\StaticTimeoutJob;

use const SIG_DFL;
use const SIGALRM;

class TimeoutExtensionTest extends TestCase
{
    use QueueTestTrait;

    public function setUp(): void
    {
        parent::setUp();

        EventManager::instance()->setEventList(new EventList());
    }

    #[BeforeClass, After]
    public static function dropConfigs(): void
    {
        Log::drop('debug');
        QueueManager::drop('default');
    }

    public function testStampedTimeoutRequeuesByDefaultUntilAttemptsExhausted(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue(messageLimit: 2);

        QueueManager::push(SleepJob::class, ['sleep' => 5], [
            'stamps' => [new TimeoutStamp(1), new MaxAttemptsStamp(2)],
        ]);

        $startedAt = microtime(true);
        $consume();
        $elapsed = microtime(true) - $startedAt;

        $this->assertLessThan(5.0, $elapsed);
        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 2);
        $this->assertDebugLogContainsExactly('SleepJob finished', 0);
    }

    public function testRejectOnTimeoutStampRejectsTerminallyBeforeAttemptsLimit(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue();

        QueueManager::push(SleepJob::class, ['sleep' => 5], [
            'stamps' => [new TimeoutStamp(1), new RejectOnTimeoutStamp(true), new MaxAttemptsStamp(3)],
        ]);

        $startedAt = microtime(true);
        $consume();
        $elapsed = microtime(true) - $startedAt;

        $this->assertLessThan(4.0, $elapsed);
        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 1);
        $this->assertDebugLogContainsExactly('SleepJob finished', 0);
        $this->assertEventFired('Consumption.TimeoutExtension.failed');
    }

    public function testJobStaticTimeoutAndRejectOnTimeoutApply(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue();

        QueueManager::push(StaticTimeoutJob::class, ['sleep' => 5]);

        $consume();

        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 1);
        $this->assertDebugLogContainsExactly('SleepJob finished', 0);
        $this->assertEventFired('Consumption.TimeoutExtension.failed');
    }

    public function testStampOverridesJobStaticAndWorkerTimeout(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue(workerTimeout: 1);

        QueueManager::push(StaticTimeoutJob::class, ['sleep' => 2], [
            'stamps' => [new TimeoutStamp(3), new RejectOnTimeoutStamp(false)],
        ]);

        $startedAt = microtime(true);
        $consume();
        $elapsed = microtime(true) - $startedAt;

        $this->assertGreaterThanOrEqual(1.9, $elapsed);
        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 1);
        $this->assertDebugLogContainsExactly('SleepJob finished', 1);
    }

    public function testWorkerTimeoutFallbackApplies(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue(workerTimeout: 1);

        QueueManager::push(SleepJob::class, ['sleep' => 5], [
            'stamps' => [new RejectOnTimeoutStamp(true)],
        ]);

        $consume();

        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 1);
        $this->assertDebugLogContainsExactly('SleepJob finished', 0);
        $this->assertEventFired('Consumption.TimeoutExtension.failed');
    }

    public function testArmedTimeoutDoesNotLeakIntoNextJob(): void
    {
        $consume = $this->setupQueue(messageLimit: 2);

        QueueManager::push(SleepJob::class, ['sleep' => 1], [
            'stamps' => [new TimeoutStamp(10)],
        ]);
        QueueManager::push(SleepJob::class, ['sleep' => 2]);

        $consume();

        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 2);
        $this->assertDebugLogContainsExactly('SleepJob finished', 2);
    }

    public function testWorkerTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('`timeout` must be null or a positive integer');

        new TimeoutExtension(0);
    }

    public function testKillOnTimeoutTerminatesTheProcess(): void
    {
        if (!extension_loaded('pcntl') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are required for kill-on-timeout.');
        }

        $script = ROOT . 'timeout_kill_probe.php';
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(137, $status);
        $this->assertStringNotContainsString('survived', implode("\n", $output));
    }

    public function testStampedTimeoutInterruptsUsleepLoop(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue();

        QueueManager::push(SleepJob::class, ['loop' => true], [
            'stamps' => [new TimeoutStamp(1), new RejectOnTimeoutStamp(true)],
        ]);

        $startedAt = microtime(true);
        $consume();
        $elapsed = microtime(true) - $startedAt;

        $this->assertLessThan(4.0, $elapsed);
        $this->assertDebugLogContainsExactly('SleepJob is sleeping', 1);
        $this->assertDebugLogContainsExactly('SleepJob finished', 0);
    }

    public function testPreviousSignalHandlerIsRestoredAfterMessage(): void
    {
        $this->skipIfNoPcntl();

        $called = false;
        $handler = static function () use (&$called): void {
            $called = true;
        };
        pcntl_signal(SIGALRM, $handler);

        try {
            $consume = $this->setupQueue();
            QueueManager::push(SleepJob::class, ['sleep' => 5], [
                'stamps' => [new TimeoutStamp(1), new RejectOnTimeoutStamp(true)],
            ]);
            $consume();

            $this->assertSame($handler, pcntl_signal_get_handler(SIGALRM));

            pcntl_alarm(1);
            sleep(2);
            pcntl_signal_dispatch();
            $this->assertTrue($called);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
    }

    public function testKillOnTimeoutTerminatesWorkerMidJob(): void
    {
        if (!extension_loaded('pcntl') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are required for kill-on-timeout.');
        }

        Log::setConfig('debug', [
            'className' => 'Array',
            'levels' => ['debug'],
        ]);

        $queuePath = TMP . DS . uniqid('queue');
        $url = 'file:///' . $queuePath;
        $marker = TMP . DS . uniqid('marker') . '.txt';
        $done = TMP . DS . uniqid('done') . '.txt';

        QueueManager::setConfig('default', [
            'url' => $url,
            'receiveTimeout' => 100,
        ]);
        QueueManager::push(SleepOnceJob::class, ['marker' => $marker, 'done' => $done], [
            'stamps' => [new TimeoutStamp(1)],
        ]);

        $script = ROOT . 'timeout_kill_worker_probe.php';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' ' . escapeshellarg($url) . ' 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);

        $this->assertSame(137, $status);
        $this->assertFileExists($marker);
        $this->assertFileDoesNotExist($done);

        @unlink($marker);
    }

    public function testHandleTimeoutThrowsJobTimeoutException(): void
    {
        $extension = new TimeoutExtension();

        try {
            $extension->handleTimeout(14);
            $this->fail('handleTimeout must throw JobTimeoutException.');
        } catch (JobTimeoutException $jobTimeoutException) {
            $this->assertSame('Job timed out after 0 seconds.', $jobTimeoutException->getMessage());
            $this->assertSame(0, $jobTimeoutException->getTimeout());
        }
    }

    public function testSwallowedTimeoutIsStillRejectedWhenRejectOnTimeout(): void
    {
        $this->skipIfNoPcntl();
        $consume = $this->setupQueue();

        QueueManager::push(CatchTimeoutSleepJob::class, ['sleep' => 5], [
            'stamps' => [new TimeoutStamp(1), new RejectOnTimeoutStamp(true), new MaxAttemptsStamp(3)],
        ]);

        $startedAt = microtime(true);
        $consume();
        $elapsed = microtime(true) - $startedAt;

        $this->assertLessThan(4.0, $elapsed);
        $this->assertDebugLogContainsExactly('CatchTimeoutSleepJob is sleeping', 1);
        $this->assertDebugLogContainsExactly('CatchTimeoutSleepJob caught timeout', 1);
        $this->assertDebugLogContainsExactly('CatchTimeoutSleepJob finished', 0);
        $this->assertEventFired('Consumption.TimeoutExtension.failed');
    }

    public function testOnMessageReceivedIgnoresCorruptMessage(): void
    {
        $this->skipIfNoPcntl();

        $context = (new NullConnectionFactory())->createContext();
        $received = new MessageReceived(
            $context,
            $this->createStub(Consumer::class),
            new NullMessage('broken'),
            $this->createStub(InteropProcessor::class),
            0,
            new NullLogger(),
        );

        $extension = new TimeoutExtension(1);
        $extension->onMessageReceived($received);

        $this->assertSame(SIG_DFL, pcntl_signal_get_handler(SIGALRM));
    }

    public function testUnavailableLogIsEmittedOnce(): void
    {
        Log::setConfig('debug', [
            'className' => 'Array',
            'levels' => ['debug'],
        ]);

        $extension = new TimeoutExtension(1);
        $logger = new ReflectionProperty(TimeoutExtension::class, 'logger');
        $logger->setValue($extension, Log::engine('debug'));

        $method = new ReflectionMethod(TimeoutExtension::class, 'logUnavailableOnce');
        $method->invoke($extension);
        $method->invoke($extension);

        $this->assertDebugLogContainsExactly('[TimeoutExtension] pcntl is not available; job timeouts are disabled.', 1);
    }

    public function testExtensionStaysInertWithoutPcntl(): void
    {
        if (extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl is available in this environment.');
        }

        $context = (new NullConnectionFactory())->createContext();
        $extension = new TimeoutExtension(1);
        $extension->onStart(new Start($context, new NullLogger(), [], 0, 0));

        $this->addToAssertionCount(1);
    }

    protected function skipIfNoPcntl(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('The pcntl extension is required for timeout interruption tests.');
        }
    }

    protected function setupQueue(?int $workerTimeout = null, ?int $maxAttempts = null, int $messageLimit = 1): Closure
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

        $processor = new BusProcessor(new MessageBus([new HandlerMiddleware(new NullLogger())]));
        $client->bindTopic('default', $processor);

        $extension = new ChainExtension([
            new LimitConsumedMessagesExtension($messageLimit),
            new TimeoutExtension($workerTimeout),
            new LimitAttemptsExtension($maxAttempts),
        ]);

        return function () use ($client, $extension): void {
            $client->consume($extension);
        };
    }
}
