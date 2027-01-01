<?php

namespace App\Livewire;

use App\Actions\Server\ManageMirror;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The line over every page of a server that does not serve (a mirror's
 * standby, or a primary that stepped down): the sites are managed elsewhere.
 * Live, so an open page says so as the roles change, and stops saying so
 * once this server serves. A server outside a mirror does not poll.
 */
class StandbyBanner extends Component
{
    /** The agent is asked once in this many seconds, however many pages are open. */
    private const EVERY = 8;

    #[Locked]
    public string $role = '';

    /** The serving server's panel; '' = its address is not known. */
    #[Locked]
    public string $url = '';

    public function mount(ManageMirror $mirror): void
    {
        if (Gate::allows('admin')) {
            $this->show($mirror->cached());
        }
    }

    #[On('agent-task-finished')]
    public function refresh(ManageMirror $mirror): void
    {
        abort_unless(Gate::allows('admin'), 403);
        $before = $this->role;
        $state = Cache::add('mirror.banner.asked', true, self::EVERY)
            ? rescue(fn () => $mirror->status(), [], report: false)
            : $mirror->cached();
        if ($state === []) {
            return; // no answer (the agent restarts): what was known stays
        }
        $this->show($state);
        if ($this->role !== $before) {
            $this->dispatch('mirror-role-changed');
        }
    }

    /** @param  array<string, mixed>  $state */
    private function show(array $state): void
    {
        $this->role = (string) ($state['role'] ?? '');
        $peer = (array) ($state['status']['peer'] ?? []);
        $this->url = ($peer['role'] ?? '') === 'primary' ? (string) ManageMirror::panelUrl($peer['panel_url'] ?? null) : '';
    }

    public function render(): View
    {
        return view('livewire.standby-banner');
    }
}
