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

namespace Cake\Queue\Test\TestCase\Mailer;

use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\ORM\Entity;
use Cake\ORM\Exception\PersistenceFailedException;
use Cake\ORM\Locator\TableLocator;
use Cake\Queue\Job\Message;
use Cake\Queue\Listener\FailedJobsListener;
use Cake\Queue\Model\Table\FailedJobsTable;
use Cake\Queue\QueueManager;
use Cake\Queue\Test\TestCase\QueueTestTrait;
use Cake\TestSuite\TestCase;
use Enqueue\Null\NullConnectionFactory;
use Enqueue\Null\NullMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use TestApp\Dto\OrderDto;
use TestApp\Job\LogToDebugJob;

class FailedJobsListenerTest extends TestCase
{
    use QueueTestTrait;

    /**
     * @var string[]
     */
    protected array $fixtures = [
        'plugin.Cake/Queue.FailedJobs',
    ];

    public function setUp(): void
    {
        parent::setUp();

        QueueManager::setConfig('example_config', [
            'url' => 'null:',
            'storeFailedJobs' => true,
        ]);
    }

    public function testFailedJobIsAddedWhenEventIsFired()
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            ['exception' => 'some message'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();

        $this->assertSame(LogToDebugJob::class, $failedJob->class);
        $this->assertSame('execute', $failedJob->method);
        $this->assertSame(['example_key' => 'example_value'], $failedJob->data);
        $this->assertSame('example_config', $failedJob->config);
        $this->assertSame('example_priority', $failedJob->priority);
        $this->assertSame('example_queue', $failedJob->queue);
        $this->assertStringContainsString('some message', $failedJob->exception);
    }

    public function testFailedJobPreservesDtoClass()
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['id' => 7, 'customer' => 'Acme Corp'],
            'dtoClass' => OrderDto::class,
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            ['exception' => 'some message'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();

        $this->assertSame(['id' => 7, 'customer' => 'Acme Corp'], $failedJob->data);
        $this->assertSame(OrderDto::class, $failedJob->dto_class);
    }

    public function testFailedJobWithoutDtoClassStoresNull()
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            ['exception' => 'some message'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();

        $this->assertNull($failedJob->dto_class);
    }

    public function testFailedJobPreservesMetadata()
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'metadata' => ['tags' => ['finance'], '_uniqueId' => 'abc123'],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            ['exception' => 'some message'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();

        $this->assertSame($parsedBody['metadata'], $failedJob->metadata);
    }

    public function testFailedJobPreservesStamps(): void
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'metadata' => [
                'tags' => ['finance'],
                'stamps' => [
                    ['type' => 'ReceivedStamp', 'v' => 1, 'transport' => 'default'],
                    ['type' => 'TenantStamp', 'v' => 1, 'tenant' => 'tenant:acme'],
                ],
            ],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            ['exception' => 'some message'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();

        $this->assertSame($parsedBody['metadata'], $failedJob->metadata);
    }

    public function testFailedJobPreservesTimeoutStampsOnTimeoutEvent()
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'metadata' => [
                'stamps' => [
                    ['type' => 'TimeoutStamp', 'v' => 1, 'seconds' => 5],
                    ['type' => 'RejectOnTimeoutStamp', 'v' => 1, 'rejectOnTimeout' => true],
                ],
            ],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.TimeoutExtension.failed',
            $message,
            ['exception' => 'Job timed out after 5 seconds.'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();
        $this->assertSame($parsedBody['metadata'], $failedJob->metadata);
        $this->assertSame('Job timed out after 5 seconds.', $failedJob->exception);
    }

    public function testFailedJobWithoutMetadataStoresNull()
    {
        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            ['exception' => 'some message'],
        );

        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');
        $failedJobsTable->deleteAll(['1=1']);

        EventManager::instance()->on(new FailedJobsListener());
        EventManager::instance()->dispatch($event);

        $this->assertSame(1, $failedJobsTable->find()->count());

        $failedJob = $failedJobsTable->find()->first();

        $this->assertNull($failedJob->metadata);
    }

    /**
     * Data provider for testStoreFailedJobException
     *
     * @return array[]
     */
    public static function storeFailedJobExceptionDataProvider()
    {
        return [
            [['exception' => 'some message'], '`logger` was not defined on Consumption.LimitAttemptsExtension.failed event'],
            [['exception' => 'some message', 'logger' => new stdClass()], '`logger` is not an instance of `LoggerInterface` on Consumption.LimitAttemptsExtension.failed event.'],
        ];
    }

    /**
     * @return void
     */
    #[DataProvider('storeFailedJobExceptionDataProvider')]
    public function testStoreFailedJobException($eventData, $exceptionMessage)
    {
        $tableLocator = $this
            ->getMockBuilder(TableLocator::class)
            ->onlyMethods(['get'])
            ->getMock();
        $failedJobsTable = $this
            ->getMockBuilder(FailedJobsTable::class)
            ->onlyMethods(['saveOrFail'])
            ->getMock();
        $failedJobsListener = $this
            ->getMockBuilder(FailedJobsListener::class)
            ->onlyMethods(['getTableLocator'])
            ->getMock();
        $failedJobsTable->expects($this->once())
            ->method('saveOrFail')
            ->willThrowException(new PersistenceFailedException(new Entity(), 'Persistence Failed'));
        $tableLocator->expects($this->once())
            ->method('get')
            ->with('Cake/Queue.FailedJobs')
            ->willReturn($failedJobsTable);
        $failedJobsListener->expects($this->once())
            ->method('getTableLocator')
            ->willReturn($tableLocator);

        $parsedBody = [
            'class' => [LogToDebugJob::class, 'execute'],
            'data' => ['example_key' => 'example_value'],
            'requeueOptions' => [
                'config' => 'example_config',
                'priority' => 'example_priority',
                'queue' => 'example_queue',
            ],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $event = new Event(
            'Consumption.LimitAttemptsExtension.failed',
            $message,
            $eventData,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($exceptionMessage);

        EventManager::instance()->on($failedJobsListener);
        EventManager::instance()->dispatch($event);
    }
}
