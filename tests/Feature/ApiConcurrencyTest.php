<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

class ApiConcurrencyTest extends DatabaseConcurrencyTestCase
{
    public function test_concurrent_logins_cannot_both_claim_the_last_slot(): void
    {
        // Keep both processes in the same window, even across a wall-clock minute boundary.
        $this->travelTo(now()->startOfMinute()->addSeconds(13));
        for ($i = 0; $i < 11; $i++) {
            $this->postJson('/api/login', [])->assertUnprocessable();
        }

        $responses = $this->runContendingWorkers(
            'request-login.php',
            fn () => DB::table('api_rate_limits')->lockForUpdate()->sole(),
            [now()->timestamp],
            [now()->timestamp],
        );

        $this->assertEqualsCanonicalizing([['200', '0', '-'], ['429', '0', '47']], $responses);
        $this->assertSame(12, DB::table('api_rate_limits')->sole()->hits);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
