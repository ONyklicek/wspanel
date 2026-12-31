<?php

namespace Tests\Feature;

use App\Actions\Clients\Impersonation;
use App\Actions\Clients\ManageClients;
use App\Livewire\ApiTokenTable;
use App\Livewire\Pages\NotificationsPage;
use App\Livewire\Sites\SiteSettings;
use App\Models\ApiToken;
use App\Models\Client;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Wire\Sites\SiteActions;
use App\Wire\Sites\SiteFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use NyonCode\WireModuleUsers\Pages\EditProfile;
use Tests\Concerns\RunsWireActions;
use Tests\TestCase;

/** What ends with a password, an owner or a role, and what a browser alone must not do. */
class AccountAccessTest extends TestCase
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
    }

    public function test_a_new_password_ends_other_sessions_and_the_api_tokens(): void
    {
        $user = User::factory()->create();
        [, $plain] = ApiToken::issue($user, 'cli', false, null);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
        $this->get('/api-tokens')->assertOk();

        // Changed in another browser.
        User::query()->whereKey($user->id)->toBase()->update(['password' => Hash::make('another-password-1')]);
        $this->app['auth']->forgetGuards();
        $this->get('/api-tokens')->assertRedirect('/login');

        $this->assertNotNull(ApiToken::findValid($plain));
        $user->refresh()->forceFill(['password' => Hash::make('another-password-2')])->save();
        $this->assertNull(ApiToken::findValid($plain));
    }

    public function test_looking_as_a_client_survives_the_session_check(): void
    {
        $admin = User::factory()->create(['password' => Hash::make('admin-password-1')]);
        $target = User::factory()->forClient(Client::factory()->create())->create();
        $this->post('/login', ['email' => $admin->email, 'password' => 'admin-password-1']);
        $this->get('/api-tokens')->assertOk();
        Route::middleware('web')->get('/_as', function () use ($admin, $target) {
            app(Impersonation::class)->start($admin, $target);

            return 'ok';
        });
        $this->get('/_as')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get('/api-tokens')->assertOk();
        $this->assertSame($target->id, auth()->id());
    }

    public function test_an_api_token_needs_the_password(): void
    {
        $this->actingAs($user = User::factory()->create());
        $data = ['name' => 'cli', 'can_write' => true, 'days' => '90'];

        $this->headerTableAction(Livewire::test(ApiTokenTable::class), 'create', $data + ['password' => 'wrong']);
        $this->assertSame(0, ApiToken::query()->count());
        $this->headerTableAction(Livewire::test(ApiTokenTable::class), 'create', $data + ['password' => 'password']);
        $this->assertSame($user->id, ApiToken::query()->sole()->user_id);
    }

    public function test_ones_own_address_changes_only_with_the_password_confirmed(): void
    {
        $this->actingAs($user = User::factory()->create(['email' => 'old@example.com']));
        $send = fn () => $this->from('/')->put('/user/profile-information', ['name' => 'Me', 'email' => 'new@example.com']);

        $send()->assertSessionHasErrors('email');
        $this->assertSame('old@example.com', $user->fresh()->email);
        Livewire::actingAs($user->fresh())->test(EditProfile::class)->set('data.email', 'new@example.com')->call('save')->assertHasErrors('data.email');
        $this->actingAs($user = $user->fresh());
        $this->post('/user/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $send();
        $this->assertSame('new@example.com', $user->fresh()->email);
    }

    public function test_the_reset_form_does_not_tell_who_has_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => $user->email]);
        $status = session('status');
        $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.com']);

        $this->assertNotEmpty($status);
        $unknown->assertSessionHasNoErrors()->assertSessionHas('status', $status);
        $this->assertSame($known->headers->get('Location'), $unknown->headers->get('Location'));
        foreach (range(1, 4) as $_) {
            $last = $this->post('/forgot-password', ['email' => 'nobody@example.com']);
        }
        $last->assertTooManyRequests();
    }

    public function test_a_client_has_no_administrators_dialogs(): void
    {
        $client = Client::factory()->create();
        Client::factory()->create(['name' => 'Somebody else']);
        $site = $this->site($client);
        $names = fn () => collect(SiteActions::settings())->map(fn ($a) => $a->getName());
        $admins = ['mountAdd', 'mountRemove', 'mountRemount', 'assignClient', 'mirror'];

        $this->actingAs(User::factory()->create());
        $this->assertSame([], array_diff($admins, $names()->all()));
        $this->assertNotEmpty(SiteFields::client()->getOptions());

        $this->actingAs(User::factory()->forClient($client)->create());
        $this->assertSame([], $names()->intersect($admins)->all());
        $this->assertEmpty(SiteFields::client()->getOptions());
        $this->assertSame([], (fn () => $this->headerActions())->call(new NotificationsPage));
        Livewire::test(SiteSettings::class, ['record' => $site->id])->assertOk();
    }

    public function test_the_previous_client_loses_every_way_in(): void
    {
        [$old, $new] = Client::factory()->count(2)->create();
        $site = $this->site($old);
        $site->forceFill(['ssh_access' => 'shell', 'ssh_keys' => 'ssh-ed25519 AAAA old', 'ssh_password' => true, 'ci_token_hash' => 'x',
            'webhook_id' => 'old-id', 'webhook_secret' => 'old-secret', 'webhook_enabled' => true])->save();
        $this->actingAs(User::factory()->create());
        $this->agent->shouldReceive('call')->once()->with('ssh.set', ['domain' => $site->domain, 'access' => 'off', 'keys' => [], 'password_mode' => 'remove'])->andReturn(['password' => false]);

        app(ManageClients::class)->assignSite($site, $new);

        $site = Site::acrossClients()->find($site->id);
        $this->assertSame($new->id, $site->client_id);
        $this->assertNull($site->ci_token_hash);
        $this->assertNull($site->ssh_keys);
        $this->assertNotSame('old-id', $site->webhook_id);
        $this->assertNotSame('old-secret', $site->webhook_secret);
    }

    private function site(Client $owner): Site
    {
        return Site::acrossClients()->create(['domain' => 'c.example.com', 'mode' => 'classic', 'framework' => 'php', 'php_version' => '8.4',
            'status' => 'active', 'system_user' => 'web_c', 'home' => '/srv/sites/c.example.com', 'client_id' => $owner->id]);
    }
}
