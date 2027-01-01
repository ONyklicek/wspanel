<?php

namespace App\Livewire\Concerns;

use Livewire\Attributes\On;

/**
 * A list whose row actions run in the background: drawn anew when a task
 * ends (the top bar's indicator says so), so a button that turned while its
 * task ran (ShowsRunningTask) stops turning at once, not at the next poll.
 * The same when this server starts or stops serving the sites (StandbyBanner).
 */
trait RefreshesWhenTasksEnd
{
    #[On('agent-task-finished')]
    #[On('mirror-role-changed')]
    #[On('page-tick')] // resources/js/app.js: what changed elsewhere
    public function refreshWhenTaskEnds(): void {}
}
