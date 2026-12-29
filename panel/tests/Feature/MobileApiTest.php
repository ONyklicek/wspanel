<?php

namespace Tests\Feature;

use App\Actions\Clients\Impersonation;
use App\Actions\Mobile\ManageMobileDevices;
use App\Actions\Sites\ManageTls;
use App\Enums\DeviceAbility;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\ConfirmedOnDevice;
use App\Http\Middleware\DeviceMay;
use App\Http\Middleware\EnsureTwoFactor;
use App\Livewire\MobileDeviceTable;
use App\Models\Client;
use App\Models\MobileDevice;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Mobile\P256;
use App\Services\Mobile\PanelCertificate;
use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use App\Support\Actor;
use App\Support\Features;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\SignsAsPhone;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;
    use SignsAsPhone;

    protected function setUp(): void
    {
        parent::setUp();
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $agent);
        Features::setMobile(true);
        $this->key = P256::generate();
        $this->faceId = P256::generate();
    }

    private function code(User $user, DeviceAbility $ability = DeviceAbility::Manage): string
    {
        parse_str((string) parse_url(app(ManageMobileDevices::class)->start($user, $ability)['uri'], PHP_URL_QUERY), $q);

        return $q['c'];
    }

    private function pair(string $code, bool $confirm = true): TestResponse
    {
        return $this->phone('POST', '/api/app/v1/pair', ['purpose' => 'pair', 'confirm' => $confirm, 'body' => json_encode([
            'code' => $code, 'name' => 'iPhone Jana', 'platform' => 'ios', 'public_key' => $this->key['public'], 'confirm_key' => $this->faceId['public']])]);
    }

    public function test_a_phone_is_paired_with_the_qr_code_and_works_only_once_confirmed_in_the_panel(): void
    {
        $user = User::factory()->create();
        $code = $this->code($user);
        $paired = $this->pair($code)->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.public_key', $this->key['public'])->assertJsonPath('data.confirm_key', $this->faceId['public'])->json('data');
        $id = $paired['device_id'];
        $device = MobileDevice::acrossUsers()->findOrFail($id);

        $this->phone('GET', '/api/app/v1/session', ['device' => $id])->assertOk()->assertExactJson(['data' => ['status' => 'pending']]);
        $this->phone('POST', '/api/app/v1/session/confirmation-check', ['device' => $id, 'confirm' => true])->assertForbidden()->assertJsonPath('error', 'device_pending');

        // The code the app counts for itself.
        $raw = hash('sha256', implode("\n", ['wspanel-app-v1', 'code', app(ServerIdentity::class)->id(), $this->key['public'], $this->faceId['public'], $code, $paired['salt']]), true);
        $this->assertSame(sprintf('%06d', unpack('N', $raw)[1] % 1000000), $device->verification_code);

        $this->actingAs($user);
        Livewire::test(MobileDeviceTable::class)->assertSee('iPhone Jana')->assertSee(substr($device->verification_code, 0, 3))->call('approve', $id)->assertNotified('iPhone Jana', 'success');
        $this->phone('GET', '/api/app/v1/session', ['device' => $id])->assertOk()->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.user.email', $user->email)->assertJsonPath('data.device.ability', 'manage');
    }

    public function test_a_qr_code_works_once_and_for_five_minutes(): void
    {
        $user = User::factory()->create();
        $code = $this->code($user);
        $this->pair($code)->assertCreated();
        [$this->key, $this->faceId] = [P256::generate(), P256::generate()];
        $this->pair($code)->assertStatus(410)->assertJsonPath('error', 'pairing_expired');

        $old = $this->code($user);
        $this->code($user); // a newer one replaces it
        $this->pair($old)->assertStatus(410);

        $late = $this->code($user);
        $this->travel(6)->minutes();
        $this->pair($late)->assertStatus(410);
    }

    public function test_pairing_needs_proof_of_both_keys(): void
    {
        $code = $this->code(User::factory()->create());
        $this->pair($code, confirm: false)->assertUnprocessable()->assertJsonPath('error', 'invalid_key');
        $this->faceId['public'] = base64_encode("\x04".str_repeat("\x01", 64)); // not a point on the curve
        $this->pair($code)->assertUnprocessable();
        $this->assertSame(0, MobileDevice::acrossUsers()->count());
    }

    public function test_an_unconfirmed_phone_expires(): void
    {
        $id = $this->pair($this->code($user = User::factory()->create()))->json('data.device_id');
        $this->travel(11)->minutes();
        $this->phone('GET', '/api/app/v1/session', ['device' => $id])->assertUnauthorized()->assertJsonPath('error', 'device_revoked');
        $this->actingAs($user);
        Livewire::test(MobileDeviceTable::class)->call('approve', $id)->assertNotified(null, 'error');
        $this->assertNull(MobileDevice::query()->find($id)->approved_at);
    }

    public function test_a_changed_repeated_or_misdirected_request_is_refused(): void
    {
        $id = $this->device(User::factory()->create())->id;
        $url = '/api/app/v1/session';

        $this->phone('GET', $url, ['device' => $id, 'nonce' => $nonce = Str::random(32)])->assertOk();
        $this->phone('GET', $url, ['device' => $id, 'nonce' => $nonce])->assertConflict()->assertJsonPath('error', 'replayed');
        $this->phone('GET', $url, ['device' => $id, 'time' => now()->getTimestamp() - 121])->assertUnauthorized()->assertJsonPath('error', 'clock_skew')->assertJsonStructure(['server_time']);
        // Another query, another body, another server's request, another phone.
        $this->phone('GET', $url, ['device' => $id, 'with' => ['uri' => $url.'?all=1']])->assertUnauthorized();
        $this->phone('POST', $url.'/confirmation-check', ['device' => $id, 'body' => '{"a":1}', 'with' => ['body' => '{"a":2}']])->assertUnauthorized();
        $this->phone('GET', $url, ['device' => $id, 'server' => str_repeat('0', 32)])->assertUnauthorized();
        $this->phone('GET', $url, ['device' => (string) Str::uuid()])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
        // What a signature cannot cover.
        $this->phone('POST', $url.'/confirmation-check', ['device' => $id, 'with' => ['X-HTTP-Method-Override' => 'DELETE']])->assertStatus(405);
        $this->phone('POST', $url, ['device' => $id, 'with' => ['X-HTTP-Method-Override' => 'DELETE']])->assertStatus(400);
        $this->phone('GET', $url, ['device' => $id, 'with' => ['Content-Type' => 'multipart/form-data; boundary=x']])->assertStatus(400);
        $this->assertNull(MobileDevice::acrossUsers()->find($id)->revoked_at);
    }

    public function test_a_dangerous_action_needs_the_second_key_for_that_very_request(): void
    {
        $id = $this->device(User::factory()->create(), DeviceAbility::Read)->id;
        $url = '/api/app/v1/session/confirmation-check';

        $this->phone('POST', $url, ['device' => $id])->assertStatus(428)->assertJsonPath('error', 'confirmation_required');
        $this->phone('POST', $url, ['device' => $id, 'confirm' => true])->assertOk();
        // The phone's first key does not confirm, nor does a confirmation of another request.
        $face = $this->faceId;
        $this->faceId = $this->key;
        $this->phone('POST', $url, ['device' => $id, 'confirm' => true])->assertForbidden()->assertJsonPath('error', 'confirmation_invalid');
        $this->faceId = $face;
        $this->phone('POST', $url, ['device' => $id, 'with' => [RequestSignature::CONFIRMATION => P256::sign('another request', $face['private'])]])->assertForbidden();
    }

    public function test_a_phone_does_only_what_its_ability_allows(): void
    {
        foreach (['operate', 'manage'] as $needed) {
            Route::post("/api/app/v1/test-{$needed}", fn () => ['actor' => Actor::describe()])->middleware([AuthenticateDevice::class, DeviceMay::class.':'.$needed]);
        }
        $user = User::factory()->create();
        $device = $this->device($user, DeviceAbility::Read);
        $this->phone('POST', '/api/app/v1/test-operate', ['device' => $device->id])->assertForbidden()->assertJsonPath('ability', 'operate');
        $device->update(['ability' => DeviceAbility::Operate]);
        $actor = $this->phone('POST', '/api/app/v1/test-operate', ['device' => $device->id])->assertOk()->json('actor');
        $this->assertSame($user->email.' (#'.$user->id.') · app: iPhone ['.substr($device->id, 0, 8).']', $actor);
        $this->phone('POST', '/api/app/v1/test-manage', ['device' => $device->id])->assertForbidden();
    }

    public function test_every_route_checks_the_phone_and_names_what_it_needs(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/app/') && $r->getName() !== 'api.app.pair');
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $all = implode(' ', $route->gatherMiddleware());
            $this->assertStringContainsString(AuthenticateDevice::class, $all, $route->uri());
            $this->assertStringContainsString(DeviceMay::class.':', $all, $route->uri());
            // What changes anything is not for a phone that may only read (its own pairing aside).
            if (! in_array('GET', $route->methods(), true) && ! str_starts_with((string) $route->getName(), 'api.app.session')) {
                $this->assertMatchesRegularExpression('/DeviceMay:(operate|manage)/', $all, $route->uri());
            }
            // Deleting anything but the pairing itself is dangerous.
            if (in_array('DELETE', $route->methods(), true) && ! in_array($route->getName(), ['api.app.session.destroy', 'api.app.session.push.off'], true)) {
                $this->assertStringContainsString(ConfirmedOnDevice::class, $all, $route->uri());
            }
        }
    }

    public function test_the_panel_signs_its_answers_errors_too(): void
    {
        $identity = app(ServerIdentity::class);
        $id = $this->device(User::factory()->create())->id;
        foreach (['/api/app/v1/session' => 200, '/api/app/v1/session/confirmation-check' => 428] as $uri => $status) {
            $nonce = Str::random(32);
            $res = $this->phone($status === 200 ? 'GET' : 'POST', $uri, ['device' => $id, 'nonce' => $nonce])->assertStatus($status);
            $message = implode("\n", ['wspanel-app-v1', 'response', $identity->id(), $nonce, $status, hash('sha256', $res->getContent())]);
            $this->assertTrue(P256::verify($message, (string) $res->headers->get(RequestSignature::SIGNATURE), $identity->publicKey()));
        }
        $this->assertSame($identity->id(), (new ServerIdentity)->id());
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode(Setting::get(ServerIdentity::SETTING)));
    }

    public function test_a_removed_phone_a_new_password_and_a_suspended_client_end_the_access(): void
    {
        $url = '/api/app/v1/session';
        $client = Client::factory()->create();
        $user = User::factory()->forClient($client)->create();
        $device = $this->device($user);
        $client->update(['suspended_at' => now()]);
        $this->phone('GET', $url, ['device' => $device->id])->assertForbidden()->assertJsonPath('error', 'account_suspended');
        $client->update(['suspended_at' => null]);
        $this->phone('GET', $url, ['device' => $device->id])->assertOk();

        Auth::forgetGuards();
        $user->update(['password' => 'a-new-password']);
        $this->phone('GET', $url, ['device' => $device->id])->assertUnauthorized()->assertJsonPath('error', 'device_revoked');

        $device->update(['revoked_at' => null]);
        $this->phone('DELETE', $url, ['device' => $device->id])->assertNoContent();
        $this->phone('GET', $url, ['device' => $device->id])->assertUnauthorized();
    }

    public function test_signing_in_with_older_hashing_keeps_the_phones_but_a_new_password_never_does(): void
    {
        $old = Hash::driver('bcrypt')->make('password', ['rounds' => 5]); // not today's settings (4 in tests)
        $user = User::factory()->create();
        User::query()->whereKey($user->id)->toBase()->update(['password' => $old]);
        $device = $this->device($user);
        $this->assertTrue(Auth::guard('web')->attempt(['email' => $user->email, 'password' => 'password']));
        $this->assertNotSame($old, $user->fresh()->password);
        $this->assertNull($device->fresh()->revoked_at);

        User::query()->whereKey($user->id)->toBase()->update(['password' => $old]);
        $user->fresh()->update(['password' => 'a-new-password']);
        $this->assertNotNull($device->fresh()->revoked_at);
    }

    public function test_signing_out_the_other_browsers_removes_the_phones(): void
    {
        $user = User::factory()->create();
        $device = $this->device($user);
        $this->actingAs($user);
        Auth::guard('web')->logoutOtherDevices('password');
        $this->assertNotNull($device->fresh()->revoked_at);
    }

    public function test_the_qr_code_carries_the_panels_own_root_certificate_only_when_it_uses_it(): void
    {
        $make = function (string $name): array {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $cert = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key), null, $key, 30);
            openssl_x509_export($cert, $pem);

            return [$cert, $pem];
        };
        [$own, $pem] = $make('Local root');
        [$public] = $make('Public');
        $agent = Mockery::mock(AgentClient::class);
        // In a mirror the sites have the other server's authority, the panel its own.
        $agent->shouldReceive('call')->with('ssl.root_ca')->andReturn(['pem' => $make('Sites root')[1], 'panel_pem' => $pem], ['pem' => $pem]);
        $this->app->instance(AgentClient::class, $agent);
        $root = function (array $served): ?string {
            $this->app->instance(PanelCertificate::class, new class(app(ManageTls::class), $served) extends PanelCertificate
            {
                /** @param list<\OpenSSLCertificate> $chain */
                public function __construct(ManageTls $tls, private readonly array $chain)
                {
                    parent::__construct($tls);
                }

                protected function served(): array
                {
                    return $this->chain;
                }
            });
            parse_str((string) parse_url(app(ManageMobileDevices::class)->start(User::factory()->create(), DeviceAbility::Read)['uri'], PHP_URL_QUERY), $q);

            return $q['r'] ?? null;
        };

        $this->assertSame(openssl_x509_fingerprint($pem, 'sha256'), hash('sha256', (string) base64_decode(strtr((string) $root([$own]), '-_', '+/'))));
        $this->assertNotNull($root([$own])); // an older agent names only one
        $this->assertNull($root([$public]));
        $this->assertNotNull($root([])); // the panel could not be asked
    }

    public function test_required_two_factor_applies_to_phones(): void
    {
        Setting::put(EnsureTwoFactor::SETTING, 'all');
        $user = User::factory()->create();
        $id = $this->device($user)->id;
        $this->phone('GET', '/api/app/v1/session', ['device' => $id])->assertForbidden()->assertJsonPath('error', 'two_factor_required');
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->phone('GET', '/api/app/v1/session', ['device' => $id])->assertOk();
    }

    public function test_the_page_asks_for_the_password_and_shows_only_ones_own_phones(): void
    {
        $user = User::factory()->create();
        $this->device(User::factory()->create())->update(['name' => 'Cizí telefon']);
        $this->actingAs($user)->get('/mobile-devices')->assertOk()->assertDontSee('Cizí telefon');

        $pair = fn (string $password) => Livewire::test(MobileDeviceTable::class)->call('openHeaderActionModal', 'pair')
            ->set('tableState.modal.actions.0.data.ability', 'read')->set('tableState.modal.actions.0.data.password', $password)->call('submitActionModal');
        $pair('wrong')->assertNotified(null, 'error')->assertSet('uri', '');
        $pair('password')->assertSee('<svg', false);
    }

    public function test_an_administrator_cannot_pair_a_phone_as_the_client_they_look_as(): void
    {
        $client = User::factory()->forClient()->create();
        $this->actingAs($admin = User::factory()->create());
        app(Impersonation::class)->start($admin, $client);
        $this->expectException(AuthorizationException::class);
        app(ManageMobileDevices::class)->start($client, DeviceAbility::Manage);
    }

    public function test_nothing_of_it_exists_while_the_module_is_off(): void
    {
        Features::setMobile(false);
        $user = User::factory()->create();
        $id = $this->device($user)->id;
        $this->phone('GET', '/api/app/v1/session', ['device' => $id])->assertNotFound();
        $this->actingAs($user)->get('/mobile-devices')->assertForbidden();
    }
}
