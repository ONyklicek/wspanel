<div class="space-y-6" wire:poll.5s="refreshState">
    @include('partials.background-jobs')
    @if ($error)
        <x-wire::section>
            <p class="text-sm text-red-600 dark:text-red-400">{{ __('Stav zrcadla se nepodařilo načíst:') }} {{ $error }}</p>
        </x-wire::section>
    @else
        @php($rt = $this->runtime())
        @php($peer = $state['peer'] ?? null)

        @if ($this->role() === 'fenced')
            <x-wire::callout color="danger" icon="outline:shield-exclamation" :heading="__('Tento server je odstavený')">
                {{ __('Neobsluhuje weby ani poštu a databáze jsou jen pro čtení. Důvod:') }}
                <strong>{{ $this->fencedReason() }}</strong>.
                @unless (($state['rejoin'] ?? false) || $this->rejoinsAsHome())
                    {{ __('Když je druhý server primár, připojte tento zpět jako jeho zrcadlo.') }}
                @endunless
            </x-wire::callout>
        @elseif ($this->role() === 'standby' && ! empty($rt['primary_down_since']) && ! str_starts_with($rt['primary_down_since'], '0001'))
            <x-wire::callout color="danger" icon="outline:exclamation-triangle" :heading="__('Primár neodpovídá')">
                {{ __('Od :ago neodpovídá spojení zrcadla, HTTPS ani HTTP.', ['ago' => $this->ago($rt['primary_down_since'])]) }}
                @if ($state['auto_failover'] ?? false)
                    {{ __('Automatické přepnutí proběhne po :s s, pokud odpovídá svědek.', ['s' => $state['failover_after'] ?? 60]) }}
                @else
                    {{ __('Automatické přepnutí je vypnuté: povyšte zrcadlo tlačítkem Povýšit na primár, nebo na serveru příkazem') }} <code>sudo panel-agent -mirror-promote</code>.
                @endif
            </x-wire::callout>
        @elseif ($this->role() === '')
            {{-- Before a role the page has two buttons only: say what comes after them. --}}
            @php($guide = \App\Livewire\Pages\HelpPage::url(parameters: ['doc' => 'high-availability/mirror-setup']))
            <x-wire::callout color="info" icon="outline:square-2-stack" :heading="__('Zrcadlo zatím není nastavené')">
                <ol class="list-decimal space-y-1 ps-5">
                    <li>{{ __('Na serveru, který obsluhuje weby, zvolte Nastavit jako primár. Panel ukáže párovací kód.') }}</li>
                    <li>{{ __('Na druhém, prázdném serveru zvolte Připojit jako zrcadlo a zadejte kód.') }}</li>
                    <li>{{ __('Pak se nahoře objeví Nastavení (svědci, automatické přepnutí), Plovoucí IP a Windows DNS. Nastavte je na obou serverech stejně.') }}</li>
                </ol>
                <a href="{{ $guide }}" class="mt-2 inline-block font-medium text-primary-600 hover:underline dark:text-primary-400" @wireNavigate($guide)>{{ __('Návod: nastavení zrcadla') }} →</a>
            </x-wire::callout>
        @endif

        <div class="grid gap-6 lg:grid-cols-3">
            <x-wire::section :heading="__('Tento server')">
                <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Role') }}</dt>
                    <dd><x-wire::badge :color="$this->roleColor()">{{ $this->roleLabel() }}</x-wire::badge></dd>
                    @if ($this->role() !== '')
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('ID') }}</dt><dd class="font-mono text-xs">{{ $state['node_id'] }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Adresa') }}</dt><dd class="font-mono text-xs">{{ $state['address'] }}:{{ $state['port'] }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('IP pro DNS') }}</dt><dd class="font-mono text-xs">{{ $state['lan_address'] ?: '—' }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Epocha') }}</dt><dd>{{ $state['epoch'] }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Od') }}</dt><dd>{{ $this->ago($state['since'] ?? null) }}</dd>
                    @endif
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Verze') }}</dt><dd>{{ $state['version'] ?? '?' }}</dd>
                </dl>
            </x-wire::section>

            <x-wire::section :heading="__('Druhý server')">
                @if ($peer)
                    @php($ph = $rt['peer'] ?? null)
                    <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Spojení') }}</dt>
                        <dd><x-wire::badge :color="($rt['peer_up'] ?? false) ? 'success' : 'danger'">{{ ($rt['peer_up'] ?? false) ? __('odpovídá') : __('neodpovídá') }}</x-wire::badge></dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Server') }}</dt><dd>{{ $peer['name'] ?? '' }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Adresa') }}</dt><dd class="font-mono text-xs">{{ $peer['address'] }}:{{ $peer['port'] }}</dd>
                        @if ($ph)
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Role') }}</dt><dd><x-wire::badge :color="$this->roleColor($ph['role'] ?? '')">{{ $this->roleLabel($ph['role'] ?? '') }}</x-wire::badge></dd>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Verze') }}</dt><dd>{{ $ph['version'] ?? '?' }}</dd>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Webů') }}</dt><dd>{{ $ph['sites'] ?? 0 }}</dd>
                            @if (str_starts_with((string) ($ph['panel_url'] ?? ''), 'https://'))
                                <dt class="text-gray-500 dark:text-gray-400">{{ __('Panel') }}</dt>
                                <dd class="break-all"><a href="{{ $ph['panel_url'] }}" target="_blank" rel="noopener" class="text-primary-600 dark:text-primary-400 hover:underline">{{ $ph['panel_url'] }}</a></dd>
                            @endif
                        @endif
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Naposledy') }}</dt><dd>{{ $this->ago($rt['peer_seen'] ?? null) }}</dd>
                    </dl>
                    @if (! ($rt['peer_up'] ?? true) && ! empty($rt['peer_error']))
                        <p class="mt-2 break-words text-xs text-red-600 dark:text-red-400">{{ $rt['peer_error'] }}</p>
                    @endif
                @elseif ($this->role() === 'primary')
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Čeká na zrcadlo: na druhém serveru zvolte Připojit jako zrcadlo a zadejte párovací kód.') }}
                        @if (! empty($state['pairing']['expires'])) {{ __('Kód platí do :t.', ['t' => \App\Support\ServerTime::at($state['pairing']['expires'])->format('H:i')]) }} @endif
                    </p>
                @else
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádný.') }}</p>
                @endif
            </x-wire::section>

            <x-wire::section :heading="__('Přepnutí')">
                <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                    @if (in_array($this->role(), ['primary', 'standby'], true) && $peer)
                        @php($ready = $this->switchReady())
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Plánovaně') }}</dt>
                        <dd><x-wire::badge :color="match ($ready) { true => 'success', false => 'warning', null => 'gray' }">{{ match ($ready) { true => __('připraveno'), false => __('zatím nejde'), null => __('neznámé') } }}</x-wire::badge></dd>
                        @if ($ready === false)
                            <dd class="col-span-2 space-y-1 text-xs text-gray-600 dark:text-gray-300">
                                @foreach ($this->switchWaitsFor() as $why)
                                    <p class="break-words">{{ $why }}</p>
                                @endforeach
                                <p>{{ __('Tlačítko pro přepnutí se objeví, až bude kopie úplná.') }}</p>
                            </dd>
                        @endif
                    @endif
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Automaticky') }}</dt>
                    <dd><x-wire::badge :color="($state['auto_failover'] ?? false) ? 'success' : 'gray'">{{ ($state['auto_failover'] ?? false) ? __('ano, po :s s', ['s' => $state['failover_after'] ?? 60]) : __('ne (ručně)') }}</x-wire::badge></dd>
                    @if ($home = $this->homeServer())
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Hlavní server') }}</dt>
                        <dd><x-wire::badge :color="$home['color']">{{ $home['name'] }}</x-wire::badge></dd>
                        @if ($home['note'] !== '')
                            <dd class="col-span-2 text-xs text-gray-600 dark:text-gray-300">{{ $home['note'] }}</dd>
                        @endif
                    @endif
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Svědci') }}</dt>
                    <dd class="space-y-1">
                        @forelse ((array) ($state['witness'] ?? []) as $w)
                            <div class="flex items-center gap-1 font-mono text-xs">
                                @if (array_key_exists($w, (array) ($rt['witness'] ?? [])))
                                    <x-wire::badge size="xs" :color="$rt['witness'][$w] ? 'success' : 'danger'">{{ $rt['witness'][$w] ? '✓' : '✗' }}</x-wire::badge>
                                @endif
                                {{ $w }}
                            </div>
                        @empty
                            <span class="text-gray-500 dark:text-gray-400">{{ __('žádný') }}</span>
                        @endforelse
                    </dd>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Plovoucí IP') }}</dt>
                    <dd>
                        @if (! empty($state['vip']))
                            <span class="font-mono text-xs">{{ $state['vip']['address'] }}/{{ $state['vip']['prefix'] }}</span>
                            <x-wire::badge size="xs" :color="$state['vip']['held'] ? 'success' : 'gray'">{{ $state['vip']['held'] ? __('drží tento server') : (($rt['peer']['vip'] ?? '') === $state['vip']['address'] ? __('drží druhý server') : __('nedrží ji nikdo z páru')) }}</x-wire::badge>
                        @else
                            <span class="text-gray-500 dark:text-gray-400">{{ __('nenastavena') }}</span>
                        @endif
                    </dd>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Windows DNS') }}</dt>
                    <dd>
                        @if (! empty($state['windns']))
                            <span class="font-mono text-xs">{{ $state['windns']['host'] }}</span>
                            <x-wire::badge size="xs" :color="$state['windns']['trusted'] ? 'success' : 'warning'">{{ $state['windns']['trusted'] ? __('ověřený') : __('neověřený hostitel') }}</x-wire::badge>
                        @else
                            <span class="text-gray-500 dark:text-gray-400">{{ __('nenastaveno') }}</span>
                        @endif
                    </dd>
                </dl>
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Bez panelu: sudo panel-agent -mirror-status, sudo panel-agent -mirror-promote') }}</p>
                @if ($this->role() !== '')
                    @php($where = \App\Livewire\Pages\HelpPage::url(parameters: ['doc' => 'high-availability/mirror']).'#'.(\App\Support\Handbook::lang() === 'cs' ? 'kde-se-co-nastavuje' : 'where-things-are-set'))
                    <a href="{{ $where }}" class="mt-2 inline-block text-xs font-medium text-primary-600 hover:underline dark:text-primary-400" @wireNavigate($where)>{{ __('Kde se nastavuje plovoucí IP, svědci a DNS') }} →</a>
                @endif
            </x-wire::section>
        </div>

        @php($inPair = $peer && in_array($this->role(), ['primary', 'standby'], true))
        @if ($inPair || $this->layers() !== [])
            <x-wire::section :heading="__('Kopie')" :description="$this->role() === 'primary' ? __('Co z tohoto serveru drží zrcadlo a jak čerstvé to je.') : __('Co zrcadlo drží a jak čerstvé to je.')">
                @if ($inPair)
                    @php($sync = $this->syncSummary())
                    <div class="mb-2 flex flex-wrap items-center gap-2 text-sm">
                        <span class="font-medium">{{ __('Synchronizace') }}</span>
                        <x-wire::badge :color="$sync['color']">{{ $sync['label'] }}</x-wire::badge>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $sync['note'] }}</span>
                    </div>
                @endif
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                    @foreach ($this->layers() as $l)
                        <li class="flex flex-wrap items-start justify-between gap-2 py-2" wire:key="layer-{{ $l['key'] }}">
                            <span class="flex items-center gap-2">
                                <x-wire::badge size="xs" :color="$l['ok'] ? 'success' : 'danger'">{{ $l['ok'] ? __('v pořádku') : __('chyba') }}</x-wire::badge>
                                <span class="font-medium">{{ $l['label'] }}</span>
                            </span>
                            <span class="text-right text-xs text-gray-500 dark:text-gray-400">
                                {{ $l['detail'] }}
                                @if ($l['lag'] !== null) · {{ __('zpoždění :s s', ['s' => round($l['lag'], 1)]) }} @endif
                                · {{ $this->ago($l['at']) }}
                                @if (! $l['ok'] && $l['error'] !== '')
                                    <span class="block break-words text-red-600 dark:text-red-400">{{ $l['error'] }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </x-wire::section>
        @endif

        @if ($inPair && ($mirrored = $this->mirroredSites()))
            <x-wire::section :heading="__('Weby v zrcadle')" :description="__('Co se z každého webu kopíruje na zrcadlo a co se spustí, až převezme provoz.')">
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                    @foreach ($mirrored as $s)
                        <li class="space-y-1 py-2" wire:key="mirrored-site-{{ $s['domain'] }}">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ $s['domain'] }}</span>
                                @if ($s['disabled'])
                                    <x-wire::badge size="xs" color="gray">{{ __('vypnutý') }}</x-wire::badge>
                                @endif
                                @foreach ($s['parts'] as $p)
                                    <x-wire::badge size="xs" :color="match ($p['ok']) { true => 'success', false => 'danger', null => 'gray' }">{{ $p['label'] }}: {{ match ($p['ok']) { true => __('v pořádku'), false => __('chyba'), null => __('neznámé') } }}</x-wire::badge>
                                @endforeach
                            </div>
                            @if ($s['workers'] !== '')
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Po převzetí se spustí: :list', ['list' => $s['workers']]) }}</p>
                            @endif
                            @if ($s['local'] !== '')
                                <p class="text-xs text-amber-700 dark:text-amber-400">{{ __('Jen na primáru, nekopíruje se: :list. Po převzetí tato data nebudou dostupná, dokud se provoz nevrátí.', ['list' => $s['local']]) }}</p>
                            @endif
                            @if ($s['mounts'] !== '')
                                <p class="text-xs text-amber-700 dark:text-amber-400">{{ __('Nekopíruje se obsah síťových disků: :list. Po převzetí se připojí na druhém serveru, pokud jsou odtud dostupné.', ['list' => $s['mounts']]) }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-wire::section>
        @endif

        @if ($this->nodeSites() !== [])
            <x-wire::section :heading="__('Weby mimo zrcadlo')" :description="__('Nekopírují se: běží jen na svém serveru, a jen když ten obsluhuje weby. Nastavení webu → Zrcadlo.')">
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                    @foreach ($this->nodeSites() as $s)
                        <li class="flex flex-wrap items-start justify-between gap-2 py-2" wire:key="node-site-{{ $s['domain'] }}">
                            <span class="flex items-center gap-2">
                                <x-wire::badge size="xs" :color="$s['here'] ? 'success' : 'warning'">{{ $s['here'] ? __('tento server') : __('jen na :node', ['node' => $s['node']]) }}</x-wire::badge>
                                <span class="font-medium">{{ $s['domain'] }}</span>
                            </span>
                            <span class="text-right text-xs text-gray-500 dark:text-gray-400">{{ $s['databases'] !== '' ? __('databáze: :list', ['list' => $s['databases']]) : __('bez databáze MariaDB') }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-wire::section>
        @endif

        @if ($this->role() === '')
            <x-wire::section :heading="__('Jak zrcadlo funguje')">
                <div class="space-y-2 text-sm text-gray-600 dark:text-gray-300">
                    <p>{{ __('Dva servery: primár obsluhuje weby, zrcadlo (standby) drží jeho kopii a při výpadku převezme provoz. Zrcadlo může běžet i ve VM v Hyper-V na Windows.') }}</p>
                    <p>{{ __('Zrcadlo se připojuje k primáru jedním šifrovaným spojením (vzájemné TLS) a stahuje: stav a konfiguraci, soubory webů a poštu (rsync), databáze průběžnou replikací (MariaDB, PostgreSQL, MongoDB i vyhrazené DB servery) a repliku Valkey/Redis každého webu.') }}</p>
                    <p>{{ __('O přepnutí rozhoduje agent zrcadla sám, takže funguje i tehdy, když vypadne panel primáru. Automaticky jen se svědkem (brána LAN, řadič domény): odříznuté zrcadlo se nikdy samo nepovýší. Primár, který ztratí spojení se zrcadlem i se svědky, se sám odstaví. Když se oba vrátí, rozhodne epocha, který je primár.') }}</p>
                    <p>{{ __('Ve stejné LAN je nejjednodušší plovoucí IP: jedna volná adresa, kterou drží vždy aktivní server. DNS i router na ni míří natrvalo a při přepnutí se nic nepřepisuje. Jinak aktivní server přepíše A záznamy svých webů ve Windows DNS (a v Cloudflare, mají-li servery různé veřejné IP); pro přesměrování portů na routeru jsou háky v /etc/wspanel/mirror/hooks/promote.d.') }}</p>
                    <p>{{ __('Každý server má vlastní panel (vlastní doménu): na zrcadle spravujete server samotný (aktualizace, moduly, služby, zrcadlo), weby, databáze a poštu na aktivním serveru.') }}</p>
                </div>
            </x-wire::section>
        @endif

        @if ($this->events() !== [])
            <x-wire::section :heading="__('Události')">
                <ul class="space-y-1 text-sm">
                    @foreach ($this->events() as $e)
                        <li class="flex gap-3">
                            <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ \App\Support\ServerTime::at($e['at'])->format('j. n. H:i:s') }}</span>
                            <span @class(['text-red-600 dark:text-red-400' => $e['level'] === 'danger', 'text-amber-700 dark:text-amber-400' => $e['level'] === 'warning'])>{{ $e['message'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-wire::section>
        @endif
    @endif
</div>
