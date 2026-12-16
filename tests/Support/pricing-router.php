<?php

use App\Services\Pricing\QuoteResponseParser;

if ($_SERVER['REQUEST_URI'] === '/oversized') {
    require __DIR__.'/../../vendor/autoload.php';

    // Omit Content-Length and keep the stream open past the client timeout.
    echo str_repeat(' ', QuoteResponseParser::MAX_BYTES + 1);
    flush();
    sleep(4);
} elseif ($_SERVER['REQUEST_URI'] === '/slow') {
    sleep(4);
    readfile(__DIR__.'/../../resources/fixtures/pricing/get-quotes-success.xml');
} else {
    return false;
}
