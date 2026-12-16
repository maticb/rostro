<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RdKafka\Conf;
use RdKafka\Producer;
use Tests\TestCase;

class InfrastructureTest extends TestCase
{
    public function test_portal_uses_the_local_build_even_with_a_vite_hot_marker(): void
    {
        $public = sys_get_temp_dir().'/portal-'.bin2hex(random_bytes(8));
        mkdir($public, 0700);
        $build = public_path('build');
        try {
            symlink($build, "$public/build");
            file_put_contents("$public/hot", 'http://localhost:5173');
            $this->app->usePublicPath($public);

            $response = $this->get('/')->assertOk()->assertDontSee('localhost:5173')
                ->assertSee('/build/assets/app-')->assertDontSee('@vite/client');
            $this->assertStringNotContainsString('5173', $response->headers->get('Content-Security-Policy'));
        } finally {
            unlink("$public/hot");
            unlink("$public/build");
            rmdir($public);
        }
    }

    public function test_laravel_serves_the_portal_and_health_pages(): void
    {
        $this->get('/')->assertOk()->assertSee('<trade-positions>', false)
            ->assertSee('alice@example.test')->assertDontSee(config('broadcasting.connections.reverb.secret'))
            ->assertHeader('Content-Security-Policy');
        config(['app.env' => 'production']);
        $this->get('/')->assertOk()->assertDontSee('alice@example.test')->assertDontSee('value="password"', false);
        $this->get('/up')->assertOk();
    }

    public function test_postgres_uses_the_test_database_and_returns_exact_decimals(): void
    {
        $this->assertSame('rostro_testing', DB::scalar('SELECT current_database()'));

        $total = DB::scalar('SELECT CAST(? AS NUMERIC(24, 8)) + 0.00000001', ['123456789012345.12345678']);

        $this->assertSame('123456789012345.12345679', $total);
    }

    public function test_redis_preserves_a_price_string(): void
    {
        $cache = Cache::store('redis');
        $key = 'test:quote:'.bin2hex(random_bytes(8));

        try {
            $cache->put($key, '1.08430', 5);
            $this->assertSame('1.08430', $cache->get($key));
        } finally {
            $cache->forget($key);
        }
    }

    public function test_kafka_has_the_trade_and_dead_letter_topics(): void
    {
        $producer = new Producer(app(Conf::class));
        $metadata = $producer->getMetadata(true, null, 5000);

        $this->assertNotEmpty($metadata->getBrokers());
        $partitions = [];
        foreach ($metadata->getTopics() as $topic) {
            $partitions[$topic->getTopic()] = count($topic->getPartitions());
        }
        $this->assertGreaterThanOrEqual(2, $partitions['mt5.trade-events'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $partitions['mt5.trade-events.dlq'] ?? 0);
    }
}
