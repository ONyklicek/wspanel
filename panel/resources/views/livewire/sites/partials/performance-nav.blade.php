{{-- The row inside the "Výkon a chyby" tab: its pages, the open one marked. --}}
@php($pages = \App\Livewire\Sites\SiteErrorsPage::performancePages($site))
@if (count($pages) > 1)
    <nav aria-label="{{ __('Výkon a chyby') }}" class="flex flex-wrap gap-1" data-testid="performance-nav">
        @foreach ($pages as $kind => $page)
            <a href="{{ $page['url'] }}" @wireNavigate($page['url']) @if ($kind === $current) aria-current="page" @endif
                @class(['rounded-lg px-3 py-1.5 text-sm font-medium',
                    'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $kind === $current,
                    'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5' => $kind !== $current])>{{ $page['label'] }}</a>
        @endforeach
    </nav>
@endif
