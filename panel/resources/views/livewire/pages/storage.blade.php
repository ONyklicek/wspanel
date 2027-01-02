<div class="space-y-6">
    @include('partials.background-jobs')
    @if ($error)
        <x-panel.agent-error :error="$error" />
    @else
        @if (($advice = $this->advice()) !== [])
            <x-wire::section :heading="__('Doporučení')">
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                    @foreach ($advice as $a)
                        <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="advice-{{ $a['mount'] }}">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium {{ $a['level'] === 'danger' ? 'text-red-600 dark:text-red-400' : ($a['level'] === 'warning' ? 'text-amber-700 dark:text-amber-400' : '') }}">{{ $this->adviceTitle($a) }}</p>
                                <p class="text-gray-500 dark:text-gray-400">{{ $this->adviceText($a) }}</p>
                            </div>
                            @if ($a['grow'] !== null)
                                <x-wire::button size="sm" color="gray" outlined wire:click="growDisk({{ \Illuminate\Support\Js::from($a['mount']) }})">{{ __('Zvětšit…') }}</x-wire::button>
                            @endif
                            @if ($a['blank'] !== null)
                                <x-wire::button size="sm" color="gray" outlined wire:click="prepareDisk('{{ $a['blank'] }}')">{{ __('Připravit…') }}</x-wire::button>
                            @endif
                            @if ($a['kind'] !== null)
                                <x-wire::button size="sm" color="gray" outlined wire:click="moveAdvised('{{ $a['kind'] }}', {{ \Illuminate\Support\Js::from($a['to']) }})">{{ __('Přesunout…') }}</x-wire::button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-wire::section>
        @endif

        <x-wire::section :heading="__('Disky')" :description="__('Zálohy nechávají na disku volnou rezervu (desetinu, nejvýš 10 GB). Záloha, která by se nevešla, se nespustí, aby plný disk nezastavil databáze.')">
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                @foreach ($status['disks'] as $d)
                    @php($pct = $d['total'] > 0 ? (int) round(100 * ($d['total'] - $d['free']) / $d['total']) : 0)
                    <li class="space-y-1.5 py-3" wire:key="disk-{{ $d['mount'] }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <span><span class="font-mono font-medium">{{ $d['mount'] }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ $d['type'] }}</span></span>
                            <span class="text-gray-500 dark:text-gray-400">{{ __('volno :free z :total', ['free' => \Illuminate\Support\Number::fileSize($d['free'], 1), 'total' => \Illuminate\Support\Number::fileSize($d['total'], 1)]) }}</span>
                        </div>
                        <div class="h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                            <div class="h-full rounded-full {{ $pct >= 95 ? 'bg-red-500' : ($pct >= 85 ? 'bg-amber-500' : 'bg-primary-500') }}" style="width: {{ $pct }}%"></div>
                        </div>
                        @if ($this->contents($d['mount']) !== '')
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $this->contents($d['mount']) }}</p>
                        @endif
                        @if (($soon = $this->forecast($d)) !== null)
                            <p class="text-xs text-amber-700 dark:text-amber-400">{{ $soon }} {{ __('při současném tempu růstu.') }}</p>
                        @endif
                        @if (($growth = $this->growthText($d)) !== null)
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $growth }}</p>
                                @if (($d['grow']['blocked'] ?? '') === '')
                                    <x-wire::button size="xs" color="gray" outlined wire:click="growDisk({{ \Illuminate\Support\Js::from($d['mount']) }})">{{ __('Zvětšit…') }}</x-wire::button>
                                @endif
                            </div>
                        @endif
                        @if ($this->whyNot($d) !== null)
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Data sem přesunout nejde: :why.', ['why' => $this->whyNot($d)]) }}</p>
                        @endif
                        @if ($this->canBrowse($d['mount']))
                            <p><a href="{{ \App\Livewire\Pages\DiskFilesPage::url() }}?disk={{ urlencode($d['mount']) }}" class="text-xs text-primary-600 hover:underline dark:text-primary-400">{{ __('Procházet soubory') }}</a></p>
                        @endif
                        @if ($this->canDetach($d))
                            <div class="flex justify-end">
                                <x-wire::button size="xs" color="gray" outlined wire:click="detachDisk({{ \Illuminate\Support\Js::from($d['mount']) }})">{{ __('Odpojit…') }}</x-wire::button>
                            </div>
                        @elseif (($stays = $this->staysText($d)) !== null)
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="min-w-0 flex-1 text-xs text-gray-500 dark:text-gray-400">{{ $stays }}</p>
                                @if (($d['stays'] ?? '') === 'offsite')
                                    <x-wire::button size="xs" color="gray" outlined wire:click="mountAction('stopCopies')">{{ __('Vypnout kopírování…') }}</x-wire::button>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
                @foreach ($status['blank'] as $d)
                    <li class="py-3" wire:key="blank-{{ $d['name'] }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <span><span class="font-mono font-medium">/dev/{{ $d['name'] }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ $d['model'] ?? '' }}</span></span>
                            <span class="text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Number::fileSize($d['size'], 1) }}</span>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Prázdný nepoužitý disk. Až ho připravíte, půjdou na něj přesunout data.') }}</p>
                            <x-wire::button size="xs" color="gray" outlined wire:click="prepareDisk('{{ $d['name'] }}')">{{ __('Připravit…') }}</x-wire::button>
                        </div>
                    </li>
                @endforeach
                @foreach ($status['found'] ?? [] as $d)
                    <li class="py-3" wire:key="found-{{ $d['name'] }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <span><span class="font-mono font-medium">/dev/{{ $d['name'] }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$d['label'] ?? '', $d['type'] ?? '', $d['model'] ?? ''])) }}</span></span>
                            <span class="text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Number::fileSize($d['size'], 1) }}</span>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $this->foundText($d) }}</p>
                            <div class="flex flex-wrap gap-2">
                                @if (($d['why'] ?? '') === '')
                                    <x-wire::button size="xs" color="gray" outlined wire:click="attachDisk({{ \Illuminate\Support\Js::from($d['name']) }})">{{ __('Připojit…') }}</x-wire::button>
                                @endif
                                @if (($part = $this->freePart($d['name'])) !== null)
                                    <x-wire::button size="xs" color="gray" outlined wire:click="prepareDisk({{ \Illuminate\Support\Js::from($d['name']) }})">{{ __('Naformátovat…') }}</x-wire::button>
                                    @if (($part['before'] ?? '') !== '')
                                        <x-wire::button size="xs" color="gray" outlined wire:click="dropPart({{ \Illuminate\Support\Js::from($d['name']) }})">{{ __('Smazat…') }}</x-wire::button>
                                    @endif
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
                @foreach ($this->otherParts() as $d)
                    <li class="py-3" wire:key="part-{{ $d['name'] }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <span><span class="font-mono font-medium">/dev/{{ $d['name'] }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([$d['type'] ?? __('neznámý obsah'), $d['model'] ?? ''])) }}</span></span>
                            <span class="text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Number::fileSize($d['size'], 1) }}</span>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Část disku, kterou nic nepoužívá.') }}</p>
                            <div class="flex flex-wrap gap-2">
                                @if (($part = $this->freePart($d['name'])) !== null)
                                    <x-wire::button size="xs" color="gray" outlined wire:click="prepareDisk({{ \Illuminate\Support\Js::from($d['name']) }})">{{ __('Naformátovat…') }}</x-wire::button>
                                    @if (($part['before'] ?? '') !== '')
                                        <x-wire::button size="xs" color="gray" outlined wire:click="dropPart({{ \Illuminate\Support\Js::from($d['name']) }})">{{ __('Smazat…') }}</x-wire::button>
                                    @endif
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
                @foreach ($status['used'] ?? [] as $d)
                    <li class="py-3" wire:key="used-{{ $d['name'] }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                            <span><span class="font-mono font-medium">/dev/{{ $d['name'] }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ implode(' · ', array_filter([__('celý disk'), $d['model'] ?? ''])) }}</span></span>
                            <span class="text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Number::fileSize($d['size'], 1) }}</span>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="min-w-0 flex-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Nic ho nepoužívá. Je na něm: :what.', ['what' => $this->usedText($d)]) }} {{ $this->usedWhy($d) }}</p>
                            @if ($this->usedWhy($d) === null)
                                <x-wire::button size="xs" color="gray" outlined wire:click="prepareDisk({{ \Illuminate\Support\Js::from($d['name']) }})">{{ __('Naformátovat…') }}</x-wire::button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
            @unless ($this->forecastReady())
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Odhad, kdy se disky zaplní, se ukáže po týdnu měření.') }}</p>
            @endunless
        </x-wire::section>

        <x-wire::section :heading="__('Co jde přesunout')">
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                @foreach ($status['places'] as $p)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-3 py-3" wire:key="place-{{ $p['kind'] }}">
                        <div>
                            <p class="font-medium">{{ $this->kindLabel($p['kind']) }}</p>
                            <p class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $p['folder'] }}</p>
                            @if (! $p['connected'])
                                <p class="text-sm text-red-600 dark:text-red-400">{{ ($p['service'] ?? false) ? __('Disk s těmito daty není připojený. Služba se do jeho návratu nespustí.') : __('Disk se zálohami není připojený. Nové zálohy se do jeho návratu nevytvoří.') }}</p>
                            @elseif (! $p['movable'])
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Vlastní disk připojený správcem serveru.') }}</p>
                            @endif
                        </div>
                        <span class="text-gray-500 dark:text-gray-400">{{ $this->size($p) }} · {{ __('disk') }} <span class="font-mono">{{ $p['disk'] }}</span></span>
                    </li>
                @endforeach
            </ul>
        </x-wire::section>
    @endif
</div>
