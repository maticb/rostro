<?php

namespace App\Support;

final class DemoEnvironment
{
    private const array ALLOWED = ['local', 'testing'];

    public static function enabled(): bool
    {
        // Artisan's --env can override the runtime without changing the configured services.
        return in_array(config('app.env'), self::ALLOWED, true) && app()->environment(self::ALLOWED);
    }
}
