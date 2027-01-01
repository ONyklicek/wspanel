{{-- The agent does not answer: asked again every few seconds, so the message
     goes by itself once it does (it restarts with every upgrade). `retry` is
     the method that reads the state; null where it would undo typed values. --}}
@props(['error', 'retry' => 'refreshPage', 'heading' => null])
<div data-wire="agent-error" @if ($retry) wire:poll.3s="{{ $retry }}" @endif>
    <x-wire::callout color="danger" :heading="$heading ?? __('Agent neodpovídá')">
        <p>{{ $error }}</p>
        @if ($retry)
            <p class="mt-1">{{ __('Při aktualizaci nebo restartu je to na chvíli v pořádku. Zkouší se znovu, stránka se obnoví sama.') }}</p>
        @endif
    </x-wire::callout>
</div>
