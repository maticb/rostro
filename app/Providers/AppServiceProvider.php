<?php

namespace App\Providers;

use App\Services\Pricing\CachedPricingClient;
use App\Services\Pricing\PricingClient;
use App\Services\Pricing\SoapPricingClient;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PricingClient::class, CachedPricingClient::class);
        $this->app->when(CachedPricingClient::class)
            ->needs(PricingClient::class)
            ->give(SoapPricingClient::class);

        $this->app->bind(Conf::class, function (): Conf {
            $config = new Conf;
            $config->set('bootstrap.servers', config('kafka.brokers'));

            return $config;
        });

        $this->app->bind(KafkaConsumer::class, function () {
            $config = $this->app->make(Conf::class);
            $config->set('group.id', config('kafka.group'));
            $config->set('client.id', 'trade-consumer-'.gethostname());
            $config->set('auto.offset.reset', 'earliest');
            $config->set('enable.auto.commit', 'false');
            $config->set('enable.auto.offset.store', 'false');
            $config->set('allow.auto.create.topics', 'false');

            return new KafkaConsumer($config);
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
