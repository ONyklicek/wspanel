<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * What of the panel's database belongs to this node only, kept across a
 * mirror's promotion (the agent runs it): the promotion replaces the whole
 * database with the primary's, but game servers are each node's own (never
 * copied, never applied on the other node). "export" writes this node's
 * rows before the database is replaced; "import" (after the migrations)
 * drops the other node's game servers from the new database and puts this
 * node's back, with their ids (the agent keeps their files under them).
 * A game server's client is matched by its Linux group (the same on both
 * nodes); without a match the game server has no client.
 *
 * So is who watches this node from outside (KEYS) and what it has reported:
 * with the primary's address and key both nodes would speak as one, and the
 * silence of the one that went down would go unnoticed.
 */
#[Signature('panel:mirror-node-local {action : export|import} {path : the JSON file}')]
#[Description('Keep this node\'s own rows (game servers) across a mirror promotion')]
class MirrorNodeLocal extends Command
{
    /** Not monitor.error_sites: sites, whose ids are the primary's. */
    private const KEYS = ['heartbeat.url', 'heartbeat.last', 'monitor.url', 'monitor.key', 'monitor.state', 'monitor.pending', 'monitor.last'];

    public function handle(): int
    {
        $path = (string) $this->argument('path');

        return match ((string) $this->argument('action')) {
            'export' => $this->export($path),
            'import' => $this->import($path),
            default => $this->fail('action: export or import'),
        };
    }

    private function export(string $path): int
    {
        $rows = DB::table('game_servers')->get()->map(fn ($r) => (array) $r)->all();
        $alerts = DB::table('alert_states')->get()->map(fn ($r) => (array) $r)->all();
        $groups = DB::table('clients')->pluck('linux_group', 'id')->all();
        $withGroup = fn (array $r) => $r + ['client_linux_group' => $r['client_id'] !== null ? ($groups[$r['client_id']] ?? null) : null];
        $rows = array_map($withGroup, $rows);
        $alerts = array_map($withGroup, $alerts);
        $settings = DB::table('settings')->whereIn('key', self::KEYS)->get()->map(fn ($r) => (array) $r)->all();
        // Encrypted with this node's APP_KEY, which the primary's replaces.
        $monitorKey = Setting::get('monitor.key');
        $monitorKey = is_string($monitorKey) ? rescue(fn () => Crypt::decryptString($monitorKey), null, report: false) : null;
        $json = json_encode(['format' => 1, 'game_servers' => $rows, 'settings' => $settings, 'monitor_key' => $monitorKey, 'alerts' => $alerts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $tmp = $path.'.tmp';
        @unlink($tmp);
        // It holds a key: nobody else's from the first byte.
        $mask = umask(0077);
        $written = file_put_contents($tmp, $json);
        umask($mask);
        if ($written === false || ! rename($tmp, $path)) {
            $this->error("cannot write {$path}");

            return self::FAILURE;
        }
        @chmod($path, 0600);
        $this->info(count($rows).' game servers of this node kept');

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $data */
    private function importWatching(array $data): void
    {
        if (! array_key_exists('settings', $data)) {
            return; // written by an older version
        }
        DB::table('settings')->whereIn('key', self::KEYS)->delete();
        DB::table('settings')->insert(array_values(array_filter((array) $data['settings'], fn (array $r) => $r['key'] !== 'monitor.key')));
        if (is_string($data['monitor_key'] ?? null)) {
            Setting::put('monitor.key', Crypt::encryptString($data['monitor_key']));
        }
        // What this node has announced: it says when that is resolved, and
        // not what the primary announced.
        DB::table('alert_states')->delete();
        // By the Linux group: this node's number of a client may be another
        // client's in the primary's database.
        $clients = DB::table('clients')->whereNotNull('linux_group')->pluck('id', 'linux_group')->all();
        foreach ((array) ($data['alerts'] ?? []) as $r) {
            $r['client_id'] = $clients[$r['client_linux_group'] ?? ''] ?? null; // null: the administrator only
            unset($r['id'], $r['client_linux_group']);
            DB::table('alert_states')->insert($r);
        }
    }

    private function import(string $path): int
    {
        if (! is_file($path)) {
            $this->error("{$path} does not exist (nothing was exported)");

            return self::FAILURE;
        }
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $rows = (array) ($data['game_servers'] ?? []);
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('game_servers'));
        $unmatched = 0;
        DB::transaction(function () use ($data, $rows, $columns, &$unmatched) {
            $this->importWatching($data);
            // The other node's game servers run there, not here.
            DB::table('game_servers')->delete();
            $clients = DB::table('clients')->whereNotNull('linux_group')->pluck('id', 'linux_group')->all();
            foreach ($rows as $r) {
                $group = $r['client_linux_group'] ?? null;
                $r['client_id'] = $group !== null ? ($clients[$group] ?? null) : null;
                if ($group !== null && $r['client_id'] === null) {
                    $unmatched++;
                }
                DB::table('game_servers')->insert(array_intersect_key($r, $columns));
            }
        });
        if ($unmatched > 0) {
            $this->warn("{$unmatched} game servers lost their client (no client with the same Linux group on the primary)");
        }
        $this->info(count($rows).' game servers of this node restored');

        return self::SUCCESS;
    }
}
