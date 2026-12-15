<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RdKafka\Conf;
use RdKafka\Producer;
use Tests\TestCase;

class InfrastructureTest extends TestCase
{
    public function test_laravel_serves_the_welcome_and_health_pages(): void
    {
        $this->get('/')->assertOk();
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
