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
 * @since         4.0.0
 * @license       https://opensource.org/licenses/MIT MIT License
 */
namespace Cake\Queue\Attribute;

use ReflectionClass;
use ReflectionProperty;

/**
 * Resolves additive job defaults declared via attributes.
 *
 * Resolution order everywhere: explicit value > nearest declaration in the
 * class hierarchy > global default. At the same hierarchy level an attribute
 * wins over a static property.
 */
class JobAttributeReader
{
    /**
     * Cached attribute instances per job class.
     *
     * @var array<string, array<string, object|null>>
     */
    protected static array $cache = [];

    /**
     * Cached max attempts per job class.
     *
     * @var array<string, int|null>
     */
    protected static array $maxAttemptsCache = [];

    /**
     * Cached uniqueness per job class.
     *
     * @var array<string, bool>
     */
    protected static array $isUniqueCache = [];

    /**
     * Cached timeout per job class.
     *
     * @var array<string, int|null>
     */
    protected static array $timeoutCache = [];

    /**
     * Cached reject-on-timeout per job class.
     *
     * @var array<string, bool>
     */
    protected static array $rejectOnTimeoutCache = [];

    /**
     * Get attribute instance from class hierarchy, if present.
     *
     * Child class attributes win over parent class attributes.
     *
     * @param class-string|object $target Job class name or instance.
     * @param class-string $attribute Attribute class name.
     */
    public static function get(string|object $target, string $attribute): ?object
    {
        $class = is_object($target) ? $target::class : $target;

        if (array_key_exists($attribute, static::$cache[$class] ?? [])) {
            return static::$cache[$class][$attribute];
        }

        $resolved = null;
        foreach (static::hierarchy($class) as $candidate) {
            $reflection = new ReflectionClass($candidate);
            $attributes = $reflection->getAttributes($attribute);
            if ($attributes !== []) {
                $resolved = $attributes[0]->newInstance();
            }
        }

        static::$cache[$class][$attribute] = $resolved;

        return $resolved;
    }

    /**
     * Get configured queue name for a job, if declared.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getQueue(string|object $target): ?string
    {
        $attribute = static::get($target, Queue::class);

        return $attribute instanceof Queue ? $attribute->queue : null;
    }

    /**
     * Get configured config name for a job, if declared.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getConfig(string|object $target): ?string
    {
        $attribute = static::get($target, Config::class);

        return $attribute instanceof Config ? $attribute->config : null;
    }

    /**
     * Get configured delay for a job, if declared.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getDelay(string|object $target): ?int
    {
        $attribute = static::get($target, Delay::class);

        return $attribute instanceof Delay ? $attribute->delay : null;
    }

    /**
     * Get configured expiry for a job, if declared.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getExpires(string|object $target): ?int
    {
        $attribute = static::get($target, Expires::class);

        return $attribute instanceof Expires ? $attribute->expires : null;
    }

    /**
     * Get configured priority for a job, if declared.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getPriority(string|object $target): ?string
    {
        $attribute = static::get($target, Priority::class);

        return $attribute instanceof Priority ? $attribute->priority : null;
    }

    /**
     * Get configured max attempts for a job.
     *
     * The nearest declaration in the class hierarchy wins. At the same level
     * an attribute wins over a static property. Both remain supported.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getMaxAttempts(string|object $target): ?int
    {
        $class = is_object($target) ? $target::class : $target;
        if (array_key_exists($class, static::$maxAttemptsCache)) {
            return static::$maxAttemptsCache[$class];
        }

        $resolved = null;
        foreach (array_reverse(static::hierarchy($class)) as $level) {
            $attribute = static::attributeAtLevel($level, MaxAttempts::class);
            if ($attribute instanceof MaxAttempts) {
                $resolved = $attribute->maxAttempts;
                break;
            }

            [$declared, $value] = static::staticPropertyAtLevel($level, 'maxAttempts');
            if ($declared) {
                $resolved = is_int($value) ? $value : null;
                break;
            }
        }

        static::$maxAttemptsCache[$class] = $resolved;

        return $resolved;
    }

    /**
     * Check if a job should be treated as unique.
     *
     * The nearest declaration in the class hierarchy wins. At the same level
     * an attribute wins over a static property. Both remain supported.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function isUnique(string|object $target): bool
    {
        $class = is_object($target) ? $target::class : $target;
        if (array_key_exists($class, static::$isUniqueCache)) {
            return static::$isUniqueCache[$class];
        }

        $resolved = false;
        foreach (array_reverse(static::hierarchy($class)) as $level) {
            $attribute = static::attributeAtLevel($level, ShouldBeUnique::class);
            if ($attribute instanceof ShouldBeUnique) {
                $resolved = $attribute->shouldBeUnique;
                break;
            }

            [$declared, $value] = static::staticPropertyAtLevel($level, 'shouldBeUnique');
            if ($declared) {
                $resolved = !empty($value);
                break;
            }
        }

        static::$isUniqueCache[$class] = $resolved;

        return $resolved;
    }

    /**
     * Get configured timeout for a job.
     *
     * The nearest declaration in the class hierarchy wins. At the same level
     * an attribute wins over a static property. Both remain supported.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function getTimeout(string|object $target): ?int
    {
        $class = is_object($target) ? $target::class : $target;
        if (array_key_exists($class, static::$timeoutCache)) {
            return static::$timeoutCache[$class];
        }

        $resolved = null;
        foreach (array_reverse(static::hierarchy($class)) as $level) {
            $attribute = static::attributeAtLevel($level, Timeout::class);
            if ($attribute instanceof Timeout) {
                $resolved = $attribute->timeout;
                break;
            }

            [$declared, $value] = static::staticPropertyAtLevel($level, 'timeout');
            if ($declared) {
                $resolved = is_int($value) ? $value : null;
                break;
            }
        }

        static::$timeoutCache[$class] = $resolved;

        return $resolved;
    }

    /**
     * Check if an expired timeout should reject the message instead of requeueing it.
     *
     * The nearest declaration in the class hierarchy wins. At the same level
     * an attribute wins over a static property. Both remain supported.
     *
     * @param class-string|object $target Job class name or instance.
     */
    public static function isRejectOnTimeout(string|object $target): bool
    {
        $class = is_object($target) ? $target::class : $target;
        if (array_key_exists($class, static::$rejectOnTimeoutCache)) {
            return static::$rejectOnTimeoutCache[$class];
        }

        $resolved = false;
        foreach (array_reverse(static::hierarchy($class)) as $level) {
            $attribute = static::attributeAtLevel($level, RejectOnTimeout::class);
            if ($attribute instanceof RejectOnTimeout) {
                $resolved = $attribute->rejectOnTimeout;
                break;
            }

            [$declared, $value] = static::staticPropertyAtLevel($level, 'rejectOnTimeout');
            if ($declared) {
                $resolved = !empty($value);
                break;
            }
        }

        static::$rejectOnTimeoutCache[$class] = $resolved;

        return $resolved;
    }

    /**
     * Clear the attribute instance cache.
     *
     * Useful for testing or when classes are reloaded.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        static::$cache = [];
        static::$maxAttemptsCache = [];
        static::$isUniqueCache = [];
        static::$timeoutCache = [];
        static::$rejectOnTimeoutCache = [];
    }

    /**
     * Get an attribute instance declared on exactly one hierarchy level.
     *
     * @param class-string $level Hierarchy level to inspect.
     * @param class-string $attribute Attribute class name.
     * @return object|null Attribute instance or null when not declared at this level.
     */
    protected static function attributeAtLevel(string $level, string $attribute): ?object
    {
        $attributes = (new ReflectionClass($level))->getAttributes($attribute);
        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }

    /**
     * Read a static property declared on exactly one hierarchy level.
     *
     * @param class-string $level Hierarchy level to inspect.
     * @param string $property Static property name.
     * @return array{bool, mixed} Whether the property is declared at this level, and its value.
     */
    protected static function staticPropertyAtLevel(string $level, string $property): array
    {
        if (!property_exists($level, $property)) {
            return [false, null];
        }

        $reflection = new ReflectionProperty($level, $property);
        if (!$reflection->isStatic() || $reflection->getDeclaringClass()->getName() !== $level) {
            return [false, null];
        }

        return [true, $reflection->getValue()];
    }

    /**
     * Parent-to-child class hierarchy, including the class itself.
     *
     * @param class-string $class Job class name.
     * @return list<class-string>
     */
    protected static function hierarchy(string $class): array
    {
        if (!class_exists($class)) {
            return [];
        }

        $parents = class_parents($class);
        if ($parents === false) {
            return [$class];
        }

        $hierarchy = array_reverse(array_values($parents));
        $hierarchy[] = $class;

        return $hierarchy;
    }
}
