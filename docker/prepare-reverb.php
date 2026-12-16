<?php

use Dotenv\Dotenv;
use Illuminate\Support\Env;

require __DIR__.'/../vendor/autoload.php';

// Use the same parsed value as Laravel. A CR, quotes or a comment can follow an empty assignment.
$name = 'REVERB_APP_SECRET';
$repository = Env::getRepository();
$external = $repository->has($name);
$dotenv = Dotenv::create($repository, getcwd());
$dotenv->load();
$secret = Env::get($name);

if (is_string($secret) && trim($secret) !== '') {
    return;
}

if ($external) {
    throw new RuntimeException('The process environment overrides REVERB_APP_SECRET with an invalid value.');
}

$generated = bin2hex(random_bytes(32));
Env::writeVariable($name, $generated, '.env', overwrite: true);
$dotenv->load();
if (Env::get($name) !== $generated) {
    throw new RuntimeException('Could not persist REVERB_APP_SECRET in .env.');
}
