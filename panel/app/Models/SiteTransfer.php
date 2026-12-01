<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A site moving in from another WSPanel server: its phase (copy, sync,
 * switch, finish), the plan of steps and where it is in it, the agent job it
 * waits for, and the source panel's description of the site.
 */
class SiteTransfer extends Model
{
    /** Status → label. */
    public const STATUSES = [
        'queued' => 'čeká',
        'running' => 'probíhá',
        'synced' => 'zkopírováno',
        'switched' => 'přepnuto',
        'done' => 'dokončeno',
        'failed' => 'selhalo',
    ];

    protected $fillable = [
        'domain', 'kind', 'source', 'site_id', 'status', 'phase', 'plan', 'step', 'job_id', 'blueprint', 'original_tls', 'notes', 'stats', 'error',
        'synced_at', 'switched_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'plan' => 'array',
            'step' => 'integer',
            'blueprint' => 'encrypted:array',
            'notes' => 'array',
            'stats' => 'array',
            'synced_at' => 'datetime',
            'switched_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScopes();
    }

    public function isBusy(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    /** The step it is at, as its plan names it. */
    public function currentStep(): ?string
    {
        return $this->plan[$this->step] ?? null;
    }

    public function note(string $text): void
    {
        $notes = $this->notes ?? [];
        if (! in_array($text, $notes, true)) {
            $notes[] = $text;
            $this->notes = $notes;
        }
    }
}
