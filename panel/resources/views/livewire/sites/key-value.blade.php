@php
    use App\Actions\Sites\BrowseKeyValue as KV;
    use Illuminate\Support\Number;
    $enabled = $this->enabled();
    $info = $enabled ? $this->info() : [];
    $server = $this->serverLabel();
    $num = fn ($n) => number_format((float) $n, 0, ',', ' ');
@endphp
<div class="wire-resource-page space-y-4 sm:space-y-6">
    @include('wire-panels::pages.partials.header')

    @if (! $enabled)
        <x-wire::callout color="info" icon="outline:cube-transparent" :heading="__('Web nemá zapnutý Valkey')">
            {{ __('Vlastní Valkey (nebo Redis 8) zapnete v nastavení webu. Pak tu uvidíte jeho klíče, statistiky, pomalé dotazy a konzoli.') }}
            <div class="mt-3"><x-wire::button size="sm" :href="\App\Wire\Resources\SiteResource::url('settings', $site)" icon="outline:cog-6-tooth">{{ __('Nastavení webu') }}</x-wire::button></div>
        </x-wire::callout>
    @elseif (isset($info['error']))
        <x-wire::callout color="danger" :heading="__(':server neodpovídá', ['server' => $server])">
            {{ $info['error'] }}
            <p class="mt-1">{{ __('Zkontrolujte jeho stav na přehledu webu; restart najdete tamtéž.') }}</p>
        </x-wire::callout>
    @else
        @php($srv = $info['info']['server'] ?? [])
        @php($mem = $info['info']['memory'] ?? [])
        <div class="flex flex-wrap items-center gap-3">
            <nav class="flex flex-wrap gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/5" aria-label="{{ __('Části') }}">
                @foreach (['keys' => [__('Klíče'), 'outline:key'], 'overview' => [__('Přehled'), 'outline:chart-bar'], 'analysis' => [__('Analýza paměti'), 'outline:chart-pie'],
                    'slowlog' => [__('Pomalé dotazy'), 'outline:clock'], 'console' => [__('Konzole'), 'outline:command-line'], 'data' => [__('Export a import'), 'outline:arrows-up-down']] as $t => [$l, $i])
                    <button type="button" wire:click="show('{{ $t }}')" data-testid="kv-tab-{{ $t }}" aria-current="{{ $tab === $t ? 'page' : 'false' }}"
                        @class(['inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium transition',
                            'bg-white text-gray-900 shadow-sm dark:bg-white/10 dark:text-white' => $tab === $t,
                            'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $tab !== $t])>
                        {!! icon($i, 'size-4') !!}{{ $l }}
                    </button>
                @endforeach
            </nav>
            @if (in_array($tab, ['keys', 'console'], true))
                <label class="flex items-center gap-2 text-sm">
                    <span class="text-gray-500 dark:text-gray-400">{{ __('Databáze') }}</span>
                    <select wire:change="useDb($event.target.value)" class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" data-testid="kv-db">
                        @foreach ($info['databases'] ?? [] as $d)
                            <option value="{{ $d['db'] }}" @selected($d['db'] === $db)>db {{ $d['db'] }}{{ $d['keys'] > 0 ? ' · '.$num($d['keys']).' '.__('klíčů') : '' }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <span class="ms-auto text-xs text-gray-500 dark:text-gray-400">
                {{ $server }} {{ $srv['valkey_version'] ?? $srv['redis_version'] ?? '' }} · 127.0.0.1:{{ $info['port'] ?? '' }} · {{ KV::bytes((int) ($mem['used_memory'] ?? 0)) }} / {{ ($mem['maxmemory'] ?? 0) > 0 ? KV::bytes((int) $mem['maxmemory']) : '∞' }}
            </span>
        </div>

        @switch($tab)
            @case('keys')
                @livewire(\App\Livewire\Sites\KeyBrowser::class, ['site' => $site->getKey(), 'db' => $db], key('kv-'.$site->getKey().'-'.$db))
                @break

            @case('overview')
                @php($stats = $info['info']['stats'] ?? [])
                @php($clients = $info['info']['clients'] ?? [])
                @php($persist = $info['info']['persistence'] ?? [])
                @php($repl = $info['info']['replication'] ?? [])
                @php($hits = (int) ($stats['keyspace_hits'] ?? 0))
                @php($misses = (int) ($stats['keyspace_misses'] ?? 0))
                @php($used = (int) ($mem['used_memory'] ?? 0))
                @php($max = (int) ($mem['maxmemory'] ?? 0))
                @php($keys = array_sum(array_column($info['databases'] ?? [], 'keys')))
                <div wire:poll.5s="sample" wire:init="sample" class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        @foreach ([
                            [__('Paměť'), KV::bytes($used), $max > 0 ? __(':p % z limitu :max', ['p' => round($used * 100 / $max), 'max' => KV::bytes($max)]) : __('bez limitu'), 'mem'],
                            [__('Operací za sekundu'), $num($stats['instantaneous_ops_per_sec'] ?? 0), __(':n příkazů od startu', ['n' => $num($stats['total_commands_processed'] ?? 0)]), 'ops'],
                            [__('Úspěšnost cache'), $hits + $misses > 0 ? number_format($hits * 100 / ($hits + $misses), 1, ',', ' ').' %' : '—', __(':h zásahů, :m minutí', ['h' => $num($hits), 'm' => $num($misses)]), 'hit'],
                            [__('Klíčů'), $num($keys), __(':e vypršelo, :v vyhozeno pro paměť', ['e' => $num($stats['expired_keys'] ?? 0), 'v' => $num($stats['evicted_keys'] ?? 0)]), null],
                        ] as [$label, $value, $sub, $series])
                            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                                <div class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</div>
                                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $value }}</div>
                                <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $sub }}</div>
                                @if ($series)
                                    @php($line = $this->sparkline($series))
                                    <svg viewBox="0 0 300 60" class="mt-2 h-10 w-full text-primary-500 dark:text-primary-400" preserveAspectRatio="none" aria-hidden="true">
                                        @if ($line['points'] !== '')
                                            <polyline points="{{ $line['points'] }}" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke" />
                                        @endif
                                    </svg>
                                @endif
                                @if ($series === 'mem' && $max > 0)
                                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                        <div @class(['h-full rounded-full', 'bg-success-500' => $used < $max * 0.75, 'bg-warning-500' => $used >= $max * 0.75 && $used < $max * 0.9, 'bg-danger-500' => $used >= $max * 0.9]) style="width: {{ min(100, round($used * 100 / $max)) }}%"></div>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Grafy kreslí posledních několik minut, co máte stránku otevřenou (každých 5 s).') }}</p>

                    <div class="grid gap-4 lg:grid-cols-3">
                        <x-wire::section :heading="__('Server')">
                            <dl class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-sm">
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Verze') }}</dt><dd>{{ $server }} {{ $srv['valkey_version'] ?? $srv['redis_version'] ?? '' }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Běží') }}</dt><dd>{{ \Carbon\CarbonInterval::seconds((int) ($srv['uptime_in_seconds'] ?? 0))->cascade()->forHumans(['short' => true, 'parts' => 2]) }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Klienti') }}</dt><dd>{{ $clients['connected_clients'] ?? 0 }}@if (($clients['blocked_clients'] ?? 0) > 0) · {{ __(':n čeká', ['n' => $clients['blocked_clients']]) }}@endif</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Role') }}</dt><dd>{{ ($repl['role'] ?? '') === 'slave' ? __('kopie (zrcadlo)') : __('hlavní') }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Síť') }}</dt><dd>↓ {{ KV::bytes((int) ($stats['total_net_input_bytes'] ?? 0)) }} · ↑ {{ KV::bytes((int) ($stats['total_net_output_bytes'] ?? 0)) }}</dd>
                            </dl>
                        </x-wire::section>
                        <x-wire::section :heading="__('Paměť')">
                            <dl class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-sm">
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Data') }}</dt><dd>{{ $mem['used_memory_human'] ?? '' }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Špička') }}</dt><dd>{{ $mem['used_memory_peak_human'] ?? '' }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Proces (RSS)') }}</dt><dd>{{ $mem['used_memory_rss_human'] ?? '' }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Fragmentace') }}</dt><dd @class(['text-warning-700 dark:text-warning-400' => (float) ($mem['mem_fragmentation_ratio'] ?? 1) > 1.5])>{{ $mem['mem_fragmentation_ratio'] ?? '' }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Při zaplnění') }}</dt><dd class="font-mono text-xs">{{ $mem['maxmemory_policy'] ?? '' }}</dd>
                            </dl>
                        </x-wire::section>
                        <x-wire::section :heading="__('Ukládání na disk')">
                            <dl class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-sm">
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Naposledy uloženo') }}</dt>
                                <dd>{{ ($persist['rdb_last_save_time'] ?? 0) > 0 ? \Illuminate\Support\Carbon::createFromTimestamp((int) $persist['rdb_last_save_time'])->diffForHumans() : '—' }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Neuložených změn') }}</dt><dd>{{ $num($persist['rdb_changes_since_last_save'] ?? 0) }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Poslední uložení') }}</dt>
                                <dd>@if (($persist['rdb_last_bgsave_status'] ?? 'ok') === 'ok')<x-wire::badge color="success">OK</x-wire::badge>@else<x-wire::badge color="danger">{{ $persist['rdb_last_bgsave_status'] }}</x-wire::badge>@endif</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Ukládání') }}</dt><dd>{{ ($site->valkey['persist'] ?? false) ? __('zapnuté (snímky RDB)') : __('vypnuté (jen v paměti)') }}</dd>
                            </dl>
                        </x-wire::section>
                    </div>

                    <div class="grid gap-4 lg:grid-cols-2">
                        <x-wire::section :heading="__('Databáze')">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 pe-3">db</th><th class="py-1 pe-3 text-right">{{ __('Klíčů') }}</th><th class="py-1 pe-3 text-right">{{ __('S expirací') }}</th><th class="py-1 text-right">{{ __('Průměrná expirace') }}</th></tr></thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                    @foreach (array_filter($info['databases'] ?? [], fn ($d) => $d['keys'] > 0) as $d)
                                        <tr>
                                            <td class="py-1 pe-3"><button type="button" class="text-primary-600 dark:text-primary-400 hover:underline" wire:click="useDb({{ $d['db'] }}); show('keys')">db {{ $d['db'] }}</button></td>
                                            <td class="py-1 pe-3 text-right tabular-nums">{{ $num($d['keys']) }}</td>
                                            <td class="py-1 pe-3 text-right tabular-nums">{{ $num($d['expires']) }}</td>
                                            <td class="py-1 text-right tabular-nums">{{ $d['avg_ttl'] > 0 ? KV::ttl((int) $d['avg_ttl']) : '—' }}</td>
                                        </tr>
                                    @endforeach
                                    @if ($keys === 0)<tr><td colspan="4" class="py-3 text-center text-gray-500 dark:text-gray-400">{{ __('Žádné klíče.') }}</td></tr>@endif
                                </tbody>
                            </table>
                        </x-wire::section>
                        <x-wire::section :heading="__('Nejčastější příkazy')">
                            <div class="max-h-80 overflow-y-auto">
                                <table class="w-full text-left text-sm">
                                    <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 pe-3">{{ __('Příkaz') }}</th><th class="py-1 pe-3 text-right">{{ __('Volání') }}</th><th class="py-1 pe-3 text-right">{{ __('µs / volání') }}</th><th class="py-1 text-right">{{ __('Chyb') }}</th></tr></thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                        @forelse ($info['commands'] ?? [] as $c)
                                            <tr>
                                                <td class="py-1 pe-3 font-mono text-xs uppercase">{{ $c['command'] }}</td>
                                                <td class="py-1 pe-3 text-right tabular-nums">{{ $num($c['calls']) }}</td>
                                                <td class="py-1 pe-3 text-right tabular-nums">{{ number_format((float) $c['usec_per_call'], 1, ',', ' ') }}</td>
                                                <td class="py-1 text-right tabular-nums">{{ $c['failed'] ?: '' }}</td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="4" class="py-3 text-center text-gray-500 dark:text-gray-400">{{ __('Zatím žádné příkazy.') }}</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </x-wire::section>
                    </div>
                </div>
                @break

            @case('analysis')
                @php($a = $this->analysis())
                @php($running = $this->analyzing())
                <x-wire::section :heading="__('Kam jde paměť')">
                    <div class="flex flex-wrap items-center gap-3">
                        <p class="flex-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Projde všechny klíče (SCAN, po dávkách, server tím nezablokuje) a změří paměť každého. U milionů klíčů to trvá několik minut.') }}
                            @if ($a)<br>{{ __('Poslední analýza: :when, trvala :s s.', ['when' => \Illuminate\Support\Carbon::parse($a['analyzed_at'] ?? $a['finished_at'])->diffForHumans(), 's' => round(($a['elapsed_ms'] ?? 0) / 1000, 1)]) }}@endif
                        </p>
                        <x-wire::button icon="outline:play" wire:click="analyze" :disabled="$running">{{ $running ? __('Analýza běží…') : ($a ? __('Analyzovat znovu') : __('Spustit analýzu')) }}</x-wire::button>
                    </div>
                </x-wire::section>
                @if ($a)
                    @php($total = max(1, (int) ($a['bytes'] ?? 0)))
                    <div class="grid gap-4 lg:grid-cols-3">
                        <x-wire::section :heading="__('Podle typu')">
                            <div class="space-y-2 text-sm">
                                @foreach (collect($a['types'] ?? [])->sortByDesc('bytes') as $t => $v)
                                    <div>
                                        <div class="flex justify-between"><span><x-wire::badge size="sm" :color="KV::TYPE_COLORS[$t] ?? 'gray'">{{ KV::TYPES[$t] ?? $t }}</x-wire::badge> <span class="text-xs text-gray-500 dark:text-gray-400">{{ $num($v['count']) }} {{ __('klíčů') }}</span></span><span class="tabular-nums">{{ KV::bytes((int) $v['bytes']) }}</span></div>
                                        <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10"><div class="h-full rounded-full bg-primary-500" style="width: {{ round($v['bytes'] * 100 / $total, 1) }}%"></div></div>
                                    </div>
                                @endforeach
                            </div>
                            <dl class="mt-4 grid grid-cols-2 gap-y-1 text-sm">
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Celkem') }}</dt><dd class="text-right">{{ $num($a['keys'] ?? 0) }} · {{ KV::bytes((int) ($a['bytes'] ?? 0)) }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Bez expirace') }}</dt><dd class="text-right">{{ $num($a['without_ttl'] ?? 0) }}</dd>
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('S expirací') }}</dt><dd class="text-right">{{ $num($a['with_ttl'] ?? 0) }}</dd>
                            </dl>
                            @if (($a['keys'] ?? 0) > 0 && ($a['without_ttl'] ?? 0) / max(1, $a['keys']) > 0.5 && str_contains((string) ($mem['maxmemory_policy'] ?? ''), 'volatile'))
                                <div class="mt-3"><x-wire::callout color="warning">{{ __('Většina klíčů nemá expiraci, ale politika :p maže jen klíče s expirací: při zaplnění pak zápisy selžou.', ['p' => $mem['maxmemory_policy']]) }}</x-wire::callout></div>
                            @endif
                        </x-wire::section>
                        <x-wire::section :heading="__('Jmenné prostory')" class="lg:col-span-2">
                            <div class="max-h-96 overflow-y-auto">
                                <table class="w-full text-left text-sm">
                                    <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 pe-3">{{ __('Prefix') }}</th><th class="py-1 pe-3 text-right">{{ __('Klíčů') }}</th><th class="py-1 pe-3 text-right">{{ __('Paměť') }}</th><th class="w-1/4 py-1"></th></tr></thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                        @forelse ($a['prefixes'] ?? [] as $p)
                                            <tr>
                                                <td class="py-1 pe-3"><button type="button" wire:click="openPrefix(@js($p['prefix']))" class="font-mono text-xs text-primary-600 dark:text-primary-400 hover:underline">{{ $p['prefix'] }}</button></td>
                                                <td class="py-1 pe-3 text-right tabular-nums">{{ $num($p['count']) }}</td>
                                                <td class="py-1 pe-3 text-right tabular-nums">{{ KV::bytes((int) $p['bytes']) }}</td>
                                                <td class="py-1"><div class="h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10"><div class="h-full rounded-full bg-primary-500" style="width: {{ round($p['bytes'] * 100 / $total, 1) }}%"></div></div></td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="4" class="py-3 text-center text-gray-500 dark:text-gray-400">{{ __('Klíče nemají jmenné prostory (část před dvojtečkou).') }}</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </x-wire::section>
                    </div>
                    <x-wire::section :heading="__('Největší klíče')">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 pe-3">{{ __('Klíč') }}</th><th class="py-1 pe-3">{{ __('Typ') }}</th><th class="py-1 pe-3">db</th><th class="py-1 text-right">{{ __('Paměť') }}</th></tr></thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                    @foreach ($a['biggest'] ?? [] as $k)
                                        <tr>
                                            <td class="max-w-xl truncate py-1 pe-3"><button type="button" wire:click="openKey({{ (int) $k['db'] }}, @js($k['id']))" class="font-mono text-xs text-primary-600 dark:text-primary-400 hover:underline" title="{{ $k['key'] }}">{{ $k['key'] }}</button></td>
                                            <td class="py-1 pe-3"><x-wire::badge size="sm" :color="KV::TYPE_COLORS[$k['type']] ?? 'gray'">{{ KV::TYPES[$k['type']] ?? $k['type'] }}</x-wire::badge></td>
                                            <td class="py-1 pe-3">{{ $k['db'] }}</td>
                                            <td class="py-1 text-right tabular-nums">{{ KV::bytes((int) $k['bytes']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-wire::section>
                @endif
                @break

            @case('slowlog')
                @php($slow = $this->slowlog())
                <x-wire::section :heading="__('Pomalé dotazy')">
                    <div class="mb-3 flex flex-wrap items-center gap-3">
                        <p class="flex-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Příkazy, jejichž provedení trvalo déle než :us µs (bez čekání na síť), nejnovější nahoře. Server si jich pamatuje 128.', ['us' => $num($slow['slower_than_us'])]) }}</p>
                        <x-wire::button size="sm" color="gray" outlined icon="outline:arrow-path" wire:click="$refresh">{{ __('Načíst znovu') }}</x-wire::button>
                        <x-wire::button size="sm" color="gray" outlined icon="outline:trash" wire:click="resetSlowlog" wire:confirm="{{ __('Vyprázdnit záznam pomalých dotazů?') }}">{{ __('Vyprázdnit') }}</x-wire::button>
                    </div>
                    @isset($slow['error'])<div class="mb-3"><x-wire::callout color="danger">{{ $slow['error'] }}</x-wire::callout></div>@endisset
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="py-1 pe-3">{{ __('Kdy') }}</th><th class="py-1 pe-3 text-right">{{ __('Trvání') }}</th><th class="py-1 pe-3">{{ __('Příkaz') }}</th><th class="py-1">{{ __('Klient') }}</th></tr></thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @forelse ($slow['entries'] as $e)
                                    <tr class="align-top">
                                        <td class="whitespace-nowrap py-1 pe-3 text-xs">{{ \Illuminate\Support\Carbon::createFromTimestamp((int) $e['time'])->setTimezone(\App\Support\ServerTime::zone())->isoFormat('D. M. HH:mm:ss') }}</td>
                                        <td @class(['whitespace-nowrap py-1 pe-3 text-right tabular-nums', 'text-danger-600 dark:text-danger-400 font-semibold' => $e['duration_us'] > 100000])>{{ $e['duration_us'] >= 1000 ? number_format($e['duration_us'] / 1000, 1, ',', ' ').' ms' : $e['duration_us'].' µs' }}</td>
                                        <td class="break-all py-1 pe-3 font-mono text-xs">{{ $e['command'] }}</td>
                                        <td class="whitespace-nowrap py-1 text-xs text-gray-500 dark:text-gray-400">{{ $e['client'] ?? '' }}{{ ($e['client_name'] ?? '') !== '' ? ' ('.$e['client_name'].')' : '' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="py-6 text-center text-gray-500 dark:text-gray-400">{{ __('Žádné pomalé dotazy.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-wire::section>
                @break

            @case('console')
                <x-wire::section>
                    <p class="mb-3 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Příkazy běží přímo na :server tohoto webu v db :db, každý řádek samostatně (víc příkazů najednou: EVAL). Správa serveru (CONFIG SET, MODULE, ACL, replikace), blokující a odběrové příkazy tu nejdou. Šipky nahoru a dolů listují historií, Tab doplní příkaz.', ['server' => $server, 'db' => $db]) }}
                    </p>
                    <div x-data="{
                            hints: @js($this->hints()),
                            past: @js(array_column($history, 'line')),
                            pos: null,
                            get hint() {
                                const word = ($wire.line || '').trimStart().split(/\s+/)[0].toUpperCase();
                                if (word === '') return '';
                                if (this.hints[word] !== undefined) return word + ' ' + this.hints[word];
                                const match = Object.keys(this.hints).find(c => c.startsWith(word));
                                return match ? match + ' ' + this.hints[match] : '';
                            },
                            complete() {
                                const parts = ($wire.line || '').split(' ');
                                const match = Object.keys(this.hints).find(c => c.startsWith(parts[0].toUpperCase()));
                                if (match && parts.length === 1) $wire.line = match + ' ';
                            },
                            older() { if (! this.past.length) return; this.pos = this.pos === null ? this.past.length - 1 : Math.max(0, this.pos - 1); $wire.line = this.past[this.pos]; },
                            newer() { if (this.pos === null) return; this.pos++; if (this.pos >= this.past.length) { this.pos = null; $wire.line = ''; } else { $wire.line = this.past[this.pos]; } },
                        }"
                        x-on:kv-console-ran.window="past = $event.detail.lines; pos = null; $nextTick(() => { $refs.out.scrollTop = $refs.out.scrollHeight; $refs.input.focus() })"
                        x-init="$refs.out.scrollTop = $refs.out.scrollHeight">
                        <div x-ref="out" class="max-h-[32rem] min-h-[10rem] overflow-auto rounded-t-lg bg-gray-950 p-3 font-mono text-xs text-gray-100" data-testid="kv-console-output">
                            @forelse ($history as $h)
                                <div class="mb-2" wire:key="h-{{ $loop->index }}-{{ md5($h['line']) }}">
                                    <div class="text-emerald-400">db{{ $h['db'] }}&gt; <span class="text-gray-100">{{ $h['line'] }}</span> <span class="text-gray-500 dark:text-gray-400">{{ $h['ms'] }} ms</span></div>
                                    <pre @class(['whitespace-pre-wrap break-all', 'text-red-400' => $h['error']])>{{ $h['output'] }}</pre>
                                </div>
                            @empty
                                <div class="text-gray-500 dark:text-gray-400">{{ __('Zkuste třeba PING, INFO memory nebo SCAN 0 MATCH * COUNT 20.') }}</div>
                            @endforelse
                        </div>
                        <form wire:submit="run" class="flex items-center gap-2 rounded-b-lg border-t border-gray-800 bg-gray-900 px-3 py-2">
                            <span class="font-mono text-xs text-emerald-400">db{{ $db }}&gt;</span>
                            <input x-ref="input" type="text" wire:model="line" autocomplete="off" spellcheck="false" autofocus data-testid="kv-console-input"
                                x-on:keydown.arrow-up.prevent="older()" x-on:keydown.arrow-down.prevent="newer()" x-on:keydown.tab.prevent="complete()"
                                class="flex-1 border-0 bg-transparent p-0 font-mono text-xs text-gray-100 focus:ring-0" aria-label="{{ __('Příkaz') }}">
                            <x-wire::button type="submit" size="xs" wire:loading.attr="disabled" wire:target="run">{{ __('Spustit') }}</x-wire::button>
                            @if ($history !== [])<x-wire::button size="xs" color="gray" outlined wire:click="clearConsole">{{ __('Vyčistit') }}</x-wire::button>@endif
                        </form>
                        <p class="mt-1 h-4 font-mono text-xs text-gray-500 dark:text-gray-400" x-text="hint"></p>
                        @error('line')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>
                </x-wire::section>
                @break

            @case('data')
                @php($files = $this->exports())
                <x-wire::section :heading="__('Exporty')">
                    <p class="mb-3 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Export i import spustíte tlačítky nahoře; běží na pozadí. Exporty se ukládají do složky valkey-export v domově webu (počítají se do jeho místa na disku).') }}
                        {{ __('JSON Lines nese typy, hodnoty i expirace a načte se do Valkey i Redisu jakékoli verze. Skupiny konzumentů streamů se přenesou bez nepotvrzených zpráv.') }}
                        {{ __('Pro migraci: z jiného webu nebo serveru přeneste data tlačítkem Migrace; z jiného serveru s WSPanelem (jeho Valkey poslouchá jen lokálně) exportem a importem. Import přijme i dump.rdb ze starého serveru.') }}
                    </p>
                    <table class="w-full text-left text-sm">
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @forelse ($files as $f)
                                <tr wire:key="exp-{{ $f['name'] }}">
                                    <td class="py-1.5 pe-3 font-mono text-xs">{{ $f['name'] }}</td>
                                    <td class="py-1.5 pe-3 text-xs text-gray-500 dark:text-gray-400">{{ KV::bytes($f['size']) }}</td>
                                    <td class="py-1.5 pe-3 text-xs text-gray-500 dark:text-gray-400">{{ $f['mtime'] ? \Illuminate\Support\Carbon::createFromTimestamp($f['mtime'])->setTimezone(\App\Support\ServerTime::zone())->isoFormat('D. M. YYYY HH:mm') : '' }}</td>
                                    <td class="py-1.5 text-right">
                                        <x-wire::button size="xs" color="gray" outlined icon="outline:arrow-down-tray" :href="route('site-files.download', [$site, 'path' => $f['path']])" target="_blank">{{ __('Stáhnout') }}</x-wire::button>
                                        <x-wire::button size="xs" color="danger" outlined icon="outline:trash" wire:click="deleteExport({{ \Illuminate\Support\Js::from($f['name']) }})" wire:confirm="{{ __('Smazat export :name?', ['name' => $f['name']]) }}">{{ __('Smazat') }}</x-wire::button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td class="py-6 text-center text-gray-500 dark:text-gray-400">{{ __('Zatím žádný export.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </x-wire::section>
                @break
        @endswitch
    @endif

    @include('wire-panels::pages.partials.action-modals')
</div>
