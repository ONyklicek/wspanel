<div class="space-y-6">
    @include('partials.background-jobs')
    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('Volitelné části panelu. Základní instalace je bez nich; co zapnete, se doinstaluje jen tehdy, když je potřeba.') }}
        @if (($total = $this->memoryTotal()) !== null)
            {{ __('Jejich služby teď berou :size paměti.', ['size' => \Illuminate\Support\Number::fileSize($total, 0)]) }}
        @endif
    </p>

    <x-panel.card :actions="[$this->moduleAction('enableClients'), $this->moduleAction('disableClients')]" :heading="__('Klienti a balíčky')" :description="__('Hostování pro víc klientů: každý klient se přihlásí jen ke svým webům, databázím a DNS, s limity podle balíčku a kvótou disku. Bez modulu je panel pro jednoho správce.')">
        <x-slot:status><x-wire::badge :color="($this->clientsEnabled()) ? 'success' : 'gray'">{{ ($this->clientsEnabled()) ? __('zapnuto') : __('vypnuto') }}</x-wire::badge></x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">@if ($this->clientsEnabled()){{ __('Klientů: :n. Vypnout jde, jen když nejsou žádní klienti.', ['n' => $this->clientCount()]) }}@else{{ __('Po zapnutí přibudou v menu Hosting Klienti a Balíčky.') }}@endif</p>
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --clients=yes</span></x-slot:footer>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('enableMobile'), $this->moduleAction('mobilePush'), $this->moduleAction('disableMobile')]" :heading="__('Mobilní aplikace')" :description="__('Ovládání panelu z telefonu. Telefon se připojí QR kódem, každý požadavek podepisuje klíčem, který ho nikdy neopustí, a nebezpečné akce potvrzuje Face ID nebo otiskem.')">
        <x-slot:status><x-wire::badge :color="($this->mobileEnabled()) ? 'success' : 'gray'">{{ ($this->mobileEnabled()) ? __('zapnuto') : __('vypnuto') }}</x-wire::badge></x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">@if ($this->mobileEnabled()){{ __('Připojených telefonů: :n. Panel nemusí být na internetu, telefon se k němu dostane přes VPN.', ['n' => $this->mobileCount()]) }}@else{{ __('Po zapnutí přibude v menu účtu Mobilní aplikace.') }}@endif</p>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('installMail'), $this->moduleAction('uninstallMail')]" :heading="__('Pošta: schránky (IMAP, POP3, antispam)')" :description="__('Příjem pošty pro domény webů, schránky s kvótou, aliasy, přeposílání a automatické odpovědi, odesílání z poštovních programů přes 587/465, antispam Rspamd. Odesílání pošty z webů funguje i bez toho.')">
        <x-slot:status><x-wire::badge :color="($this->mailHosting()) ? 'success' : 'gray'">{{ ($this->mailHosting()) ? __('nainstalováno') : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">@if ($this->mailHosting()){{ __('Domény a schránky spravujete v menu Pošta; poštu pro doménu zapnete i při zakládání webu. Odinstalovat jde, když nezbývá žádná doména.') }}@else{{ __('Doinstaluje Dovecot a Rspamd; instalace trvá pár minut, panel mezitím můžete dál používat.') }}@endif</p>
        @include('partials.module-memory', ['bytes' => $this->memory('mail'), 'unused' => $this->unused('mail')])
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --mail-hosting=yes</span></x-slot:footer>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('installDns'), $this->moduleAction('uninstallDns')]" :heading="__('DNS server (PowerDNS)')" :description="__('Zóny domén přímo na tomto serveru: panel do nich sám zapisuje záznamy webů a pošty. Bez něj jde DNS spravovat v Cloudflare, nebo u registrátora podle záložky DNS webu.')">
        <x-slot:status><x-wire::badge :color="($this->dnsLocal()) ? 'success' : 'gray'">{{ ($this->dnsLocal()) ? __('nainstalováno') : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">@if ($this->dnsLocal()){{ __('Zóny spravujete v menu Síť → DNS. Odinstalovat jde, když na serveru nezbývá žádná zóna.') }}@else{{ __('Doinstaluje PowerDNS a otevře port 53; panel mezitím můžete dál používat.') }}@endif</p>
        @include('partials.module-memory', ['bytes' => $this->memory('dns'), 'unused' => $this->unused('dns')])
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --dns=powerdns</span></x-slot:footer>
    </x-panel.card>

    <x-panel.card :heading="__('Databázové servery')" :description="__('MariaDB, PostgreSQL a MongoDB; další engine i vyhrazený server pro jeden web přidáte v Databáze → Servery.')">
        <x-slot:status><x-wire::badge :color="($this->dbEngines() !== []) ? 'success' : 'gray'">{{ ($this->dbEngines() !== []) ? implode(', ', $this->dbEngines()) : __('žádný') }}</x-wire::badge></x-slot:status>
        <x-slot:buttons><x-wire::button size="sm" color="gray" outlined icon="outline:arrow-right" :href="\App\Livewire\Pages\DatabaseServersPage::url()">{{ __('Databázové servery') }}</x-wire::button></x-slot:buttons>
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Engine jde jen přidat: odinstalace by smazala databáze webů.') }}</p>
        <ul class="mt-2 space-y-1 text-sm">
            @foreach (['mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL', 'mongodb' => 'MongoDB', 'dedicated' => __('Vyhrazené servery webů')] as $part => $label)
                @if (($bytes = $this->memory($part)) > 0)
                    <li wire:key="mem-{{ $part }}" @class(['flex flex-wrap items-center gap-x-2', 'text-gray-600 dark:text-gray-300' => ! $this->unused($part), 'text-warning-700 dark:text-warning-400' => $this->unused($part)])>
                        {!! icon('outline:cpu-chip', 'h-4 w-4 shrink-0') !!}
                        <span>{{ $label }}: {{ \Illuminate\Support\Number::fileSize($bytes, 0) }}</span>
                        @if ($this->unused($part))
                            <span>· {{ __('nemá žádnou databázi') }}</span>
                        @endif
                    </li>
                @endif
            @endforeach
        </ul>
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --db=mariadb,postgres</span></x-slot:footer>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('installNode'), $this->moduleAction('moveNodeSites'), $this->moduleAction('removeNode')]" :heading="__('Node.js')" :description="__('Weby v režimu Node, server Inertia SSR u Laravelu a node/npm v shellu webů. Každá řada LTS má svou verzi; web si zvolí, na které běží.')">
        <x-slot:status><x-wire::badge :color="($this->nodeVersions() !== []) ? 'success' : 'gray'">{{ ($this->nodeVersions() !== []) ? collect($this->nodeVersions())->map(fn ($v) => 'Node '.$v)->implode(', ') : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        <ul class="space-y-1 text-sm text-gray-600 dark:text-gray-300">
            @foreach (array_reverse($this->nodeVersions()) as $v)
                <li>{{ $this->supportLabel('node', $v, 'Node.js '.$v) }}</li>
            @endforeach
        </ul>
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --node=22,24</span></x-slot:footer>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('upgradePython'), $this->moduleAction('installPython'), $this->moduleAction('removePython')]" :heading="__('Python (Django, Flask, FastAPI)')" :description="__('Weby v Pythonu pod gunicornem nebo uvicornem, každý release s vlastním virtualenv, deploy bez výpadku; úlohy na pozadí přes worker Celery.')">
        <x-slot:status><x-wire::badge :color="($this->pythonVersions() !== []) ? 'success' : 'gray'">{{ ($this->pythonVersions() !== []) ? implode(', ', $this->pythonLabels()) : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Python a uv se na server dostanou až tímto krokem. Opravná vydání nainstaluje Aktualizovat Python.') }}</p>
        @if ($this->pythonVersions() !== [])
            <ul class="mt-2 space-y-1 text-sm text-gray-600 dark:text-gray-300">
                @foreach ($this->pythonVersions() as $i => $v)
                    <li>{{ $this->supportLabel('python', $v, $this->pythonLabels()[$i]) }}</li>
                @endforeach
            </ul>
        @endif
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --python=3.13</span></x-slot:footer>
    </x-panel.card>

    @php($kv = $this->keyValue())
    <x-panel.card :actions="[$this->moduleAction('installValkey'), $this->moduleAction('uninstallValkey'), $this->moduleAction('installRedis'), $this->moduleAction('uninstallRedis')]" :heading="__('Valkey / Redis (cache, fronty, session)')" :description="__('Server pro cache, fronty a session webů. Každý web, který ho zapne, má vlastní instanci pod svým uživatelem, s heslem a limitem paměti. Na serveru může být Valkey, Redis 8, nebo oba (pak si web vybere).')">
        <x-slot:status>
            @foreach (\App\Actions\Server\ManageKeyValue::SERVERS as $server => $label)
                @if ($kv['servers'][$server]['installed'] ?? $server === 'valkey')
                    <x-wire::badge color="success">{{ $label }}</x-wire::badge>
                @endif
            @endforeach
        </x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">
            @foreach (\App\Actions\Server\ManageKeyValue::SERVERS as $server => $label)
                @if ($kv['servers'][$server]['installed'] ?? false)
                    {{ __(':server: webů :n', ['server' => $label, 'n' => count($kv['servers'][$server]['sites'] ?? [])]) }}@if (! $loop->last) · @endif
                @endif
            @endforeach
            @if ($kv['mail'] ?? null) · {{ __('antispam pošty běží na :server', ['server' => \App\Actions\Server\ManageKeyValue::SERVERS[$kv['mail']] ?? $kv['mail']]) }}@endif
        </p>
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --kv=valkey|redis|both</span></x-slot:footer>
    </x-panel.card>

    @php($mq = $this->rabbitmq())
    <x-panel.card :actions="[$this->moduleAction('installRabbitMQ'), $this->moduleAction('uninstallRabbitMQ')]" :heading="__('Fronty zpráv (RabbitMQ)')" :description="__('Fronta zpráv pro Symfony Messenger, Laravel (rabbitmq driver) a další AMQP klienty. Každý web má vlastní virtuální host a uživatele s limity; server poslouchá jen na 127.0.0.1.')">
        <x-slot:status><x-wire::badge :color="($mq['installed'] ?? false) ? (($mq['running'] ?? false) ? 'success' : 'danger') : 'gray'">{{ ($mq['installed'] ?? false) ? (($mq['running'] ?? false) ? __('běží') : __('neběží')) : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        @if ($mq['installed'] ?? false)
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Verze :v · weby: :n', ['v' => $mq['version'] ?? '?', 'n' => $mq['sites'] ?? 0]) }}</p>
            @include('partials.module-memory', ['bytes' => $this->memory('rabbitmq'), 'unused' => false])
        @endif
    </x-panel.card>

    @php($ms = $this->meilisearch())
    <x-panel.card :actions="[$this->moduleAction('installMeilisearch'), $this->moduleAction('uninstallMeilisearch')]" :heading="__('Vyhledávání (Meilisearch)')" :description="__('Rychlé fulltextové vyhledávání s překlepy a filtry, přímo pro Laravel Scout a Symfony. Každý web, který ho zapne, má vlastní instanci pod svým uživatelem, s klíčem, daty ve svém adresáři a limitem paměti z balíčku.')">
        <x-slot:status><x-wire::badge :color="($ms['installed'] ?? false) ? 'success' : 'gray'">{{ ($ms['installed'] ?? false) ? __('nainstalováno') : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        @if ($ms['installed'] ?? false)
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Verze :v · weby: :n', ['v' => $ms['version'] ?? '?', 'n' => $ms['sites'] ?? 0]) }}</p>
            @include('partials.module-memory', ['bytes' => $this->memory('meilisearch'), 'unused' => false])
        @endif
    </x-panel.card>

    @php($ts = $this->typesense())
    <x-panel.card :actions="[$this->moduleAction('installTypesense'), $this->moduleAction('uninstallTypesense')]" :heading="__('Vyhledávání (Typesense)')" :description="__('Rychlé vyhledávání s překlepy, filtry a vektorovým hledáním, pro Laravel Scout a Symfony. Každý web, který ho zapne, má vlastní instanci pod svým uživatelem, s klíčem, daty ve svém adresáři a limitem paměti z balíčku.')">
        <x-slot:status><x-wire::badge :color="($ts['installed'] ?? false) ? 'success' : 'gray'">{{ ($ts['installed'] ?? false) ? __('nainstalováno') : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        @if ($ts['installed'] ?? false)
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Verze :v · weby: :n', ['v' => $ts['version'] ?? '?', 'n' => $ts['sites'] ?? 0]) }}</p>
            @include('partials.module-memory', ['bytes' => $this->memory('typesense'), 'unused' => false])
        @endif
    </x-panel.card>

    @php($pv = $this->pgvector())
    <x-panel.card :actions="[$this->moduleAction('installPgvector'), $this->moduleAction('uninstallPgvector')]" :heading="__('Vektory v PostgreSQL (pgvector)')" :description="__('Ukládání a hledání vektorů (embeddingy pro AI, podobnost) přímo v databázi PostgreSQL, bez další služby. Zapíná se u jednotlivé databáze.')">
        <x-slot:status><x-wire::badge :color="($pv['installed'] ?? false) ? 'success' : 'gray'">{{ ($pv['installed'] ?? false) ? __('nainstalováno') : (($pv['postgresql'] ?? false) ? __('nenainstalováno') : __('vyžaduje PostgreSQL')) }}</x-wire::badge></x-slot:status>
        @if ($pv['installed'] ?? false)
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Databáze s pgvector: :list', ['list' => ($pv['databases'] ?? []) === [] ? __('žádná') : implode(', ', $pv['databases'])]) }}</p>
        @endif
    </x-panel.card>

    @php($os = $this->opensearch())
    <x-panel.card :actions="[$this->moduleAction('installOpenSearch'), $this->moduleAction('uninstallOpenSearch')]" :heading="__('Vyhledávání (OpenSearch)')" :description="__('Plnotextové vyhledávání a analýza logů kompatibilní s Elasticsearch (Apache 2.0). Jeden server pro všechny weby; každý web má vlastního uživatele, který vidí jen své indexy.')">
        <x-slot:status><x-wire::badge :color="($os['installed'] ?? false) ? (($os['health'] ?? '') === 'green' || ($os['health'] ?? '') === 'yellow' ? 'success' : 'danger') : 'gray'">{{ ($os['installed'] ?? false) ? ($os['health'] ?? __('neznámý stav')) : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        @if ($os['installed'] ?? false)
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Verze :v · weby: :n', ['v' => $os['version'] ?? '?', 'n' => $os['sites'] ?? 0]) }}</p>
            @include('partials.module-memory', ['bytes' => $this->memory('opensearch'), 'unused' => ($os['sites'] ?? 0) === 0])
        @endif
    </x-panel.card>

    @php($cups = $this->cups())
    <x-panel.card :actions="[$this->moduleAction('installCups'), $this->moduleAction('uninstallCups')]" :heading="__('Tisk (CUPS)')" :description="__('Tiskový server pro weby: aplikace tisknou faktury, štítky a doklady příkazem lp na tiskárny, které jim přidělíte. Tiskárny jde sdílet i do kancelářské sítě.')">
        <x-slot:status><x-wire::badge :color="($cups['installed'] ?? false) ? (($cups['running'] ?? false) ? 'success' : 'danger') : 'gray'">{{ ($cups['installed'] ?? false) ? (($cups['running'] ?? false) ? __('běží') : __('neběží')) : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        @if ($cups['installed'] ?? false)
            <x-slot:buttons><x-wire::button size="sm" color="gray" outlined icon="outline:arrow-right" :href="\App\Livewire\Pages\PrintingPage::url()">{{ __('Tiskárny') }}</x-wire::button></x-slot:buttons>
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Verze :v · tiskárny: :p · weby: :n', ['v' => $cups['version'] ?? '?', 'p' => $cups['printers'] ?? 0, 'n' => $cups['sites'] ?? 0]) }}@if ($cups['shared'] ?? false) · {{ __('sdílí se v síti') }}@endif</p>
            @include('partials.module-memory', ['bytes' => $this->memory('cups'), 'unused' => false])
        @endif
    </x-panel.card>

    @php($shieldOn = app(\App\Actions\Security\ManageShield::class)->settings()['enabled'])
    <x-panel.card :heading="__('Ochrana webů')" :description="__('Pozná útoky na weby, skenování a zkoušení hesel, nejdřív jen hlásí a na přání blokuje ve firewallu. Nic se neinstaluje.')">
        <x-slot:status><x-wire::badge :color="$shieldOn ? 'success' : 'gray'">{{ $shieldOn ? __('zapnuto') : __('vypnuto') }}</x-wire::badge></x-slot:status>
        <x-slot:buttons><x-wire::button size="sm" color="gray" outlined icon="outline:arrow-right" :href="\App\Livewire\Pages\ShieldPage::url()">{{ $shieldOn ? __('Otevřít') : __('Zapnout') }}</x-wire::button></x-slot:buttons>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('installXhprof'), $this->moduleAction('uninstallXhprof')]" :heading="__('Profilování PHP (XHProf + XHGui)')" :description="__('Kolik času a paměti zabraly jednotlivé funkce aplikace, s přehledem v XHGui. Zapíná se u každého webu zvlášť (PHP-FPM); profily vidí jen ten, kdo vidí web.')">
        <x-slot:status><x-wire::badge :color="($this->xhprof()) ? 'success' : 'gray'">{{ ($this->xhprof()) ? __('nainstalováno') : __('nenainstalováno') }}</x-wire::badge></x-slot:status>
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --xhprof=yes</span></x-slot:footer>
    </x-panel.card>

    <x-panel.card :actions="[$this->moduleAction('enableGames'), $this->moduleAction('disableGames')]" :heading="__('Herní servery')" :description="__('Minecraft (Paper, Vanilla, Fabric, Forge, NeoForge) a Factorio: každý server jako vlastní uživatel a služba s limity podle balíčku, konzole, hráči, pluginy a zálohy v panelu.')">
        <x-slot:status><x-wire::badge :color="($this->gamesEnabled()) ? 'success' : 'gray'">{{ ($this->gamesEnabled()) ? __('zapnuto') : __('vypnuto') }}</x-wire::badge></x-slot:status>
        <p class="text-sm text-gray-600 dark:text-gray-300">@if ($this->gamesEnabled()){{ __('Serverů: :n. Vypnout jde, jen když nejsou žádné herní servery.', ['n' => $this->gameCount()]) }}@else{{ __('Na server se nic neinstaluje: Java a server hry se stáhnou až s prvním herním serverem.') }}@endif</p>
        @if (app(\App\Actions\Server\ManageMirror::class)->role() !== '')
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Volba platí jen pro tento server. Druhý server zrcadla má svou a přepnutí provozu ji nezmění.') }}</p>
        @endif
        @include('partials.module-memory', ['bytes' => $this->memory('games'), 'unused' => false])
        <x-slot:footer>{{ __('Při instalaci:') }} <span class="font-mono">install.sh --games=yes</span></x-slot:footer>
    </x-panel.card>
</div>
