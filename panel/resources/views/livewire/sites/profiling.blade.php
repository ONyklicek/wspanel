@php
    use Illuminate\Support\Number;
    $depth = collect($rects)->max('d') ?? 0;
    $color = function (string $name): string {
        if (str_contains($name, '/vendor/') || str_starts_with($name, 'Illuminate\\') || str_starts_with($name, 'Symfony\\') || str_starts_with($name, 'Composer\\')) {
            return 'bg-gray-300 text-gray-800 dark:bg-gray-600 dark:text-gray-100';
        }
        if (! str_contains($name, '\\') && ! str_contains($name, '/') && ! str_contains($name, '{')) {
            return 'bg-sky-300 text-sky-950 dark:bg-sky-700 dark:text-sky-50'; // PHP's own functions (I/O, DB drivers)
        }
        return ['bg-orange-300 text-orange-950', 'bg-amber-300 text-amber-950', 'bg-orange-400 text-orange-950', 'bg-amber-400 text-amber-950'][crc32($name) % 4];
    };
@endphp
<div class="wire-resource-page space-y-4 sm:space-y-6">
    @include('wire-panels::pages.partials.header')
    @include('livewire.sites.partials.performance-nav', ['current' => 'profiling'])

    @if (! $classic)
        <x-wire::callout color="info" :heading="__('Jen pro weby v režimu Classic (PHP-FPM)')">{{ __('Profilování běží v PHP-FPM poolu webu.') }}</x-wire::callout>
    @else
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                @if ($site->profile_period > 0)
                    {{ __('Profilování běží (vzorek každých :ms ms). Šířka obdélníku = podíl času; oranžově váš kód, šedě knihovny (vendor), modře funkce PHP (databáze, síť, soubory). Kliknutím přiblížíte.', ['ms' => $site->profile_period]) }}
                @else
                    {{ __('Profilování je vypnuté. Zapnete ho tlačítkem Nastavit profilování nahoře.') }}
                @endif
            </p>
            <div class="inline-flex rounded-lg border border-gray-200 p-0.5 dark:border-white/10" role="group" aria-label="{{ __('Období') }}">
                @foreach (['1h' => __('hodina'), '24h' => __('24 hodin'), '7d' => __('7 dní')] as $key => $label)
                    <button type="button" wire:click="setRange('{{ $key }}')" @class(['rounded-md px-3 py-1 text-sm', 'bg-primary-600 text-white' => $range === $key, 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5' => $range !== $key])>{{ $label }}</button>
                @endforeach
            </div>
        </div>

        <div class="grid gap-4 xl:grid-cols-4">
            <x-wire::section :heading="__('Stránky')" class="xl:col-span-1">
                @if ($endpoints === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádná data.') }}</p>
                @else
                    <ul class="-mx-2 space-y-0.5 text-sm">
                        <li><button type="button" wire:click="setEndpoint('')" @class(['w-full rounded px-2 py-1 text-left', 'bg-primary-50 font-medium text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $endpoint === null, 'hover:bg-gray-50 dark:hover:bg-white/5' => $endpoint !== null])>{{ __('Všechny stránky') }}</button></li>
                        @foreach (array_slice($endpoints, 0, 30) as $e)
                            <li wire:key="ep-{{ md5($e['endpoint']) }}">
                                <button type="button" wire:click="setEndpoint(@js($e['endpoint']))" @class(['w-full rounded px-2 py-1 text-left', 'bg-primary-50 dark:bg-primary-500/10' => $endpoint === $e['endpoint'], 'hover:bg-gray-50 dark:hover:bg-white/5' => $endpoint !== $e['endpoint']])>
                                    <span class="block truncate font-mono text-xs" title="{{ $e['endpoint'] }}">{{ $e['endpoint'] }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ Number::format($e['requests']) }} × · {{ __('průměr') }} {{ $e['avg_ms'] }} ms</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-wire::section>

            <div class="space-y-4 xl:col-span-3">
                <x-wire::section :heading="__('Flame graf')" :description="$samples > 0 ? __(':n vzorků', ['n' => Number::format($samples)]).($focus ? ' · '.__('přiblíženo') : '') : null">
                    @if ($focus)
                        <button type="button" wire:click="zoom('')" class="mb-2 text-sm text-primary-600 dark:text-primary-400 hover:underline">← {{ __('celý graf') }}</button>
                    @endif
                    @if ($rects === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Pro zvolené období a stránku nejsou vzorky.') }}</p>
                    @else
                        <div class="relative w-full overflow-hidden" style="height: {{ ($depth + 1) * 20 }}px" role="img" aria-label="{{ __('Flame graf') }}">
                            @foreach ($rects as $i => $r)
                                <button type="button" wire:key="r-{{ $i }}" wire:click="zoom(@js($zoomBase.$r['path']))"
                                    class="absolute h-[19px] overflow-hidden truncate whitespace-nowrap rounded-sm px-1 text-left font-mono text-[11px] leading-[19px] hover:brightness-90 {{ $color($r['name']) }}"
                                    style="left: {{ $r['x'] }}%; width: {{ $r['w'] }}%; top: {{ $r['d'] * 20 }}px"
                                    title="{{ $r['name'] }} — {{ Number::format(100 * $r['value'] / max(1, $samples), 1) }} % ({{ Number::format($r['value']) }})">{{ $r['w'] > 3 ? $r['name'] : '' }}</button>
                            @endforeach
                        </div>
                    @endif
                </x-wire::section>

                <div class="grid gap-4 lg:grid-cols-2">
                    <x-wire::section :heading="__('Nejvíc vlastního času')" :description="__('Funkce, ve kterých vzorek zastihl požadavek: tam se čas opravdu tráví.')">
                        @if ($self === [])
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím nic.') }}</p>
                        @else
                            <table class="w-full text-left text-sm"><tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($self as $fn => $share)
                                    <tr><td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $fn }}">{{ $fn }}</td><td class="w-16 py-1 text-right tabular-nums">{{ Number::format(100 * $share, 1) }} %</td></tr>
                                @endforeach
                            </tbody></table>
                        @endif
                    </x-wire::section>
                    <x-wire::section :heading="__('Co narostlo')" :description="__('Funkce, jejichž podíl času se nejvíc zvětšil proti předchozímu stejně dlouhému období.')">
                        @if ($growth === [])
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nic výrazně nenarostlo (nebo chybí data k porovnání).') }}</p>
                        @else
                            <table class="w-full text-left text-sm"><tbody class="divide-y divide-gray-100 dark:divide-white/5">
                                @foreach ($growth as $g)
                                    <tr><td class="max-w-0 truncate py-1 pe-2 font-mono text-xs" title="{{ $g['function'] }}">{{ $g['function'] }}</td>
                                        <td class="w-32 py-1 text-right text-xs tabular-nums">{{ Number::format(100 * $g['before'], 1) }} % → <span class="font-semibold text-red-600 dark:text-red-400">{{ Number::format(100 * $g['now'], 1) }} %</span></td></tr>
                                @endforeach
                            </tbody></table>
                        @endif
                    </x-wire::section>
                </div>
            </div>
        </div>
    @endif

    @include('wire-panels::pages.partials.action-modals')
</div>
