<?php

namespace App\Services\Notify;

use App\Actions\Server\ManageMirror;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Support\ServerTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * A restart of the server: told a moment before it, when a command planned
 * it, and once the server runs again, with how long it was away. A server
 * that went down without a command (a crash, a power cut) says that instead.
 */
class Restarts
{
    /** The run of the server seen last (its boot id); this node's own. */
    public const BOOT = 'alerts.boot';

    /** The restart that is under way, or an unexpected one a moment ago: {title, body, scheduled|until}. */
    public const STATE = 'alerts.restart';

    /** A planned restart is announced this long before it (seconds): panel:alerts runs every minute. */
    private const SOON = 90;

    /** The monitoring outside sees an unexpected restart for this long (seconds). */
    private const SHOWN = 300;

    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{title: string, body: string}|null for the monitoring outside */
    public static function current(): ?array
    {
        $state = Setting::get(self::STATE);

        return is_array($state) ? $state : null;
    }

    /** Before panel:alerts notes its own time: the last one is this server's last sign of life. */
    public function announce(Notifier $notifier): void
    {
        $boot = rescue(fn () => $this->agent->call('sys.boot'), [], report: false);
        if (blank($boot['boot_id'] ?? null)) {
            return;
        }
        $known = Setting::get(self::BOOT);
        if ($known !== $boot['boot_id']) {
            Setting::put(self::BOOT, $boot['boot_id']);
            Setting::put(self::STATE, null);
            if (is_string($known)) {
                $this->back($notifier, $boot, $known);
            }

            return;
        }
        $this->ahead($notifier, $boot);
    }

    /** @param  array<string, mixed>  $boot */
    private function ahead(Notifier $notifier, array $boot): void
    {
        $state = self::current();
        $scheduled = (string) ($boot['scheduled'] ?? '');
        if ($state !== null && (isset($state['until']) ? now()->gte($state['until']) : $scheduled !== $state['scheduled'])) {
            Setting::put(self::STATE, null); // told long enough, called off or put off
            $state = null;
        }
        if ($scheduled === '' || $state !== null || Carbon::parse($scheduled)->gt(now()->addSeconds(self::SOON))) {
            return;
        }
        $title = __('Server :name se restartuje', ['name' => $boot['hostname'] ?? '']);
        $body = __('Plánovaný restart v :time.', ['time' => ServerTime::at($scheduled)->format('H:i')]).' '
            .(app(ManageMirror::class)->role() === 'standby'
                ? __('Weby běží na druhém serveru dál.')
                : __('Weby budou chvíli nedostupné.')).' '
            .__('Až server znovu poběží, přijde další zpráva.');
        Setting::put(self::STATE, ['title' => $title, 'body' => $body, 'scheduled' => $scheduled]);
        $notifier->broadcast('problems', null, $title, $body, why: 'restart');
    }

    /** @param  array<string, mixed>  $boot */
    private function back(Notifier $notifier, array $boot, string $known): void
    {
        $up = Carbon::parse($boot['booted_at'] ?? now());
        $name = ['name' => $boot['hostname'] ?? ''];
        if (($boot['shutdown']['boot_id'] ?? null) === $known) {
            $down = Carbon::parse($boot['shutdown']['at']);
            $notifier->broadcast('resolved', null, __('Server :name po restartu znovu běží', $name),
                __('Vypnul se v :from, znovu se spustil v :to (za :took).', self::times($down, $up)), why: 'restart');

            return;
        }
        $title = __('Server :name se nečekaně restartoval', $name);
        $seen = Setting::get('alerts.checked_at');
        $body = (is_string($seen) && ($seen = Carbon::parse($seen))->lt($up)
            ? __('Naposledy o sobě dal vědět v :from, znovu se spustil v :to.', self::times($seen, $up))
            : __('Znovu se spustil v :to.', self::times($up, $up)))
            .' '.__('Nevypnul ho žádný příkaz: mohl spadnout nebo přijít o proud.');
        Setting::put(self::STATE, ['title' => $title, 'body' => $body, 'until' => now()->addSeconds(self::SHOWN)->toIso8601String()]);
        $notifier->broadcast('problems', null, $title, $body, why: 'restart');
    }

    /** @return array{from: string, to: string, took: string} */
    private static function times(CarbonInterface $from, CarbonInterface $to): array
    {
        $format = ServerTime::at($from)->isSameDay(ServerTime::at($to)) ? 'H:i:s' : 'j. n. H:i:s';

        return ['from' => ServerTime::at($from)->format($format), 'to' => ServerTime::at($to)->format($format),
            'took' => $from->diffForHumans($to, ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2])];
    }
}
