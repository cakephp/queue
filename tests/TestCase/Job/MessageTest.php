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
namespace Cake\Queue\Test\TestCase\Job;

use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;
use Cake\Queue\Bus\Stamp\RejectOnTimeoutStamp;
use Cake\Queue\Bus\Stamp\TimeoutStamp;
use Cake\Queue\Job\Message;
use Cake\TestSuite\TestCase;
use Closure;
use Enqueue\Null\NullConnectionFactory;
use Enqueue\Null\NullMessage;
use Error;
use InvalidArgumentException;
use RuntimeException;
use TestApp\Dto\OrderDto;
use TestApp\Dto\OrderItemDto;
use TestApp\Dto\UserDto;
use TestApp\Job\SleepJob;
use TestApp\Job\StaticTimeoutJob;
use TestApp\WelcomeMailer;

class MessageTest extends TestCase
{
    /**
     * Test getters methods
     *
     * @return void
     */
    public function testConstructorAndGetters()
    {
        $callable = [WelcomeMailer::class, 'welcome'];
        $time = 'sample data ' . time();
        $id = 7;
        $data = ['id' => $id, 'time' => $time];
        $parsedBody = [
            'class' => $callable,
            'data' => $data,
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $this->assertSame($context, $message->getContext());
        $this->assertSame($originalMessage, $message->getOriginalMessage());
        $this->assertSame($parsedBody, $message->getParsedBody());
        $this->assertInstanceOf(Closure::class, $message->getCallable());
        $this->assertSame($data, $message->getArgument());
        $this->assertSame($id, $message->getArgument('id'));
        $this->assertSame($time, $message->getArgument('time', 'ignore_this'));
        $this->assertSame('should_use_this', $message->getArgument('unknown', 'should_use_this'));
        $this->assertNull($message->getArgument('unknown'));
        $this->assertSame(3, $message->getMaxAttempts());
        $actualJson = json_encode($message);
        $this->assertSame($messageBody, $actualJson);
        $actualToStringValue = (string)$message;
        $this->assertSame($messageBody, $actualToStringValue);
    }

    /**
     * Test legacy arguments
     *
     * @return void
     */
    public function testLegacyArguments()
    {
        $callable = [WelcomeMailer::class, 'welcome'];
        $args = [
            'first' => 1,
            'second' => 'two',
        ];
        $parsedBody = [
            'queue' => 'default',
            'class' => $callable,
            'args' => [$args],
        ];

        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage(json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->assertSame($args, $message->getArgument());
        $this->assertSame(1, $message->getArgument('first'));
        $this->assertSame('two', $message->getArgument('second', 'ignore_this'));
        $this->assertSame('no third argument', $message->getArgument('third', 'no third argument'));
    }

    public function testCorruptBodyGetArgumentDefaultsToNull(): void
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
        ];

        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage(json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->assertNull($message->getArgument());
        $this->assertNull($message->getArgument('id'));
        $this->assertSame('fallback', $message->getArgument('id', 'fallback'));
    }

    /**
     * Test that a DTO is hydrated into the class the job asks for.
     *
     * @return void
     */
    public function testGetDto()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => [
                'id' => 7,
                'customer' => 'Acme Corp',
                'items' => [
                    ['sku' => 'SKU-1', 'quantity' => 2],
                    ['sku' => 'SKU-2', 'quantity' => 1],
                ],
            ],
            'dtoClass' => OrderDto::class,
        ];
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage((string)json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->assertSame(OrderDto::class, $message->getDtoClass());

        $dto = $message->getDto(OrderDto::class);
        $this->assertInstanceOf(OrderDto::class, $dto);
        $this->assertSame(7, $dto->id);
        $this->assertSame('Acme Corp', $dto->customer);
        $this->assertCount(2, $dto->items);
        $this->assertInstanceOf(OrderItemDto::class, $dto->items[0]);
        $this->assertSame('SKU-1', $dto->items[0]->sku);
        $this->assertSame(1, $dto->items[1]->quantity);

        // The DTO is only hydrated once for the same expected class.
        $this->assertSame($dto, $message->getDto(OrderDto::class));

        // The raw data is still accessible as an array.
        $this->assertSame($parsedBody['data'], $message->getArgument());
        $this->assertSame(7, $message->getArgument('id'));
    }

    /**
     * Test that DTOs using a `createFromArray()` factory are supported.
     *
     * @return void
     */
    public function testGetDtoWithCreateFromArray()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => [
                'id' => 3,
                'username' => 'markstory',
            ],
            'dtoClass' => UserDto::class,
        ];
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage((string)json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $dto = $message->getDto(UserDto::class);
        $this->assertInstanceOf(UserDto::class, $dto);
        $this->assertSame(3, $dto->id);
        $this->assertSame('markstory', $dto->username);
    }

    /**
     * Test that hydration uses the caller-supplied class even when the body has
     * no `dtoClass` metadata (legacy array messages / gradual adoption).
     *
     * @return void
     */
    public function testGetDtoWithoutDtoClassMetadata()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => [
                'id' => 7,
                'customer' => 'Acme Corp',
                'items' => [
                    ['sku' => 'SKU-1', 'quantity' => 2],
                ],
            ],
        ];
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage((string)json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->assertNull($message->getDtoClass());

        $dto = $message->getDto(OrderDto::class);
        $this->assertInstanceOf(OrderDto::class, $dto);
        $this->assertSame(7, $dto->id);
        $this->assertSame('Acme Corp', $dto->customer);
    }

    /**
     * Test that a tampered / unresolvable `dtoClass` on the body is ignored.
     * Only the class passed to `getDto()` is instantiated.
     *
     * @return void
     */
    public function testGetDtoIgnoresUntrustedBodyDtoClass()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => [
                'id' => 7,
                'customer' => 'Acme Corp',
                'items' => [],
            ],
            'dtoClass' => 'TestApp\Dto\DoesNotExist',
        ];
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage((string)json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->assertNull($message->getDtoClass());

        $dto = $message->getDto(OrderDto::class);
        $this->assertInstanceOf(OrderDto::class, $dto);
        $this->assertSame(7, $dto->id);
    }

    /**
     * Test that requesting a class that cannot be autoloaded throws.
     *
     * @return void
     */
    public function testGetDtoThrowsForMissingExpectedClass()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => ['id' => 7],
        ];
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage((string)json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DTO class `TestApp\Dto\DoesNotExist` does not exist.');
        $message->getDto('TestApp\Dto\DoesNotExist');
    }

    /**
     * Test that envelope metadata is exposed separately from the payload.
     *
     * @return void
     */
    public function testGetMetadata()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => ['id' => 7],
            'metadata' => [
                'tags' => ['finance', 'orders'],
                '_uniqueId' => 'abc123',
            ],
        ];
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage((string)json_encode($parsedBody));
        $message = new Message($originalMessage, $context);

        $this->assertSame($parsedBody['metadata'], $message->getMetadata());
        // The payload stays pure: no envelope keys leak into the job data.
        $this->assertSame(['id' => 7], $message->getArgument());
    }

    /**
     * Test that missing metadata defaults to an empty array.
     *
     * @return void
     */
    public function testGetMetadataDefaultsToEmpty()
    {
        $connectionFactory = new NullConnectionFactory();
        $context = $connectionFactory->createContext();

        $plain = new Message(new NullMessage((string)json_encode([
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => ['id' => 7],
        ])), $context);
        $this->assertSame([], $plain->getMetadata());
    }

    /**
     * Test that a stamped attempt budget overrides the job static property.
     *
     * @return void
     */
    public function testGetMaxAttemptsStampOverridesJobStatic()
    {
        // WelcomeMailer declares `public static $maxAttempts = 3`.
        $message = $this->makeMessage([
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => ['id' => 7],
            'metadata' => [
                'stamps' => [
                    (new MaxAttemptsStamp(7))->toArray(),
                ],
            ],
        ]);

        $this->assertSame(7, $message->getMaxAttempts());
    }

    /**
     * Test that corrupt stamp rows degrade to the job static property.
     *
     * @return void
     */
    public function testGetMaxAttemptsFallsBackToJobStaticForCorruptStamp()
    {
        $message = $this->makeMessage([
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => ['id' => 7],
            'metadata' => [
                'stamps' => [
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 0],
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 'seven'],
                    ['type' => 'MaxAttemptsStamp', 'v' => 1],
                ],
            ],
        ]);

        $this->assertSame(3, $message->getMaxAttempts());
    }

    /**
     * Test that the last valid stamp wins and a later corrupt row does not erase it.
     *
     * @return void
     */
    public function testGetMaxAttemptsUsesLastValidStamp()
    {
        $message = $this->makeMessage([
            'class' => [WelcomeMailer::class, 'welcome'],
            'data' => ['id' => 7],
            'metadata' => [
                'stamps' => [
                    (new MaxAttemptsStamp(7))->toArray(),
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => -1],
                    (new MaxAttemptsStamp(9))->toArray(),
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 'nope'],
                ],
            ],
        ]);

        $this->assertSame(9, $message->getMaxAttempts());
    }

    /**
     * Test that a stamped timeout overrides the job static property.
     *
     * @return void
     */
    public function testGetTimeoutStampOverridesJobStatic()
    {
        // StaticTimeoutJob declares `public static $timeout = 1`.
        $stamped = $this->makeMessage([
            'class' => [StaticTimeoutJob::class, 'execute'],
            'data' => [],
            'metadata' => [
                'stamps' => [(new TimeoutStamp(7))->toArray()],
            ],
        ]);
        $this->assertSame(7, $stamped->getTimeout());

        $plain = $this->makeMessage([
            'class' => [StaticTimeoutJob::class, 'execute'],
            'data' => [],
        ]);
        $this->assertSame(1, $plain->getTimeout());

        $corrupt = $this->makeMessage([
            'class' => [StaticTimeoutJob::class, 'execute'],
            'data' => [],
            'metadata' => [
                'stamps' => [
                    ['type' => 'TimeoutStamp', 'v' => 1, 'seconds' => 0],
                    ['type' => 'TimeoutStamp', 'v' => 1, 'seconds' => 'seven'],
                ],
            ],
        ]);
        $this->assertSame(1, $corrupt->getTimeout());

        $none = $this->makeMessage([
            'class' => [SleepJob::class, 'execute'],
            'data' => [],
        ]);
        $this->assertNull($none->getTimeout());
    }

    /**
     * Test that a stamped rejectOnTimeout decision overrides the job static property.
     *
     * @return void
     */
    public function testGetRejectOnTimeoutStampOverridesJobStatic()
    {
        // StaticTimeoutJob declares `public static $rejectOnTimeout = true`.
        $stamped = $this->makeMessage([
            'class' => [StaticTimeoutJob::class, 'execute'],
            'data' => [],
            'metadata' => [
                'stamps' => [(new RejectOnTimeoutStamp(false))->toArray()],
            ],
        ]);
        $this->assertFalse($stamped->getRejectOnTimeout());

        $plain = $this->makeMessage([
            'class' => [StaticTimeoutJob::class, 'execute'],
            'data' => [],
        ]);
        $this->assertTrue($plain->getRejectOnTimeout());

        $none = $this->makeMessage([
            'class' => [SleepJob::class, 'execute'],
            'data' => [],
            'metadata' => [
                'stamps' => [(new RejectOnTimeoutStamp(true))->toArray()],
            ],
        ]);
        $this->assertTrue($none->getRejectOnTimeout());

        $default = $this->makeMessage([
            'class' => [SleepJob::class, 'execute'],
            'data' => [],
        ]);
        $this->assertFalse($default->getRejectOnTimeout());
    }

    /**
     * @param array<string, mixed> $parsedBody
     */
    protected function makeMessage(array $parsedBody): Message
    {
        $context = (new NullConnectionFactory())->createContext();

        return new Message(new NullMessage((string)json_encode($parsedBody)), $context);
    }

    /**
     * Test that invalid classes cannot be made into callables.
     *
     * @return void
     */
    public function testGetCallableInvalidClass()
    {
        $parsedBody = [
            'class' => ['Trash', 'trash'],
            'args' => [],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $this->expectException(Error::class);
        $message->getCallable();
    }

    /**
     * Test that invalid classes cannot be made into callables.
     *
     * @return void
     */
    public function testGetCallableInvalidType()
    {
        $parsedBody = [
            'class' => [WelcomeMailer::class, 'trash', 'oops'],
            'args' => [],
        ];
        $messageBody = json_encode($parsedBody);
        $connectionFactory = new NullConnectionFactory();

        $context = $connectionFactory->createContext();
        $originalMessage = new NullMessage($messageBody);
        $message = new Message($originalMessage, $context);

        $this->expectException(RuntimeException::class);
        $message->getCallable();
    }
}
