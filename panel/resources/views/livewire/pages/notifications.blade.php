<div class="space-y-4">
    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Panel napíše, když web přestane odpovídat, vyprší certifikát, spadne služba nebo dochází disk (správci), a když se problém vyřeší; volitelně i o dokončených deployích a správci o přihlášení na server přes SSH. Ozve se jen při změně: problém musí trvat dvě kontroly po sobě (dvě minuty). Kanály jsou vaše vlastní, klient dostává zprávy jen o svých webech.') }}</p>
    @if ($this->isAdmin())
        @php($smtp = $this->smtp())
        <p class="text-sm text-gray-600 dark:text-gray-300">
            {{ __('E-maily odchází:') }}
            @if ($smtp['enabled'] ?? false)
                <x-wire::badge color="info">{{ __('přes :host:port', ['host' => $smtp['host'], 'port' => $smtp['port']]) }}</x-wire::badge> <span class="text-xs text-gray-500">{{ __('jako :from', ['from' => $smtp['from_address']]) }}</span>
            @else
                <x-wire::badge color="gray">{{ __('poštou tohoto serveru') }}</x-wire::badge>
            @endif
        </p>
        @php($heartbeat = $this->heartbeat())
        @if ($heartbeat['url'] !== null)
            <x-wire::callout :color="($heartbeat['last']['ok'] ?? true) ? 'success' : 'danger'" icon="outline:heart" :heading="__('Hlídání serveru zvenku je zapnuté')">
                {{ __('Healthchecks.io dostává signál každých pět minut.') }}
                @if ($heartbeat['last'] !== null)
                    {{ __('Naposledy') }} {{ \Illuminate\Support\Carbon::parse($heartbeat['last']['at'])->diffForHumans() }}:
                    {{ $heartbeat['last']['ok'] ? ($heartbeat['last']['failing'] > 0 ? __('odešel s :count vážnými problémy', ['count' => $heartbeat['last']['failing']]) : __('v pořádku')) : __('neodešel').' ('.$heartbeat['last']['error'].')' }}
                @endif
            </x-wire::callout>
        @endif
        @php($monitoring = $this->monitoring())
        @if ($monitoring['enabled'])
            <x-wire::callout :color="($monitoring['last']['ok'] ?? true) ? 'success' : 'danger'" icon="outline:signal" :heading="__('Server hlásí stav do monitoringu :host', ['host' => parse_url($monitoring['url'], PHP_URL_HOST)])">
                @if ($monitoring['last'] !== null)
                    {{ __('Naposledy') }} {{ \Illuminate\Support\Carbon::parse($monitoring['last']['at'])->diffForHumans() }}:
                    {{ $monitoring['last']['ok'] ? __('odesláno, kontrol: :checks, s problémem: :failing', ['checks' => $monitoring['last']['checks'], 'failing' => $monitoring['last']['failing']]) : __('neodešlo').' ('.$monitoring['last']['error'].')' }}
                @endif
                @if ($monitoring['sites'] > 0)
                    {{ __('Chyby aplikací se posílají z webů: :count.', ['count' => $monitoring['sites']]) }}
                @endif
            </x-wire::callout>
        @endif
    @endif
    @livewire(\App\Livewire\NotificationChannelTable::class)
    <div>
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Co panel poslal, komu, proč a jak to dopadlo, za posledních 90 dní. „Nikomu“ znamená, že událost neposílá žádný kanál.') }}</p>
    </div>
    @livewire(\App\Livewire\NotificationHistoryTable::class)
</div>
