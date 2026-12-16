<?php

namespace App\Http\Middleware;

use App\Support\Operations;
use Closure;
use Illuminate\Database\LostConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Lottery;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

final class LimitApiRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        [$scope, $identity, $limit] = match (true) {
            $request->routeIs('api.login') => ['login', $request->ip(), 12],
            $request->routeIs('api.summary') => ['summary', $request->user()->getAuthIdentifier(), 30],
            default => ['read', $request->user()->getAuthIdentifier(), 120],
        };

        $bucket = hash_hmac('sha256', "$scope:$identity", config('app.key'));
        $now = now()->timestamp;
        $reset = $now - $now % 60 + 60;

        // Reserve a slot atomically. No lock is held while the controller runs.
        $hits = DB::scalar(<<<'SQL'
            INSERT INTO api_rate_limits AS r (bucket, resets_at, hits) VALUES (?, ?, 1)
            ON CONFLICT (bucket) DO UPDATE SET
                resets_at = EXCLUDED.resets_at,
                hits = CASE WHEN r.resets_at < EXCLUDED.resets_at THEN 1 ELSE r.hits + 1 END
            WHERE r.resets_at < EXCLUDED.resets_at
               OR (r.resets_at = EXCLUDED.resets_at AND r.hits < ?)
            RETURNING hits
            SQL, [$bucket, $reset, $limit], false);

        if ($hits === null) {
            $response = response()->json(['message' => 'Too Many Requests'], 429, ['Retry-After' => $reset - $now]);
        } else {
            // Reuse a single row per identity and occasionally retire inactive buckets.
            if ($hits === 1 && Lottery::odds(1, 100)->choose()) {
                try {
                    // Isolate cleanup errors from the reserved slot and any enclosing transaction.
                    DB::transaction(fn () => DB::delete(<<<'SQL'
                        DELETE FROM api_rate_limits WHERE bucket IN (
                            SELECT bucket FROM api_rate_limits WHERE resets_at < ?
                            ORDER BY resets_at LIMIT 200 FOR UPDATE SKIP LOCKED
                        )
                        SQL, [$now - 86400]));
                } catch (PDOException|LostConnectionException) {
                    Operations::log('api.rate_limit_cleanup_failed', [
                        'request_id' => $request->attributes->get('request_id'),
                    ], 'warning');
                }
            }
            $response = $next($request);
        }

        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) ($hits === null ? 0 : $limit - $hits));
        $response->headers->set('X-RateLimit-Reset', (string) $reset);

        return $response;
    }
}
