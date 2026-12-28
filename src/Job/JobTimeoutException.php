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
namespace Cake\Queue\Job;

use RuntimeException;

/**
 * Thrown into a running job when its execution timeout expires.
 */
class JobTimeoutException extends RuntimeException
{
    /**
     * Create the exception thrown when a job exceeds its timeout.
     *
     * @param int $timeout Timeout in seconds that was exceeded.
     */
    public function __construct(
        protected readonly int $timeout = 0,
    ) {
        parent::__construct(sprintf('Job timed out after %d seconds.', $timeout));
    }

    /**
     * Get the timeout in seconds that was exceeded.
     *
     * @return int
     */
    public function getTimeout(): int
    {
        return $this->timeout;
    }
}
