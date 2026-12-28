<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Cake\Queue\Consumption\TimeoutExtension;

$extension = new TimeoutExtension(1, true);
$extension->handleTimeout(14);

echo "survived\n";
