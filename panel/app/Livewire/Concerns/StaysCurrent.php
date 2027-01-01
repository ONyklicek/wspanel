<?php

namespace App\Livewire\Concerns;

use Livewire\Attributes\On;

/**
 * A page that follows the server by itself: what changed elsewhere (the other
 * server of a mirror, the command line, the phone, a restarted agent) shows
 * without a reload. resources/js/app.js sends the tick, and holds it back
 * while somebody types, selects text or has a dialog open.
 */
trait StaysCurrent
{
    #[On('page-tick')]
    #[On('mirror-role-changed')]
    public function refreshPage(): void
    {
        $this->reloadState();
    }

    /** What the page keeps from the agent, read again; the rest is drawn anew anyway. */
    protected function reloadState(): void {}
}
