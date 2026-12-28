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
 * Per-message attempt budget carried in `metadata.stamps`.
 * Read by `Message::getMaxAttempts()`; travels with the message body.
 */
final class MaxAttemptsStamp implements StampInterface
{
    /**
     * @param int $maxAttempts Total attempts for the message, including the first.
     */
    public function __construct(
        private readonly int $maxAttempts,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('MaxAttemptsStamp requires a positive integer `maxAttempts`.');
        }
    }

    /**
     * Get the total attempts allowed for the message.
     *
     * @return int
     */
    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    /**
     * @inheritDoc
     */
    public function toArray(): array
    {
        return [
            'type' => 'MaxAttemptsStamp',
            'v' => 1,
            'maxAttempts' => $this->maxAttempts,
        ];
    }

    /**
     * @inheritDoc
     */
    public static function fromArray(array $data): static
    {
        $maxAttempts = $data['maxAttempts'] ?? null;
        if (!is_int($maxAttempts) || $maxAttempts < 1) {
            throw new InvalidArgumentException('MaxAttemptsStamp requires a positive integer `maxAttempts`.');
        }

        return new self($maxAttempts);
    }
}
