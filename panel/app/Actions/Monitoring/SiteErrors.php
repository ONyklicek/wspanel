<?php

namespace App\Actions\Monitoring;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteErrorHour;
use App\Models\SiteErrorIssue;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Notifier;
use App\Support\CurrentClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Application errors of the sites (the agent reads their logs): issues added
 * up across runs, a resolved issue that happens again reopened, and a new or
 * returning one announced.
 */
class SiteErrors
{
    /** Days the hourly counts and untouched issues are kept. */
    public const KEEP_DAYS = 30;

    /** At most this many issues of one site are announced per run (a flood is one message). */
    public const ANNOUNCE_PER_RUN = 3;

    public function __construct(private readonly AgentClient $agent, private readonly Notifier $notifier) {}

    /** What a person decided about an issue: open, resolved (told again when it returns) or ignored. */
    public function setStatus(SiteErrorIssue $issue, string $status): void
    {
        abort_unless(in_array($status, ['open', 'resolved', 'ignored'], true), 422);
        $issue->update(['status' => $status, 'resolved_at' => $status === 'resolved' ? now() : null]);
    }

    public function collectAll(): int
    {
        $n = 0;
        foreach (CurrentClient::unrestricted(fn () => Site::acrossClients()->where('status', SiteStatus::Active)->servedHere()->get()) as $site) {
            try {
                $this->collect($site);
                $n++;
            } catch (AgentException) {
                // next run
            }
        }
        CurrentClient::unrestricted(function () {
            SiteErrorHour::query()->where('hour', '<', now()->subDays(self::KEEP_DAYS))->delete();
            SiteErrorIssue::query()->whereIn('status', ['resolved', 'ignored'])->where('last_seen', '<', now()->subDays(self::KEEP_DAYS))->delete();
        });

        return $n;
    }

    /**
     * @return list<SiteErrorIssue> issues that are new or came back
     *
     * @throws AgentException
     */
    public function collect(Site $site): array
    {
        $news = [];
        for ($round = 0; $round < 5; $round++) {
            $out = $this->agent->call('site.errors', ['domain' => $site->domain]);
            foreach ($out['issues'] ?? [] as $i) {
                if (($issue = $this->add($site, $i)) !== null) {
                    $news[$issue->id] = $issue;
                }
            }
            if (! ($out['more'] ?? false)) {
                break;
            }
        }
        $this->announce($site, array_values($news));

        return array_values($news);
    }

    /**
     * @param  array<string, mixed>  $i
     * @return SiteErrorIssue|null the issue when it is new or came back
     */
    private function add(Site $site, array $i): ?SiteErrorIssue
    {
        return DB::transaction(function () use ($site, $i) {
            $issue = SiteErrorIssue::query()->firstOrNew(['site_id' => $site->id, 'fingerprint' => (string) $i['fingerprint']]);
            $first = Carbon::createFromTimestampUTC((int) $i['first']);
            $last = Carbon::createFromTimestampUTC((int) $i['last']);
            $news = ! $issue->exists || $issue->status === 'resolved';
            if (! $issue->exists) {
                $issue->fill(['first_seen' => $first, 'first_release' => $i['release'] ?? null, 'count' => 0, 'status' => 'open']);
            } elseif ($issue->status === 'resolved') {
                $issue->fill(['status' => 'open', 'resolved_at' => null]); // back again: a regression
            }
            if ($issue->last_seen === null || $last->greaterThanOrEqualTo($issue->last_seen)) {
                $issue->fill(['level' => $i['level'], 'type' => Str::limit((string) $i['type'], 250, ''), 'message' => Str::limit((string) $i['message'], 2000),
                    'location' => Str::limit((string) $i['location'], 990, ''), 'source' => $i['source'], 'trace' => array_slice($i['trace'] ?? [], 0, 40),
                    'last_seen' => $last, 'last_release' => $i['release'] ?? $issue->last_release]);
            }
            $issue->count += (int) $i['count'];
            $issue->save();
            foreach ($i['hours'] ?? [] as $hour => $count) {
                $row = SiteErrorHour::query()->firstOrNew(['site_id' => $site->id, 'hour' => Carbon::createFromTimestampUTC((int) $hour)]);
                $field = $i['level'] === 'warning' ? 'warnings' : 'errors';
                $row->{$field} = (int) $row->{$field} + (int) $count;
                $row->save();
            }

            return $news && $issue->status !== 'ignored' ? $issue : null;
        });
    }

    /** @param  list<SiteErrorIssue>  $issues */
    private function announce(Site $site, array $issues): void
    {
        $errors = array_values(array_filter($issues, fn (SiteErrorIssue $i) => $i->level === 'error'));
        if ($errors === []) {
            return;
        }
        $lines = array_map(fn (SiteErrorIssue $i) => ($i->wasRecentlyCreated ? __('Nová chyba') : __('Chyba se vrátila')).': '.$i->type.': '.Str::limit($i->message, 160)
            .($i->location !== '' ? "\n  ".$i->location : ''), array_slice($errors, 0, self::ANNOUNCE_PER_RUN));
        $more = count($errors) - self::ANNOUNCE_PER_RUN;
        $this->notifier->broadcast('problems', $site->client_id, __('Chyby aplikace na :domain', ['domain' => $site->domain]),
            implode("\n", $lines).($more > 0 ? "\n".__('a :n dalších', ['n' => $more]) : ''));
    }

    /**
     * Errors per hour over the last $hours (the tab's chart).
     *
     * @return array<string, array{errors: int, warnings: int}>
     */
    public function series(Site $site, int $hours): array
    {
        $since = now()->subHours($hours)->startOfHour();
        $byDay = $hours > 72;
        $fmt = $byDay ? 'j. n.' : 'j. n. H:00';
        $series = [];
        for ($t = $since->copy(); $t <= now(); $byDay ? $t->addDay() : $t->addHour()) {
            $series[$t->format($fmt)] = ['errors' => 0, 'warnings' => 0];
        }
        foreach (SiteErrorHour::query()->where('site_id', $site->id)->where('hour', '>=', $since)->get() as $r) {
            $label = $r->hour->copy()->setTimezone(config('app.timezone'))->format($fmt);
            $series[$label] ??= ['errors' => 0, 'warnings' => 0];
            $series[$label]['errors'] += $r->errors;
            $series[$label]['warnings'] += $r->warnings;
        }

        return $series;
    }
}
