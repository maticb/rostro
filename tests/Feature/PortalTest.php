<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use Illuminate\Support\Facades\Auth;

class PortalTest extends TradingTestCase
{
    public function test_private_account_channel_requires_a_token_and_the_view_policy(): void
    {
        $endpoint = '/api/broadcasting/auth';
        $data = ['socket_id' => '123.456', 'channel_name' => 'private-accounts.'.$this->primary->id];
        $this->postJson($endpoint, $data)->assertUnauthorized();

        $this->withToken($this->primary->user->createToken('test')->plainTextToken);
        $config = config('broadcasting.connections.reverb');
        $signature = hash_hmac('sha256', '123.456:'.$data['channel_name'], $config['secret']);
        $this->postJson($endpoint, $data)->assertOk()
            ->assertExactJson(['auth' => $config['key'].':'.$signature])
            ->assertHeader('X-RateLimit-Limit', '120');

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
        $user = $this->primary->user;
        $first = $user->createToken('first')->plainTextToken;
        $second = $user->createToken('second')->plainTextToken;
        $this->postJson('/api/logout')->assertUnauthorized();
        $this->withToken($first)->postJson('/api/logout')->assertNoContent();

        Auth::forgetGuards();
        $this->getJson('/api/accounts/'.$this->primary->id)->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($second)->getJson('/api/accounts/'.$this->primary->id)->assertOk();
    }
}
