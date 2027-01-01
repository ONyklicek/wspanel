<div class="space-y-6" wire:poll.4s="refreshState">
    @if ($error)
        <x-wire::section>
            <p class="text-sm text-red-600 dark:text-red-400">{{ __('Stav přenosu se nepodařilo načíst:') }} {{ $error }}</p>
        </x-wire::section>
    @else
        @php($src = $state['source'] ?? null)
        @php($transfers = $this->transfers())
        <div class="grid gap-6 lg:grid-cols-2">
            <x-wire::section :heading="__('Weby sem (tento server je cílem)')">
                @if ($src)
                    <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Zdrojový server') }}</dt><dd>{{ $src['name'] ?? '' }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Adresa') }}</dt><dd class="font-mono text-xs">{{ $src['address'] }}:{{ $src['port'] }}</dd>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Spojení') }}</dt>
                        <dd>
                            @if ($sourceError)
                                <x-wire::badge color="danger">{{ __('neodpovídá') }}</x-wire::badge>
                            @else
                                <x-wire::badge color="success">{{ __('odpovídá') }}</x-wire::badge>
                            @endif
                        </dd>
                        @if (! empty($source['version']))
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Verze') }}</dt><dd>{{ $source['version'] }}</dd>
                        @endif
                        @if (str_starts_with((string) ($src['panel_url'] ?? ''), 'https://'))
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Panel') }}</dt>
                            <dd class="break-all"><a href="{{ $src['panel_url'] }}" target="_blank" rel="noopener" class="text-primary-600 dark:text-primary-400 hover:underline">{{ $src['panel_url'] }}</a></dd>
                        @endif
                    </dl>
                    @if ($sourceError)
                        <p class="mt-2 break-words text-xs text-red-600 dark:text-red-400">{{ $sourceError }}</p>
                    @endif
                @else
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Žádný. Na starém serveru zvolte Nabídnout přenos s adresou tohoto serveru a tady pak Připojit zdrojový server.') }}</p>
                @endif
            </x-wire::section>

            <x-wire::section :heading="__('Weby odsud (tento server je zdrojem)')">
                @if (! empty($state['offer']))
                    <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('Nabídnuto pro :allow, kód platí do :t.', ['allow' => $state['offer']['allow'], 't' => \App\Support\ServerTime::at($state['offer']['expires'])->format('j. n. H:i')]) }}</p>
                @endif
                @forelse ($state['targets'] ?? [] as $target)
                    <div class="flex items-center justify-between gap-3 border-t border-gray-100 py-2 text-sm first:border-0 dark:border-gray-800">
                        <div>
                            <span class="font-medium">{{ $target['name'] ?: $target['address'] }}</span>
                            <span class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $target['address'] }}</span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">· {{ __('připojen :ago', ['ago' => $this->ago($target['since'] ?? null)]) }}</span>
                        </div>
                    </div>
                @empty
                    @if (empty($state['offer']))
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádný nový server. Přenos nabídnete tlačítkem Nabídnout přenos.') }}</p>
                    @endif
                @endforelse
                @if (! empty($state['moved']))
                    <h4 class="mt-4 text-sm font-medium">{{ __('Přesunuté weby (požadavky jdou na nový server)') }}</h4>
                    <ul class="mt-1 space-y-1 text-sm">
                        @foreach ($state['moved'] as $m)
                            <li><span class="font-medium">{{ $m['domain'] }}</span> → <span class="font-mono text-xs">{{ $m['address'] }}</span> <span class="text-xs text-gray-500 dark:text-gray-400">{{ $this->ago($m['since'] ?? null) }}</span></li>
                        @endforeach
                    </ul>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Až doména ukazuje na nový server a přenos je tam dokončený, web tady smažte (Weby → Smazat).') }}</p>
                @endif
            </x-wire::section>
        </div>

        @if (($takeover['state'] ?? 'none') !== 'none')
            @php($run = $takeover['run'] ?? [])
            <x-wire::section :heading="__('Tento server: převzetí provozu')">
                <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Stav') }}</dt>
                    <dd>
                        @if ($takeover['state'] === 'pending')
                            <x-wire::badge color="info">{{ __('weby obsluhuje původní server') }}</x-wire::badge>
                        @else
                            <x-wire::badge color="success">{{ __('weby už obsluhuje panel') }}</x-wire::badge>
                        @endif
                    </dd>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Původní webový server') }}</dt>
                    <dd class="flex flex-wrap gap-2">
                        @foreach ($takeover['services'] ?? [] as $svc)
                            <span class="font-mono text-xs">{{ $svc['unit'] }}</span>
                            <x-wire::badge :color="$svc['active'] ? 'success' : 'gray'">{{ $svc['active'] ? __('běží') : __('stojí') }}</x-wire::badge>
                        @endforeach
                    </dd>
                </dl>
                @php($phases = \App\Actions\Server\ManageTakeover::PHASES)
                @php($phase = $run['phase'] ?? null)
                @if (array_key_exists((string) $phase, $phases) || in_array($phase, ['done', 'failed'], true))
                    @php($at = $phase === 'failed' ? ($run['failed_in'] ?? null) : $phase)
                    @php($reached = $phase === 'done' ? count($phases) : (int) array_search($at, array_keys($phases), true))
                    <ol class="mt-4 space-y-1.5 text-sm" data-wire="takeover-steps">
                        @foreach (array_keys($phases) as $i => $key)
                            <li class="flex items-center gap-2">
                                @if ($i < $reached)
                                    <x-wire::icon name="outline:check-circle" class="h-4 w-4 text-green-700 dark:text-green-400" />
                                @elseif ($i === $reached && $phase === 'failed')
                                    <x-wire::icon name="outline:x-circle" class="h-4 w-4 text-red-600 dark:text-red-400" />
                                @elseif ($i === $reached)
                                    <x-wire::icon name="outline:arrow-path" class="h-4 w-4 animate-spin text-primary-600 dark:text-primary-400" />
                                @else
                                    <span class="inline-block h-4 w-4 rounded-full border border-gray-300 dark:border-gray-600"></span>
                                @endif
                                <span @class(['text-gray-500 dark:text-gray-400' => $i > $reached, 'font-medium' => $i === $reached && $phase !== 'done'])>{{ __($phases[$key]) }}</span>
                                @if (in_array($key, ['stopping', 'syncing', 'switching'], true))
                                    <x-wire::badge color="gray" size="sm">{{ __('weby nedostupné') }}</x-wire::badge>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                    @if ($takeover['stuck'] ?? false)
                        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ __('Krok se už dlouho nepohnul: zkontrolujte, že běží fronta úloh (systemctl status panel-queue).') }}</p>
                    @endif
                @endif
                @if ($phase === 'failed')
                    <p class="mt-3 break-words text-sm text-red-600 dark:text-red-400">{{ __('Převzetí se nepodařilo:') }} {{ $run['error'] ?? '' }}</p>
                @elseif ($phase === 'done' && $takeover['downtime'] !== null)
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ __('Weby byly nedostupné :seconds s.', ['seconds' => $takeover['downtime']]) }}</p>
                @endif
                @foreach ($run['warnings'] ?? [] as $warning)
                    <p class="mt-1 break-words text-sm text-amber-700 dark:text-amber-400">{{ $warning }}</p>
                @endforeach
                @if (! empty($takeover['check']['sites']))
                    @php($check = $takeover['check'])
                    <div class="mt-4 overflow-x-auto">
                        <p class="mb-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Kontrola webů :ago (panel na portu :port)', ['ago' => $this->ago($check['at'] ?? null), 'port' => $check['port'] ?? '']) }}</p>
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-1 pr-3 font-normal">{{ __('Web') }}</th>
                                    @if (($check['state'] ?? null) === 'pending')<th class="py-1 pr-3 font-normal">{{ __('Původní server') }}</th>@endif
                                    <th class="py-1 pr-3 font-normal">{{ __('Panel') }}</th>
                                    <th class="py-1 font-normal"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($check['sites'] as $s)
                                    <tr wire:key="check-{{ $s['domain'] }}" class="border-t border-gray-100 dark:border-gray-800">
                                        <td class="py-1 pr-3 font-medium">{{ $s['domain'] }}</td>
                                        @foreach (($check['state'] ?? null) === 'pending' ? ['old', 'panel'] : ['panel'] as $side)
                                            @php($r = $s[$side] ?? [])
                                            <td class="py-1 pr-3 font-mono text-xs" title="{{ $r['location'] ?? ($r['error'] ?? '') }}">
                                                {{ isset($r['status']) ? 'HTTP '.$r['status'] : __('neodpovídá') }}{{ ($r['scheme'] ?? 'https') === 'http' ? ' (http)' : '' }}
                                                <span class="text-gray-500 dark:text-gray-400">{{ isset($r['ms']) ? $r['ms'].' ms' : '' }}</span>
                                            </td>
                                        @endforeach
                                        <td class="py-1">
                                            @if ($s['ok'] ?? false)
                                                <x-wire::badge color="success">{{ __('v pořádku') }}</x-wire::badge>
                                            @else
                                                <x-wire::badge color="danger" :title="\App\Actions\Server\ManageTakeover::problem($s)">{{ __('neodpovídá') }}</x-wire::badge>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if ($takeover['state'] === 'pending')
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ __('Weby dál běží na původním serveru. Načtěte weby tohoto serveru, zkopírujte je do panelu a zkontrolujte je na portu :port (např. https://domena::port s doménou v souboru hosts). Pak převezměte provoz.', ['port' => $takeover['https_port'] ?? '']) }}</p>
                @else
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ __('Panel obsluhuje porty 80 a 443 a weby si vystavují certifikáty. Když je vše v pořádku, převzetí dokončete; jinak ho vraťte zpět.') }}</p>
                @endif
            </x-wire::section>
        @endif

        @if (! empty($pending))
            <x-wire::callout color="warning" icon="outline:key" :heading="__('Potvrďte klíč serveru :host', ['host' => $ssh['host']])">
                <p class="text-sm">{{ __('Než se k serveru poprvé připojíme, porovnejte jeho otisk s tím, co na něm ukáže příkaz') }} <code>ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code>.</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach ($pending['fingerprints'] ?? [] as $fp)
                        <x-wire::button size="sm" wire:click="trustHost({{ \Illuminate\Support\Js::from($fp) }})">{{ __('Důvěřovat :fp', ['fp' => $fp]) }}</x-wire::button>
                    @endforeach
                </div>
                <p class="mt-3 text-sm">{{ __('A přidejte tento klíč do ~/.ssh/authorized_keys uživatele :user na tom serveru:', ['user' => $ssh['user']]) }}</p>
                <pre class="mt-1 overflow-x-auto rounded bg-gray-50 p-2 text-xs dark:bg-gray-900">{{ $pending['public_key'] ?? '' }}</pre>
            </x-wire::callout>
        @endif

        @if (! empty($probe))
            <x-wire::section :heading="__('Na serveru :host (:panel)', ['host' => $this->sourceName(), 'panel' => __(\App\Actions\Server\ManageImport::PANELS[$probe['panel'] ?? 'none'] ?? '')])">
                @if (! ($probe['rsync'] ?? false))
                    <p class="text-sm text-red-600 dark:text-red-400">{{ __('Na serveru chybí rsync: nainstalujte ho tam (apt install rsync / dnf install rsync).') }}</p>
                @endif
                @forelse ($this->probedSites() as $s)
                    <div wire:key="probed-{{ $s['domain'] }}" class="flex flex-wrap items-center gap-x-3 border-t border-gray-100 py-2 text-sm first:border-0 dark:border-gray-800">
                        <span class="font-medium">{{ $s['domain'] }}</span>
                        <x-wire::badge color="gray">{{ $s['framework'] === 'laravel' ? 'Laravel' : 'PHP'.(($s['php'] ?? '') !== '' ? ' '.$s['php'] : '') }}</x-wire::badge>
                        <span class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $s['framework'] === 'laravel' ? $s['project'] : $s['path'] }}</span>
                        @if (($s['databases'] ?? []) !== [])<span class="text-xs text-gray-500 dark:text-gray-400">{{ __('databáze: :list', ['list' => collect($s['databases'])->pluck('name')->join(', ')]) }}</span>@endif
                        @if (($s['aliases'] ?? []) !== [])<span class="text-xs text-gray-500 dark:text-gray-400">{{ __('aliasy: :list', ['list' => implode(', ', $s['aliases'])]) }}</span>@endif
                        @if ($s['here'])<x-wire::badge color="info">{{ __('už je tady') }}</x-wire::badge>@endif
                    </div>
                @empty
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádné weby. Na serveru bez panelu je přidejte tlačítkem Přidat web ručně.') }}</p>
                @endforelse
                <div class="mt-3"><x-wire::button size="sm" color="gray" wire:click="forgetServer">{{ __('Zapomenout server') }}</x-wire::button></div>
            </x-wire::section>
        @endif

        <x-wire::section :heading="__('Přenosy na tento server')">
            @forelse ($transfers as $t)
                <div wire:key="transfer-{{ $t->id }}" class="border-t border-gray-100 py-3 first:border-0 dark:border-gray-800">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">{{ $t->domain }}</span>
                            <x-wire::badge :color="$this->statusColor($t->status)">{{ __(\App\Models\SiteTransfer::STATUSES[$t->status] ?? $t->status) }}</x-wire::badge>
                            @if ($t->isBusy() && $t->currentStep())
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $this->stepLabel($t) }} ({{ $t->step + 1 }}/{{ count($t->plan ?? []) }})</span>
                                <x-wire::icon name="outline:arrow-path" class="h-4 w-4 animate-spin text-gray-400" />
                            @endif
                            @if ($t->status === 'failed' && $t->currentStep())
                                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('u kroku: :step', ['step' => $this->stepLabel($t)]) }}</span>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($t->status === 'synced' && \App\Actions\Server\ManageTakeover::isLocal($t))
                                <x-wire::button size="sm" color="gray" wire:click="sync({{ $t->id }})">{{ __('Synchronizovat znovu') }}</x-wire::button>
                            @elseif ($t->status === 'synced' && $t->kind === 'ssh')
                                <x-wire::button size="sm" color="gray" wire:click="sync({{ $t->id }})">{{ __('Synchronizovat znovu') }}</x-wire::button>
                                <x-wire::button size="sm" color="success" wire:click="finish({{ $t->id }})">{{ __('Dokončit') }}</x-wire::button>
                                <x-wire::button size="sm" color="gray" wire:click="finish({{ $t->id }}, true)" wire:confirm="{{ __('Dokončit, i když doména ještě neukazuje sem? Web pak zkusí získat certifikát Let\'s Encrypt, což se podaří, až doména bude ukazovat sem.') }}">{{ __('Dokončit i tak') }}</x-wire::button>
                            @elseif ($t->status === 'synced')
                                <x-wire::button size="sm" color="gray" wire:click="sync({{ $t->id }})">{{ __('Synchronizovat znovu') }}</x-wire::button>
                                <x-wire::button size="sm" color="warning" wire:click="switchOver({{ $t->id }})" wire:confirm="{{ __('Na zdroji se ukáže stránka údržby, proběhne poslední synchronizace a pak zdroj začne posílat požadavky webu sem. Pokračovat?') }}">{{ __('Přepnout') }}</x-wire::button>
                            @elseif ($t->status === 'switched')
                                <x-wire::button size="sm" color="success" wire:click="finish({{ $t->id }})">{{ __('Dokončit') }}</x-wire::button>
                                <x-wire::button size="sm" color="gray" wire:click="finish({{ $t->id }}, true)" wire:confirm="{{ __('Dokončit, i když doména ještě neukazuje sem? Web pak zkusí získat certifikát Let\'s Encrypt, což se podaří, až doména bude ukazovat sem.') }}">{{ __('Dokončit i tak') }}</x-wire::button>
                                <x-wire::button size="sm" color="gray" wire:click="cancelSwitch({{ $t->id }})" wire:confirm="{{ __('Web bude zase obsluhovat zdrojový server. Změny udělané mezitím tady na něj nepřejdou. Pokračovat?') }}">{{ __('Vrátit na zdroj') }}</x-wire::button>
                            @elseif ($t->status === 'failed')
                                <x-wire::button size="sm" wire:click="retry({{ $t->id }})">{{ __('Zkusit znovu') }}</x-wire::button>
                                @if ($t->phase === 'switch')
                                    <x-wire::button size="sm" color="gray" wire:click="cancelSwitch({{ $t->id }})">{{ __('Vrátit na zdroj') }}</x-wire::button>
                                @endif
                            @endif
                            @if (! $t->isBusy() && in_array($t->status, ['done', 'failed'], true))
                                <x-wire::button size="sm" color="gray" wire:click="forget({{ $t->id }})" wire:confirm="{{ __('Smazat záznam o přenosu? Web zůstane.') }}">{{ __('Smazat záznam') }}</x-wire::button>
                            @endif
                        </div>
                    </div>
                    <div class="mt-1 flex flex-wrap gap-x-4 text-xs text-gray-500 dark:text-gray-400">
                        <span>{{ __('ze :source', ['source' => $t->source]) }}</span>
                        @if ($t->synced_at)<span>{{ __('synchronizováno :ago', ['ago' => $this->ago($t->synced_at)]) }}</span>@endif
                        @if ($t->switched_at)<span>{{ __('přepnuto :ago', ['ago' => $this->ago($t->switched_at)]) }}</span>@endif
                        @if (isset($t->stats['files_env']['bytes']) || isset($t->stats['files']['bytes']))
                            <span>{{ __('soubory: :size', ['size' => \Illuminate\Support\Number::fileSize((int) ($t->stats['files']['bytes'] ?? $t->stats['files_env']['bytes']))]) }}</span>
                        @endif
                    </div>
                    @if ($t->error)
                        <p class="mt-1 break-words text-xs text-red-600 dark:text-red-400">{{ $t->error }}</p>
                    @endif
                    @if ($t->status === 'synced' && \App\Actions\Server\ManageTakeover::isLocal($t))
                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ __('Zkontrolujte web na portu panelu pro převzetí; do provozu ho uvede Převzít provoz.') }}</p>
                    @elseif ($t->status === 'synced' && $t->kind === 'ssh')
                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ __('Zkontrolujte web na tomto serveru, synchronizujte ho naposledy, změňte záznamy A/AAAA domény na adresu tohoto serveru a přenos dokončete.') }}</p>
                    @endif
                    @if ($t->status === 'switched')
                        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ __('Zdroj teď posílá požadavky webu sem. Změňte záznamy A/AAAA domény na adresu tohoto serveru a pak přenos dokončete.') }}</p>
                    @endif
                    @if (! empty($t->notes))
                        <ul class="mt-1 list-disc pl-5 text-xs text-amber-700 dark:text-amber-400">
                            @foreach ($t->notes as $note)
                                <li>{{ $note }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádný. Připojte zdrojový server a zvolte Přenést weby sem.') }}</p>
            @endforelse
        </x-wire::section>
    @endif
</div>
