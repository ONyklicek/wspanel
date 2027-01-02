<div class="space-y-6">
    @include('partials.background-jobs')
    @if ($error)
        <x-panel.agent-error :error="$error" />
    @else
        <div class="grid gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2"><x-wire::section :heading="__('Jak to funguje')">
                <div class="space-y-2 text-sm text-gray-600 dark:text-gray-300">
                    <p>{{ __('Zálohy na serveru neochrání před ztrátou serveru nebo disku. Když nastavíte úložiště –') }} <strong>S3</strong> (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, MinIO…), <strong>FTP/FTPS</strong> {{ __('nebo sdílenou složku') }} <strong>SMB</strong> {{ __('(NAS, Windows, Hetzner Storage Box), případně další disk tohoto serveru – každá nová záloha webu i databáze – ruční i plánovaná – se hned nahraje i tam.') }}</p>
                    <p>{{ __('Kopie leží v') }} <span class="font-mono">{!! __('sites/&lt;doména&gt;/') !!}</span> a <span class="font-mono">{!! __('db/&lt;engine&gt;/&lt;databáze&gt;/') !!}</span>{{ __('. Kopie starší než nastavený počet dní se mažou, nejnovější zůstává vždy. Zálohy pořízené těsně před obnovou se nenahrávají.') }}</p>
                    <p>{{ __('Zálohu, která už na serveru není, stáhnete zpět na záložce') }} <strong>{{ __('Zálohy') }}</strong> {{ __('u webu a obnovíte ji jako každou jinou.') }}</p>
                    <p>{{ __('Každá kopie je') }} <strong>{{ __('podepsaná') }}</strong> {{ __('klíčem, který zná jen tento server. Panel stáhne zpět jen kopii s platným podpisem, takže podvrženou nebo pozměněnou zálohu z úložiště neobnoví. Klíč si uložte (na serveru ho vypíše') }} <code>sudo panel-agent -recovery-key</code>{{ __('): bez něj nový server staré zálohy neověří.') }}</p>
                    <p>{{ __('Zálohy obsahují') }} <span class="font-mono">.env</span> {{ __('a data webů: použijte soukromý bucket s klíčem jen pro něj, ideálně se zapnutým šifrováním a verzováním na straně úložiště.') }}</p>
                </div>
            </x-wire::section></div>
            <x-wire::section :heading="__('Stav')">
                @foreach ($status as $store => $s)
                    @continue($store !== '' && ! $s['configured'])
                    <dl @class(['grid grid-cols-2 gap-x-3 gap-y-2 text-sm', 'mt-4 border-t border-gray-100 pt-4 dark:border-white/5' => $store !== ''])>
                        <dt class="text-gray-500 dark:text-gray-400">{{ $store === '' ? __('Kopírování') : __('Druhé úložiště') }}</dt>
                        <dd><x-wire::badge :color="$this->enabled($store) ? 'success' : 'gray'">{{ $this->enabled($store) ? __('zapnuto') : ($s['configured'] ? __('vypnuto') : __('nenastaveno')) }}</x-wire::badge></dd>
                        @if ($s['configured'])
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Typ') }}</dt><dd>{{ $this->typeLabel($store) }}</dd>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Kam') }}</dt><dd class="break-all font-mono text-xs">{{ $this->where($store) }}</dd>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Uchovávat') }}</dt><dd>{{ $s['config']['keep_days'] ?? 30 }} {{ __('dní') }}</dd>
                        @endif
                    </dl>
                @endforeach
                <dl class="mt-4 grid grid-cols-2 gap-x-3 border-t border-gray-100 pt-4 text-sm dark:border-white/5">
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Zkoušky obnovy') }}</dt>
                    <dd><x-wire::badge :color="$this->restoreTests() ? 'success' : 'gray'">{{ $this->restoreTests() ? __('jednou za měsíc') : __('vypnuto') }}</x-wire::badge></dd>
                </dl>
                @if ($this->onlyLocal())
                    <p class="mt-3 text-sm text-amber-700 dark:text-amber-400">{{ __('Kopie jsou na disku tohoto serveru: při ztrátě, krádeži nebo napadení serveru přijdete i o ně.') }}</p>
                @endif
            </x-wire::section>
        </div>

        <x-wire::section :heading="__('Záloha serveru')"
            :description="__('Každou noc: stav panelu a agenta, konfigurace webů, účty databází, DKIM klíče, certifikáty a DNS zóny (šifrovaně klíčem pro obnovu), a vedle ní pošta každé domény. S kopiemi webů a databází v úložišti z ní příkaz wspanel-restore postaví na novém serveru tento server znovu.')">
            @php($backups = $this->serverBackups())
            @if ($backups === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádná. První vznikne v noci, nebo hned tlačítkem Zálohovat server teď.') }}</p>
            @else
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                    @foreach ($backups as $b)
                        <li class="flex justify-between gap-3 py-1.5">
                            <span class="font-mono text-xs">{{ $b['file'] }}</span>
                            <span class="text-gray-500 dark:text-gray-400">{{ \App\Support\ServerTime::at($b['created'])->format('j. n. Y H:i') }} · {{ \Illuminate\Support\Number::fileSize($b['size'], 1) }}</span>
                        </li>
                    @endforeach
                </ul>
                @if (! $this->enabled())
                    <p class="mt-2 text-sm text-amber-700 dark:text-amber-400">{{ __('Bez úložiště leží zálohy jen tady: při ztrátě serveru se ztratí s ním.') }}</p>
                @endif
            @endif
        </x-wire::section>
    @endif
</div>
