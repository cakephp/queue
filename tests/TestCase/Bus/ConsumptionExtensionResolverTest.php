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
 * @license       https://opensource.org/licenses/MIT MIT License
 * @link          https://cakephp.org CakePHP(tm) Project
 * @since         3.0.0
 */

namespace Cake\Queue\Test\TestCase\Bus;

use Cake\Core\ContainerInterface;
use Cake\Queue\Bus\ConsumptionExtensionResolver;
use Cake\Queue\QueueManager;
use Cake\Queue\Test\TestCase\QueueTestTrait;
use Cake\TestSuite\TestCase;
use Enqueue\Consumption\ChainExtension;
use Enqueue\Consumption\Context\Start;
use Enqueue\Consumption\StartExtensionInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use TestApp\Consumption\RecordingExtension;
use TypeError;

class ConsumptionExtensionResolverTest extends TestCase
{
    use QueueTestTrait;

    public function testResolveReturnsEmptyListWhenKeyAbsent(): void
    {
        QueueManager::setConfig('bus-a', ['url' => 'null:']);

        $this->assertSame([], ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger()));
        $this->assertSame([], ConsumptionExtensionResolver::resolveUserExtensions('bus-missing', 'consumeExtensions', new NullLogger()));
    }

    public function testResolvePreservesConfigOrderAndInstances(): void
    {
        $calls = [];
        $first = new RecordingExtension('first', $calls);
        $second = new RecordingExtension('second', $calls);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [$first, $second],
        ]);

        $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());

        $this->assertSame([$first, $second], $resolved);
    }

    public function testResolveHonoursGivenKey(): void
    {
        $calls = [];
        $extension = new RecordingExtension('custom', $calls);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'customExtensions' => [$extension],
            'consumeExtensions' => [],
        ]);

        $this->assertSame(
            [$extension],
            ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'customExtensions', new NullLogger()),
        );
        $this->assertSame(
            [],
            ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger()),
        );
    }

    public function testClosureReceivesNullContainerWithoutBootedContainer(): void
    {
        $calls = [];
        $returned = new RecordingExtension('closure', $calls);
        $logger = new NullLogger();
        $seen = [];
        QueueManager::setContainer(null);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static function (?ContainerInterface $container, string $configName, LoggerInterface $seenLogger) use (&$seen, $returned): RecordingExtension {
                    $seen = [$container, $configName, $seenLogger];

                    return $returned;
                },
            ],
        ]);

        $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', $logger);

        $this->assertSame([null, 'bus-a', $logger], $seen);
        $this->assertSame([$returned], $resolved);
    }

    public function testResolveAcceptsExtensionImplementingSinglePhaseInterface(): void
    {
        $extension = new class implements StartExtensionInterface {
            public function onStart(Start $context): void
            {
                unset($context);
            }
        };
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [$extension],
        ]);

        $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());

        $this->assertSame([$extension], $resolved);
    }

    public function testClosureReturningClassStringResolvesFromContainer(): void
    {
        $calls = [];
        $prepared = new RecordingExtension('container', $calls);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnMap([[RecordingExtension::class, true]]);
        $container->method('get')->willReturnMap([[RecordingExtension::class, $prepared]]);
        QueueManager::setContainer($container);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static fn(): string => RecordingExtension::class,
            ],
        ]);

        try {
            $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());

            $this->assertSame([$prepared], $resolved);
        } finally {
            QueueManager::setContainer(null);
        }
    }

    public function testResolveAcceptsContainerServiceId(): void
    {
        $calls = [];
        $prepared = new RecordingExtension('service', $calls);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnMap([['my.recording_extension', true]]);
        $container->method('get')->willReturnMap([['my.recording_extension', $prepared]]);
        QueueManager::setContainer($container);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => ['my.recording_extension'],
        ]);

        try {
            $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());

            $this->assertSame([$prepared], $resolved);
        } finally {
            QueueManager::setContainer(null);
        }
    }

    public function testResolvePropagatesTypeErrorForClosureRequiringNonNullableContainer(): void
    {
        $calls = [];
        $returned = new RecordingExtension('closure', $calls);
        QueueManager::setContainer(null);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static function (ContainerInterface $container) use ($returned): RecordingExtension {
                    return $returned;
                },
            ],
        ]);

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('must be of type');

        ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
    }

    public function testResolveDoesNotWrapTypeErrorsFromClosureBody(): void
    {
        QueueManager::setContainer(null);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static function (?ContainerInterface $container): object {
                    throw new TypeError('Body bug.');
                },
            ],
        ]);

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Body bug.');

        ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
    }

    public function testResolveAcceptsFullExtensionInterfaceInstance(): void
    {
        $extension = new ChainExtension([]);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [$extension],
        ]);

        $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());

        $this->assertSame([$extension], $resolved);
    }

    public function testResolveWrapsContainerHasFailure(): void
    {
        $error = new RuntimeException('has() blew up.');
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willThrowException($error);
        QueueManager::setContainer($container);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => ['my.service'],
        ]);

        try {
            ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
            $this->fail('A throwing container `has()` must surface as InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('could not be resolved', $exception->getMessage());
            $this->assertSame($error, $exception->getPrevious());
        } finally {
            QueueManager::setContainer(null);
        }
    }

    public function testResolveAcceptsClosureRequiringNonNullableContainerWhenAvailable(): void
    {
        $calls = [];
        $returned = new RecordingExtension('closure', $calls);
        $seenContainer = null;
        $container = $this->createStub(ContainerInterface::class);
        QueueManager::setContainer($container);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static function (ContainerInterface $container) use (&$seenContainer, $returned): RecordingExtension {
                    $seenContainer = $container;

                    return $returned;
                },
            ],
        ]);

        try {
            $resolved = ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());

            $this->assertSame($container, $seenContainer);
            $this->assertSame([$returned], $resolved);
        } finally {
            QueueManager::setContainer(null);
        }
    }

    public function testResolveRejectsClosureReturningNull(): void
    {
        QueueManager::setContainer(null);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static fn(?ContainerInterface $container): mixed => null,
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
    }

    public function testResolveRejectsClosureReturningNonExtension(): void
    {
        QueueManager::setContainer(null);
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [
                static fn(): object => new stdClass(),
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
    }

    public function testResolveRejectsScalarEntry(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => [42],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
    }

    public function testResolveRejectsNonArrayConfigValue(): void
    {
        QueueManager::setConfig('bus-a', [
            'url' => 'null:',
            'consumeExtensions' => 'nope',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Queue config `bus-a.consumeExtensions` must be a list of consumption extensions.');

        ConsumptionExtensionResolver::resolveUserExtensions('bus-a', 'consumeExtensions', new NullLogger());
    }
}
