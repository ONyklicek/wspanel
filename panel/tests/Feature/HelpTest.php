<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Handbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_handbook_page_renders_in_both_languages_with_links_that_land(): void
    {
        $this->assertGreaterThan(40, count(Handbook::pages('cs')));

        foreach (['cs', 'en'] as $lang) {
            $ids = [];
            $links = [];
            foreach (array_keys(Handbook::pages($lang)) as $path) {
                $html = Handbook::render($path, fn (string $p) => "/help?doc={$p}", fn (string $f) => "/help/img/{$f}", $lang);
                $this->assertNotNull($html, "{$lang}/{$path}: no page");
                $this->assertStringContainsString('<h1', $html, "{$lang}/{$path}");
                foreach (['WSPBLOCK', 'WSPID', '{#', 'href="/sites', 'href="/en/', '&lt;kbd'] as $left) {
                    $this->assertStringNotContainsString($left, $html, "{$lang}/{$path}: left over {$left}");
                }
                $this->assertDoesNotMatchRegularExpression('/^<p>:::/m', $html, "{$lang}/{$path}: a container not closed");

                preg_match_all('/ id="([^"]+)"/', $html, $m);
                $ids[$path] = array_flip($m[1]);
                preg_match_all('/href="\/help\?doc=([^"#]+)(?:#([^"]+))?"/', $html, $m, PREG_SET_ORDER);
                foreach ($m as $link) {
                    $links[] = [$path, $link[1], $link[2] ?? null];
                }
                preg_match_all('/href="#([^"]+)"/', $html, $m);
                foreach ($m[1] as $anchor) {
                    $links[] = [$path, $path, $anchor];
                }
            }

            foreach ($links as [$from, $to, $anchor]) {
                $this->assertArrayHasKey($to, $ids, "{$lang}/{$from} links to a missing page {$to}");
                if ($anchor !== null) {
                    $this->assertArrayHasKey(html_entity_decode($anchor), $ids[$to], "{$lang}/{$from} links to {$to}#{$anchor}, which is not there");
                }
            }
        }
    }

    public function test_the_panel_shows_the_handbook_in_the_viewers_language(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/help?doc=deploy/overview')->assertOk()->assertSee('Jak deploy funguje')->assertSee('wsp-callout', false);

        $this->actingAs(User::factory()->create(['locale' => 'en']));
        $this->get('/help?doc=deploy/overview')->assertOk()->assertSee('How deployment works')->assertSee('Getting started');
    }

    public function test_former_page_names_open_their_handbook_page(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (Handbook::LEGACY as $old => $path) {
            $this->assertArrayHasKey($path, Handbook::pages(), "{$old} maps to a missing page {$path}");
        }
        $this->get('/help?doc=herni-balicky')->assertOk()->assertSee(Handbook::pages()['games/packages']);
    }

    public function test_unknown_page_falls_back_to_the_first_one(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/help?doc=../../.env')->assertOk()->assertSee(Handbook::pages()[Handbook::DEFAULT]);
        $this->get('/help?doc=CONTRIBUTING')->assertOk()->assertDontSee('Writing the WSPanel documentation');
    }

    public function test_pictures_of_the_handbook_are_shown_and_only_from_its_picture_folder(): void
    {
        $this->actingAs(User::factory()->create());

        $html = $this->get('/help?doc=deploy/github')->assertOk()->getContent();
        $article = str($html)->after('<article class="wsp-doc">')->before('</article>')->toString();
        preg_match_all('/<img src="([^"]+)"/', $article, $m);
        $this->assertNotEmpty($m[1], 'the GitHub guide has screenshots');
        foreach ($m[1] as $src) {
            $this->assertStringStartsWith(url('/help/img/'), html_entity_decode($src));
            $this->get(html_entity_decode($src))->assertOk()->assertHeader('Content-Type', 'image/png');
        }
        foreach (['..%2F..%2F.env', '.env', 'x.php', 'missing.png', 'logo-light.svg'] as $bad) {
            $this->get('/help/img/'.$bad)->assertNotFound();
        }
    }

    public function test_the_online_handbook_link_follows_the_page_and_the_language(): void
    {
        config(['panel.handbook_url' => 'https://docs.example.com/wspanel/']);

        $this->actingAs(User::factory()->create());
        $this->get('/help?doc=deploy/overview')->assertOk()->assertSee('https://docs.example.com/wspanel/deploy/overview', false);

        $this->actingAs(User::factory()->create(['locale' => 'en']));
        $this->get('/help?doc=deploy')->assertOk()->assertSee('https://docs.example.com/wspanel/en/deploy/overview', false);
    }

    public function test_headings_get_the_anchors_vitepress_gives_them(): void
    {
        $this->assertSame('zalohy-a-obnova', Handbook::slug('Zálohy a obnova'));
        $this->assertSame('ssh-a-sftp', Handbook::slug('SSH a SFTP'));
        $this->assertSame('env-z-env-example', Handbook::slug('.env z .env.example'));
        $this->assertSame('_1-nainstalujte-wspanel', Handbook::slug('1. Nainstalujte WSPanel'));
    }
}
