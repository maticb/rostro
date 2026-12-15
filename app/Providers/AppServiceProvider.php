<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RdKafka\Conf;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Conf::class, function (): Conf {
            $config = new Conf;
            $config->set('bootstrap.servers', config('kafka.brokers'));

            return $config;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Keep oversized token IDs out of PostgreSQL's bigint lookup.
        Sanctum::getAccessTokenFromRequestUsing(function (Request $request): ?string {
            $token = $request->bearerToken();
            if ($token && str_contains($token, '|')) {
                [$id, $secret] = explode('|', $token, 2);
                if (! ctype_digit($id) || ! filter_var($id, FILTER_VALIDATE_INT) || $secret === '') {
                    return null;
                }
            }

            return $token;
        });
    }
}
