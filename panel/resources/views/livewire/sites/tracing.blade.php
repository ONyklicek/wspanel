@php
    use Illuminate\Support\Number;
    $typeColors = ['sql' => 'bg-violet-500', 'http' => 'bg-sky-500', 'cache' => 'bg-emerald-500', 'view' => 'bg-amber-500', 'php' => 'bg-gray-300 dark:bg-gray-600'];
    $typeNames = ['sql' => 'SQL', 'http' => 'HTTP', 'cache' => __('Cache'), 'view' => __('Šablony'), 'php' => __('PHP (zbytek)')];
    $ms = fn ($v) => $v >= 1000 ? Number::format($v / 1000, 2).' s' : Number::format($v, $v < 10 ? 1 : 0).' ms';
    $observed = $site->trace_ratio > 0 || $site->trace_slow > 0;
@endphp
<div class="wire-resource-page space-y-4 sm:space-y-6">
    @include('wire-panels::pages.partials.header')
    @include('livewire.sites.partials.performance-nav', ['current' => 'tracing'])

    @if (! $classic)
        <x-wire::callout color="info" :heading="__('Jen pro weby v režimu Classic (PHP-FPM)')">{{ __('Trasování běží v PHP-FPM poolu webu.') }}</x-wire::callout>
    @else
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ $observed
                    ? __('Trasuje se :ratio % požadavků:slow. Barvy: fialová SQL, modrá HTTP (API), zelená cache, oranžová šablony, šedá zbytek PHP.', ['ratio' => $site->trace_ratio, 'slow' => $site->trace_slow > 0 ? ' '.__('a každý delší než :ms ms', ['ms' => $site->trace_slow]) : ''])
                    : __('Trasování je vypnuté. Zapnete ho tlačítkem Nastavit trasování nahoře.') }}
            </p>
            <div class="inline-flex rounded-lg border border-gray-200 p-0.5 dark:border-white/10" role="group" aria-label="{{ __('Období') }}">
                @foreach (['1h' => __('hodina'), '24h' => __('24 hodin'), '7d' => __('7 dní')] as $key => $label)
                    <button type="button" wire:click="setRange('{{ $key }}')" @class(['rounded-md px-3 py-1 text-sm', 'bg-primary-600 text-white' => $range === $key, 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5' => $range !== $key])>{{ $label }}</button>
                @endforeach
            </div>
        </div>

        @if ($summary['n1'] !== [])
            <x-wire::callout color="warning" :heading="__('N+1 dotazy')">
                <p class="mb-2">{{ __('Stejný dotaz se v jednom požadavku opakuje mnohokrát; obvykle chybí eager loading (with()) nebo JOIN.') }}</p>
                <ul class="space-y-1">
                    @foreach (array_slice($summary['n1'], 0, 5) as $n)
                        <li><span class="font-mono text-xs">{{ \Illuminate\Support\Str::limit($n['query'], 160) }}</span> — {{ __(':n× v jednom požadavku, :req požadavků, stránka :page', ['n' => $n['max_repeat'], 'req' => $n['requests'], 'page' => $n['endpoint']]) }}</li>
                    @endforeach
                </ul>
            </x-wire::callout>
        @endif

        <x-wire::section :heading="__('Kam jde čas')" :description="__('Průměrný požadavek každé stránky rozdělený podle toho, na co čekal. Kliknutím zúžíte tabulky níže na jednu stránku.')">
            @if ($summary['endpoints'] === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádná data.') }}</p>
            @else
                @if ($endpoint)
                    <button type="button" wire:click="setEndpoint('')" class="mb-2 text-sm text-primary-600 dark:text-primary-400 hover:underline">← {{ __('všechny stránky') }}</button>
                @endif
                <div class="space-y-2">
                    @foreach (array_slice($summary['endpoints'], 0, 20) as $e)
                        <button type="button" wire:key="ep-{{ md5($e['endpoint']) }}" wire:click="setEndpoint(@js($e['endpoint']))" @class(['block w-full rounded-lg px-2 py-1.5 text-left', 'bg-primary-50 dark:bg-primary-500/10' => $endpoint === $e['endpoint'], 'hover:bg-gray-50 dark:hover:bg-white/5' => $endpoint !== $e['endpoint']])>
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="truncate font-mono text-xs">{{ $e['endpoint'] }}</span>
                                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ Number::format($e['requests']) }} × · {{ $ms($e['avg']['total']) }} · {{ __(':n SQL/požadavek', ['n' => $e['sql_per_request']]) }}</span>
                            </div>
                            <div class="mt-1 flex h-2.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-white/5">
                                @foreach (['sql', 'http', 'cache', 'view', 'php'] as $t)
                                    @if (($e['avg'][$t] ?? 0) > 0)
                                        <div class="{{ $typeColors[$t] }}" style="width: {{ round(100 * $e['avg'][$t] / max(1, $e['avg']['total']), 2) }}%" title="{{ $typeNames[$t] }}: {{ $ms($e['avg'][$t]) }}"></div>
                                    @endif
                                @endforeach
                            </div>
                        </button>
                    @endforeach
                </div>
            @endif
        </x-wire::section>

        <div class="grid gap-4 lg:grid-cols-2">
            @foreach (['queries' => [__('Nejpomalejší SQL dotazy'), 'query'], 'hosts' => [__('Externí služby (API)'), 'host']] as $key => [$heading, $col])
                <x-wire::section :heading="$heading">
                    @if ($summary[$key] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím nic.') }}</p>
                    @else
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs text-gray-500 dark:text-gray-400"><tr><th class="pb-1 font-normal"></th><th class="pb-1 text-right font-normal">{{ __('Kolikrát') }}</th><th class="pb-1 text-right font-normal">{{ __('Průměr') }}</th><th class="pb-1 text-right font-normal">{{ __('Celkem') }}</th></tr></thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($summary[$key] as $r)
                                    <tr><td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $r[$col] }}">{{ $r[$col] }}</td>
                                        <td class="py-1 text-right tabular-nums">{{ Number::format($r['count']) }}</td>
                                        <td class="py-1 text-right tabular-nums">{{ $ms($r['avg']) }}</td>
                                        <td class="py-1 text-right tabular-nums">{{ $ms($r['ms']) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-wire::section>
            @endforeach
        </div>

        <x-wire::section :heading="__('Nejpomalejší požadavky')" :description="__('Kliknutím zobrazíte vodopád: co požadavek dělal a kdy.')">
            @if ($slowest->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím nic.') }}</p>
            @else
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                    @foreach ($slowest as $t)
                        <li wire:key="tr-{{ $t->id }}">
                            <button type="button" wire:click="showTrace({{ $t->id }})" @class(['flex w-full items-center justify-between gap-3 px-2 py-1.5 text-left', 'bg-primary-50 dark:bg-primary-500/10' => $selected?->id === $t->id, 'hover:bg-gray-50 dark:hover:bg-white/5' => $selected?->id !== $t->id])>
                                <span class="truncate font-mono text-xs">{{ $t->endpoint }}</span>
                                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $t->at->setTimezone(\App\Support\ServerTime::zone())->format('j. n. H:i') }} · {{ $t->status ?: '—' }} · <span class="font-semibold text-gray-900 dark:text-white">{{ $ms($t->ms) }}</span></span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($selected)
                @php($total = max(1, $selected->ms))
                <div class="mt-4 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    <p class="mb-2 text-sm"><span class="font-mono text-xs">{{ $selected->endpoint }}</span> · {{ $ms($selected->ms) }} · {{ __('paměť') }} {{ Number::fileSize($selected->memory, 1) }} · {{ __(':n operací', ['n' => count($selected->spans)]) }}</p>
                    <div class="max-h-[32rem] space-y-px overflow-y-auto">
                        @foreach ($selected->spans as $i => [$type, $label, $start, $dur])
                            <div class="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] items-center gap-2 text-xs" wire:key="sp-{{ $i }}">
                                <span class="truncate font-mono" title="{{ $label }}">{{ $label }}</span>
                                <div class="relative h-3 rounded bg-gray-50 dark:bg-white/5">
                                    <div class="absolute inset-y-0 rounded {{ $typeColors[$type] ?? 'bg-gray-400' }}" style="left: {{ min(100, round(100 * $start / $total, 2)) }}%; width: {{ max(0.3, min(100, round(100 * $dur / $total, 2))) }}%" title="{{ $typeNames[$type] ?? $type }}: {{ $ms($dur) }} @ {{ $start }} ms"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </x-wire::section>
    @endif

    @include('wire-panels::pages.partials.action-modals')
</div>
