<?php

use App\Services\Pricing\PricingClient;
use App\Services\Pricing\PricingException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $id, $fixture] = $argv;
if (! $app->environment('testing') || ! preg_match('/\A[a-f0-9]{16}\z/', $id)
    || ! in_array($fixture, ['success', 'fault'], true)) {
    throw new RuntimeException('Expected an isolated pricing test');
}

config(['pricing.endpoint' => "https://$id.example.test/soap"]);
$redis = Redis::connection('pricing');
$redis->setEventDispatcher(app('events'));
$redis->listen(function (CommandExecuted $command) {
    static $ready = false;
    if (! $ready && $command->command === 'eval') {
        $ready = true;
        echo 'reserved'.PHP_EOL;
        flush();
    }
});

$fetched = [];
Http::preventStrayRequests();
Http::fake(function (Request $request) use ($redis, $id, $fixture, &$fetched) {
    preg_match_all('~<px:Symbol>([^<]+)</px:Symbol>~', $request->body(), $matches);
    array_push($fetched, ...$matches[1]);
    $deadline = hrtime(true) + 10_000_000_000;
    while ($redis->get('test:pricing:'.$id) !== 'go') {
        if (hrtime(true) > $deadline) {
            throw new RuntimeException('Test did not release the SOAP response');
        }
        usleep(10_000);
    }

    return Http::response(file_get_contents(resource_path("fixtures/pricing/get-quotes-$fixture.xml")), $fixture === 'fault' ? 500 : 200);
});

$error = null;
try {
    $quotes = $app->make(PricingClient::class)->getQuotes(array_slice($argv, 3));
} catch (PricingException $failure) {
    $error = $failure->reason->name;
    $quotes = $failure->available;
}
echo json_encode(compact('fetched', 'error', 'quotes'), JSON_THROW_ON_ERROR).PHP_EOL;
