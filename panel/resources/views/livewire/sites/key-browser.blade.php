@php
    use App\Actions\Sites\BrowseKeyValue as KV;
    $input = 'w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5';
    $mono = 'w-full rounded-lg border-gray-300 font-mono text-xs dark:border-white/10 dark:bg-white/5';
    $badge = fn (string $type) => KV::TYPE_COLORS[$type] ?? 'gray';
    $label = fn (string $type) => KV::TYPES[$type] ?? $type;
@endphp
<div class="grid gap-4 lg:grid-cols-5" data-testid="key-browser">
    {{-- The keys --}}
    <div class="space-y-3 lg:col-span-2">
        <form wire:submit="search" class="flex gap-2">
            <input type="text" wire:model="match" maxlength="1024" autocomplete="off" spellcheck="false" placeholder="{{ __('vzor, např. user:*') }}" class="{{ $input }} font-mono" data-testid="kv-match">
            <select wire:model="type" wire:change="search" class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" aria-label="{{ __('Typ') }}">
                <option value="">{{ __('všechny typy') }}</option>
                @foreach (KV::TYPES as $t => $l)
                    <option value="{{ $t }}">{{ $l }}</option>
                @endforeach
            </select>
            <x-wire::button type="submit" size="sm" icon="outline:magnifying-glass" title="{{ __('Hledat') }}">{{ __('Hledat') }}</x-wire::button>
        </form>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('Vzor jako SCAN: * libovolné znaky, ? jeden znak, [ab] výběr. Název bez hvězdičky najde přímo ten klíč.') }}
        </p>

        @if ($error)
            <x-wire::callout color="danger" :heading="__('Klíče se nepodařilo načíst')">{{ $error }}</x-wire::callout>
        @endif

        <div class="flex flex-wrap items-center gap-2 text-sm">
            @if ($this->prefix() !== null)
                <x-wire::button size="xs" color="gray" outlined icon="outline:arrow-up" wire:click="up">{{ __('Výš') }}</x-wire::button>
                <span class="font-mono text-xs">{{ $this->prefix() }}</span>
            @elseif ($match !== '*')
                <x-wire::button size="xs" color="gray" outlined icon="outline:x-mark" wire:click="into('')">{{ __('Zrušit filtr') }}</x-wire::button>
            @endif
            <span class="ms-auto text-xs text-gray-500 dark:text-gray-400">{{ __('nalezeno :n z :total klíčů v db :db', ['n' => number_format(count($keys), 0, ',', ' '), 'total' => number_format($total, 0, ',', ' '), 'db' => $db]) }}</span>
        </div>

        @php($groups = $this->namespaces())
        @if ($groups !== [])
            <div class="flex flex-wrap gap-1.5" aria-label="{{ __('Jmenné prostory') }}">
                @foreach (array_slice($groups, 0, 30) as $g)
                    <button type="button" wire:click="into(@js($g['prefix']))" wire:key="ns-{{ md5($g['prefix']) }}"
                        class="inline-flex items-center gap-1 rounded-full border border-gray-200 px-2.5 py-0.5 font-mono text-xs hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/5">
                        {!! icon('outline:folder', 'size-3.5 text-warning-700 dark:text-warning-400') !!}{{ $g['prefix'] }}<span class="text-gray-500 dark:text-gray-400">{{ $g['count'] }}{{ $done ? '' : '+' }}</span>
                    </button>
                @endforeach
            </div>
        @endif

        <div class="overflow-hidden rounded-xl border border-gray-200 dark:border-white/10">
            <ul class="max-h-[36rem] divide-y divide-gray-100 overflow-y-auto dark:divide-white/5" role="listbox" aria-label="{{ __('Klíče') }}">
                @forelse ($keys as $k)
                    <li wire:key="k-{{ $k['id'] }}">
                        <button type="button" wire:click="open(@js($k['id']))" role="option" aria-selected="{{ $selected === $k['id'] ? 'true' : 'false' }}"
                            @class(['flex w-full items-center gap-2 px-3 py-1.5 text-left text-sm hover:bg-gray-50 dark:hover:bg-white/5',
                                'bg-primary-50 dark:bg-primary-500/10' => $selected === $k['id']])>
                            <x-wire::badge size="sm" :color="$badge($k['type'])" class="w-20 shrink-0 justify-center">{{ $label($k['type']) }}</x-wire::badge>
                            <span @class(['min-w-0 flex-1 truncate font-mono text-xs', 'text-warning-700 dark:text-warning-400' => $k['binary'] ?? false]) title="{{ $k['key'] }}">{{ $k['key'] }}</span>
                            @if (($k['ttl_ms'] ?? -1) >= 0)
                                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400" title="{{ __('vyprší za') }}">{!! icon('outline:clock', 'inline size-3') !!} {{ KV::ttl((int) $k['ttl_ms']) }}</span>
                            @endif
                            <span class="w-16 shrink-0 text-right text-xs text-gray-500 dark:text-gray-400">{{ KV::bytes($k['bytes'] ?? null) }}</span>
                        </button>
                    </li>
                @empty
                    <li class="px-3 py-8 text-center text-sm text-gray-500 dark:text-gray-400">{{ $error ? '' : __('Žádné klíče neodpovídají.') }}</li>
                @endforelse
            </ul>
            @if (! $done)
                <div class="border-t border-gray-100 p-2 text-center dark:border-white/5">
                    <x-wire::button size="sm" color="gray" outlined wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">{{ __('Načíst další') }}</x-wire::button>
                </div>
            @endif
        </div>
    </div>

    {{-- The open key --}}
    <div class="lg:col-span-3">
        @if ($detail === null)
            <x-wire::empty-state icon="outline:key" :heading="__('Vyberte klíč')" :description="__('Hodnota, typ, expirace a velikost klíče se zobrazí tady. Nový klíč přidáte tlačítkem nahoře.')" />
        @elseif ($detail['missing'] ?? false)
            <x-wire::callout color="warning" :heading="__('Klíč tu už není')">
                {{ $detail['message'] }}
                <div class="mt-2"><x-wire::button size="xs" color="gray" outlined wire:click="close">{{ __('Zavřít') }}</x-wire::button></div>
            </x-wire::callout>
        @else
            @php($type = $detail['type'])
            <x-wire::section>
                <div class="space-y-4">
                    <div class="flex flex-wrap items-start gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-2">
                                <x-wire::badge :color="$badge($type)">{{ $label($type) }}</x-wire::badge>
                                <h3 class="min-w-0 break-all font-mono text-sm font-semibold">{{ $detail['key'] }}</h3>
                            </div>
                            <dl class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                <div><dt class="inline">{{ __('Expirace:') }}</dt> <dd class="inline font-medium text-gray-700 dark:text-gray-200">{{ KV::ttl((int) $detail['ttl_ms']) }}</dd></div>
                                <div><dt class="inline">{{ __('Paměť:') }}</dt> <dd class="inline font-medium text-gray-700 dark:text-gray-200">{{ KV::bytes($detail['bytes'] ?? null) }}</dd></div>
                                @isset($detail['length'])
                                    <div><dt class="inline">{{ $type === 'string' ? __('Délka:') : __('Prvků:') }}</dt> <dd class="inline font-medium text-gray-700 dark:text-gray-200">{{ number_format((int) $detail['length'], 0, ',', ' ') }}{{ $type === 'string' ? ' B' : '' }}</dd></div>
                                @endisset
                                <div><dt class="inline">{{ __('Kódování:') }}</dt> <dd class="inline font-mono">{{ $detail['encoding'] }}</dd></div>
                            </dl>
                        </div>
                        <div class="flex shrink-0 flex-wrap gap-1.5">
                            <x-wire::button size="xs" color="gray" outlined icon="outline:arrow-path" wire:click="$refresh" title="{{ __('Načíst znovu') }}" />
                            <x-wire::button size="xs" color="gray" outlined icon="outline:clock" wire:click="startTtl({{ (int) $detail['ttl_ms'] }})">{{ __('Expirace') }}</x-wire::button>
                            <x-wire::button size="xs" color="gray" outlined icon="outline:pencil" wire:click="startRename">{{ __('Přejmenovat') }}</x-wire::button>
                            <x-wire::button size="xs" color="danger" outlined icon="outline:trash" wire:click="deleteKey"
                                wire:confirm="{{ __('Smazat klíč :key? Nejde to vrátit.', ['key' => \Illuminate\Support\Str::limit($detail['key'], 80)]) }}">{{ __('Smazat') }}</x-wire::button>
                        </div>
                    </div>

                    @if ($newName !== '')
                        <form wire:submit="rename" class="flex gap-2 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                            <input type="text" wire:model="newName" class="{{ $input }} font-mono" aria-label="{{ __('Nový název') }}" autofocus>
                            <x-wire::button type="submit" size="sm">{{ __('Přejmenovat') }}</x-wire::button>
                            <x-wire::button size="sm" color="gray" outlined wire:click="cancel">{{ __('Zrušit') }}</x-wire::button>
                        </form>
                        @error('newName')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    @endif
                    @if ($ttlOpen)
                        <form wire:submit="saveTtl" class="flex flex-wrap items-center gap-2 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                            <label class="text-sm" for="kv-ttl">{{ __('Vyprší za (sekund)') }}</label>
                            <input id="kv-ttl" type="number" min="0" wire:model="ttl" placeholder="{{ __('prázdné = nikdy') }}" class="w-40 rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                            <x-wire::button type="submit" size="sm">{{ __('Nastavit') }}</x-wire::button>
                            <x-wire::button size="sm" color="gray" outlined wire:click="cancel">{{ __('Zrušit') }}</x-wire::button>
                            @error('ttl')<p class="w-full text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                        </form>
                    @endif

                    @if ($type === 'unsupported' || ($detail['unsupported'] ?? false))
                        <x-wire::callout color="info" :heading="__('Typ :t', ['t' => $type])">
                            {{ __('Tento typ patří modulu Redis 8 (TimeSeries, Bloom…). Pracujte s ním v konzoli jeho příkazy, např. TS.RANGE nebo BF.EXISTS.') }}
                        </x-wire::callout>
                    @elseif ($type === 'string' || $type === 'ReJSON-RL')
                        @php($kind = \App\Livewire\Sites\KeyBrowser::looksLike($detail['value']))
                        @if ($editValue !== null)
                            <form wire:submit="saveString" class="space-y-2">
                                <textarea wire:model="editValue" rows="16" spellcheck="false" class="{{ $mono }}" aria-label="{{ __('Hodnota') }}"></textarea>
                                @error('editValue')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                                <div class="flex gap-2">
                                    <x-wire::button type="submit" size="sm">{{ __('Uložit') }}</x-wire::button>
                                    <x-wire::button size="sm" color="gray" outlined wire:click="cancel">{{ __('Zrušit') }}</x-wire::button>
                                    <span class="self-center text-xs text-gray-500 dark:text-gray-400">{{ __('Expirace zůstane. Když se hodnota mezitím změní, uložení se odmítne.') }}</span>
                                </div>
                            </form>
                        @else
                            <div class="flex flex-wrap items-center gap-2">
                                <div class="inline-flex overflow-hidden rounded-lg border border-gray-200 text-xs dark:border-white/10" role="group" aria-label="{{ __('Zobrazení') }}">
                                    @foreach (['text' => __('Text'), 'json' => 'JSON', 'hex' => 'Hex'] as $v => $l)
                                        <button type="button" wire:click="$set('view', '{{ $v }}')" @class(['px-2.5 py-1', 'bg-primary-600 text-white' => $view === $v, 'hover:bg-gray-50 dark:hover:bg-white/5' => $view !== $v])>{{ $l }}</button>
                                    @endforeach
                                </div>
                                @if ($kind === 'php')
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Serializovaná data PHP (cache Laravelu): panel je kvůli bezpečnosti nerozbaluje.') }}</span>
                                @elseif ($kind === 'binary')
                                    <span class="text-xs text-warning-700 dark:text-warning-400">{{ __('Binární hodnota (např. komprimovaná): upravit ji jde jen v konzoli.') }}</span>
                                @endif
                                @if (! ($detail['truncated'] ?? false) && $kind !== 'binary')
                                    <x-wire::button size="xs" icon="outline:pencil-square" wire:click="editString" class="ms-auto">{{ __('Upravit') }}</x-wire::button>
                                @endif
                            </div>
                            <pre class="max-h-[32rem] overflow-auto whitespace-pre-wrap break-all rounded-lg bg-gray-950 p-3 font-mono text-xs text-gray-100">{{ $this->shown($detail['value']) }}</pre>
                            @if ($detail['truncated'] ?? false)
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Zobrazen první 1 MB z :size. Celou hodnotu získáte exportem nebo v konzoli (GETRANGE).', ['size' => KV::bytes((int) ($detail['length'] ?? 0))]) }}</p>
                            @endif
                        @endif
                    @else
                        {{-- A collection: its elements, page by page --}}
                        <div class="flex flex-wrap items-center gap-2">
                            @if (in_array($type, ['hash', 'set'], true))
                                <form wire:submit="filterItems" class="flex gap-2">
                                    <input type="text" wire:model="itemMatch" placeholder="{{ $type === 'hash' ? __('pole, např. user_*') : __('prvek, např. a*') }}" class="rounded-lg border-gray-300 font-mono text-xs dark:border-white/10 dark:bg-white/5" aria-label="{{ __('Filtr') }}">
                                    <x-wire::button type="submit" size="xs" color="gray" outlined icon="outline:funnel">{{ __('Filtrovat') }}</x-wire::button>
                                </form>
                            @endif
                            @if ($type === 'zset')
                                <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" wire:model.live="rev" wire:change="firstItems" class="rounded border-gray-300"> {{ __('nejvyšší skóre první') }}</label>
                            @endif
                            <x-wire::button size="xs" icon="outline:plus" wire:click="startItem" class="ms-auto">{{ $type === 'stream' ? __('Přidat záznam') : __('Přidat prvek') }}</x-wire::button>
                        </div>

                        @if ($item !== null)
                            <form wire:submit="saveItem" class="space-y-2 rounded-lg bg-gray-50 p-3 dark:bg-white/5" data-testid="kv-item-form">
                                @if ($type === 'stream')
                                    @foreach ($item['fields'] as $i => $f)
                                        <div class="flex gap-2" wire:key="sf-{{ $i }}">
                                            <input type="text" wire:model="item.fields.{{ $i }}.field" placeholder="{{ __('pole') }}" class="{{ $mono }} w-1/3">
                                            <input type="text" wire:model="item.fields.{{ $i }}.value" placeholder="{{ __('hodnota') }}" class="{{ $mono }}">
                                        </div>
                                    @endforeach
                                    <x-wire::button size="xs" color="gray" outlined icon="outline:plus" wire:click="addStreamField">{{ __('Další pole') }}</x-wire::button>
                                @else
                                    @if ($type === 'hash')
                                        <input type="text" wire:model="item.field" placeholder="{{ __('pole') }}" class="{{ $mono }}" aria-label="{{ __('Pole') }}">
                                    @endif
                                    @if ($type === 'zset')
                                        <input type="text" wire:model="item.score" inputmode="decimal" placeholder="{{ __('skóre') }}" class="{{ $mono }}" aria-label="{{ __('Skóre') }}">
                                    @endif
                                    <textarea wire:model="item.value" rows="4" spellcheck="false" placeholder="{{ $type === 'set' || $type === 'zset' ? __('prvek') : __('hodnota') }}" class="{{ $mono }}" aria-label="{{ __('Hodnota') }}"></textarea>
                                    @if ($type === 'list' && $item['kind'] === 'new')
                                        <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" wire:model="item.head" class="rounded border-gray-300"> {{ __('na začátek seznamu (LPUSH), jinak na konec') }}</label>
                                    @endif
                                @endif
                                <div class="flex gap-2">
                                    <x-wire::button type="submit" size="sm">{{ __('Uložit') }}</x-wire::button>
                                    <x-wire::button size="sm" color="gray" outlined wire:click="cancel">{{ __('Zrušit') }}</x-wire::button>
                                </div>
                            </form>
                        @endif

                        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
                            <table class="w-full text-left text-xs">
                                <thead class="bg-gray-50 text-gray-500 dark:text-gray-400 dark:bg-white/5">
                                    <tr>
                                        @switch($type)
                                            @case('hash')<th class="px-3 py-2">{{ __('Pole') }}</th><th class="px-3 py-2">{{ __('Hodnota') }}</th>@break
                                            @case('list')<th class="w-14 px-3 py-2">#</th><th class="px-3 py-2">{{ __('Hodnota') }}</th>@break
                                            @case('set')<th class="px-3 py-2">{{ __('Prvek') }}</th>@break
                                            @case('zset')<th class="w-24 px-3 py-2">{{ __('Skóre') }}</th><th class="px-3 py-2">{{ __('Prvek') }}</th>@break
                                            @case('stream')<th class="w-44 px-3 py-2">ID</th><th class="px-3 py-2">{{ __('Pole') }}</th>@break
                                        @endswitch
                                        <th class="w-20"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 font-mono dark:divide-white/5">
                                    @forelse ($detail['items'] ?? [] as $i => $row)
                                        <tr wire:key="it-{{ $i }}-{{ md5(json_encode($row)) }}" class="align-top">
                                            @switch($type)
                                                @case('hash')
                                                    <td class="max-w-[12rem] break-all px-3 py-1.5 font-semibold">{{ KV::text($row['field']) }}</td>
                                                    <td class="break-all px-3 py-1.5 whitespace-pre-wrap">{{ \Illuminate\Support\Str::limit(KV::text($row['value']), 2000) }}</td>
                                                    @break
                                                @case('list')
                                                    <td class="px-3 py-1.5 text-gray-500 dark:text-gray-400">{{ $row['index'] }}</td>
                                                    <td class="break-all px-3 py-1.5 whitespace-pre-wrap">{{ \Illuminate\Support\Str::limit(KV::text($row['value']), 2000) }}</td>
                                                    @break
                                                @case('set')
                                                    <td class="break-all px-3 py-1.5">{{ \Illuminate\Support\Str::limit(KV::text($row['member']), 2000) }}</td>
                                                    @break
                                                @case('zset')
                                                    <td class="px-3 py-1.5 text-gray-500 dark:text-gray-400">{{ $row['score'] }}</td>
                                                    <td class="break-all px-3 py-1.5">{{ \Illuminate\Support\Str::limit(KV::text($row['member']), 2000) }}</td>
                                                    @break
                                                @case('stream')
                                                    <td class="px-3 py-1.5 text-gray-500 dark:text-gray-400">{{ $row['id'] }}<div class="font-sans text-[11px] text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::createFromTimestampMs((int) explode('-', $row['id'])[0])->setTimezone(\App\Support\ServerTime::zone())->isoFormat('D. M. YYYY HH:mm:ss') }}</div></td>
                                                    <td class="px-3 py-1.5">
                                                        @foreach ($row['fields'] ?? [] as $f)
                                                            <div class="break-all"><span class="font-semibold">{{ KV::text($f['field']) }}</span> = {{ \Illuminate\Support\Str::limit(KV::text($f['value']), 500) }}</div>
                                                        @endforeach
                                                    </td>
                                                    @break
                                            @endswitch
                                            <td class="whitespace-nowrap px-2 py-1 text-right">
                                                @if ($type !== 'stream')
                                                    <button type="button" wire:click="startItem({{ $i }})" class="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-white/10" title="{{ __('Upravit') }}" aria-label="{{ __('Upravit') }}">{!! icon('outline:pencil', 'size-4') !!}</button>
                                                @endif
                                                <button type="button" wire:click="removeItem({{ $i }})" wire:confirm="{{ __('Odebrat tento prvek?') }}" class="rounded p-1 text-gray-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10" title="{{ __('Odebrat') }}" aria-label="{{ __('Odebrat') }}">{!! icon('outline:trash', 'size-4') !!}</button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="3" class="px-3 py-6 text-center font-sans text-gray-500 dark:text-gray-400">{{ __('Žádné prvky.') }}</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        @php($count = count($detail['items'] ?? []))
                        <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                            @if (in_array($type, ['list', 'zset'], true))
                                <span>{{ $count > 0 ? __('prvky :from–:to z :n', ['from' => $itemOffset + 1, 'to' => $itemOffset + $count, 'n' => number_format((int) $detail['length'], 0, ',', ' ')]) : '' }}</span>
                                <span class="ms-auto flex gap-1">
                                    @if ($itemOffset > 0)<x-wire::button size="xs" color="gray" outlined wire:click="prevItems">{{ __('Předchozí') }}</x-wire::button>@endif
                                    @if ($itemOffset + $count < (int) $detail['length'])<x-wire::button size="xs" color="gray" outlined wire:click="nextItems">{{ __('Další') }}</x-wire::button>@endif
                                </span>
                            @elseif (in_array($type, ['hash', 'set', 'stream'], true))
                                <span>{{ __('zobrazeno :n z :total', ['n' => $count, 'total' => number_format((int) $detail['length'], 0, ',', ' ')]) }}</span>
                                <span class="ms-auto flex gap-1">
                                    @if ($itemCursor !== '')<x-wire::button size="xs" color="gray" outlined wire:click="firstItems">{{ __('Na začátek') }}</x-wire::button>@endif
                                    @if (($detail['cursor'] ?? '') !== '' && ($detail['cursor'] ?? '0') !== '0')
                                        <x-wire::button size="xs" color="gray" outlined wire:click="nextItems({{ \Illuminate\Support\Js::from($detail['cursor']) }})">{{ __('Další') }}</x-wire::button>
                                    @endif
                                </span>
                            @endif
                        </div>

                        @if ($type === 'stream' && ! empty($detail['groups']))
                            <div>
                                <h4 class="mb-1 text-xs font-semibold text-gray-500 dark:text-gray-400">{{ __('Skupiny konzumentů') }}</h4>
                                <table class="w-full text-left text-xs">
                                    <thead class="text-gray-500 dark:text-gray-400"><tr><th class="py-1 pe-3">{{ __('Skupina') }}</th><th class="py-1 pe-3">{{ __('Konzumentů') }}</th><th class="py-1 pe-3">{{ __('Nepotvrzených') }}</th><th class="py-1 pe-3">{{ __('Zpoždění') }}</th><th class="py-1">{{ __('Poslední doručené') }}</th></tr></thead>
                                    <tbody class="font-mono">
                                        @foreach ($detail['groups'] as $g)
                                            <tr><td class="py-1 pe-3">{{ $g['name'] ?? '' }}</td><td class="py-1 pe-3">{{ $g['consumers'] ?? 0 }}</td><td class="py-1 pe-3">{{ $g['pending'] ?? 0 }}</td><td class="py-1 pe-3">{{ $g['lag'] ?? '—' }}</td><td class="py-1">{{ $g['last-delivered-id'] ?? '' }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    @endif
                </div>
            </x-wire::section>
        @endif
    </div>
</div>
