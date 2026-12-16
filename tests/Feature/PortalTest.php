<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class PortalTest extends TradingTestCase
{
    public function test_private_account_channel_requires_a_token_and_the_view_policy(): void
    {
        $endpoint = '/api/broadcasting/auth';
        $data = ['socket_id' => '123.456', 'channel_name' => 'private-accounts.'.$this->primary->id];
        $this->postJson($endpoint, $data)->assertUnauthorized();

        $this->withToken($this->primary->user->createToken('test')->plainTextToken);
        $config = config('broadcasting.connections.reverb');
        $signed = $this->postJson($endpoint, $data)->assertOk()->assertHeader('X-RateLimit-Limit', '120')->json();
        $this->assertMatchesRegularExpression('/^\{"user_id":"[a-f0-9]{64}"\}$/', $signed['channel_data']);
        $signature = hash_hmac('sha256', '123.456:'.$data['channel_name'].':'.$signed['channel_data'], $config['secret']);
        $this->assertSame($config['key'].':'.$signature, $signed['auth']);

        foreach (['private-accounts.9223372036854775808', 'private-accounts.999999999',
            'private-accounts.'.TradingAccount::where('login', 5012347)->sole()->id] as $channel) {
            $this->postJson($endpoint, ['channel_name' => $channel] + $data)
                ->assertForbidden()->assertExactJson(['message' => 'Forbidden']);
        }
        foreach (['accounts.1', 'private-accounts.1.extra', 'presence-accounts.1', ['private-accounts.1']] as $channel) {
            $this->postJson($endpoint, ['channel_name' => $channel] + $data)
                ->assertUnprocessable()->assertJsonValidationErrors('channel_name');
        }
        foreach (['1.2:private-accounts.1', '1', ['1.2']] as $socket) {
            $this->postJson($endpoint, ['socket_id' => $socket] + $data)
                ->assertUnprocessable()->assertJsonValidationErrors('socket_id');
        }
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $reverb = new MockHandler([new Response(200, [], '{}')]);
        config(['broadcasting.connections.reverb.client_options.handler' => $reverb]);
        $user = $this->primary->user;
        $first = $user->createToken('first')->plainTextToken;
        $second = $user->createToken('second')->plainTextToken;
        $this->postJson('/api/logout')->assertUnauthorized();
        $channel = ['socket_id' => '123.456', 'channel_name' => 'private-accounts.'.$this->primary->id];
        $authorize = fn (string $token) => $this->withToken($token)->postJson('/api/broadcasting/auth', $channel)
            ->assertOk()->json('channel_data');
        $firstSession = json_decode($authorize($first), true, flags: JSON_THROW_ON_ERROR)['user_id'];
        Auth::forgetGuards();
        $this->assertNotSame($firstSession, json_decode($authorize($second), true, flags: JSON_THROW_ON_ERROR)['user_id']);
        Auth::forgetGuards();
        $this->withToken($first)->postJson('/api/logout')->assertNoContent();
        $this->assertSame('POST', $reverb->getLastRequest()->getMethod());
        $this->assertSame("/apps/tradeledger/users/{$firstSession}/terminate_connections", $reverb->getLastRequest()->getUri()->getPath());

        Auth::forgetGuards();
        $this->postJson('/api/broadcasting/auth', $channel)->assertUnauthorized();
        $this->getJson('/api/accounts/'.$this->primary->id)->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($second)->getJson('/api/accounts/'.$this->primary->id)->assertOk();
    }

    public function test_a_reverb_outage_cannot_prevent_token_revocation(): void
    {
        $reverb = new MockHandler([new RuntimeException('unreachable')]);
        config(['broadcasting.connections.reverb.client_options.handler' => $reverb]);
        $token = $this->primary->user->createToken('test')->plainTextToken;
        $this->withToken($token)->postJson('/api/logout')->assertNoContent();
        $this->assertCount(0, $reverb);
        Auth::forgetGuards();
        $this->getJson('/api/accounts/'.$this->primary->id)->assertUnauthorized();
    }
}
