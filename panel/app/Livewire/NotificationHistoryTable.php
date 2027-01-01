<?php

namespace App\Livewire;

use App\Enums\NotificationChannelType;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Support\Lang;
use App\Support\ServerTime;
use App\Support\Toast;
use App\Wire\Actions\HeaderAction;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Component;
use NyonCode\WireCore\Actions\ViewAction;
use NyonCode\WireCore\Infolists\Components\TextEntry;
use NyonCode\WireTable\Columns\BadgeColumn;
use NyonCode\WireTable\Columns\TextColumn;
use NyonCode\WireTable\Concerns\WithTable;
use NyonCode\WireTable\Filters\SelectFilter;
use NyonCode\WireTable\Table;

/** What was sent, when, where to, why and how it ended (Notifikace). */
class NotificationHistoryTable extends Component
{
    use WithTable;

    private const EVENTS = NotificationChannel::EVENTS + ['test' => 'Zkouška'];

    private static function where(NotificationLog $log): string
    {
        if ($log->status === 'nobody') {
            return '—';
        }
        $type = $log->channel === 'push' ? __('Telefon') : (NotificationChannelType::tryFrom($log->channel)?->getLabel() ?? $log->channel);

        return $type.($log->channel_name !== '' ? ' · '.$log->channel_name : '');
    }

    private static function why(NotificationLog $log): string
    {
        return $log->why === '' ? '—' : __(NotificationLog::WHY[$log->why] ?? $log->why);
    }

    public function table(Table $table): Table
    {
        $admin = (bool) auth()->user()?->isAdmin();

        return $table
            ->stackedOnMobile()
            ->query(NotificationLog::query()->with('user'))
            ->defaultSort('created_at', 'desc')
            ->poll('30s')
            ->columns([
                TextColumn::make('created_at')->label(__('Kdy'))->since()->sortable(),
                TextColumn::make('title')->label(__('Co'))->weight('medium')->wrap()->searchable(['title', 'body'])
                    ->description(fn (NotificationLog $record) => self::why($record)),
                TextColumn::make('channel')->label(__('Kam'))->state(fn (NotificationLog $record) => self::where($record))
                    ->description(fn (NotificationLog $record) => $admin ? (string) $record->user?->name : ''),
                BadgeColumn::make('status')->label(__('Výsledek'))->colors(collect(['sent' => 'success', 'waiting' => 'info', 'failed' => 'danger', 'dropped' => 'gray', 'nobody' => 'warning'])
                    ->mapWithKeys(fn ($color, $status) => [__(NotificationLog::STATUSES[$status]) => $color])->all())
                    ->formatStateUsing(fn ($state) => __(NotificationLog::STATUSES[$state] ?? $state)),
            ])
            ->filters([
                SelectFilter::make('event')->label(__('Událost'))->options(Lang::values(self::EVENTS)),
                SelectFilter::make('status')->label(__('Výsledek'))->options(Lang::values(NotificationLog::STATUSES)),
            ])
            ->headerActions([
                HeaderAction::make('clear')->label(__('Smazat historii'))->icon('outline:trash')->color('gray')->requiresConfirmation()
                    ->visible($admin)
                    ->modalHeading(__('Smazat historii notifikací?'))
                    ->modalDescription(__('Smaže záznamy všech uživatelů. Na to, co se bude posílat, to nemá vliv.'))
                    ->action(function () {
                        abort_unless((bool) auth()->user()?->isAdmin(), 403);
                        NotificationLog::query()->delete();
                        Toast::success(__('Historie smazána'));
                    }),
            ])
            ->actions([
                ViewAction::make()->label(__('Detail'))->modalHeading(__('Detail notifikace'))->slideOver()
                    ->infolist([
                        TextEntry::make('title')->label(__('Co')),
                        TextEntry::make('body')->label(__('Text'))->state(fn (NotificationLog $record) => $record->body === '' ? ['—'] : explode("\n", $record->body))->listWithLineBreaks(),
                        TextEntry::make('event')->label(__('Událost'))->state(fn (NotificationLog $record) => __(self::EVENTS[$record->event] ?? $record->event)),
                        TextEntry::make('why')->label(__('Proč'))->state(fn (NotificationLog $record) => self::why($record)),
                        TextEntry::make('channel')->label(__('Kam'))->state(fn (NotificationLog $record) => self::where($record)),
                        TextEntry::make('status')->label(__('Výsledek'))->state(fn (NotificationLog $record) => __(NotificationLog::STATUSES[$record->status] ?? $record->status)
                            .($record->error !== null ? ': '.Str::limit($record->error, 500) : '')),
                        TextEntry::make('at')->label(__('Kdy'))->state(fn (NotificationLog $record) => $record->created_at->copy()->setTimezone(ServerTime::zone())->format('j. n. Y H:i:s')),
                        TextEntry::make('server')->label(__('Odeslal server'))->placeholder('—'),
                    ]),
            ])
            ->emptyState(__('Zatím nic neodešlo'), __('Každá odeslaná notifikace se tu objeví i s důvodem a výsledkem.'), 'outline:bell');
    }

    public function render(): View
    {
        return view('livewire.notification-history-table');
    }
}
