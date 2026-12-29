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

#[Attribute(Attribute::TARGET_CLASS)]
readonly class RejectOnTimeout
{
    /**
     * @param bool $rejectOnTimeout Whether an expired timeout rejects the message instead of requeueing it.
     */
    public function __construct(
        public bool $rejectOnTimeout = true,
    ) {
    }
}
