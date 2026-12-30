<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Site;
use App\Services\Notify\Notifier;
use App\Support\RuntimeLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class RuntimeLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, list<string>|string> $inventory */
    private function installed(array $inventory): void
    {
        Cache::put('agent.runtime.inventory', $inventory, 600);
    }

    private function releases(string $product): array
    {
        return match ($product) {
            'php' => [
                ['name' => '8.6', 'eolFrom' => '2030-12-31', 'isMaintained' => true, 'isLts' => false, 'latest' => ['name' => '8.6.0']],
                ['name' => '8.4', 'eolFrom' => now()->addDays(20)->toDateString(), 'isMaintained' => true, 'isLts' => false, 'latest' => ['name' => '8.4.28']],
                ['name' => '8.1', 'eolFrom' => '2025-12-31', 'isMaintained' => false, 'isLts' => false, 'latest' => ['name' => '8.1.34']],
            ],
            'nodejs' => [
                ['name' => '27', 'eolFrom' => '2027-06-01', 'isMaintained' => true, 'isLts' => false],
                ['name' => '26', 'eolFrom' => '2029-04-30', 'isMaintained' => true, 'isLts' => true],
                ['name' => '24', 'eolFrom' => '2028-04-30', 'isMaintained' => true, 'isLts' => true],
            ],
            'mariadb' => [['name' => '11.8', 'eolFrom' => '2025-01-01', 'isMaintained' => false, 'isLts' => true]],
            default => [],
        };
    }

    private function fakeEndOfLife(): void
    {
        Http::fake(function ($request) {
            $product = basename(parse_url($request->url(), PHP_URL_PATH));

            return $product === 'python' ? Http::response('down', 503) : Http::response(['result' => ['releases' => $this->releases($product)]]);
        });
    }

    public function test_the_cycles_are_kept_and_read(): void
    {
        $this->fakeEndOfLife();
        Setting::put(RuntimeLifecycle::SETTING, ['products' => ['python' => ['3.12' => ['eol' => '2028-10-31', 'latest' => null, 'lts' => false, 'maintained' => true]]]]);

        $out = RuntimeLifecycle::check();

        $this->assertStringContainsString('Python: HTTP 503', (string) $out['error']);
        $this->assertSame('2028-10-31', RuntimeLifecycle::eol('python', '3.12.4')?->toDateString(), 'a product that did not answer keeps what was known');
        $this->assertSame('eol', RuntimeLifecycle::state('php', '8.1'));
        $this->assertSame('soon', RuntimeLifecycle::state('php', '8.4'));
        $this->assertSame('ok', RuntimeLifecycle::state('php', '8.6'));
        $this->assertNull(RuntimeLifecycle::state('php', '9.1'), 'unknown, not "fine"');
        $this->assertSame('eol', RuntimeLifecycle::state('php', '7.4'), 'known without the check too');
        $this->assertSame('PHP 8.1 (EOL, bez podpory od 31. 12. 2025)', RuntimeLifecycle::named('php', '8.1'));
        $this->assertNotNull(RuntimeLifecycle::warning('python', '3.8'));
        $this->assertNull(RuntimeLifecycle::warning('php', '8.6'));
        $this->assertSame('24', RuntimeLifecycle::cycle('node', '24.3.1'));
        $this->assertSame('11.8', RuntimeLifecycle::cycle('mariadb', '11.8.3'));
        $this->assertSame('8.6', RuntimeLifecycle::newer('php', ['8.4']));
        $this->assertNull(RuntimeLifecycle::newer('php', ['8.6']));
        $this->assertSame('26', RuntimeLifecycle::newer('node', ['24']), 'Node: the newest LTS, not 27');
    }

    public function test_notices_name_the_sites_and_say_what_to_do(): void
    {
        $this->fakeEndOfLife();
        RuntimeLifecycle::check();
        $this->installed(['php' => ['8.1', '8.4'], 'mariadb' => '11.8.3', 'node' => ['24']]);
        Site::create(['domain' => 'old.example.com', 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.1', 'status' => 'active']);

        $notices = collect(RuntimeLifecycle::notices())->keyBy('key');

        $this->assertSame('danger', $notices['eol:php:8.1']['level']);
        $this->assertStringContainsString('old.example.com', $notices['eol:php:8.1']['detail']);
        $this->assertSame('warning', $notices['eol-soon:php:8.4']['level']);
        $this->assertSame('warning', $notices['eol:mariadb:11.8.3']['level'], 'Debian keeps fixing its MariaDB');
        $this->assertStringContainsString('Debian', $notices['eol:mariadb:11.8.3']['detail']);
        $this->assertSame('info', $notices['new:php:8.6']['level']);
        $this->assertArrayNotHasKey('eol:node:24', $notices->all());
        $this->assertSame('K dispozici je Node.js 26', $notices['new:node:26']['title']);
    }

    public function test_each_notice_is_announced_once(): void
    {
        $this->fakeEndOfLife();
        RuntimeLifecycle::check();
        $this->installed(['php' => ['8.1']]);
        $titles = [];
        $notifier = Mockery::mock(Notifier::class);
        $notifier->shouldReceive('broadcast')->andReturnUsing(function (string $event, ?int $client, string $title) use (&$titles) {
            $titles[] = $title;

            return 1;
        });
        $this->app->instance(Notifier::class, $notifier);

        $this->artisan('panel:alerts')->assertSuccessful();
        $this->artisan('panel:alerts')->assertSuccessful();

        $php = array_values(array_filter($titles, fn ($t) => str_contains($t, 'PHP')));
        $this->assertCount(2, $php, implode(' | ', $titles));
        $this->assertMatchesRegularExpression('/PHP 8\.1 nemá od/', $php[0]);
        $this->assertSame('K dispozici je PHP 8.6', $php[1]);
    }

    public function test_the_installer_chooses_by_the_same_dates(): void
    {
        preg_match_all('/^(php|node|python) ([0-9.]+) (\d{4}-\d{2}-\d{2})$/m', (string) file_get_contents(base_path('../provision/runtimes.sh')), $m, PREG_SET_ORDER);
        $dates = [];
        foreach ($m as [, $kind, $version, $eol]) {
            $dates[$kind][$version] = $eol;
        }

        $this->assertSame(RuntimeLifecycle::KNOWN, $dates);
    }
}
