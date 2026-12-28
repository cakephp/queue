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
namespace Cake\Queue\Bus\Stamp;

use Cake\Queue\Bus\StampInterface;
use InvalidArgumentException;

/**
 * Per-message execution timeout in seconds.
 * Read by `Message::getTimeout()`; travels with the message body.
 */
final class TimeoutStamp implements StampInterface
{
    /**
     * Create a stamp carrying the per-message execution timeout.
     *
     * @param int $seconds Timeout in seconds, including any single attempt.
     */
    public function __construct(
        private readonly int $seconds,
    ) {
        if ($seconds < 1) {
            throw new InvalidArgumentException('TimeoutStamp requires a positive integer `seconds`.');
        }
    }

    /**
     * Get the timeout in seconds.
     *
     * @return int
     */
    public function getTimeout(): int
    {
        return $this->seconds;
    }

    /**
     * @inheritDoc
     */
    public function toArray(): array
    {
        return [
            'type' => 'TimeoutStamp',
            'v' => 1,
            'seconds' => $this->seconds,
        ];
    }

    /**
     * @inheritDoc
     */
    public static function fromArray(array $data): static
    {
        $seconds = $data['seconds'] ?? null;
        if (!is_int($seconds) || $seconds < 1) {
            throw new InvalidArgumentException('TimeoutStamp requires a positive integer `seconds`.');
        }

        return new self($seconds);
    }
}
