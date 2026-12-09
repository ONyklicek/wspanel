<?php

namespace Tests\Feature;

use App\Actions\Sites\ManageCompression;
use App\Livewire\Sites\SiteSettings;
use App\Livewire\Sites\ViewSite;
use App\Models\AgentTask;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

class SiteCompressionTest extends TestCase
{
    use RefreshDatabase;
    use RunsWireActions;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function site(array $attributes = []): Site
    {
        return Site::create($attributes + [
            'domain' => 'app.example.com', 'mode' => 'classic', 'framework' => 'laravel', 'php_version' => '8.4',
            'status' => 'active', 'system_user' => 'web_app_example_com', 'home' => '/srv/sites/app.example.com',
            'doc_root' => '/srv/sites/app.example.com/current/public',
        ]);
    }

    public function test_the_level_is_saved_with_the_other_edge_settings_and_precompression_starts(): void
    {
        $site = $this->site(['edge_settings' => ['aliases' => ['app.example.net'], 'hsts' => true]]);
        $this->agent->shouldReceive('call')->once()
            ->with('site.edge', Mockery::on(fn ($p) => $p['compression'] === 'strong' && $p['precompress'] === true
                && $p['aliases'] === ['app.example.net'] && $p['hsts'] === true))
            ->andReturn(['edge' => ['aliases' => ['app.example.net'], 'hsts' => true, 'compression' => 'strong', 'precompress' => true]]);
        $this->agent->shouldReceive('call')->once()
            ->with('site.precompress', ['domain' => 'app.example.com', 'remove' => false])
            ->andReturn(['stats' => ['made' => 12, 'kept' => 0, 'removed' => 0, 'orig' => 400000, 'packed' => 100000, 'brotli' => true]]);

        $this->siteSetting($site, 'compression', ['compression' => 'strong', 'precompress' => true])
            ->assertHasNoErrors()->assertNotified('Komprese uložena');

        $this->assertSame('strong', $site->refresh()->edge_settings['compression']);
        $task = AgentTask::query()->where('op', 'site.precompress')->sole();
        $this->assertSame(AgentTask::DONE, $task->status);
        $this->assertStringContainsString('úspora 75 %', (string) $task->body);
    }

    public function test_the_default_level_is_stored_as_nothing_and_turning_copies_off_removes_ours(): void
    {
        $site = $this->site(['edge_settings' => ['compression' => 'off', 'precompress' => true]]);
        $this->agent->shouldReceive('call')->once()
            ->with('site.edge', Mockery::on(fn ($p) => ! isset($p['compression']) && ! isset($p['precompress'])))
            ->andReturn(['edge' => null]);
        $this->agent->shouldReceive('call')->once()
            ->with('site.precompress', ['domain' => 'app.example.com', 'remove' => true])->andReturn(['removed_all' => true, 'stats' => ['removed' => 3]]);

        $this->siteSetting($site, 'compression', ['compression' => 'default', 'precompress' => false])->assertHasNoErrors();
    }

    public function test_an_unknown_level_is_refused(): void
    {
        $site = $this->site();
        $this->agent->shouldNotReceive('call')->with('site.edge', Mockery::any());

        $this->siteSetting($site, 'compression', ['compression' => 'brotli-11'])->assertHasErrors();
    }

    public function test_only_a_classic_site_keeps_copies(): void
    {
        $site = $this->site(['mode' => 'worker', 'edge_settings' => ['precompress' => true]]);
        $this->agent->shouldReceive('call')->once()
            ->with('site.edge', Mockery::on(fn ($p) => ! isset($p['precompress'])))->andReturn(['edge' => null]);

        $this->siteSetting($site, 'compression', ['compression' => 'fast', 'precompress' => true])->assertHasNoErrors();
        $this->assertFalse($this->tableActionVisibleOnSettings($site, 'precompress'));
    }

    public function test_the_probe_shows_what_a_visitor_gets(): void
    {
        $site = $this->site();
        $this->agent->shouldReceive('call')->with('site.compression', ['domain' => 'app.example.com'])->andReturn(['probes' => [
            ['path' => '/', 'status' => 200, 'content_type' => 'text/html; charset=utf-8', 'encoding' => 'zstd', 'size' => 50000, 'transferred' => 10000],
            ['path' => '/build/app.css', 'status' => 200, 'content_type' => 'text/css', 'encoding' => 'br', 'size' => 80000, 'transferred' => 12000],
            ['path' => '/build/app.js', 'status' => 200, 'content_type' => 'text/javascript', 'encoding' => '', 'size' => 900, 'transferred' => 900],
        ]]);

        Livewire::test(SiteSettings::class, ['record' => $site->id])
            ->call('mountAction', 'compressionProbe')
            ->assertSee('/ · text/html · zstd')
            ->assertSee('(−80 %)')
            ->assertSee('br (předkomprimovaný soubor)')
            ->assertSee('/build/app.js · text/javascript · nekomprimováno');
    }

    public function test_the_overview_says_how_the_site_compresses(): void
    {
        $site = $this->site(['mode' => 'node', 'edge_settings' => ['compression' => 'fast']]);

        Livewire::test(ViewSite::class, ['record' => $site->id])
            ->assertSee('Komprese')
            ->assertSee('Za běhu: zstd + gzip, rychlá');
        $this->assertSame('Za běhu: zstd + gzip · předkomprese .br/.gz při deployi', ManageCompression::describe($this->site(['domain' => 'b.example.com', 'system_user' => 'web_b', 'home' => '/srv/sites/b.example.com', 'edge_settings' => ['precompress' => true]])));
    }

    private function tableActionVisibleOnSettings(Site $site, string $name): bool
    {
        $component = Livewire::test(SiteSettings::class, ['record' => $site->id]);
        $action = collect((fn () => $this->actions())->call($component->instance()))->first(fn ($a) => $a->getName() === $name);

        return $action !== null && ! $action->isHidden($site->refresh());
    }
}
