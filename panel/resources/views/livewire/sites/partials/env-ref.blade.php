{{-- What a reference in the site's environment is up to (ManageEnvironment::list). --}}
@if ($ref)
    @if ($uses ?? false)<span class="font-mono text-gray-500 dark:text-gray-400">{{ implode(', ', $ref['uses'] ?? []) }}</span>@endif
    @if ($ref['missing'] ?? [])
        <x-wire::badge color="danger" title="{{ __('Zůstala poslední známá hodnota.') }}">{{ __('chybí :what', ['what' => implode(', ', $ref['missing'])]) }}</x-wire::badge>
    @elseif ($ref['drift'] ?? false)
        <x-wire::badge color="warning" title="{{ __('Při příštím zápisu nebo deployi se vrátí hodnota podle odkazu.') }}">{{ __('v .env je jiná hodnota') }}</x-wire::badge>
    @endif
    @if ($ref['repo'] ?? false)
        <x-wire::badge color="gray">.env.wspanel</x-wire::badge>
    @endif
@endif
