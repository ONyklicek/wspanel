<?php

namespace App\Actions\Sites;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use Illuminate\Support\Number;

/**
 * Compression of a site's answers: the edge compresses on the fly (zstd,
 * gzip; ManageEdge sets the level), and a classic site may keep a .br and a
 * .gz beside its static text files, made at each deploy or on demand here.
 * The probe shows what a visitor actually gets.
 */
class ManageCompression
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * The current release's copies made again (files edited since get new
     * ones) or, with $remove, taken away: in the background.
     *
     * @throws AgentException
     */
    public function precompress(Site $site, bool $remove = false): AgentTask
    {
        $job = $this->agent->call('site.precompress', ['domain' => $site->domain, 'remove' => $remove]);

        return AgentTasks::start($job, 'site.precompress', [
            'title' => $remove ? __('Odebrání předkomprimovaných souborů :domain', ['domain' => $site->domain]) : __('Předkomprese souborů :domain', ['domain' => $site->domain]),
            'done' => $remove ? __('Předkomprimované soubory odebrány') : __('Soubory předkomprimovány'),
        ], self::class.'@precompressed', subject: $site, key: 'site.precompress');
    }

    /** What the agent did, as the task's text. */
    public static function precompressed(AgentTask $task): void
    {
        if ($task->status !== AgentTask::DONE) {
            return;
        }
        $task->forceFill(['body' => self::describeStats((array) ($task->output['stats'] ?? []), (bool) ($task->output['removed_all'] ?? false))])->save();
    }

    /** @param array<string, mixed> $stats */
    public static function describeStats(array $stats, bool $removedAll = false): string
    {
        if ($removedAll) {
            return __('Odebráno :n souborů.', ['n' => (int) ($stats['removed'] ?? 0)]);
        }
        $orig = (int) ($stats['orig'] ?? 0);
        $packed = (int) ($stats['packed'] ?? 0);
        if ($orig === 0) {
            return __('Ve složce public/ není nic, co by se vyplatilo komprimovat (textové soubory nad 1 kB).');
        }

        return __('Nově :made, aktuálních :kept, odebráno :removed. :from → :to (úspora :pct %).', [
            'made' => (int) ($stats['made'] ?? 0),
            'kept' => (int) ($stats['kept'] ?? 0),
            'removed' => (int) ($stats['removed'] ?? 0),
            'from' => Number::fileSize($orig, 1),
            'to' => Number::fileSize($packed, 1),
            'pct' => (int) round(100 - $packed * 100 / $orig),
        ]).(($stats['brotli'] ?? true) ? '' : ' '.__('Jen .gz: balíček brotli se nepodařilo nainstalovat.'));
    }

    /**
     * What a visitor gets: the home page and the first stylesheet and script
     * it links, each without and with compression.
     *
     * @return list<array{path: string, status: int, type: string, encoding: string, size: int, transferred: int, error: string|null}>
     *
     * @throws AgentException
     */
    public function probe(Site $site): array
    {
        $out = $this->agent->call('site.compression', ['domain' => $site->domain]);

        return collect($out['probes'] ?? [])->map(fn (array $p) => [
            'path' => (string) ($p['path'] ?? '/'),
            'status' => (int) ($p['status'] ?? 0),
            'type' => trim(explode(';', (string) ($p['content_type'] ?? ''))[0]),
            'encoding' => (string) ($p['encoding'] ?? ''),
            'size' => (int) ($p['size'] ?? 0),
            'transferred' => (int) ($p['transferred'] ?? 0),
            'error' => $p['error'] ?? null,
        ])->values()->all();
    }

    /** One probe as a line: "/ · text/html · zstd · 48 kB → 9 kB (−81 %)". */
    public static function describeProbe(array $p): string
    {
        if ($p['error'] !== null) {
            return $p['path'].' · '.__('nedostupné: :e', ['e' => $p['error']]);
        }
        $head = $p['path'].' · '.($p['status'] >= 400 ? 'HTTP '.$p['status'].' · ' : '').($p['type'] ?: '?');
        if ($p['encoding'] === '' || $p['transferred'] >= $p['size']) {
            return $head.' · '.__('nekomprimováno').' · '.Number::fileSize($p['size'], 1);
        }
        // Brotli never comes from the edge itself: it is a file made beforehand.
        $how = $p['encoding'] === 'br' ? __('br (předkomprimovaný soubor)') : $p['encoding'];

        return $head.' · '.$how.' · '.Number::fileSize($p['size'], 1).' → '.Number::fileSize($p['transferred'], 1)
            .' (−'.(int) round(100 - $p['transferred'] * 100 / max(1, $p['size'])).' %)';
    }

    /** The site's setting as a line. */
    public static function describe(Site $site): string
    {
        $e = $site->edge_settings ?? [];
        $level = match ($e['compression'] ?? '') {
            'off' => __('vypnutá'),
            'fast' => __('zstd + gzip, rychlá'),
            'strong' => __('zstd + gzip, silnější'),
            default => __('zstd + gzip'),
        };

        return __('Za běhu: :level', ['level' => $level]).(($e['precompress'] ?? false) ? ' · '.__('předkomprese .br/.gz při deployi') : '');
    }
}
