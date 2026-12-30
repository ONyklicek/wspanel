<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One notification to one place (or to nobody), and how it ended. Kept for
 * KEEP_DAYS. A failure to write it never stops the notification itself.
 */
class NotificationLog extends Model
{
    use HasUuids;

    public const KEEP_DAYS = 90;

    /** Why it was sent: the rule, not the event itself (that is the title). */
    public const WHY = [
        'confirmed' => 'Problém trval dvě kontroly po sobě.',
        'gone' => 'Oznámený problém pominul.',
        'backup_failed' => 'Záloha nebo její kopie selhala.',
        'backup_ok' => 'Po selhání se povedla další záloha.',
        'runtime' => 'Změnila se podpora verze, kterou server používá.',
        'release' => 'Vyšla nová verze WSPanelu.',
        'deploy' => 'Deploy skončil.',
        'deploy_watch' => 'Web je po deployi horší než před ním.',
        'app_error' => 'V logu webu je nová chyba, nebo se vyřešená vrátila.',
        'updating' => 'Problém trval jen během aktualizace, restartu nebo přepnutí serveru, nic se neposlalo.',
        'restart' => 'Server se restartuje nebo se restartoval.',
        'takeover' => 'V zrcadle se změnil server, na kterém běží provoz.',
        'ssh_login' => 'Někdo se přihlásil na server přes SSH.',
        'test' => 'Zkoušku spustil uživatel.',
    ];

    public const STATUSES = ['sent' => 'odesláno', 'waiting' => 'čeká', 'failed' => 'selhalo', 'dropped' => 'neodesláno', 'nobody' => 'nikomu'];

    protected $table = 'notification_log';

    protected $fillable = ['event', 'why', 'client_id', 'user_id', 'channel', 'channel_name', 'title', 'body', 'status', 'error', 'server'];

    /** A client sees what went to its own channels, an administrator everything. */
    protected static function booted(): void
    {
        static::addGlobalScope('visible', function (Builder $q) {
            if (auth()->check() && ! auth()->user()->isAdmin()) {
                $q->where('user_id', auth()->id());
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param  array<string, mixed>  $values */
    public static function note(array $values): ?string
    {
        return rescue(fn () => self::create($values + ['server' => (string) parse_url((string) config('app.url'), PHP_URL_HOST)])->id);
    }

    /** How one that waited has ended. */
    public static function settle(?string $id, string $status, ?string $error = null): void
    {
        if ($id !== null) {
            rescue(fn () => self::query()->withoutGlobalScopes()->whereKey($id)->update(['status' => $status, 'error' => $error]));
        }
    }

    public static function prune(): void
    {
        self::query()->withoutGlobalScopes()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }
}
