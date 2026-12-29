<?php

namespace App\Services\Notify;

use App\Enums\NotificationChannelType;
use App\Jobs\SendPush;
use App\Models\MobileDevice;
use App\Models\NotificationChannel;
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
     * @param  string  $event  problems | resolved | deploys
     * @param  int|null  $clientId  the owner (null = the server: administrators only)
     * @param  bool  $admins  false: only the owner's users, the administrators are told in their own words
     */
    public function broadcast(string $event, ?int $clientId, string $title, string $body = '', bool $admins = true): int
    {
        $sent = 0;
        // A suspended client's users are signed out of everything, notifications included.
        $users = User::query()->with('client')->get()->filter(fn (User $u) => $u->isAdmin() ? $admins : ($clientId !== null && $u->client_id === $clientId && $u->client !== null && $u->client->suspended_at === null));
        foreach (NotificationChannel::withoutGlobalScopes()->whereIn('user_id', $users->pluck('id'))->where('enabled', true)->get() as $channel) {
            if ($channel->wants($event) && $this->send($channel, $title, $body)) {
                $sent++;
            }
        }

        $this->push($event, $users, $title, $body);

        return $sent;
    }

    /**
     * To the phones of these users that want it, through the queue: a relay
     * that is away must not hold up the other channels.
     *
     * @param  Collection<int, User>  $users
     */
    private function push(string $event, Collection $users, string $title, string $body): void
    {
        if (! Features::mobile() || PushRelay::url() === null) {
            return;
        }
        $message = ['id' => (string) Str::uuid(), 'event' => $event, 'title' => $title, 'body' => $body, 'at' => now()->toIso8601String()];
        foreach (MobileDevice::acrossUsers()->active()->whereIn('user_id', $users->pluck('id'))->whereNotNull('push_id')->get() as $device) {
            if ($device->hasPush() && in_array($event, $device->push_events ?? [], true)) {
                SendPush::dispatch($device->id, $message);
            }
        }
    }

    public function send(NotificationChannel $channel, string $title, string $body = ''): bool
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

            return true;
        } catch (Throwable $e) {
            $channel->forceFill(['last_error' => mb_substr(str_replace([(string) ($cfg['token'] ?? "\0"), (string) ($cfg['topic'] ?? "\0")], '***', $e->getMessage()), 0, 500)])->saveQuietly();

            return false;
        }
    }
}
