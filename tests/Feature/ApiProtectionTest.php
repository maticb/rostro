<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;

class ApiProtectionTest extends TradingTestCase
{
    private function authenticate(TradingAccount $account): void
    {
        Auth::forgetGuards();
        $this->withToken($account->user->createToken('test')->plainTextToken);
    }

    public function test_api_root_errors_are_sanitised_and_patch_preserves_allowed_methods(): void
    {
        config(['app.debug' => true]);
        $this->get('/api')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->getJson('/api/')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->patch('/api/login')->assertStatus(405)->assertHeader('Allow', 'POST')
            ->assertExactJson(['message' => 'Method Not Allowed']);
        $this->patch("/api/accounts/{$this->primary->id}/positions")->assertStatus(405)
            ->assertHeader('Allow', 'GET, HEAD')->assertExactJson(['message' => 'Method Not Allowed']);
    }

    public function test_api_headers_are_present_on_success_and_errors_without_trusting_an_incoming_id(): void
    {
        $url = "/api/accounts/{$this->primary->id}";
        $supplied = (string) Str::uuid();
        $this->withHeader('X-Request-ID', $supplied);
        $responses = [
            $this->get($url)->assertUnauthorized(),
            $this->get('/api/unknown')->assertNotFound(),
            $this->get('/api/login')->assertStatus(405)->assertHeader('Allow', 'POST'),
            $this->postJson('/api/login', [])->assertUnprocessable(),
            $this->postJson('/api/login', ['email' => 'alice@example.test', 'password' => 'password'])->assertOk(),
        ];
        $this->authenticate($this->primary);
        $responses[] = $this->get($url)->assertOk();
        $responses[] = $this->get($url.'/positions')->assertOk();
        $responses[] = $this->get($url.'/summary')->assertUnprocessable();
        $ids = [$supplied];
        foreach ($responses as $response) {
            $response->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
            $this->assertTrue($response->headers->hasCacheControlDirective('private'));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $id = $response->headers->get('X-Request-ID');
            $this->assertTrue(Str::isUuid($id));
            $this->assertNotContains($id, $ids);
            $ids[] = $id;
        }
        $this->get('/up')->assertOk()->assertHeaderMissing('X-Request-ID')->assertHeaderMissing('X-RateLimit-Limit');
    }

    public function test_login_limit_counts_invalid_requests_by_source_ip_and_resets_at_the_minute(): void
    {
        $this->travelTo(now()->startOfMinute()->addSeconds(13));
        for ($i = 0; $i < 12; $i++) {
            $this->withHeader('X-Forwarded-For', '192.0.2.'.($i + 1))
                ->post('/api/login', ['email' => "test$i@example.test"])->assertUnprocessable();
        }
        $credentials = ['email' => 'alice@example.test', 'password' => 'password'];
        $this->post('/api/login', $credentials)->assertTooManyRequests()
            ->assertExactJson(['message' => 'Too Many Requests'])->assertHeader('Retry-After', '47')
            ->assertHeader('X-RateLimit-Limit', '12')->assertHeader('X-RateLimit-Remaining', '0')
            ->assertHeader('X-RateLimit-Reset', (string) now()->addSeconds(47)->timestamp)
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Request-ID');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40'])->postJson('/api/login', $credentials)
            ->assertOk()->assertHeader('X-RateLimit-Remaining', '11');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->travel(47)->seconds();
        $this->postJson('/api/login', $credentials)->assertOk()->assertHeader('X-RateLimit-Remaining', '11');
    }

    public function test_summary_budget_is_shared_by_tokens_and_accounts_but_separate_from_reads_and_other_users(): void
    {
        $this->freezeTime();
        $this->authenticate($this->primary);
        $url = "/api/accounts/{$this->primary->id}";
        $query = '/summary?from=2025-11-01&to=2025-11-30';
        $other = TradingAccount::where('login', 5012346)->sole();
        $bob = TradingAccount::where('login', 5012347)->sole();
        for ($i = 0; $i < 30; $i++) {
            $this->get($url.$query)->assertOk()->assertHeader('X-RateLimit-Remaining', (string) (29 - $i));
        }

        $this->authenticate($other);
        DB::enableQueryLog();
        $limited = $this->get("/api/accounts/{$other->id}".$query)->assertTooManyRequests()
            ->assertExactJson(['message' => 'Too Many Requests'])->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', '30')->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertTrue($limited->headers->hasCacheControlDirective('no-store'));
        $this->assertStringNotContainsString('from "positions"', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
        $this->get($url)->assertOk()->assertHeader('X-RateLimit-Remaining', '119');
        $this->get($url.'/positions')->assertOk()->assertHeader('X-RateLimit-Remaining', '118');
        $this->authenticate($bob);
        $this->get("/api/accounts/{$bob->id}".$query)->assertOk()->assertHeader('X-RateLimit-Remaining', '29');
        $this->get($url.$query)->assertNotFound();
    }

    public function test_read_budget_is_shared_across_routes_and_cleanup_only_removes_stale_buckets(): void
    {
        $this->freezeTime();
        $this->authenticate($this->primary);
        $url = "/api/accounts/{$this->primary->id}";
        DB::table('api_rate_limits')->insert([
            ['bucket' => 'stale', 'resets_at' => now()->subDays(2)->timestamp, 'hits' => 1],
            ['bucket' => 'recent', 'resets_at' => now()->subMinute()->timestamp, 'hits' => 1],
        ]);
        Lottery::alwaysWin(fn () => $this->get($url)->assertOk());
        $this->assertDatabaseMissing('api_rate_limits', ['bucket' => 'stale']);
        $this->assertDatabaseHas('api_rate_limits', ['bucket' => 'recent']);
        $row = DB::table('api_rate_limits')->where('bucket', '!=', 'recent')->sole();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $row->bucket);
        DB::table('api_rate_limits')->where('bucket', $row->bucket)->update(['hits' => 119]);
        $this->get($url.'/positions')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
        $this->get($url)->assertTooManyRequests()->assertHeader('X-RateLimit-Limit', '120');
        $this->get($url.'/positions?include_quotes=1')->assertTooManyRequests();
        $this->assertDatabaseHas('api_rate_limits', ['bucket' => $row->bucket, 'hits' => 120]);
    }

    public function test_failed_optional_cleanup_keeps_the_admitted_request_and_its_quota_charge(): void
    {
        $this->freezeTime();
        $this->authenticate($this->primary);
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION pg_temp.block_cleanup() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'private cleanup error';
            END;
            $$;
            CREATE TRIGGER block_cleanup BEFORE DELETE ON api_rate_limits
                FOR EACH STATEMENT EXECUTE FUNCTION pg_temp.block_cleanup();
            SQL);

        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$warnings) {
            if ($entry->message === 'api.rate_limit_cleanup_failed') {
                $warnings[] = $entry->context;
            }
        });
        $url = "/api/accounts/{$this->primary->id}";
        Lottery::alwaysWin();
        try {
            $response = $this->get($url);
        } finally {
            Lottery::determineResultNormally();
        }
        $response->assertOk()->assertHeader('X-RateLimit-Remaining', '119');
        $this->assertSame([['request_id' => $response->headers->get('X-Request-ID')]], $warnings);
        $this->get($url)->assertOk()->assertHeader('X-RateLimit-Remaining', '118');
    }

    public function test_summary_log_matches_the_request_and_contains_only_aggregate_metadata(): void
    {
        $this->authenticate($this->primary);
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logs) {
            if ($entry->message === 'api.summary') {
                $logs[] = $entry->context;
            }
        });
        $response = $this->get("/api/accounts/{$this->primary->id}/summary?from=2024-02-28&to=2024-03-01&note=private")
            ->assertOk()->assertExactJson(['data' => []]);
        $this->assertCount(1, $logs);
        $this->assertSame([
            'request_id' => $response->headers->get('X-Request-ID'),
            'days' => 3,
            'groups' => 0,
            'duration_ms' => $logs[0]['duration_ms'],
        ], $logs[0]);
        $this->assertGreaterThanOrEqual(0, $logs[0]['duration_ms']);
    }
}
