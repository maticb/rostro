<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class PositionsWidgetTest extends TestCase
{
    public function test_browser_component_behaviour(): void
    {
        $tests = Process::timeout(30)->run(['npm', 'test']);

        $this->assertTrue($tests->successful(), $tests->output().$tests->errorOutput());
    }
}
