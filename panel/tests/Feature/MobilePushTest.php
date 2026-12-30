<?php

namespace Tests\Feature;

use App\Actions\Mobile\ManageMobileDevices;
use App\Jobs\SendPush;
use App\Livewire\Pages\ModulesPage;
use App\Models\Client;
use App\Models\MobileDevice;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Mobile\P256;
use App\Services\Mobile\PushRelay;
use App\Services\Notify\Notifier;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\SignsAsPhone;
use Tests\TestCase;

class MobilePushTest extends TestCase
{
    use RefreshDatabase;
    use SignsAsPhone;

    private const RELAY = 'https://push.example.com';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Features::setMobile(true);
        PushRelay::configure(self::RELAY.'/');
        $this->key = P256::generate();
        $this->faceId = P256::generate();
        $this->secret = random_bytes(32);
    }

    /** @param  list<string>  $events */
    private function registered(User $user, array $events = ['problems']): MobileDevice
    {
        [$this->key, $this->faceId] = [P256::generate(), P256::generate()];
        $device = $this->device($user);
        $device->update(['push_relay' => self::RELAY, 'push_id' => 'reg-'.$user->id.'-0123456789', 'push_key' => str_repeat('k', 43), 'push_secret' => base64_encode($this->secret), 'push_events' => $events]);

        return $device;
    }

    /** @return array<string, mixed> what the phone reads */
    private function open(string $sealed, string $device): array
    {
        $raw = (string) base64_decode($sealed, true);
        $plain = openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', $this->secret, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, -16), "wspanel-push-v1\n".$device);

        return json_decode((string) $plain, true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_a_phone_registers_and_its_keys_are_stored_encrypted_and_never_returned(): void
    {
        $device = $this->device(User::factory()->create());
        $body = ['relay' => self::RELAY, 'registration' => 'registration-000001', 'send_key' => str_repeat('s', 43), 'secret' => base64_encode($this->secret), 'events' => ['problems', 'deploys']];
        $put = fn (array $with) => $this->phone('PUT', '/api/app/v1/session/push', ['device' => $device->id, 'body' => json_encode($with + $body)]);

        $put(['relay' => 'https://evil.example.com'])->assertConflict()->assertJsonPath('error', 'push_unavailable');
        $put(['secret' => base64_encode('short')])->assertUnprocessable();
        $put(['events' => ['nonsense']])->assertUnprocessable();
        $answer = $put([])->assertOk()->assertJsonPath('data.registered', true)->assertJsonPath('data.events', ['problems', 'deploys']);
        $this->assertStringNotContainsString($body['send_key'], (string) $answer->getContent());
        $row = (array) DB::table('mobile_devices')->first();
        $this->assertStringNotContainsString($body['send_key'], (string) $row['push_key']);
        $this->assertStringNotContainsString($body['secret'], (string) $row['push_secret']);

        $this->phone('GET', '/api/app/v1/session', ['device' => $device->id])->assertJsonPath('data.push.relay', self::RELAY)->assertJsonPath('data.push.registration', 'registration-000001');
        $this->phone('DELETE', '/api/app/v1/session/push', ['device' => $device->id])->assertNoContent();
        $this->assertNull($device->fresh()->push_secret);
        $this->phone('POST', '/api/app/v1/session/push/test', ['device' => $device->id])->assertConflict();
    }

    public function test_the_relay_gets_only_a_sealed_content(): void
    {
        Http::fake([self::RELAY.'/*' => Http::response(['data' => []], 202)]);
        $device = $this->registered(User::factory()->create());
        app(Notifier::class)->broadcast('problems', null, 'Problém: tajny.cz neodpovídá', str_repeat('ř', 5000));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) use ($device) {
            $this->assertSame(self::RELAY.PushRelay::PATH, $r->url());
            $this->assertSame('Bearer '.str_repeat('k', 43), $r->header('Authorization')[0]);
            $this->assertStringNotContainsString('tajny', $r->body());
            $this->assertSame(['registration', 'id', 'urgent', 'sealed'], array_keys($r->data()));
            $this->assertLessThanOrEqual(PushRelay::MAX_SEALED, strlen($r['sealed']));
            $m = $this->open($r['sealed'], $device->id);

            return $m['title'] === 'Problém: tajny.cz neodpovídá' && mb_strlen($m['body']) === 500 && $m['id'] === $r['id'] && $m['event'] === 'problems';
        });
        $this->assertNotNull($device->fresh()->push_sent_at);
    }

    public function test_the_longest_content_fits_whatever_it_is_made_of(): void
    {
        $device = $this->registered(User::factory()->create());
        foreach (['🚨', "\u{1}", '"'] as $char) {
            $sealed = PushRelay::seal($device, ['id' => 'x', 'event' => 'problems', 'title' => str_repeat($char, 999), 'body' => str_repeat($char, 9999), 'at' => now()->toIso8601String()]);
            $this->assertLessThanOrEqual(PushRelay::MAX_SEALED, strlen($sealed));
            $this->assertStringStartsWith($char, $this->open($sealed, $device->id)['title']);
        }
    }

    public function test_only_those_whom_it_concerns_and_who_want_it_are_told(): void
    {
        Queue::fake();
        [$a, $b] = Client::factory()->count(2)->create();
        $admin = $this->registered(User::factory()->create());
        $own = $this->registered(User::factory()->forClient($a)->create());
        $this->registered(User::factory()->forClient($b)->create());
        $this->registered(User::factory()->create(), ['deploys']);
        $revoked = $this->registered(User::factory()->create());
        app(ManageMobileDevices::class)->revoke($revoked);

        app(Notifier::class)->broadcast('problems', $a->id, 't');
        $this->assertEqualsCanonicalizing([$admin->id, $own->id], Queue::pushed(SendPush::class)->map->deviceId->all());
        $this->assertNull($revoked->fresh()->push_secret);

        Features::setMobile(false);
        app(Notifier::class)->broadcast('problems', $a->id, 't');
        Queue::assertPushed(SendPush::class, 2);
    }

    public function test_a_phone_removed_while_a_notification_waits_gets_nothing(): void
    {
        Http::fake();
        $device = $this->registered(User::factory()->create());
        $job = new SendPush($device->id, ['id' => 'x', 'event' => 'problems', 'title' => 't', 'body' => '', 'at' => '']);
        app(ManageMobileDevices::class)->revoke($device);
        $job->handle(app(PushRelay::class));
        Http::assertNothingSent();
    }

    public function test_an_outage_is_retried_and_a_dead_registration_forgotten(): void
    {
        $device = $this->registered(User::factory()->create());
        $message = ['id' => 'x', 'event' => 'problems', 'title' => 't', 'body' => '', 'at' => ''];
        Http::fakeSequence()->push('', 503)->push('', 429, ['Retry-After' => '120'])->push('', 422)->push('', 410);

        foreach ([30, 120] as $delay) {
            $log = NotificationLog::note(['event' => 'problems', 'title' => 't', 'body' => '', 'status' => 'waiting']);
            $job = (new SendPush($device->id, $message, $log))->withFakeQueueInteractions();
            $job->handle(app(PushRelay::class));
            $job->assertReleased($delay);
            $this->assertSame('waiting', NotificationLog::find($log)->status);
            $this->assertNotNull(NotificationLog::find($log)->error);
            $this->assertNotNull($device->fresh()->push_id);
        }
        $job = (new SendPush($device->id, $message, $log))->withFakeQueueInteractions();
        $job->handle(app(PushRelay::class));
        $job->assertNotReleased();
        $this->assertSame('failed', NotificationLog::find($log)->status);
        $this->assertSame('HTTP 422', $device->fresh()->push_error);

        $job->handle(app(PushRelay::class));
        $this->assertNull($device->fresh()->push_id);
    }

    public function test_changing_the_relay_forgets_the_registrations(): void
    {
        $device = $this->registered(User::factory()->create());
        PushRelay::configure(self::RELAY);
        $this->assertTrue($device->fresh()->hasPush());
        PushRelay::configure('https://other.example.com');
        $this->assertNull($device->fresh()->push_key);
        PushRelay::configure('http://insecure.example.com');
        $this->assertNull(PushRelay::url());
    }

    public function test_only_an_administrator_sets_the_relay(): void
    {
        $this->actingAs(User::factory()->forClient()->create());
        $this->get(ModulesPage::url())->assertForbidden();
        $this->actingAs(User::factory()->create());
        Livewire::test(ModulesPage::class)->assertSee('Notifikace do telefonu');
    }
}
