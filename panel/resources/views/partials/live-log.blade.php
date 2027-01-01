{{--
    Output that grows while a command runs (a deploy, the site console). It is
    the browser's: drawn once, then appended from an event the component
    dispatches with {content, reset}; with keep, a reset (the whole log
    anew) stays where the reader scrolled to. Carried in the component state, a long
    log rode every poll in both directions.

    @param string $event    the browser event to listen to
    @param string $initial  what to draw on the first render, as HTML (App\Support\ConsoleText),
                            like the event's content
    @param string $empty    shown while there is no output
    @param string $class    the box's classes
    @param int    $lines    optional: how many lines tall the box is (it scrolls past them)

    New output keeps the box at its end only when it is there already, within
    a fraction of a line: with a log one line taller than the box, its top is
    a line from the end and still where the reader scrolled to.
--}}
<pre wire:ignore
     x-data="{ placeholder: @js($empty), blank: @js($initial === '') }"
     x-init="$el.scrollTop = $el.scrollHeight"
     x-on:{{ $event }}.window="
         const atEnd = $el.scrollHeight - $el.scrollTop - $el.clientHeight < 8;
         if ($event.detail.reset || blank) { $el.textContent = '' }
         $el.insertAdjacentHTML('beforeend', $event.detail.content);
         blank = $el.textContent === '';
         if (blank) { $el.textContent = placeholder }
         if (atEnd || ($event.detail.reset && ! $event.detail.keep)) { $el.scrollTop = $el.scrollHeight }
     "
     class="{{ $class }}"@isset($lines) style="max-height: calc({{ (int) $lines }}lh + 1.5rem)"@endisset>@if ($initial !== ''){!! $initial !!}@else{{ $empty }}@endif</pre>
