@php($size = fn ($b) => \Illuminate\Support\Number::fileSize((int) $b, 1))
@php($stateColor = ['idle' => 'success', 'printing' => 'info', 'stopped' => 'danger'])
@php($stateLabel = ['idle' => __('připravena'), 'printing' => __('tiskne'), 'stopped' => __('pozastavena')])
@php($jobColor = ['pending' => 'gray', 'held' => 'warning', 'printing' => 'info', 'stopped' => 'danger', 'completed' => 'success', 'canceled' => 'gray', 'failed' => 'danger'])
@php($jobLabel = ['pending' => __('čeká'), 'held' => __('pozdržena'), 'printing' => __('tiskne se'), 'stopped' => __('zastavena'), 'completed' => __('vytištěna'), 'canceled' => __('zrušena'), 'failed' => __('selhala')])
<div class="space-y-6" wire:poll.5s="refresh">
    @include('partials.background-jobs')
    @if ($error)
        <x-wire::callout color="danger" :heading="__('Tisk neodpovídá')">{{ $error }}</x-wire::callout>
    @endif

    <x-panel.card flush :heading="__('Tiskárny')" :description="__('Weby tisknou jen na tiskárny, které jim přidělíte (web → Nastavení → Tisk): přes balíček rawilk/laravel-printing (přihlášení k CUPS jim panel zapíše do .env), nebo příkazem lp z workeru či plánovače.')">
        <x-slot:status>
            @if ($shared)
                <x-wire::badge color="info">{{ __('sdílí se v síti :nets', ['nets' => implode(', ', $subnets)]) }}</x-wire::badge>
            @endif
        </x-slot:status>
        @if ($printers === [])
            <div class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400 sm:px-6">{{ __('Zatím žádná tiskárna. Vyhledejte tiskárny v síti, nebo přidejte tiskárnu podle adresy.') }}</div>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($printers as $p)
                    <li wire:key="pr-{{ $p['name'] }}" class="flex flex-col gap-3 px-4 py-4 sm:px-6 lg:flex-row lg:items-start lg:justify-between">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                {!! icon('outline:printer', 'size-5 shrink-0 text-gray-400') !!}
                                <span class="font-medium">{{ $p['name'] }}</span>
                                <x-wire::badge :color="$stateColor[$p['state']] ?? 'gray'">{{ $stateLabel[$p['state']] ?? $p['state'] }}</x-wire::badge>
                                @unless ($p['accepting'])
                                    <x-wire::badge color="warning">{{ __('nepřijímá úlohy') }}</x-wire::badge>
                                @endunless
                                @if ($p['default'])
                                    <x-wire::badge color="primary">{{ __('výchozí') }}</x-wire::badge>
                                @endif
                                @if ($p['shared'])
                                    <x-wire::badge :color="$shared ? 'info' : 'gray'">{{ $shared ? __('sdílená v síti') : __('ke sdílení (sdílení serveru je vypnuté)') }}</x-wire::badge>
                                @endif
                            </div>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                {{ collect([$p['info'] ?: null, $p['location'] ?: null, $p['make_model'] ?: null])->filter()->unique()->implode(' · ') }}
                            </p>
                            <p class="mt-1 break-all font-mono text-xs text-gray-500 dark:text-gray-400">{{ $p['uri'] }}</p>
                            @if ($p['reason'] ?? '')
                                <p class="mt-1 text-sm text-danger-600 dark:text-danger-400">{{ $p['reason'] }}</p>
                            @endif
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                @if ($p['sites'] === [])
                                    {{ __('Žádný web na ni netiskne.') }}
                                @else
                                    {{ __('Weby:') }} {{ implode(', ', $p['sites']) }}
                                @endif
                            </p>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-2">
                            <x-wire::button size="xs" color="gray" outlined icon="outline:document-text" wire:click="testPage('{{ $p['name'] }}')" wire:loading.attr="disabled" wire:target="testPage('{{ $p['name'] }}')">{{ __('Zkušební stránka') }}</x-wire::button>
                            @if ($p['state'] === 'stopped')
                                <x-wire::button size="xs" color="gray" outlined icon="outline:play" wire:click="printerState('{{ $p['name'] }}', 'resume')">{{ __('Spustit') }}</x-wire::button>
                            @else
                                <x-wire::button size="xs" color="gray" outlined icon="outline:pause" wire:click="printerState('{{ $p['name'] }}', 'pause')">{{ __('Pozastavit') }}</x-wire::button>
                            @endif
                            @if ($p['accepting'])
                                <x-wire::button size="xs" color="gray" outlined wire:click="printerState('{{ $p['name'] }}', 'reject')" wire:confirm="{{ __('Tiskárna :name přestane přijímat nové úlohy (rozpracované dotiskne). Pokračovat?', ['name' => $p['name']]) }}">{{ __('Nepřijímat') }}</x-wire::button>
                            @else
                                <x-wire::button size="xs" color="gray" outlined wire:click="printerState('{{ $p['name'] }}', 'accept')">{{ __('Přijímat') }}</x-wire::button>
                            @endif
                            @unless ($p['default'])
                                <x-wire::button size="xs" color="gray" outlined wire:click="makeDefault('{{ $p['name'] }}')">{{ __('Nastavit jako výchozí') }}</x-wire::button>
                            @endunless
                            <x-wire::button size="xs" color="gray" outlined icon="outline:pencil-square" wire:click="edit('{{ $p['name'] }}')">{{ __('Upravit') }}</x-wire::button>
                            <x-wire::button size="xs" color="danger" outlined icon="outline:trash" wire:click="removePrinter('{{ $p['name'] }}')" wire:confirm="{{ __('Odebrat tiskárnu :name i s jejími úlohami? Weby, které na ni tisknou, ji ztratí.', ['name' => $p['name']]) }}">{{ __('Odebrat') }}</x-wire::button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-panel.card>

    @php($found = $this->discovery())
    @if ($found !== null)
        <x-panel.card flush :heading="__('Nalezené tiskárny')" :description="__('Co CUPS našel v síti (Bonjour/DNS-SD, SNMP) a na USB při posledním hledání (:when). Tiskárnu v jiné síti přidejte podle její IP adresy.', ['when' => \Illuminate\Support\Carbon::createFromTimestamp($found['at'])->diffForHumans()])">
            @if ($found['devices'] === [])
                <div class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400 sm:px-6">{{ __('Nic se nenašlo. Tiskárny v kancelářské síti server najde, jen když je v ní (nebo ji vidí přes VPN s multicastem); jinak je přidejte podle adresy.') }}</div>
            @else
                <ul class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($found['devices'] as $i => $d)
                        <li wire:key="dev-{{ md5($d['uri']) }}" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                            <div class="min-w-0">
                                <p class="text-sm font-medium">{{ $d['make_model'] ?: $d['info'] }}</p>
                                <p class="break-all font-mono text-xs text-gray-500 dark:text-gray-400">{{ $d['uri'] }}@if ($d['location'] ?? '') · {{ $d['location'] }}@endif</p>
                            </div>
                            @if ($this->known($d['uri']))
                                <x-wire::badge color="success">{{ __('přidaná') }}</x-wire::badge>
                            @else
                                <x-wire::button size="xs" icon="outline:plus" wire:click="addFound({{ $i }})">{{ __('Přidat') }}</x-wire::button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-panel.card>
    @endif

    <x-panel.card flush :heading="__('Tiskové úlohy')" :description="__('Fronta se obnovuje sama. Úlohu webu poznáte podle jeho domény; zrušit, pozdržet a znovu vytisknout jde kteroukoli.')">
        <x-slot:buttons>
            <x-wire::button size="sm" :color="$jobsShown === 'active' ? 'primary' : 'gray'" :outlined="$jobsShown !== 'active'" wire:click="showJobs('active')">{{ __('Ve frontě') }}</x-wire::button>
            <x-wire::button size="sm" :color="$jobsShown === 'completed' ? 'primary' : 'gray'" :outlined="$jobsShown !== 'completed'" wire:click="showJobs('completed')">{{ __('Dokončené (7 dní)') }}</x-wire::button>
        </x-slot:buttons>
        @if ($jobs === [])
            <div class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400 sm:px-6">{{ $jobsShown === 'active' ? __('Ve frontě nic není.') : __('Za posledních 7 dní se nic netisklo.') }}</div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2 font-normal sm:px-6">{{ __('Úloha') }}</th>
                            <th class="py-2 pe-3 font-normal">{{ __('Odeslal') }}</th>
                            <th class="py-2 pe-3 font-normal">{{ __('Velikost') }}</th>
                            <th class="py-2 pe-3 font-normal">{{ __('Odesláno') }}</th>
                            <th class="py-2 pe-3 font-normal">{{ __('Stav') }}</th>
                            <th class="py-2 pe-4 sm:pe-6"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($jobs as $j)
                            <tr wire:key="job-{{ $j['id'] }}">
                                <td class="px-4 py-2 text-xs sm:px-6"><span class="font-mono">{{ $j['id'] }}</span>@if ($j['title'] ?? '')<br><span class="text-gray-500 dark:text-gray-400">{{ $j['title'] }}</span>@endif</td>
                                <td class="py-2 pe-3 text-xs">{{ $j['site'] ?? null ?: $j['user'] }}@if ($j['site'] ?? null)<br><span class="text-gray-500 dark:text-gray-400">{{ $j['user'] }}</span>@endif</td>
                                <td class="py-2 pe-3 text-xs tabular-nums">{{ $size($j['size']) }}</td>
                                <td class="py-2 pe-3 text-xs">{{ ($j['submitted'] ?? 0) > 0 ? \Illuminate\Support\Carbon::createFromTimestamp($j['submitted'])->timezone(\App\Support\ServerTime::zone())->format('j. n. H:i') : $j['when'] }}</td>
                                <td class="py-2 pe-3"><x-wire::badge :color="$jobColor[$j['state']] ?? 'gray'">{{ $jobLabel[$j['state']] ?? $j['state'] }}</x-wire::badge></td>
                                <td class="whitespace-nowrap py-2 pe-4 text-right sm:pe-6">
                                    @if (in_array($j['state'], ['pending', 'printing'], true))
                                        <x-wire::button size="xs" color="gray" outlined wire:click="jobAction('{{ $j['id'] }}', 'hold')">{{ __('Pozdržet') }}</x-wire::button>
                                    @elseif ($j['state'] === 'held')
                                        <x-wire::button size="xs" color="gray" outlined wire:click="jobAction('{{ $j['id'] }}', 'release')">{{ __('Uvolnit') }}</x-wire::button>
                                    @endif
                                    @if (in_array($j['state'], ['pending', 'printing', 'held', 'stopped'], true))
                                        <x-wire::button size="xs" color="danger" outlined wire:click="jobAction('{{ $j['id'] }}', 'cancel')" wire:confirm="{{ __('Zrušit úlohu :id?', ['id' => $j['id']]) }}">{{ __('Zrušit') }}</x-wire::button>
                                    @else
                                        <x-wire::button size="xs" color="gray" outlined icon="outline:arrow-path" wire:click="jobAction('{{ $j['id'] }}', 'restart')">{{ __('Vytisknout znovu') }}</x-wire::button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($jobsShown === 'active')
                <div class="flex flex-wrap gap-2 border-t border-gray-100 px-4 py-3 sm:px-6 dark:border-white/5">
                    @foreach (collect($jobs)->pluck('printer')->unique() as $printer)
                        <x-wire::button size="xs" color="danger" outlined wire:key="ca-{{ $printer }}" wire:click="cancelAll('{{ $printer }}')" wire:confirm="{{ __('Zrušit všechny úlohy tiskárny :name?', ['name' => $printer]) }}">{{ __('Zrušit vše na :name', ['name' => $printer]) }}</x-wire::button>
                    @endforeach
                </div>
            @endif
        @endif
    </x-panel.card>

    <x-panel.card :heading="__('Ovladače')" :description="__('Tiskárny s IPP Everywhere ovladač nepotřebují. Pro starší tiskárny doinstalujte balík ovladačů z Debianu a pak ho vyberte při přidání tiskárny.')">
        <form wire:submit="searchDrivers" class="flex flex-wrap items-center gap-3">
            <input type="search" wire:model="driverQuery" placeholder="{{ __('Výrobce a model, např. brother hl') }}"
                class="w-full max-w-sm rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
            <x-wire::button type="submit" size="sm" icon="outline:magnifying-glass">{{ __('Hledat ovladače') }}</x-wire::button>
            <span wire:loading wire:target="searchDrivers" class="text-xs text-gray-500 dark:text-gray-400">{{ __('Načítám…') }}</span>
        </form>
        @if ($drivers !== null)
            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <div>
                    <h4 class="mb-2 text-sm font-medium">{{ __('Nalezené ovladače') }}</h4>
                    @if ($drivers['drivers'] === [])
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádný ovladač neodpovídá. Zkuste balík ovladačů vpravo.') }}</p>
                    @else
                        <ul class="max-h-72 space-y-1 overflow-y-auto text-sm">
                            @foreach ($drivers['drivers'] as $d)
                                <li wire:key="drv-{{ md5($d['name']) }}">{{ $d['model'] }} <span class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $d['name'] }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div>
                    <h4 class="mb-2 text-sm font-medium">{{ __('Balíky ovladačů') }}</h4>
                    <ul class="space-y-2 text-sm">
                        @foreach ($drivers['packages'] as $pkg)
                            <li wire:key="pkg-{{ $pkg }}" class="flex items-center justify-between gap-2">
                                <span class="font-mono text-xs">{{ $pkg }}</span>
                                @if (in_array($pkg, $drivers['installed'], true))
                                    <x-wire::badge color="success">{{ __('nainstalováno') }}</x-wire::badge>
                                @else
                                    <x-wire::button size="xs" color="gray" outlined icon="outline:arrow-down-tray" wire:click="installDriver('{{ $pkg }}')" :disabled="isset($backgroundJobs['cups-driver'])">{{ __('Nainstalovat') }}</x-wire::button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
    </x-panel.card>
</div>
