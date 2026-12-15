<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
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
        //
    }
}
