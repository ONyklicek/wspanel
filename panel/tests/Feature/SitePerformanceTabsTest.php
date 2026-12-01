<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Errors, tracing, profiling and diagnostics are one tab, "Výkon a chyby", with a row inside. */
class SitePerformanceTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturn([]);
        $this->app->instance(AgentClient::class, $agent);
        $this->actingAs(User::factory()->create());
    }

    private function site(string $mode = 'classic'): Site
    {
        return Site::create(['domain' => 'shop.example.com', 'mode' => $mode, 'framework' => 'laravel', 'php_version' => '8.4', 'status' => 'active']);
    }

    public function test_one_tab_lit_on_each_of_its_pages_with_the_row_inside(): void
    {
        $site = $this->site();
        foreach (['errors', 'tracing', 'profiling', 'diagnostics'] as $kind) {
            $html = $this->get('/sites/'.$site->id.'/'.$kind)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, 'Výkon a chyby</'), $kind.': one tab');
            $this->assertMatchesRegularExpression('/data-page="'.$kind.'"\s+data-active="true"/', $html, $kind.': the tab is lit');
            foreach (['>Chyby<', '>Trasování<', '>Profilování<', '>Diagnostika<'] as $inner) {
                $this->assertStringContainsString($inner, $html, $kind.': the row inside');
            }
        }
        $this->get('/sites/'.$site->id)->assertOk()->assertSee('Výkon a chyby')->assertDontSee('data-page="tracing"', false);
    }

    public function test_a_worker_site_has_only_its_errors_there(): void
    {
        $site = $this->site('worker');

        $html = $this->get('/sites/'.$site->id.'/errors')->assertOk()->getContent();
        $this->assertStringContainsString('Výkon a chyby', $html);
        $this->assertStringNotContainsString('data-testid="performance-nav"', $html, 'one page: no row');
    }
}
