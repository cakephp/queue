<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\BusProcessor;
use Cake\Queue\Consumption\LimitConsumedMessagesExtension;
use Cake\Queue\QueueManager;
use Enqueue\Consumption\ChainExtension;
use Psr\Log\NullLogger;

$url = (string)($argv[1] ?? '');

QueueManager::setConfig('default', [
    'url' => $url,
    'receiveTimeout' => 5000,
]);

$client = QueueManager::engine('default');
$bus = BusFactory::consumeBus('default');
$processor = new BusProcessor($bus, null, 'default', BusFactory::stampTypes('default'), new NullLogger());
$client->bindTopic('default', $processor, 'timeout-kill-worker');

$extension = new ChainExtension([
    new LimitConsumedMessagesExtension(1),
    BusFactory::consumeExtensions('default', new NullLogger(), null, null, null, null, true),
]);

$client->consume($extension);

echo "consume returned\n";
