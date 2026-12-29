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
 * Whether a timeout is terminal for this message.
 * Read by `Message::getRejectOnTimeout()`; travels with the message body.
 */
final class RejectOnTimeoutStamp implements StampInterface
{
    /**
     * Create a stamp carrying the reject-on-timeout decision for a message.
     *
     * @param bool $rejectOnTimeout Whether a timeout rejects instead of requeueing.
     */
    public function __construct(
        private readonly bool $rejectOnTimeout = true,
    ) {
    }

    /**
     * Whether a timeout is terminal for this message.
     *
     * @return bool
     */
    public function isRejectOnTimeout(): bool
    {
        return $this->rejectOnTimeout;
    }

    /**
     * @inheritDoc
     */
    public function toArray(): array
    {
        return [
            'type' => 'RejectOnTimeoutStamp',
            'v' => 1,
            'rejectOnTimeout' => $this->rejectOnTimeout,
        ];
    }

    /**
     * @inheritDoc
     */
    public static function fromArray(array $data): static
    {
        $rejectOnTimeout = $data['rejectOnTimeout'] ?? null;
        if (!is_bool($rejectOnTimeout)) {
            throw new InvalidArgumentException('RejectOnTimeoutStamp requires a boolean `rejectOnTimeout`.');
        }

        return new self($rejectOnTimeout);
    }
}
