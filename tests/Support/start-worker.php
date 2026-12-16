<?php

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

return $app;
