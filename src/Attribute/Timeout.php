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
 * @since 4.0.0
 * @link https://cakephp.org
 */
namespace Cake\Queue\Attribute;

use Attribute;

/**
 * Execution timeout attribute for a job class.
 *
 * A value of 0 or less disables the timeout for the job class,
 * including any worker `--job-timeout` fallback.
 */
#[Attribute(Attribute::TARGET_CLASS)]
readonly class Timeout
{
    /**
     * @param int $timeout Execution timeout in seconds for a job.
     */
    public function __construct(
        public int $timeout,
    ) {
    }
}
