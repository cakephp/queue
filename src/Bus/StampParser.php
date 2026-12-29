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
namespace Cake\Queue\Bus;

use Cake\Queue\Bus\Stamp\HandledStamp;
use Cake\Queue\Bus\Stamp\JobMessageStamp;
use Cake\Queue\Bus\Stamp\MaxAttemptsStamp;
use Cake\Queue\Bus\Stamp\ReceivedStamp;
use Cake\Queue\Bus\Stamp\RejectOnTimeoutStamp;
use Cake\Queue\Bus\Stamp\SentStamp;
use Cake\Queue\Bus\Stamp\SkippedAsDuplicateStamp;
use Cake\Queue\Bus\Stamp\TimeoutStamp;
use InvalidArgumentException;
use Throwable;

/**
 * Stamp type registry and tolerant wire-row parsing.
 *
 * @internal
 */
final class StampParser
{
    /**
     * Core stamp types, keyed by their wire `type` string.
     *
     * @return array<string, class-string<\Cake\Queue\Bus\StampInterface>>
     */
    public static function coreTypes(): array
    {
        return [
            'ReceivedStamp' => ReceivedStamp::class,
            'HandledStamp' => HandledStamp::class,
            'JobMessageStamp' => JobMessageStamp::class,
            'SentStamp' => SentStamp::class,
            'SkippedAsDuplicateStamp' => SkippedAsDuplicateStamp::class,
            'MaxAttemptsStamp' => MaxAttemptsStamp::class,
            'TimeoutStamp' => TimeoutStamp::class,
            'RejectOnTimeoutStamp' => RejectOnTimeoutStamp::class,
        ];
    }

    /**
     * Merge app-defined stamp types over the core map. Idempotent.
     *
     * @param array<string, class-string<\Cake\Queue\Bus\StampInterface>> $customTypes Short type to stamp class map.
     * @return array<string, class-string<\Cake\Queue\Bus\StampInterface>>
     * @throws \InvalidArgumentException When a key is not a string, a class does not exist,
     *   does not implement `StampInterface`, or collides with a core type.
     */
    public static function resolveTypes(array $customTypes): array
    {
        $coreTypes = self::coreTypes();
        foreach ($customTypes as $type => $class) {
            if (!is_string($type) || $type === '' || !is_string($class) || !class_exists($class)) {
                throw new InvalidArgumentException(sprintf(
                    'Stamp type `%s` must map to an existing class-string, `%s` given.',
                    is_string($type) ? $type : get_debug_type($type),
                    is_string($class) ? $class : get_debug_type($class),
                ));
            }

            $coreClass = $coreTypes[$type] ?? null;
            if ($coreClass !== $class && is_subclass_of($class, NonSendableStampInterface::class, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Stamp type `%s` must not map to in-memory `%s`: it never leaves the process.',
                    $type,
                    $class,
                ));
            }

            if (!is_subclass_of($class, StampInterface::class, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Stamp type `%s` must implement `%s`, `%s` given.',
                    $type,
                    StampInterface::class,
                    $class,
                ));
            }

            if (array_key_exists($type, $coreTypes) && $coreTypes[$type] !== $class) {
                throw new InvalidArgumentException(sprintf(
                    'Stamp type `%s` collides with a core stamp type.',
                    $type,
                ));
            }
        }

        return [...$coreTypes, ...$customTypes];
    }

    /**
     * Parse serialized stamp rows. Unknown types and corrupt rows are skipped.
     *
     * @param mixed $rows Serialized stamp rows.
     * @param array<string, class-string<\Cake\Queue\Bus\StampInterface>> $types Resolved type map.
     * @return list<\Cake\Queue\Bus\StampInterface>
     */
    public static function parseRows(mixed $rows, array $types): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $stamps = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $stamp = self::parseRow($row, $types);
            if ($stamp instanceof StampInterface) {
                $stamps[] = $stamp;
            }
        }

        return $stamps;
    }

    /**
     * Parse the last stamp of the given class from a decoded transport body.
     *
     * @param array<string, mixed> $body Decoded transport body.
     * @param class-string $stampClass Stamp class to look up.
     * @param array<string, class-string<\Cake\Queue\Bus\StampInterface>> $stampTypes App-defined stamp types.
     */
    public static function lastFromBody(array $body, string $stampClass, array $stampTypes = []): ?StampInterface
    {
        $metadata = $body['metadata'] ?? [];
        if (!is_array($metadata)) {
            return null;
        }

        $types = self::resolveTypes($stampTypes);
        $last = null;
        foreach (self::parseRows($metadata['stamps'] ?? [], $types) as $stamp) {
            if ($stamp instanceof $stampClass) {
                $last = $stamp;
            }
        }

        return $last;
    }

    /**
     * Rebuild one stamp from a serialized row, or `null` when it must be skipped.
     *
     * @param array<string, mixed> $row Serialized stamp row.
     * @param array<string, class-string<\Cake\Queue\Bus\StampInterface>> $types Type map.
     */
    private static function parseRow(array $row, array $types): ?StampInterface
    {
        $type = $row['type'] ?? null;
        if (!is_string($type)) {
            return null;
        }

        $class = $types[$type] ?? null;
        if ($class === null || is_subclass_of($class, NonSendableStampInterface::class, true)) {
            return null;
        }

        try {
            return $class::fromArray($row);
        } catch (Throwable) {
            return null;
        }
    }
}
