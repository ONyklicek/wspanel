<?php

namespace App\Console\Commands;

use App\Actions\Security\SshLogins;
use App\Models\Setting;
use App\Services\Mobile\ServerIdentity;
use App\Services\Notify\Restarts;
use App\Services\Notify\UpdateWindow;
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
 * A client is matched by its Linux group and the time it was created: a copy
 * of the same client has both, while the group alone is only its number
 * (wsc_7), which another client may have on the other node. Without a match
 * the row has no client (the administrator's only).
 *
 * So is who watches this node from outside (KEYS) and what it has reported:
 * with the primary's address and key both nodes would speak as one, and the
 * silence of the one that went down would go unnoticed. And whether it has
 * the game servers module at all.
 *
 * The history of notifications is joined: the primary's stays, this node's is
 * added (each record says which server sent it).
 *
 * Locks are nobody's: they came with the database from what ran on the primary
 * when it was copied, and would hold the same tasks here (panel:alerts, a day).
 *
 * And the phones paired with this node, with the key it proves itself to them
 * with: each node's panel has its own address, and a phone refuses an address
 * that answers with another server's key. A phone acts as its user, who is
 * therefore matched by e-mail, role and client, and a phone paired before the
 * primary removed all of that user's (a new password) does not come back.
 */
#[Signature('panel:mirror-node-local {action : export|import} {path : the JSON file}')]
#[Description('Keep this node\'s own rows (game servers, paired phones) across a mirror promotion')]
class MirrorNodeLocal extends Command
{
    /** Not monitor.error_sites: sites, whose ids are the primary's. */
    private const KEYS = ['heartbeat.url', 'heartbeat.last', 'monitor.url', 'monitor.key', 'monitor.state', 'monitor.pending', 'monitor.last',
        SshLogins::SINCE, SshLogins::SEEN, UpdateWindow::SEEN, SendAlerts::TAKEOVER, Restarts::BOOT, Restarts::STATE,
        'feature.games'];

    /** The mobile app; the identity's private key is encrypted, so it goes apart. */
    private const MOBILE_KEYS = ['feature.mobile', 'mobile.push_relay'];

    private const NOTIFICATIONS = 2000;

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
        $clients = array_flip($this->clients());
        $withClient = fn (array $r) => $r + ['client' => $clients[$r['client_id'] ?? 0] ?? null];
        $rows = array_map($withClient, $rows);
        $alerts = array_map($withClient, $alerts);
        $settings = DB::table('settings')->whereIn('key', self::KEYS)->get()->map(fn ($r) => (array) $r)->all();
        // Encrypted with this node's APP_KEY, which the primary's replaces.
        $monitorKey = Setting::get('monitor.key');
        $monitorKey = is_string($monitorKey) ? rescue(fn () => Crypt::decryptString($monitorKey), null, report: false) : null;
        $json = json_encode(['format' => 1, 'game_servers' => $rows, 'settings' => $settings, 'monitor_key' => $monitorKey, 'alerts' => $alerts, 'mobile' => $this->mobile(), 'notifications' => $this->notifications()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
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

    /** @return list<array<string, mixed>> the newest, so that the file stays small */
    private function notifications(): array
    {
        $clients = array_flip($this->clients());
        $users = array_flip($this->users());

        return array_values(DB::table('notification_log')->orderByDesc('created_at')->limit(self::NOTIFICATIONS)->get()
            ->map(fn ($r) => ['client' => $clients[$r->client_id ?? 0] ?? null, 'user' => $users[$r->user_id ?? 0] ?? null] + (array) $r)->all());
    }

    /** @param  array<string, mixed>  $data */
    private function importNotifications(array $data): void
    {
        $clients = $this->clients();
        $users = $this->users();
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('notification_log'));
        $rows = array_map(fn (array $r) => array_intersect_key(['client_id' => $clients[$r['client'] ?? ''] ?? null, 'user_id' => $users[$r['user'] ?? ''] ?? null] + $r, $columns), (array) ($data['notifications'] ?? []));
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('notification_log')->insertOrIgnore($chunk); // a record both have stays the primary's
        }
    }

    /** @return array<string, int> the clients by what names the same one on both nodes */
    private function clients(): array
    {
        return DB::table('clients')->whereNotNull('linux_group')->whereNotNull('created_at')->get(['id', 'linux_group', 'created_at'])
            ->mapWithKeys(fn ($c) => ["{$c->linux_group} {$c->created_at}" => (int) $c->id])->all();
    }

    /**
     * What is encrypted goes out readable: the primary's APP_KEY replaces this node's.
     *
     * @return array<string, mixed>
     */
    private function mobile(): array
    {
        $identity = Setting::get(ServerIdentity::SETTING);
        if (is_array($identity)) {
            $private = $this->decrypted($identity['private'] ?? null);
            $identity = $private === null ? null : ['private' => $private, 'public' => $identity['public']];
        }
        $users = array_flip($this->users());

        return [
            'settings' => DB::table('settings')->whereIn('key', self::MOBILE_KEYS)->get()->map(fn ($r) => (array) $r)->all(),
            'identity' => $identity,
            'devices' => DB::table('mobile_devices')->get()->map(fn ($r) => [
                'push_key' => $this->decrypted($r->push_key), 'push_secret' => $this->decrypted($r->push_secret), 'user' => $users[$r->user_id] ?? null,
            ] + (array) $r)->all(),
        ];
    }

    /** @return array<string, int> the users by what names the same one, with the same rights, on both nodes */
    private function users(): array
    {
        $clients = array_flip($this->clients());

        return DB::table('users')->get(['id', 'email', 'role', 'client_id'])->mapWithKeys(function ($u) use ($clients) {
            $client = $u->client_id === null ? '' : ($clients[$u->client_id] ?? "unknown {$u->client_id}");

            return [json_encode([$u->email, $u->role ?? 'admin', $client], JSON_THROW_ON_ERROR) => (int) $u->id];
        })->all();
    }

    private function decrypted(mixed $value): ?string
    {
        return is_string($value) ? rescue(fn () => Crypt::decryptString($value), null, report: false) : null;
    }

    /** @param  array<string, mixed>  $data */
    private function importMobile(array $data): void
    {
        if (! is_array($data['mobile'] ?? null)) {
            return; // written by an older version
        }
        $mobile = $data['mobile'];
        DB::table('settings')->whereIn('key', [...self::MOBILE_KEYS, ServerIdentity::SETTING])->delete();
        DB::table('settings')->insert($mobile['settings']);
        if (is_array($mobile['identity'])) {
            Setting::put(ServerIdentity::SETTING, ['private' => Crypt::encryptString($mobile['identity']['private']), 'public' => $mobile['identity']['public']]);
        }
        // The other node's phones talk to its address, its QR codes carry its key.
        DB::table('mobile_pairings')->delete();
        DB::table('mobile_devices')->delete();
        $users = $this->users();
        $revoked = DB::table('users')->whereNotNull('phones_revoked_at')->pluck('phones_revoked_at', 'id');
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('mobile_devices'));
        $lost = 0;
        foreach ($mobile['devices'] as $r) {
            $r['user_id'] = $users[$r['user'] ?? ''] ?? null;
            if ($r['user_id'] === null || (string) $r['created_at'] <= (string) ($revoked[$r['user_id']] ?? '')) {
                $lost++;

                continue;
            }
            foreach (['push_key', 'push_secret'] as $key) {
                $r[$key] = is_string($r[$key]) ? Crypt::encryptString($r[$key]) : null;
            }
            DB::table('mobile_devices')->insert(array_intersect_key($r, $columns));
        }
        if ($lost > 0) {
            $this->warn("{$lost} phones were left out (their user is not the same on the primary, or has a new password)");
        }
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
        $clients = $this->clients();
        foreach ((array) ($data['alerts'] ?? []) as $r) {
            $r['client_id'] = $clients[$r['client'] ?? ''] ?? null;
            unset($r['id'], $r['client']);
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
            DB::table('cache_locks')->delete();
            $this->importWatching($data);
            $this->importMobile($data);
            $this->importNotifications($data);
            // The other node's game servers run there, not here.
            DB::table('game_servers')->delete();
            $clients = $this->clients();
            foreach ($rows as $r) {
                $had = $r['client_id'] !== null;
                $r['client_id'] = $clients[$r['client'] ?? ''] ?? null;
                if ($had && $r['client_id'] === null) {
                    $unmatched++;
                }
                DB::table('game_servers')->insert(array_intersect_key($r, $columns));
            }
        });
        if ($unmatched > 0) {
            $this->warn("{$unmatched} game servers lost their client (the primary does not have the same client)");
        }
        $this->info(count($rows).' game servers of this node restored');

        return self::SUCCESS;
    }
}
