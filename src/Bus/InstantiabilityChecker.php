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
 * @copyright Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 * @license MIT License
 * @since 3.0.0
 * @link https://cakephp.org
 */
namespace Cake\Queue\Bus;

use ReflectionClass;
use ReflectionMethod;

/**
 * Whether a class can be built without constructor arguments.
 *
 * Shared by the middleware and consumption extension resolvers so a
 * class needing arguments fails with a clear exception instead of a
 * raw engine error from `new`.
 *
 * @internal
 */
final class InstantiabilityChecker
{
    /**
     * Check whether a class can be built without constructor arguments.
     *
     * Anything else (non-instantiable classes, non-public constructors, or
     * constructors with required parameters) must come from the container or
     * a factory closure.
     *
     * @param class-string $class Class name.
     */
    public static function canInstantiateWithoutArguments(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            return false;
        }

        $constructor = $reflection->getConstructor();

        return !$constructor instanceof ReflectionMethod
            || ($constructor->isPublic() && $constructor->getNumberOfRequiredParameters() === 0);
    }
}
