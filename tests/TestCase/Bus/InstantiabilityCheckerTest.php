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

use Cake\Queue\Bus\BusMiddlewareInterface;
use Cake\Queue\Bus\InstantiabilityChecker;
use Cake\Queue\TestSuite\Constraint\Queue\QueueConstraintBase;
use Cake\TestSuite\TestCase;
use stdClass;
use TestApp\Consumption\NoArgRecordingExtension;
use TestApp\Consumption\PrivateConstructorExtension;
use TestApp\Consumption\RecordingExtension;

class InstantiabilityCheckerTest extends TestCase
{
    public function testCanInstantiateWithoutArgumentsSuccessCases(): void
    {
        $this->assertTrue(InstantiabilityChecker::canInstantiateWithoutArguments(stdClass::class));
        $this->assertTrue(InstantiabilityChecker::canInstantiateWithoutArguments(NoArgRecordingExtension::class));
    }

    public function testCanInstantiateWithoutArgumentsFailureCases(): void
    {
        $this->assertFalse(InstantiabilityChecker::canInstantiateWithoutArguments(RecordingExtension::class));
        $this->assertFalse(InstantiabilityChecker::canInstantiateWithoutArguments(PrivateConstructorExtension::class));
        $this->assertFalse(InstantiabilityChecker::canInstantiateWithoutArguments(BusMiddlewareInterface::class));
        $this->assertFalse(InstantiabilityChecker::canInstantiateWithoutArguments(QueueConstraintBase::class));
        $this->assertFalse(InstantiabilityChecker::canInstantiateWithoutArguments('NonExistentClassXYZ'));
    }
}
