<?php

namespace Tests\Feature;

use App\Models\TradingAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class TradingTestCase extends TestCase
{
    use RefreshDatabase;

    protected TradingAccount $primary;

    protected function migrateDatabases(): void
    {
        $this->assertSame('rostro_testing', DB::scalar('SELECT current_database()'));
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('rostro_testing', DB::scalar('SELECT current_database()'));
        $this->seed();
        $this->primary = TradingAccount::where('login', 5012345)->firstOrFail();
    }
}
