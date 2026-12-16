<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;

$app = require __DIR__.'/start-worker.php';
[$timestamp] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
Date::setTestNow(Date::createFromTimestamp($timestamp));
$request = Request::create('/api/login', 'POST', ['email' => 'alice@example.test', 'password' => 'password']);
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode().PHP_EOL;
echo $response->headers->get('X-RateLimit-Remaining').PHP_EOL;
echo $response->headers->get('Retry-After', '-').PHP_EOL;
$kernel->terminate($request, $response);
