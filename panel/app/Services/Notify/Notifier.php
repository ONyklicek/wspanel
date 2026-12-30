<?php

namespace App\Services\Notify;

use App\Enums\NotificationChannelType;
use App\Jobs\SendPush;
use App\Models\MobileDevice;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Models\User;
use App\Services\Mobile\PushRelay;
use App\Support\Features;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one message to the channels that want it: e-mail through the local
 * Postfix, Slack and Discord webhooks, a Telegram bot. A failing channel is
 * marked (last_error) and never stops the others.
 */
class Notifier
{
    /**
     * @param  string  $event  problems | resolved | deploys | logins
     * @param  int|null  $clientId  the owner (null = the server: administrators only)
     * @param  bool  $admins  false: only the owner's users, the administrators are told in their own words
     * @param  string  $why  the rule that sent it, for the history (NotificationLog::WHY)
     */
    public function broadcast(string $event, ?int $clientId, string $title, string $body = '', bool $admins = true, string $why = ''): int
    {
        $sent = $tried = 0;
        $log = ['event' => $event, 'why' => $why, 'client_id' => $clientId, 'title' => $title, 'body' => $body];
        // A suspended client's users are signed out of everything, notifications included.
        $users = User::query()->with('client')->get()->filter(fn (User $u) => $u->isAdmin() ? $admins : ($clientId !== null && $u->client_id === $clientId && $u->client !== null && $u->client->suspended_at === null));
        foreach (NotificationChannel::withoutGlobalScopes()->whereIn('user_id', $users->pluck('id'))->where('enabled', true)->get() as $channel) {
            if ($channel->wants($event)) {
                $tried++;
                $sent += $this->deliver($channel, $log) ? 1 : 0;
            }
        }
        $tried += $this->push($users, $log);
        if ($tried === 0) {
            NotificationLog::note(['status' => 'nobody'] + $log);
        }

        return $sent;
    }

    /**
     * To the phones of these users that want it, through the queue: a relay
     * that is away must not hold up the other channels.
     *
     * @param  Collection<int, User>  $users
     * @param  array<string, mixed>  $log
     * @return int how many phones
     */
    private function push(Collection $users, array $log): int
    {
        $event = $log['event'];
        if (! Features::mobile() || PushRelay::url() === null) {
            return 0;
        }
        $phones = 0;
        $message = ['id' => (string) Str::uuid(), 'event' => $event, 'title' => $log['title'], 'body' => $log['body'], 'at' => now()->toIso8601String()];
        foreach (MobileDevice::acrossUsers()->active()->whereIn('user_id', $users->pluck('id'))->whereNotNull('push_id')->get() as $device) {
            if ($device->hasPush() && in_array($event, $device->push_events ?? [], true)) {
                $phones++;
                SendPush::dispatch($device->id, $message, NotificationLog::note(['status' => 'waiting', 'user_id' => $device->user_id, 'channel' => 'push', 'channel_name' => (string) $device->name] + $log));
            }
        }

        return $phones;
    }

    /** The test message of a channel. */
    public function send(NotificationChannel $channel, string $title, string $body = ''): bool
    {
        return $this->deliver($channel, ['event' => 'test', 'why' => 'test', 'title' => $title, 'body' => $body]);
    }

    /** @param  array<string, mixed>  $log */
    private function deliver(NotificationChannel $channel, array $log): bool
    {
        $error = $this->transmit($channel, $log['title'], $log['body']);
        NotificationLog::note(['status' => $error === null ? 'sent' : 'failed', 'error' => $error, 'user_id' => $channel->user_id,
            'channel' => $channel->type->value, 'channel_name' => $channel->name] + $log);

        return $error === null;
    }

    /** @return string|null why it did not go through, without the channel's secrets */
    private function transmit(NotificationChannel $channel, string $title, string $body): ?string
    {
        $text = trim($title."\n".$body);
        $cfg = $channel->config;
        try {
            match ($channel->type) {
                NotificationChannelType::Email => Mail::raw($text."\n\n— WSPanel ".config('app.url'), fn ($m) => $m->to($cfg['address'])->subject('[WSPanel] '.$title)),
                NotificationChannelType::Slack => Http::timeout(10)->post($cfg['url'], ['text' => $text])->throw(),
                NotificationChannelType::Discord => Http::timeout(10)->post($cfg['url'], ['content' => mb_substr($text, 0, 1900)])->throw(),
                NotificationChannelType::Telegram => Http::timeout(10)->post('https://api.telegram.org/bot'.$cfg['token'].'/sendMessage', ['chat_id' => $cfg['chat_id'], 'text' => $text])->throw(),
                // ntfy.sh only (a fixed host, like the webhooks): the topic is the channel.
                NotificationChannelType::Ntfy => Http::timeout(10)
                    ->withHeaders(array_filter(['Title' => mb_substr('WSPanel: '.$title, 0, 250), 'Tags' => 'computer',
                        'Authorization' => filled($cfg['token'] ?? null) ? 'Bearer '.$cfg['token'] : null]))
                    ->withBody(mb_substr($body !== '' ? $body : $title, 0, 3500), 'text/plain')
                    ->post('https://ntfy.sh/'.$cfg['topic'])->throw(),
            };
            $channel->forceFill(['last_sent_at' => now(), 'last_error' => null])->saveQuietly();

            return null;
        } catch (Throwable $e) {
            $secrets = array_filter([$cfg['url'] ?? '', $cfg['token'] ?? '', $cfg['topic'] ?? ''], fn ($s) => is_string($s) && $s !== '');
            $error = mb_substr(str_replace($secrets, '***', $e->getMessage()), 0, 500);
            $channel->forceFill(['last_error' => $error])->saveQuietly();

            return $error;
        }
    }
}
