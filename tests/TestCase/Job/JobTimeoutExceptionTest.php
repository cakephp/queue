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

namespace Cake\Queue\Test\TestCase\Job;

use Cake\Queue\Job\JobTimeoutException;
use Cake\TestSuite\TestCase;
use RuntimeException;

class JobTimeoutExceptionTest extends TestCase
{
    public function testMessageAndTimeoutWithValue(): void
    {
        $exception = new JobTimeoutException(5);

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('Job timed out after 5 seconds.', $exception->getMessage());
        $this->assertSame(5, $exception->getTimeout());
    }

    public function testDefaultsToZeroTimeout(): void
    {
        $exception = new JobTimeoutException();

        $this->assertSame('Job timed out after 0 seconds.', $exception->getMessage());
        $this->assertSame(0, $exception->getTimeout());
    }
}
