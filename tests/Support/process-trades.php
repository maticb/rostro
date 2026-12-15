<?php

use App\Services\Trades\TradeEventProcessor;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::scalar('SELECT current_database()') !== 'rostro_testing') {
    throw new RuntimeException('Expected the dedicated test database');
}

DB::select("SELECT set_config('search_path', ?, false)", [$argv[1]]);
echo DB::scalar('SELECT pg_backend_pid()').PHP_EOL;
flush();

$processor = $app->make(TradeEventProcessor::class);
foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $event) {
    $result = $processor->process((string) $event['login'], json_encode($event, JSON_THROW_ON_ERROR));
    echo $result->name.PHP_EOL;
}
