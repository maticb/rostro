<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Process;
use Laravel\Reverb\Connection;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\WebSocketConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReverbTest extends TestCase
{
    public function test_a_socket_cannot_mix_account_subscriptions_from_different_sessions(): void
    {
        $application = app(ApplicationProvider::class)->findById('tradeledger');
        $socket = new Connection($this->createStub(WebSocketConnection::class), $application, 'http://localhost');
        $socket->addChannel('private-accounts.1');
        $this->assertFalse($socket->canSubscribeTo('private-accounts.2'));
        $socket->removeChannel('private-accounts.1');
        $this->assertTrue($socket->canSubscribeTo('private-accounts.2'));
    }

    public function test_broadcast_post_has_bounded_connection_and_total_timeouts(): void
    {
        $handler = new MockHandler([new Response(200, [], '{}')]);
        $config = config('broadcasting.connections.reverb');
        $config['client_options']['handler'] = $handler;
        $config['secret'] = 'test-secret';

        app(BroadcastManager::class)->pusher($config)->trigger('private-accounts.1', 'PositionUpdated', []);

        $this->assertSame('POST', $handler->getLastRequest()->getMethod());
        $this->assertEquals(0.5, $handler->getLastOptions()['connect_timeout']);
        $this->assertEquals(1, $handler->getLastOptions()['timeout']);
    }

    public static function secretLines(): iterable
    {
        yield 'missing' => [''];
        yield 'blank' => ["REVERB_APP_SECRET=\n"];
        yield 'CRLF' => ["REVERB_APP_SECRET=\r\n"];
        yield 'spaces' => ["REVERB_APP_SECRET=   \n"];
        yield 'quoted' => ["REVERB_APP_SECRET=\"\"\n"];
        yield 'quoted whitespace' => ["REVERB_APP_SECRET='   '\n"];
        yield 'Laravel empty' => ["REVERB_APP_SECRET=(empty)\n"];
        yield 'already configured' => ["REVERB_APP_SECRET='configured-value'\r\n", 'configured-value'];
    }

    public function test_a_blank_process_override_cannot_replace_the_file_secret_or_register_an_app(): void
    {
        $dir = sys_get_temp_dir().'/reverb-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $original = "REVERB_APP_SECRET=configured-value\n";
        $environment = ['REVERB_APP_SECRET' => '   '];
        try {
            file_put_contents("$dir/.env", $original);
            $setup = Process::path($dir)->env($environment)
                ->run([PHP_BINARY, base_path('docker/prepare-reverb.php')]);
            $this->assertTrue($setup->failed());
            $this->assertStringContainsString('overrides REVERB_APP_SECRET', $setup->output().$setup->errorOutput());
            $this->assertSame($original, file_get_contents("$dir/.env"));

            $check = Process::path(base_path())->env($environment)->run([
                PHP_BINARY, '-r', 'require "vendor/autoload.php"; echo count((require "config/reverb.php")["apps"]["apps"]);',
            ])->throw();
            $this->assertSame('0', $check->output());
        } finally {
            unlink("$dir/.env");
            rmdir($dir);
        }
    }

    #[DataProvider('secretLines')]
    public function test_startup_persists_a_nonempty_secret_across_restarts(string $line, ?string $existing = null): void
    {
        $dir = sys_get_temp_dir().'/reverb-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            file_put_contents("$dir/.env", "APP_KEY=keep-this\r\n".$line."OTHER=value\r\n");
            $prepare = fn () => Process::path($dir)->env(['REVERB_APP_SECRET' => false])
                ->run([PHP_BINARY, base_path('docker/prepare-reverb.php')])->throw();
            $prepare();
            $env = Dotenv::createArrayBacked($dir)->load();
            $this->assertSame('keep-this', $env['APP_KEY']);
            $this->assertSame('value', $env['OTHER']);
            if ($existing === null) {
                $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $env['REVERB_APP_SECRET']);
            } else {
                $this->assertSame($existing, $env['REVERB_APP_SECRET']);
            }

            $first = file_get_contents("$dir/.env");
            $prepare();
            $this->assertSame($first, file_get_contents("$dir/.env"));
        } finally {
            unlink("$dir/.env");
            rmdir($dir);
        }
    }
}
