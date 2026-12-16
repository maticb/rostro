<?php

use App\Services\Trades\TradeEventProcessor;

$app = require __DIR__.'/start-worker.php';

$processor = $app->make(TradeEventProcessor::class);
foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $event) {
    $result = $processor->process((string) $event['login'], json_encode($event, JSON_THROW_ON_ERROR));
    echo $result->name.PHP_EOL;
}
