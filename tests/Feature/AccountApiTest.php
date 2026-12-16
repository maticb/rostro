<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Mockery;

class AccountApiTest extends TradingTestCase
{
    private function login(string $email = 'alice@example.test'): array
    {
        $data = $this->post('/api/login', ['email' => $email, 'password' => 'password'])
            ->assertOk()->json('data');

        $this->assertSame(['token', 'accounts'], array_keys($data));
        $this->assertNotEmpty($data['token']);
        Auth::forgetGuards();
        $this->withToken($data['token']);

        return $data['accounts'];
    }

    public function test_login_and_exact_account_details(): void
    {
        $secondary = TradingAccount::where('login', 5012346)->firstOrFail();
        $this->assertSame([
            ['id' => $this->primary->id, 'login' => 5012345],
            ['id' => $secondary->id, 'login' => 5012346],
        ], $this->login());

        $this->primary->ledgerEntries()->create([
            'type' => 'balance.adjusted',
            'amount' => '-1234567890133456.12345678',
            'occurred_at' => now(),
        ]);
        $this->get("/api/accounts/{$this->primary->id}")->assertOk()->assertExactJson(['data' => [
            'id' => $this->primary->id, 'login' => 5012345, 'currency' => 'USD',
            'balance' => '-1234567890123456.12345678',
        ]]);
        $this->get("/api/accounts/{$secondary->id}")->assertOk()->assertJsonPath('data.currency', 'EUR');
        $this->get("/api/accounts/{$secondary->id}/positions")->assertExactJson(['data' => []]);
    }

    public function test_login_requires_body_credentials_and_rejects_query_credentials(): void
    {
        $body = ['email' => 'alice@example.test', 'password' => 'password'];
        $url = '/api/login';
        $query = '?'.http_build_query($body);

        $this->post($url.$query)->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
        $this->postJson($url.$query, $body)->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);

        foreach ($body as $field => $value) {
            $partial = $body;
            unset($partial[$field]);
            $withQuery = $url.'?'.http_build_query([$field => $value]);
            $this->postJson($url, $partial)->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->post($withQuery, $partial)->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->postJson($withQuery, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->postJson($url.'?password=private-marker', $body)
            ->assertUnprocessable()->assertDontSee('private-marker')->assertDontSee($body['email']);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->postJson($url.'?lang=en', $body)->assertOk()->assertJsonStructure(['data' => ['token', 'accounts']]);
        $this->post($url, $body)->assertOk()->assertJsonStructure(['data' => ['token', 'accounts']]);
        $this->assertDatabaseCount('personal_access_tokens', 2);
    }

    public function test_login_checks_a_hash_for_both_known_and_unknown_users(): void
    {
        $user = $this->primary->user;
        Hash::shouldReceive('check')->once()->with('incorrect', $user->password)->andReturn(false);
        // Even a successful dummy check must never authenticate a missing user.
        Hash::shouldReceive('check')->once()->with('incorrect', Mockery::on(
            fn (string $hash) => $hash !== $user->password && password_get_info($hash)['algoName'] === 'bcrypt'
        ))->andReturn(true);

        foreach ([$user->email, 'missing@example.test'] as $email) {
            $this->postJson('/api/login', ['email' => $email, 'password' => 'incorrect'])
                ->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
        }
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_invalid_login_and_tokens_without_accept_header(): void
    {
        $this->post('/api/login')->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
        foreach (['alice@example.test', 'missing@example.test'] as $email) {
            $this->post('/api/login', ['email' => $email, 'password' => 'incorrect'])
                ->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
        }
        $this->assertDatabaseCount('personal_access_tokens', 0);
        foreach (['', '/positions'] as $suffix) {
            $url = "/api/accounts/{$this->primary->id}".$suffix;
            $this->get($url)->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
            $this->get($url, ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
            $this->get($url, ['Authorization' => 'Bearer '.str_repeat('9', 40).'|invalid'])->assertUnauthorized();
        }
    }

    public function test_invalid_methods_retain_the_allowed_method_without_debug_details(): void
    {
        $this->get('/api/login')
            ->assertStatus(405)
            ->assertHeader('Allow', 'POST')
            ->assertExactJson(['message' => 'Method Not Allowed']);
    }

    public function test_bob_cannot_discover_alice_even_with_invalid_filters(): void
    {
        $bob = TradingAccount::where('login', 5012347)->firstOrFail();
        $this->assertSame([['id' => $bob->id, 'login' => 5012347]], $this->login('bob@example.test'));
        $expected = ['data' => [[
            'position_id' => 99887765, 'side' => 'sell', 'symbol' => 'EURUSD',
            'volume' => '0.75000000', 'open_price' => '1.08510000', 'profit' => '0.00000000',
            'opened_at' => '2026-11-30T09:30:00.000000Z', 'comment' => 'Bob demo entry',
        ]]];
        $this->get("/api/accounts/{$bob->id}/positions")->assertOk()->assertExactJson($expected);
        $this->get("/api/accounts/{$bob->id}/positions?symbol=EURUSD")->assertOk()->assertExactJson($expected);

        foreach ([$this->primary->id, PHP_INT_MAX, 'bogus', str_repeat('9', 40)] as $id) {
            foreach (['', '/positions', '/positions?symbol[]=x'] as $suffix) {
                $this->get("/api/accounts/{$id}".$suffix)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
            }
        }
    }

    public function test_open_positions_and_exact_symbol_filter(): void
    {
        $this->login();
        $bob = TradingAccount::where('login', 5012347)->firstOrFail();
        $this->get("/api/accounts/{$bob->id}/positions?symbol=EURUSD")->assertNotFound();

        $url = "/api/accounts/{$this->primary->id}/positions";
        $this->primary->positions()->create([
            'position_id' => 123, 'side' => 'sell', 'symbol' => 'EURUSD', 'volume' => '1',
            'opened_at' => '2026-01-01', 'closed_at' => '2026-01-02', 'open_price' => '1', 'close_price' => '1',
        ]);
        $this->get($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.symbol', 'XAUUSD');
        $this->get($url.'?symbol=EURUSD')->assertOk()->assertExactJson(['data' => [[
            'position_id' => 99887765, 'side' => 'buy', 'symbol' => 'EURUSD',
            'volume' => '1.50000000', 'open_price' => '1.08432000', 'profit' => '0.00000000',
            'opened_at' => '2026-11-30T09:15:02.123000Z', 'comment' => 'Entry <limit> & review',
        ]]]);
        $this->get($url.'?symbol=eurusd')->assertOk()->assertExactJson(['data' => []]);
        foreach (['=', '[]=x', '=%25', '='.str_repeat('X', 33)] as $invalid) {
            $this->get($url.'?symbol'.$invalid)->assertUnprocessable()->assertJsonValidationErrors('symbol');
        }
    }

    public function test_positions_only_use_query_parameters_for_symbol_and_cursor(): void
    {
        $this->login();
        $url = "/api/accounts/{$this->primary->id}/positions";
        $body = ['symbol' => 'XAUUSD', 'after' => '99887765'];

        $this->json('GET', $url.'?symbol=EURUSD&after=1', $body)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.symbol', 'EURUSD');
        $this->json('GET', $url, $body)->assertOk()->assertJsonCount(2, 'data');
        $this->json('GET', $url.'?symbol=%25&after=-1', $body)
            ->assertUnprocessable()->assertJsonValidationErrors(['symbol', 'after']);
    }

    public function test_positions_page_by_ticket_with_a_fixed_limit_owner_scope_and_symbol_filter(): void
    {
        $this->login();
        $url = "/api/accounts/{$this->primary->id}/positions";
        $rows = [];
        foreach (range(101, 1) as $ticket) {
            $rows[] = [
                'account_id' => $this->primary->id, 'position_id' => $ticket, 'symbol' => 'GBPUSD',
                'side' => 'sell', 'volume' => '0.25', 'open_price' => '1.28', 'opened_at' => now(),
                'comment' => str_repeat('é', 2048),
            ];
        }
        $this->primary->positions()->insert($rows);

        $first = $this->get($url.'?symbol=GBPUSD&per_page=1000')->assertOk()
            ->assertJsonCount(100, 'data')->assertJsonPath('next_after', '100')
            ->assertJsonPath('data.0.comment', str_repeat('é', 2048));
        $this->assertSame(range(1, 100), array_column($first->json('data'), 'position_id'));
        $this->get($url.'?symbol=GBPUSD&after='.$first->json('next_after'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.position_id', 101)
            ->assertJsonMissingPath('next_after');
        $this->get($url.'?after=100')->assertOk()->assertJsonCount(3, 'data');
        $bob = TradingAccount::where('login', 5012347)->firstOrFail();
        $this->get("/api/accounts/{$bob->id}/positions?after=100")->assertNotFound();

        foreach (['0', '-1', '1.5', '9223372036854775808', 'bad', ''] as $after) {
            $this->get($url.'?after='.$after)->assertUnprocessable()->assertJsonValidationErrors('after');
        }
        $this->get($url.'?after[]=1')->assertUnprocessable()->assertJsonValidationErrors('after');
    }

    public function test_oversized_legacy_comments_are_omitted_from_the_response_only(): void
    {
        $this->login();
        $legacy = str_repeat('é', 2049);
        $position = $this->primary->positions()->where('symbol', 'EURUSD')->sole();
        $position->update(['comment' => $legacy]);

        $this->get("/api/accounts/{$this->primary->id}/positions")->assertOk()
            ->assertJsonPath('data.0.comment', null)->assertJsonPath('data.0.comment_omitted', true)
            ->assertJsonMissingPath('data.1.comment_omitted');
        $this->assertSame($legacy, $position->refresh()->comment);
    }
}
