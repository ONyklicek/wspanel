@php
    use Illuminate\Support\Number;
    $max = max(1, collect($series)->map(fn ($p) => $p['errors'] + $p['warnings'])->max());
    $total = collect($series)->sum('errors');
@endphp
<div class="wire-resource-page space-y-4 sm:space-y-6">
    @include('wire-panels::pages.partials.header')
    @include('livewire.sites.partials.performance-nav', ['current' => 'errors'])

    @if ($elsewhere)
        <x-wire::section :heading="__('Chyby jsou na druhém serveru')">
            <p class="text-sm text-gray-600 dark:text-gray-300" data-testid="errors-elsewhere">{{ __('Web běží na druhém serveru zrcadla. Tam se jeho chyby sbírají a řeší, tady by byly zastaralé. Při převzetí provozu se sem přenesou i s tím, co je vyřešené.') }}</p>
        </x-wire::section>
    @else
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Z logu chyb PHP a z logů Laravelu a Symfony, každou minutu. Stejná chyba je jeden řádek, ať nastala kolikrát chce; o nové nebo vrácené chybě dá panel vědět v notifikacích.') }}</p>
        <div class="inline-flex rounded-lg border border-gray-200 p-0.5 dark:border-white/10" role="group" aria-label="{{ __('Období') }}">
            @foreach (['24h' => __('24 hodin'), '7d' => __('7 dní'), '30d' => __('30 dní')] as $key => $label)
                <button type="button" wire:click="setRange('{{ $key }}')" @class(['rounded-md px-3 py-1 text-sm', 'bg-primary-600 text-white' => $range === $key, 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5' => $range !== $key]) aria-pressed="{{ $range === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach ([
            [__('Otevřené chyby'), $openErrors],
            [__('Otevřená varování'), $openWarnings],
            [__('Nové za 24 hodin'), $newToday],
            [__('Chyb v období'), $total],
        ] as [$label, $value])
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                <div class="mt-1 text-xl font-semibold tabular-nums text-gray-900 dark:text-white">{{ Number::format($value) }}</div>
            </div>
        @endforeach
    </div>

    <x-wire::section :heading="__('Chyby v čase')" :description="__('Sloupec = :unit; červeně chyby, oranžově varování.', ['unit' => $range === '24h' ? __('hodina') : __('den')])">
        <div class="flex h-24 items-end gap-px" role="img" aria-label="{{ __('Chyby v čase') }}">
            @foreach ($series as $label => $p)
                <div class="flex h-full flex-1 flex-col justify-end" title="{{ $label }}: {{ $p['errors'] }} {{ __('chyb') }}, {{ $p['warnings'] }} {{ __('varování') }}">
                    @if ($p['warnings'] > 0)<div class="w-full bg-amber-400" style="height: {{ max(2, round(100 * $p['warnings'] / $max, 1)) }}%"></div>@endif
                    @if ($p['errors'] > 0)<div class="w-full rounded-b-sm bg-red-500" style="height: {{ max(2, round(100 * $p['errors'] / $max, 1)) }}%"></div>@endif
                </div>
            @endforeach
        </div>
        <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
            <span>{{ array_key_first($series) }}</span><span>{{ array_key_last($series) }}</span>
        </div>
    </x-wire::section>

    @livewire(\App\Livewire\Sites\ErrorList::class, ['site' => $site->getKey()], key('errors-'.$site->getKey()))
    @endif

    @include('wire-panels::pages.partials.action-modals')
</div>
