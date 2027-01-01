<?php

namespace App\Filament\Widgets\Diagnostics;

use App\Services\Mail\AccountMail;
use App\Services\Mail\Invitations;
use App\Services\Mail\ItemMail;
use App\Services\Mail\MailQueue;
use App\Services\Mail\OutboundMail;
use App\Services\Mail\Reminders;
use App\Services\Mail\ShareMail;
use App\Services\Scheduling\Tasks\AdminReportTask;
use App\Services\Scheduling\Tasks\AgendaMailTask;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Number;

/**
 * Mail on the queue: waiting, waiting for another try, failed (with Retry
 * and Delete), and the mail not sent while email was off. Type, recipient
 * domain and time only. Shown on Diagnostics only.
 */
class MailQueueTable extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Mail'))
            ->description(function (): string {
                $counts = app(MailQueue::class)->counts();
                $line = __(':waiting waiting, :retrying waiting to try again, :failed failed.', [
                    'waiting' => Number::format($counts[MailQueue::WAITING]),
                    'retrying' => Number::format($counts[MailQueue::RETRYING]),
                    'failed' => Number::format($counts[MailQueue::FAILED]),
                ]);

                return app(OutboundMail::class)->enabled() ? $line : __('Outbound email is off.').' '.$line;
            })
            ->records(fn (): array => app(MailQueue::class)->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('time')->label(__('Time'))->dateTime(),
                TextColumn::make('state')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        MailQueue::FAILED => 'danger',
                        MailQueue::RETRYING, MailQueue::NOT_SENT => 'warning',
                        default => 'info',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        MailQueue::FAILED => __('Failed'),
                        MailQueue::RETRYING => __('Waiting to try again'),
                        MailQueue::NOT_SENT => __('Not sent: email is off'),
                        default => __('Waiting'),
                    }),
                TextColumn::make('type')
                    ->label(__('Type'))
                    ->formatStateUsing(fn (string $state): string => self::type($state)),
                TextColumn::make('domain')->label(__('Recipient domain'))->placeholder('—'),
                TextColumn::make('count')->label(__('Count'))->numeric(),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label(__('Retry'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (array $record): bool => $record['state'] === MailQueue::FAILED)
                    ->action(function (array $record): void {
                        if (app(MailQueue::class)->retry((string) $record['uuid'])) {
                            Notification::make()->success()->title(__('The mail is back on the queue'))->send();
                        }
                    }),
                Action::make('delete')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('The mail is not sent.'))
                    ->visible(fn (array $record): bool => $record['state'] === MailQueue::FAILED)
                    ->action(function (array $record): void {
                        if (app(MailQueue::class)->delete((string) $record['uuid'])) {
                            Notification::make()->success()->title(__('Failed mail deleted'))->send();
                        }
                    }),
            ])
            ->emptyStateHeading(__('No mail on the queue'));
    }

    private static function type(string $type): string
    {
        return match ($type) {
            AccountMail::PASSWORD_LINK => __('Password link'),
            AccountMail::NEW_ACCOUNT => __('New account'),
            AccountMail::SIGN_IN => __('Sign-in notice'),
            AccountMail::LOCKOUT => __('Lockout notice'),
            ShareMail::TYPE => __('Share notice'),
            Invitations::TYPE => __('Invitation'),
            Reminders::TYPE => __('Reminder'),
            ItemMail::TYPE => __('Contact, task or note'),
            AdminReportTask::TYPE => __('Admin summary'),
            AgendaMailTask::TYPE => __('Agenda'),
            default => $type,
        };
    }
}
