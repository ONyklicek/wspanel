<div>
    <div class="grid gap-6 lg:grid-cols-[15rem_1fr]">
        @php($current = $this->page())
        <nav class="flex flex-col gap-4 text-sm" aria-label="{{ __('Dokumentace') }}">
            @foreach (\App\Support\Handbook::sections() as $section)
                <div>
                    <p class="px-3 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $section['title'] }}</p>
                    <div class="flex flex-col gap-0.5">
                        @foreach ($section['pages'] as $path => $title)
                            <a href="{{ \App\Livewire\Pages\HelpPage::url(parameters: ['doc' => $path]) }}"
                               @if ($current === $path) aria-current="page" @endif
                               @class(['rounded-lg px-3 py-1.5', 'bg-primary-50 font-medium text-primary-700 dark:bg-primary-400/10 dark:text-primary-300' => $current === $path, 'text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5' => $current !== $path])>{{ $title }}</a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </nav>
        <x-wire::section>
            <article class="wsp-doc">{{ $this->renderedDoc() }}</article>
        </x-wire::section>
    </div>
</div>
