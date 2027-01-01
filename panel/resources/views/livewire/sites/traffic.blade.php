@php
    use Illuminate\Support\Number;
    $max = max(1, collect($stats['series'])->max('requests'));
    $errorRate = $stats['requests'] > 0 ? 100 * $stats['errors'] / $stats['requests'] : 0;
    $maxP95 = max(1, collect($stats['series'])->max('p95_ms') ?? 0);
    $speedColor = fn (?int $ms) => match (true) { $ms === null => 'bg-gray-300 dark:bg-white/10', $ms <= 300 => 'bg-emerald-500', $ms <= 1000 => 'bg-amber-500', default => 'bg-red-500' };
    $speedLight = fn (?int $ms) => match (true) { $ms === null => 'bg-gray-200 dark:bg-white/5', $ms <= 300 => 'bg-emerald-500/30', $ms <= 1000 => 'bg-amber-500/30', default => 'bg-red-500/30' };
    $ms = fn (?int $v) => $v === null ? '—' : ($v >= 1000 ? Number::format($v / 1000, 2).' s' : $v.' ms');
    $bandColors = ['bg-emerald-500', 'bg-lime-500', 'bg-amber-500', 'bg-orange-500', 'bg-red-500'];
    $distTotal = array_sum($stats['distribution']);
@endphp
<div class="wire-resource-page space-y-4 sm:space-y-6">
    @include('wire-panels::pages.partials.header')

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Z access logu edge serveru (obnovuje se po 5 minutách) a z kontroly dostupnosti každou minutu.') }}</p>
        <div class="inline-flex rounded-lg border border-gray-200 p-0.5 dark:border-white/10" role="group" aria-label="{{ __('Období') }}">
            @foreach (['24h' => __('24 hodin'), '7d' => __('7 dní'), '30d' => __('30 dní')] as $key => $label)
                <button type="button" wire:click="setRange('{{ $key }}')" @class(['rounded-md px-3 py-1 text-sm', 'bg-primary-600 text-white' => $range === $key, 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5' => $range !== $key]) aria-pressed="{{ $range === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        @foreach ([
            [__('Požadavky'), Number::format($stats['requests']), $stats['bots'] > 0 ? __('z toho roboti ').Number::format($stats['bots']) : null],
            [__('Přeneseno'), Number::fileSize($stats['bytes'], 1), null],
            [__('Chyby 5xx'), Number::format($stats['errors']), $stats['requests'] > 0 ? Number::format($errorRate, 2).__(' % požadavků') : null],
            [__('Odezva'), $stats['avg_ms'] !== null ? $stats['avg_ms'].' ms' : '—', __('průměr všech požadavků')],
            [__('Dostupnost'), $stats['uptime'] !== null ? Number::format($stats['uptime'], 2).' %' : '—', $stats['checks_avg_ms'] !== null ? __('kontrola odpovídá za ').$stats['checks_avg_ms'].' ms' : __('zatím bez kontrol')],
        ] as [$label, $value, $hint])
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                <div class="mt-1 text-xl font-semibold tabular-nums text-gray-900 dark:text-white">{{ $value }}</div>
                @if ($hint)<div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $hint }}</div>@endif
            </div>
        @endforeach
    </div>

    <x-wire::section :heading="__('Požadavky v čase')" :description="__('Sloupec = :unit; červeně chyby 5xx; svislá čára = deploy (červená, když web zhoršil).', ['unit' => $range === '24h' ? __('hodina') : __('den')])">
        <div class="flex h-40 items-end gap-px" role="img" aria-label="{{ __('Požadavky v čase') }}">
            @foreach ($stats['series'] as $label => $point)
                <div class="group relative flex h-full flex-1 flex-col justify-end" title="{{ __(':label: :requests požadavků', ['label' => $label, 'requests' => Number::format($point['requests'])]) }}{{ $point['errors'] ? __(', :errors chyb', ['errors' => $point['errors']]) : '' }}{{ isset($stats['deploys'][$label]) ? ' · '.__('deploy').' '.collect($stats['deploys'][$label])->pluck('time')->implode(', ') : '' }}">
                    @isset($stats['deploys'][$label])
                        @php($worst = collect($stats['deploys'][$label])->pluck('level')->contains('bad') ? 'bg-red-600' : (collect($stats['deploys'][$label])->pluck('level')->contains('worse') ? 'bg-amber-500' : 'bg-gray-700 dark:bg-gray-300'))
                        <div class="absolute inset-y-0 left-1/2 w-px {{ $worst }}" aria-hidden="true"></div>
                    @endisset
                    <div class="w-full rounded-t-sm bg-primary-500/80 group-hover:bg-primary-600" style="height: {{ round(100 * $point['requests'] / $max, 1) }}%">
                        @if ($point['errors'] > 0)
                            <div class="w-full rounded-t-sm bg-red-500" style="height: {{ max(2, round(100 * $point['errors'] / max(1, $point['requests']), 1)) }}%"></div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
            <span>{{ array_key_first($stats['series']) }}</span><span>{{ array_key_last($stats['series']) }}</span>
        </div>
    </x-wire::section>

    <x-wire::section :heading="__('Rychlost stránek')" :description="__('Doba odpovědi serveru na stránky aplikace, bez statických souborů (CSS, JS, obrázky) a WebSocketů. Polovina stránek odpověděla do mediánu, 95 % do p95.')">
        @if ($stats['pages'] === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádné stránky v tomto období.') }}</p>
        @else
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                @foreach ([
                    [__('Medián (p50)'), $stats['p50_ms']],
                    [__('p95'), $stats['p95_ms']],
                    [__('p99'), $stats['p99_ms']],
                    [__('Průměr'), $stats['pages_avg_ms']],
                ] as [$label, $value])
                    <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <div class="flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400"><span class="size-2 rounded-full {{ $speedColor($value) }}"></span>{{ $label }}</div>
                        <div class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ $ms($value) }}</div>
                    </div>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __(':pages stránek; zelená do 300 ms, oranžová do 1 s, červená nad 1 s.', ['pages' => Number::format($stats['pages'])]) }}</p>

            @if ($distTotal > 0)
                <div class="mt-4">
                    <div class="flex h-3 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-white/5" role="img" aria-label="{{ __('Rozložení doby odpovědi') }}">
                        @foreach (array_values($stats['distribution']) as $i => $count)
                            @if ($count > 0)
                                <div class="{{ $bandColors[$i] }}" style="width: {{ round(100 * $count / $distTotal, 2) }}%" title="{{ array_keys($stats['distribution'])[$i] }}: {{ Number::format($count) }}"></div>
                            @endif
                        @endforeach
                    </div>
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600 dark:text-gray-300">
                        @foreach (array_keys($stats['distribution']) as $i => $band)
                            <span class="inline-flex items-center gap-1.5"><span class="size-2 rounded-full {{ $bandColors[$i] }}"></span>{{ $band }}: {{ Number::format(100 * $stats['distribution'][$band] / $distTotal, 1) }} %</span>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="mt-5">
                <p class="mb-1 text-xs text-gray-500 dark:text-gray-400">{{ __('p95 v čase (sloupec = :unit, tmavší část = průměr)', ['unit' => $range === '24h' ? __('hodina') : __('den')]) }}</p>
                <div class="flex h-32 items-end gap-px" role="img" aria-label="{{ __('Doba odpovědi v čase') }}">
                    @foreach ($stats['series'] as $label => $point)
                        <div class="relative flex h-full flex-1 flex-col justify-end" title="{{ $label }}: p95 {{ $ms($point['p95_ms']) }}, {{ __('průměr') }} {{ $ms($point['avg_ms']) }}, {{ Number::format($point['pages']) }} {{ __('stránek') }}">
                            @if ($point['p95_ms'] !== null)
                                <div class="flex w-full flex-col justify-end rounded-t-sm {{ $speedLight($point['p95_ms']) }}" style="height: {{ max(2, round(100 * $point['p95_ms'] / $maxP95, 1)) }}%">
                                    <div class="w-full rounded-t-sm {{ $speedColor($point['avg_ms']) }}" style="height: {{ $point['p95_ms'] > 0 ? min(100, round(100 * ($point['avg_ms'] ?? 0) / $point['p95_ms'], 1)) : 0 }}%"></div>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
                    <span>{{ array_key_first($stats['series']) }}</span><span>{{ __('nejvíc :ms', ['ms' => $ms($maxP95)]) }}</span><span>{{ array_key_last($stats['series']) }}</span>
                </div>
            </div>
        @endif
    </x-wire::section>

    @if (! empty($stats['slowest']))
        <x-wire::section :heading="__('Nejpomalejší stránky')" :description="__('Seřazeno podle celkového času, který na nich server strávil (počet × průměr): co web brzdí nejvíc.')">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400"><tr>
                        <th class="pb-1 font-normal">{{ __('Cesta') }}</th>
                        <th class="pb-1 text-right font-normal">{{ __('Požadavků') }}</th>
                        <th class="pb-1 text-right font-normal">{{ __('Průměr') }}</th>
                        <th class="pb-1 text-right font-normal">{{ __('Celkem') }}</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($stats['slowest'] as $path => $row)
                            <tr>
                                <td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $path }}">{{ $path }}</td>
                                <td class="py-1 text-right tabular-nums">{{ Number::format($row['requests']) }}</td>
                                <td class="py-1 text-right tabular-nums"><span class="me-1.5 inline-block size-2 rounded-full {{ $speedColor($row['avg_ms']) }}"></span>{{ $ms($row['avg_ms']) }}</td>
                                <td class="py-1 text-right tabular-nums">{{ $ms($row['total_ms']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-wire::section>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        @foreach (['paths' => [__('Nejčastější stránky'), __('Cesta')], 'referers' => [__('Odkud přišli'), __('Web')], 'ips' => [__('Nejaktivnější adresy'), 'IP adresa']] as $key => [$heading, $col])
            <x-wire::section :heading="$heading">
                @if (empty($stats[$key]))
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím nic.') }}</p>
                @else
                    <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="pb-1 font-normal">{{ $col }}</th><th class="pb-1 text-right font-normal">{{ __('Požadavků') }}</th></tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($stats[$key] as $value => $count)
                                <tr><td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $value }}">{{ $value }}</td><td class="py-1 text-right tabular-nums">{{ Number::format($count) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                @endif
            </x-wire::section>
        @endforeach
    </div>

    @include('wire-panels::pages.partials.action-modals')
</div>
