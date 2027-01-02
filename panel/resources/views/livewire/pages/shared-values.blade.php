<div class="space-y-6">
    @if ($error)
        <x-panel.agent-error :error="$error" retry="load" />
    @endif

    <x-panel.card flush :heading="__('Společné hodnoty')" :description="$this->isClient()
        ? __('Jedna hodnota pro víc vašich webů. V Prostředí webu na ni odkážete zápisem :ref. Když ji tady změníte, přepíše se u všech webů, které ji používají.', ['ref' => $this->reference('NAZEV')])
        : __('Jedna hodnota pro víc webů, i různých klientů. V Prostředí webu na ni odkážete zápisem :ref. Kdo spravuje vybraný web, hodnotu z něj přečte. Klienti mají svoje vlastní, ty tu nejsou.', ['ref' => $this->reference('NAZEV')])">
        <x-slot:buttons>
            <x-wire::button size="sm" icon="outline:plus" wire:click="add">{{ __('Přidat hodnotu') }}</x-wire::button>
        </x-slot:buttons>
        @if ($values === [])
            <p class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400 sm:px-6">{{ __('Zatím žádné společné hodnoty.') }}</p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($values as $v)
                    <li wire:key="sv-{{ $v['name'] }}" class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-6">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-sm font-medium">{{ $v['name'] }}</span>
                                @if ($v['secret'])<x-wire::badge color="gray">{{ __('tajná') }}</x-wire::badge>@endif
                            </div>
                            <p class="mt-1 truncate font-mono text-xs text-gray-600 dark:text-gray-300">{{ $v['secret'] ? '••••••••' : $v['value'] }}</p>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ __('Smějí číst:') }} {{ $v['all'] ? ($this->isClient() ? __('všechny vaše weby') : __('všechny weby')) : (implode(', ', $v['sites']) ?: '—') }}
                                · {{ __('Používají:') }} {{ implode(', ', $v['used_by']) ?: '—' }}
                            </p>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-2">
                            <x-wire::button size="xs" color="gray" outlined wire:click="edit({{ \Illuminate\Support\Js::from($v['name']) }})">{{ __('Upravit') }}</x-wire::button>
                            <x-wire::button size="xs" color="danger" outlined :disabled="$v['used_by'] !== []" wire:click="remove({{ \Illuminate\Support\Js::from($v['name']) }})" wire:confirm="{{ __('Smazat společnou hodnotu :name?', ['name' => $v['name']]) }}">{{ __('Smazat') }}</x-wire::button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-panel.card>

    <x-wire-modals::modal wire:model="formOpen" id="shared-form" :heading="$editing ? __('Upravit :key', ['key' => $editing]) : __('Nová společná hodnota')" width="lg">
        <form id="shared-value-form" wire:submit="save" class="space-y-4">
            <div>
                <label for="shared-name" class="mb-1 block text-sm font-medium">{{ __('Název') }}</label>
                <input id="shared-name" type="text" wire:model="name" placeholder="SMTP_TOKEN" maxlength="64" @readonly($editing !== null) class="w-full rounded-lg border-gray-300 font-mono text-sm read-only:bg-gray-50 dark:border-white/10 dark:bg-white/5">
                @error('name')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="shared-value" class="mb-1 block text-sm font-medium">{{ __('Hodnota') }}</label>
                <input id="shared-value" type="{{ $secret ? 'password' : 'text' }}" wire:model="value" autocomplete="off" maxlength="8192"
                    placeholder="{{ $wasSecret ? __('prázdné = beze změny') : '' }}" class="w-full rounded-lg border-gray-300 font-mono text-sm dark:border-white/10 dark:bg-white/5">
                @error('value')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
            <label class="flex items-start gap-2 text-sm">
                <input type="checkbox" wire:model.live="secret" class="mt-0.5 rounded border-gray-300 dark:border-white/10 dark:bg-white/5">
                <span>{{ __('Tajná: panel ji po uložení už nezobrazí') }}</span>
            </label>
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">{{ __('Které weby ji smějí číst') }}</legend>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" wire:model.live="all" class="rounded border-gray-300 dark:border-white/10 dark:bg-white/5">
                    <span>{{ $this->isClient() ? __('Všechny moje weby, i budoucí') : __('Všechny weby na serveru, i budoucí a weby klientů') }}</span>
                </label>
                @unless ($all)
                    <div class="max-h-56 space-y-1 overflow-y-auto rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        @forelse ($this->siteOptions() as $domain)
                            <label class="flex items-center gap-2 text-sm" wire:key="so-{{ $domain }}">
                                <input type="checkbox" wire:model="sites" value="{{ $domain }}" class="rounded border-gray-300 dark:border-white/10 dark:bg-white/5">
                                <span class="break-all">{{ $domain }}</span>
                            </label>
                        @empty
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádný web.') }}</p>
                        @endforelse
                    </div>
                @endunless
                @error('sites')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </fieldset>
        </form>
        <x-slot:footer>
            <div class="flex justify-end gap-2">
                <x-wire::button type="button" color="gray" outlined wire:click="cancel">{{ __('Zrušit') }}</x-wire::button>
                <x-wire::button type="submit" form="shared-value-form">{{ __('Uložit') }}</x-wire::button>
            </div>
        </x-slot:footer>
    </x-wire-modals::modal>
</div>
