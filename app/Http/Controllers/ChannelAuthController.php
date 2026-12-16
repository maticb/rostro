<?php

namespace App\Http\Controllers;

use App\Models\TradingAccount;
use App\Support\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ChannelAuthController extends Controller
{
    public function __invoke(Request $request): array
    {
        $input = $request->validate([
            'channel_name' => ['required', 'string', 'regex:/\Aprivate-accounts\.[1-9][0-9]{0,18}\z/'],
            'socket_id' => ['required', 'string', 'regex:/\A[0-9]{1,20}\.[0-9]{1,20}\z/'],
        ]);

        $id = substr($input['channel_name'], strlen('private-accounts.'));
        $account = (new TradingAccount)->resolveRouteBinding($id);
        abort_unless($account && $request->user()->can('view', $account), 403);

        // Reverb uses signed channel_data to find the sockets belonging to this token on logout.
        $signed = Broadcast::connection('reverb')->getPusher()->authorizeChannel(
            $input['channel_name'], $input['socket_id'],
            json_encode(['user_id' => $this->sessionId($request)], JSON_THROW_ON_ERROR),
        );

        return json_decode($signed, true, flags: JSON_THROW_ON_ERROR);
    }

    public function logout(Request $request): Response
    {
        $session = $this->sessionId($request);
        $request->user()->currentAccessToken()->delete();

        try {
            Broadcast::connection('reverb')->getPusher()->terminateUserConnections($session);
        } catch (Throwable) {
            Operations::log('reverb.disconnect_failed', [], 'warning');
        }

        return response()->noContent();
    }

    private function sessionId(Request $request): string
    {
        return hash_hmac('sha256', 'reverb:'.$request->user()->currentAccessToken()->token, config('app.key'));
    }
}
