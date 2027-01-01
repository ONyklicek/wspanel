@php
    use Illuminate\Support\Number;
    $pool = $status['pool'] ?? null;
    $oc = $status['opcache'] ?? null;
    $xd = $status['xdebug'] ?? [];
    $ms = fn ($v) => $v === null ? '—' : ($v >= 1000 ? Number::format($v / 1000, 2).' s' : $v.' ms');
    $card = 'rounded-lg border border-gray-200 p-3 dark:border-white/10';
    $label = 'text-xs text-gray-500 dark:text-gray-400';
    $value = 'mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white';
@endphp
<div class="wire-resource-page space-y-4 sm:space-y-6" wire:poll.15s>
    @include('wire-panels::pages.partials.header')
    @include('livewire.sites.partials.performance-nav', ['current' => 'diagnostics'])

    @if (! $classic)
        <x-wire::callout color="info" :heading="__('Jen pro weby v režimu Classic (PHP-FPM)')">
            {{ __('Web v režimu worker (FrankenPHP), Node.js nebo Python má vlastní procesy; jejich stav najdete v záložce Přehled a v logu.') }}
        </x-wire::callout>
    @elseif (isset($status['error']))
        <x-wire::callout color="danger" :heading="__('Diagnostiku se nepodařilo načíst')">{{ $status['error'] }}</x-wire::callout>
    @else
        @foreach ($advice as $tip)
            <x-wire::callout :color="$tip['level'] === 'warning' ? 'warning' : 'info'">{{ $tip['text'] }}</x-wire::callout>
        @endforeach

        <div class="grid gap-4 lg:grid-cols-2">
            <x-wire::section :heading="__('PHP-FPM workery')" :description="__('Procesy, které obsluhují požadavky webu (PHP :v). Obnovuje se každých 15 s.', ['v' => $status['php_version'] ?? ''])">
                @if ($pool === null)
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Stav se ukáže po prvním požadavku na web (nebo po restartu agenta, který pool doplní o stavový socket).') }}</p>
                @else
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Pracuje') }}</div><div class="{{ $value }}">{{ $pool['active'] }} / {{ $pool['max_children'] }}</div></div>
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Nejvíc najednou') }}</div><div class="{{ $value }}">{{ $pool['max_active'] }}</div></div>
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Čekalo ve frontě') }}</div><div class="{{ $value }}">{{ $pool['max_queue'] }}</div></div>
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Požadavků') }}</div><div class="{{ $value }}">{{ Number::format($pool['accepted']) }}</div></div>
                    </div>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Od spuštění :since; limit workerů dosažen :n×; pomalých požadavků :slow; nejvíc paměti na požadavek :mem.', [
                            'since' => \Illuminate\Support\Carbon::createFromTimestamp($pool['since'])->setTimezone(\App\Support\ServerTime::zone())->format('j. n. H:i'),
                            'n' => $pool['max_children_reached'], 'slow' => $pool['slow_requests'], 'mem' => Number::fileSize($pool['peak_memory'], 1)]) }}
                    </p>
                    @if ($pool['running'] !== [])
                        <table class="mt-3 w-full text-left text-sm">
                            <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="pb-1 font-normal">{{ __('Právě běží') }}</th><th class="pb-1 text-right font-normal">{{ __('Trvá') }}</th></tr></thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($pool['running'] as $r)
                                    <tr><td class="max-w-0 truncate py-1 pe-2 font-mono text-xs">{{ $r['method'] }} {{ $r['uri'] }}</td><td class="py-1 text-right tabular-nums">{{ $ms($r['ms']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                @endif
            </x-wire::section>

            <x-wire::section :heading="__('OPcache')" :description="__('Přeložený kód v paměti, společný pro všechny weby na PHP :v.', ['v' => $status['php_version'] ?? ''])">
                @if ($oc === null)
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Stav OPcache není k dispozici.') }}</p>
                @elseif (! ($oc['enabled'] ?? false))
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('OPcache je vypnutá.') }}</p>
                @else
                    @php($size = max(1, $oc['memory_used'] + $oc['memory_free'] + $oc['memory_wasted']))
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Úspěšnost') }}</div><div class="{{ $value }}">{{ Number::format($oc['hit_rate'], 1) }} %</div></div>
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Paměť') }}</div><div class="{{ $value }}">{{ Number::format(100 * $oc['memory_used'] / $size, 0) }} %</div></div>
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Skriptů') }}</div><div class="{{ $value }}">{{ Number::format($oc['scripts']) }}</div></div>
                        <div class="{{ $card }}"><div class="{{ $label }}">{{ __('Restartů') }}</div><div class="{{ $value }}">{{ $oc['oom_restarts'] + $oc['hash_restarts'] }}</div></div>
                    </div>
                    <div class="mt-3 flex h-2 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-white/5" role="img" aria-label="{{ __('Využití paměti OPcache') }}">
                        <div class="bg-primary-500" style="width: {{ round(100 * $oc['memory_used'] / $size, 1) }}%"></div>
                        <div class="bg-amber-500" style="width: {{ round(100 * $oc['memory_wasted'] / $size, 1) }}%"></div>
                    </div>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Použito :used, promrháno :wasted, volno :free z :total; skriptů :n z nejvýš :max; JIT :jit.', [
                            'used' => Number::fileSize($oc['memory_used'], 1), 'wasted' => Number::fileSize($oc['memory_wasted'], 1), 'free' => Number::fileSize($oc['memory_free'], 1),
                            'total' => Number::fileSize($size, 0), 'n' => Number::format($oc['scripts']), 'max' => Number::format($oc['max_scripts']), 'jit' => $oc['jit'] ? __('zapnutý') : __('vypnutý')]) }}
                    </p>
                @endif
            </x-wire::section>
        </div>

        <x-wire::section :heading="__('Pomalé požadavky')"
            :description="($status['slow_after'] ?? 0) > 0
                ? __('Požadavky delší než :s s: kde v kódu právě byly. Seskupeno podle místa ve vašem kódu (bez vendor/).', ['s' => $status['slow_after']])
                : __('Vypnuto. Zapnete tlačítkem Pomalé požadavky nahoře.')">
            @if (($status['slow_groups'] ?? []) === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ ($status['slow_after'] ?? 0) > 0 ? __('Zatím žádný pomalý požadavek.') : __('Nic zaznamenáno.') }}</p>
            @else
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="pb-1 font-normal">{{ __('Místo v kódu') }}</th><th class="pb-1 text-right font-normal">{{ __('Kolikrát') }}</th><th class="pb-1 text-right font-normal">{{ __('Naposledy') }}</th></tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($status['slow_groups'] as $g)
                            <tr><td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $g['place'] }}">{{ $g['place'] }}</td><td class="py-1 text-right tabular-nums">{{ $g['count'] }}</td><td class="py-1 text-right text-xs tabular-nums">{{ $g['last'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="mt-4 space-y-2">
                    @foreach (array_slice($status['slow'], 0, 10) as $i => $e)
                        <details class="rounded-lg border border-gray-200 px-3 py-2 dark:border-white/10" wire:key="slow-{{ $i }}-{{ $e['time'] }}">
                            <summary class="cursor-pointer text-sm"><span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $e['time'] }}</span> · <span class="font-mono text-xs">{{ $e['trace'][0] ?? $e['script'] }}</span></summary>
                            <ol class="mt-2 space-y-0.5 font-mono text-xs text-gray-700 dark:text-gray-300">
                                @foreach ($e['trace'] as $frame)
                                    <li @class(['text-gray-500 dark:text-gray-400' => str_contains($frame, '/vendor/')])>{{ $frame }}</li>
                                @endforeach
                            </ol>
                        </details>
                    @endforeach
                </div>
                <button type="button" wire:click="clearSlowLog" class="mt-3 text-sm text-primary-600 dark:text-primary-400 hover:underline">{{ __('Vyprázdnit záznam') }}</button>
            @endif
        </x-wire::section>

        <x-wire::section :heading="__('Xdebug')">
            @if (! ($xd['installed'] ?? false))
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Xdebug není pro PHP :v nainstalovaný. Správce ho přidá v Server → PHP → Přidat rozšíření (sada Ladění).', ['v' => $status['php_version'] ?? '']) }}</p>
            @elseif (! ($xd['on'] ?? false))
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Vypnuto. Zapnete tlačítkem Zapnout Xdebug nahoře, na dobu, kterou zvolíte.') }}</p>
            @else
                <p class="text-sm">{{ __('Zapnuto do :time. Ladění spustí jen požadavek s klíčem níže.', ['time' => \Illuminate\Support\Carbon::createFromTimestamp($xd['until'])->setTimezone(\App\Support\ServerTime::zone())->format('j. n. H:i')]) }}</p>
                <ol class="mt-3 list-decimal space-y-2 ps-5 text-sm">
                    <li>{{ __('V IDE (PhpStorm, VS Code) zapněte naslouchání Xdebugu na portu 9003.') }}</li>
                    <li>{{ __('Otevřete tunel z počítače, kde IDE běží (SSH přístup webu):') }}
                        <pre class="mt-1 overflow-x-auto rounded bg-gray-100 p-2 font-mono text-xs dark:bg-white/5">ssh -N -R {{ $xd['socket'] }}:localhost:9003 {{ $xd['user'].'@'.request()->getHost() }}</pre>
                    </li>
                    <li>{{ __('Spusťte požadavek s klíčem: v prohlížeči rozšíření Xdebug Helper (trigger), nebo parametr či cookie:') }}
                        <pre class="mt-1 overflow-x-auto rounded bg-gray-100 p-2 font-mono text-xs dark:bg-white/5">XDEBUG_TRIGGER={{ $xd['trigger'] }}</pre>
                    </li>
                    <li>{{ __('Cesty na serveru namapujte v IDE na projekt: :path → kořen projektu.', ['path' => dirname($xd['socket'], 2).'/current']) }}</li>
                </ol>
            @endif
        </x-wire::section>

        <x-wire::section :heading="__('Pomalé SQL dotazy')" :description="__('Dotazy databází webu delší než limit serveru, seskupené podle tvaru (hodnoty nahrazené ?), podle celkového času.')">
            @if ($queries === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Web nemá databázi MariaDB ani PostgreSQL na sdíleném serveru.') }}</p>
            @endif
            @foreach ($queries as $key => $q)
                <div class="mb-4" wire:key="sql-{{ $key }}">
                    <p class="text-sm font-medium">{{ $q['name'] }} <span class="font-normal text-gray-500 dark:text-gray-400">({{ $q['engine'] === 'mariadb' ? 'MariaDB' : 'PostgreSQL' }}{{ ($q['ms'] ?? 0) > 0 ? ', '.__('nad :ms ms', ['ms' => $q['ms']]).(($q['own'] ?? false) ? ' · '.__('vlastní limit') : '') : '' }})</span></p>
                    @if (isset($q['error']))
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $q['error'] }}</p>
                    @elseif (($q['ms'] ?? 0) === 0 && $q['groups'] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Záznam pomalých dotazů je vypnutý; zapnete ho tlačítkem Pomalé SQL webu.') }}</p>
                    @elseif ($q['groups'] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádný pomalý dotaz.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs text-gray-500 dark:text-gray-400"><tr>
                                    <th class="pb-1 font-normal">{{ __('Dotaz') }}</th><th class="pb-1 text-right font-normal">{{ __('Kolikrát') }}</th>
                                    <th class="pb-1 text-right font-normal">{{ __('Průměr') }}</th><th class="pb-1 text-right font-normal">{{ __('Nejvíc') }}</th><th class="pb-1 text-right font-normal">{{ __('Celkem') }}</th>
                                </tr></thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                    @foreach ($q['groups'] as $g)
                                        <tr>
                                            <td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $g['example'] }}">{{ $g['query'] }}</td>
                                            <td class="py-1 text-right tabular-nums">{{ Number::format($g['count']) }}</td>
                                            <td class="py-1 text-right tabular-nums">{{ $ms($g['avg_ms']) }}</td>
                                            <td class="py-1 text-right tabular-nums">{{ $ms($g['max_ms']) }}</td>
                                            <td class="py-1 text-right tabular-nums">{{ $ms($g['total_ms']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endforeach
        </x-wire::section>
    @endif

    @include('wire-panels::pages.partials.action-modals')
</div>
