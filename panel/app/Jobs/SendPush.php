<?php

namespace App\Jobs;

use App\Models\MobileDevice;
use App\Models\NotificationLog;
use App\Services\Mobile\PushRelay;
use App\Support\Features;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One notification to one phone. Repeated while the relay is away, for an
 * hour at most: later it would only be old news. Its id stays the same, so
 * a repeated one replaces the first on the phone.
 */
class SendPush implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    /** Its record in the history; a job queued by an older version has none. */
    public ?string $logId = null;

    /** @param  array{id: string, event: string, title: string, body: string, at: string}  $message */
    public function __construct(public string $deviceId, public array $message, ?string $logId = null)
    {
        $this->logId = $logId;
        $this->until = now()->addHour()->getTimestamp();
    }

    private int $until;

    public function retryUntil(): DateTimeInterface
    {
        return now()->setTimestamp($this->until);
    }

    public function handle(PushRelay $relay): void
    {
        // As things are now, not when it was queued: a removed phone gets nothing more.
        $device = MobileDevice::acrossUsers()->active()->find($this->deviceId);
        if ($device === null || ! Features::mobile() || ! $device->hasPush() || $device->user === null || $device->user->client?->suspended_at !== null) {
            NotificationLog::settle($this->logId, 'dropped', __('Telefon je mezitím odebraný nebo má notifikace vypnuté.'));

            return;
        }
        $used = $device->push_id;
        $wait = min(600, 30 * 2 ** ($this->attempts() - 1));
        try {
            $response = $relay->send($device, $this->message);
        } catch (Throwable $e) {
            $this->remember($used, ['push_error' => $error = mb_substr($e->getMessage(), 0, 300)]);
            NotificationLog::settle($this->logId, 'waiting', $error);
            $this->release($wait);

            return;
        }
        if ($response->successful()) {
            $this->remember($used, ['push_error' => null, 'push_sent_at' => now()]);
            NotificationLog::settle($this->logId, 'sent');

            return;
        }
        $error = 'HTTP '.$response->status();
        if (in_array($response->status(), [401, 403, 404, 410], true)) {
            // The app is gone from the phone, or the registration is: the app makes a new one when opened.
            $this->remember($used, MobileDevice::NO_PUSH + ['push_error' => $error]);
            NotificationLog::settle($this->logId, 'failed', $error);

            return;
        }
        $this->remember($used, ['push_error' => $error]);
        $again = $response->status() === 429 || $response->serverError();
        NotificationLog::settle($this->logId, $again ? 'waiting' : 'failed', $error);
        if ($again) {
            $this->release(max($wait, min(1800, (int) $response->header('Retry-After'))));
        }
    }

    /** The hour is over, or the job broke. */
    public function failed(?Throwable $e): void
    {
        NotificationLog::settle($this->logId, 'failed', __('Předávací služba neodpověděla do hodiny.'));
    }

    /**
     * Only for the registration it was sent with: the phone may have made a new one meanwhile.
     *
     * @param  array<string, mixed>  $values
     */
    private function remember(string $pushId, array $values): void
    {
        MobileDevice::acrossUsers()->whereKey($this->deviceId)->where('push_id', $pushId)->update($values);
    }
}
