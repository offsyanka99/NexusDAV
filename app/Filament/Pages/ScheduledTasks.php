<?php

namespace App\Filament\Pages;

use App\Models\ScheduledTaskRun;
use App\Services\Scheduling\CronSchedule;
use App\Services\Scheduling\ScheduledTask;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\ScheduledTasks as TaskRegistry;
use App\Services\SettingsService;
use App\Services\WorkerStatus;
use App\Support\ScheduledTaskLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Log;

/**
 * The scheduled tasks (PR 72): each task's schedule in words, its last and
 * next run, and Edit schedule, Run now and History. A schedule is a panel
 * setting (SettingsService), so a task whose schedule the environment sets
 * cannot be edited here. Times are in the server's time zone.
 */
class ScheduledTasks extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'scheduled-tasks';

    public static function getNavigationLabel(): string
    {
        return __('Scheduled tasks');
    }

    public function getTitle(): string
    {
        return __('Scheduled tasks');
    }

    public function getSubheading(): string
    {
        $line = __('Times are in the server time zone (:zone). Tasks run on the queue worker; a run missed while it was stopped is made once when it starts again.', ['zone' => CronSchedule::zone()]);

        return app(WorkerStatus::class)->state() === WorkerStatus::RUNNING
            ? $line
            : $line.' '.__('The queue worker is not running, so no task runs now.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No scheduled tasks'))
            ->columns([
                TextColumn::make('label')
                    ->label(__('Task'))
                    ->weight('medium')
                    ->description(fn (array $record): string => $record['description'])
                    ->wrap(),
                TextColumn::make('schedule')
                    ->label(__('Schedule'))
                    ->icon(fn (array $record): ?Heroicon => $record['locked'] ? Heroicon::LockClosed : null)
                    ->tooltip(fn (array $record): ?string => $record['locked'] ? __('Set by :name', ['name' => $record['env']]) : null),
                TextColumn::make('status')
                    ->label(__('Last run'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ScheduledTaskLabels::status($state))
                    ->color(fn (string $state): string => ScheduledTaskLabels::color($state))
                    ->description(fn (array $record): ?string => $record['details'])
                    ->wrap(),
                TextColumn::make('next')
                    ->label(__('Next run'))
                    ->placeholder(__('Off')),
            ])
            ->recordActions([
                $this->editScheduleAction(),
                $this->runNowAction(),
                $this->historyAction(),
            ]);
    }

    /**
     * @return array<string, array{key: string, label: string, description: string, schedule: string, locked: bool, env: string, status: string, details: ?string, next: ?string}>
     */
    private function rows(): array
    {
        $runner = app(ScheduledTaskRunner::class);
        $rows = [];

        foreach (TaskRegistry::all() as $key => $task) {
            $latest = $runner->latest($task);
            $next = $runner->next($task);

            $rows[$key] = [
                'key' => $key,
                'label' => $task->label(),
                'description' => $task->description(),
                'schedule' => CronSchedule::describe($runner->expression($task)),
                'locked' => $runner->isLocked($task),
                'env' => $task->envName(),
                'status' => $latest->status ?? ScheduledTaskLabels::NEVER,
                'details' => $latest === null ? null : ScheduledTaskLabels::details($latest),
                'next' => $next === null ? null : ScheduledTaskLabels::when($next),
            ];
        }

        return $rows;
    }

    private function editScheduleAction(): Action
    {
        return Action::make('editSchedule')
            ->label(__('Edit schedule'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->iconButton()
            ->disabled(fn (array $record): bool => $record['locked'])
            ->tooltip(fn (array $record): string => $record['locked'] ? __('Set by :name', ['name' => $record['env']]) : __('Edit schedule'))
            ->modalHeading(fn (array $record): string => __('Schedule of :task', ['task' => $record['label']]))
            ->modalWidth('md')
            ->fillForm(function (array $record): array {
                $expression = app(ScheduledTaskRunner::class)->expression($this->task($record));
                $parts = CronSchedule::parts($expression);

                return [...$parts, 'expression' => $parts['frequency'] === CronSchedule::CUSTOM ? $expression : null];
            })
            ->schema([
                Select::make('frequency')
                    ->label(__('Runs'))
                    ->options([
                        CronSchedule::OFF => __('Off'),
                        CronSchedule::DAILY => __('Daily'),
                        CronSchedule::WEEKLY => __('Weekly'),
                        CronSchedule::MONTHLY => __('Monthly'),
                        CronSchedule::CUSTOM => __('Custom'),
                    ])
                    ->selectablePlaceholder(false)
                    ->live(),
                Select::make('weekday')
                    ->label(__('Day of the week'))
                    ->options(collect([1, 2, 3, 4, 5, 6, 0])->mapWithKeys(fn (int $day): array => [$day => CronSchedule::weekdayName($day)])->all())
                    ->selectablePlaceholder(false)
                    ->live()
                    ->visible(fn (Get $get): bool => $get('frequency') === CronSchedule::WEEKLY),
                Select::make('day')
                    ->label(__('Day of the month'))
                    ->options(array_combine(range(1, 28), array_map('strval', range(1, 28))))
                    ->selectablePlaceholder(false)
                    ->live()
                    ->helperText(__('1 to 28, so that no month is skipped.'))
                    ->visible(fn (Get $get): bool => $get('frequency') === CronSchedule::MONTHLY),
                TextInput::make('time')
                    ->label(__('Time'))
                    ->type('time')
                    ->required()
                    ->regex('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/')
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => in_array($get('frequency'), [CronSchedule::DAILY, CronSchedule::WEEKLY, CronSchedule::MONTHLY], true)),
                TextInput::make('expression')
                    ->label(__('Cron expression'))
                    ->required()
                    ->helperText(__('Five fields: minute, hour, day of the month, month, day of the week. At most once an hour; a day of the month from 1 to 28.'))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (in_array(CronSchedule::normalize($value), [null, CronSchedule::OFF], true)) {
                            $fail(__('This is not a schedule that can be used.'));
                        }
                    })
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => $get('frequency') === CronSchedule::CUSTOM),
                TextEntry::make('preview')
                    ->label(__('Next run'))
                    ->state(function (Get $get): string {
                        $expression = CronSchedule::fromParts((string) $get('frequency'), $get('time'), $get('weekday'), $get('day'), $get('expression'));

                        if ($expression === null) {
                            return '—';
                        }

                        $next = CronSchedule::next($expression, CarbonImmutable::now());

                        return $next === null ? __('Off') : ScheduledTaskLabels::when($next);
                    }),
            ])
            ->action(function (array $record, array $data): void {
                $task = $this->task($record);
                $expression = CronSchedule::fromParts((string) ($data['frequency'] ?? ''), $data['time'] ?? null, $data['weekday'] ?? null, $data['day'] ?? null, $data['expression'] ?? null);

                if ($expression === null || app(SettingsService::class)->isLocked($task->settingKey())) {
                    Notification::make()->danger()->title(__('The schedule was not saved'))->send();

                    return;
                }

                app(SettingsService::class)->save([$task->settingKey() => $expression]);
                Log::info('Scheduled task schedule changed', ['task' => $task->key()]);
                $this->flushCachedTableRecords();

                Notification::make()->success()->title(__('Saved'))->body(CronSchedule::describe($expression))->send();
            });
    }

    private function runNowAction(): Action
    {
        return Action::make('runNow')
            ->label(__('Run now'))
            ->icon(Heroicon::OutlinedPlay)
            ->iconButton()
            ->tooltip(__('Run now'))
            ->disabled(fn (array $record): bool => in_array($record['status'], [ScheduledTaskRun::QUEUED, ScheduledTaskRun::RUNNING], true))
            ->action(function (array $record): void {
                $task = $this->task($record);

                if (app(ScheduledTaskRunner::class)->queue($task, ScheduledTaskRun::TRIGGER_MANUAL) === null) {
                    Notification::make()->warning()->title(__('This task is already waiting or running'))->send();

                    return;
                }

                Log::info('Scheduled task queued by hand', ['task' => $task->key()]);
                $this->flushCachedTableRecords();

                Notification::make()
                    ->success()
                    ->title(__('Queued'))
                    ->body(app(WorkerStatus::class)->state() === WorkerStatus::RUNNING
                        ? __('It runs when the queue worker takes it.')
                        : __('The queue worker is not running: the task runs when it starts.'))
                    ->send();
            });
    }

    private function historyAction(): Action
    {
        return Action::make('history')
            ->label(__('History'))
            ->icon(Heroicon::OutlinedClock)
            ->iconButton()
            ->tooltip(__('History'))
            ->modalHeading(fn (array $record): string => __('History of :task', ['task' => $record['label']]))
            ->modalDescription(__('The last :count runs.', ['count' => ScheduledTaskRun::KEEP]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalContent(fn (array $record) => view('filament.pages.scheduled-task-history', [
                'runs' => app(ScheduledTaskRunner::class)->history($this->task($record)),
            ]));
    }

    /**
     * The task named by the row, from the registry again.
     *
     * @param  array<string, mixed>  $record
     */
    private function task(array $record): ScheduledTask
    {
        $task = TaskRegistry::find((string) ($record['key'] ?? ''));

        abort_if($task === null, 404);

        return $task;
    }
}
