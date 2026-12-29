<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 *
 * Licensed under The MIT License
 * Wikipedia: https://en.wikipedia.org/wiki/MIT_License
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 * @license MIT License
 * @since 3.0.0
 * @link https://cakephp.org
 */

namespace Cake\Queue\Test\TestCase\Bus;

use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\StampParser;
use Cake\TestSuite\TestCase;
use TestApp\Bus\TenantStamp;

class StampParserTest extends TestCase
{
    public function testParseRowsKeepsValidStampsAndSkipsTheRest(): void
    {
        $types = StampParser::resolveTypes(['TenantStamp' => TenantStamp::class]);

        $stamps = StampParser::parseRows([
            'not an array',
            ['type' => 'UnknownStamp', 'v' => 1],
            ['type' => 'ReceivedStamp', 'v' => 1, 'transport' => 'default'],
            ['type' => 'TenantStamp', 'v' => 1, 'tenant' => 'tenant:acme'],
            ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 0],
            ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 5],
        ], $types);

        $this->assertCount(2, $stamps);
        $this->assertInstanceOf(TenantStamp::class, $stamps[0]);
        $this->assertInstanceOf(MaxAttemptsStamp::class, $stamps[1]);
        $this->assertSame(5, $stamps[1]->getMaxAttempts());
    }

    public function testParseRowsToleratesNonArrayRows(): void
    {
        $this->assertSame([], StampParser::parseRows('corrupt', StampParser::coreTypes()));
        $this->assertSame([], StampParser::parseRows(null, StampParser::coreTypes()));
    }

    public function testLastFromBodyReturnsLastValidStampOfClass(): void
    {
        $stamp = StampParser::lastFromBody([
            'data' => ['id' => 1],
            'metadata' => [
                'stamps' => [
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 7],
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 'nope'],
                    ['type' => 'MaxAttemptsStamp', 'v' => 1, 'maxAttempts' => 9],
                ],
            ],
        ], MaxAttemptsStamp::class);

        $this->assertInstanceOf(MaxAttemptsStamp::class, $stamp);
        $this->assertSame(9, $stamp->getMaxAttempts());
    }

    public function testLastFromBodyReturnsNullWithoutUsableStamp(): void
    {
        $this->assertNull(StampParser::lastFromBody(['data' => []], MaxAttemptsStamp::class));
        $this->assertNull(StampParser::lastFromBody(['metadata' => 'corrupt'], MaxAttemptsStamp::class));
        $this->assertNull(StampParser::lastFromBody(
            ['metadata' => ['stamps' => 'corrupt']],
            MaxAttemptsStamp::class,
        ));
    }

    public function testLastFromBodyResolvesCustomStampTypes(): void
    {
        $stamp = StampParser::lastFromBody([
            'metadata' => [
                'stamps' => [
                    ['type' => 'TenantStamp', 'v' => 1, 'tenant' => 'tenant:acme'],
                    ['type' => 'ReceivedStamp', 'v' => 1, 'transport' => 'default'],
                ],
            ],
        ], TenantStamp::class, ['TenantStamp' => TenantStamp::class]);

        $this->assertInstanceOf(TenantStamp::class, $stamp);
        $this->assertSame('tenant:acme', $stamp->getTenant());
    }

    public function testCoreTypesIncludeSendableAndInMemoryStamps(): void
    {
        $types = StampParser::coreTypes();

        $this->assertSame(MaxAttemptsStamp::class, $types['MaxAttemptsStamp'] ?? null);
        $this->assertSame(ReceivedStamp::class, $types['ReceivedStamp'] ?? null);
    }
}
