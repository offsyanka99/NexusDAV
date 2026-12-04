<?php

namespace App\Portal\Calendar;

use App\Portal\PortalTime;
use App\Services\Portal\RecurringSeries;
use App\Services\Portal\RepeatRule;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The parts of the event, task and note forms for a series (PR 78): which
 * occurrences a change applies to, and the repeat editor. The server reads
 * the series again on save; these values only drive the form.
 */
final class RepeatForm
{
    /**
     * The form's values for the item and the occurrence it was opened on.
     *
     * @return array<string, mixed>
     */
    public static function values(RecurringSeries $series, ?string $key, string $timezone): array
    {
        $recurring = $series->isRecurring();
        $rule = RepeatRule::read($series->hasSeries() ? $series->master() : null, $timezone);

        return [
            ...$rule,
            'recurring' => $recurring,
            'series' => $series->hasSeries(),
            'occurrence' => $key,
            'scope' => $recurring && $key !== null ? RecurringSeries::ONE : RecurringSeries::ALL,
            'custom' => $rule['repeat'] === RepeatRule::CUSTOM,
            'changed' => count($series->overrides()),
        ];
    }

    /**
     * The occurrences to choose from on a page that lists the item once.
     *
     * @return array<string, string>
     */
    public static function occurrenceOptions(RecurringSeries $series): array
    {
        $options = [];

        foreach ($series->around(PortalTime::now()) as $occurrence) {
            $start = CarbonImmutable::instance($occurrence['start']);
            $options[$occurrence['key']] = $occurrence['date'] ? PortalTime::date($start) : PortalTime::dateTime($start);
        }

        return $options;
    }

    /**
     * The scope choice for a series opened on an occurrence.
     */
    public static function scope(): Radio
    {
        return Radio::make('scope')
            ->label(__('Change'))
            ->options(fn (Get $get): array => match (true) {
                ! $get('series') => [RecurringSeries::ONE => __('This occurrence')],
                blank($get('occurrence')) => [RecurringSeries::ALL => __('All occurrences')],
                default => [
                    RecurringSeries::ONE => __('This occurrence'),
                    RecurringSeries::FOLLOWING => __('This and the following'),
                    RecurringSeries::ALL => __('All occurrences'),
                ],
            })
            ->required()
            ->live()
            ->visible(fn (Get $get): bool => (bool) $get('recurring'));
    }

    /**
     * The hidden state and the repeat editor, shown for a single item and
     * for a change to the series.
     *
     * @return list<Component|Hidden>
     */
    public static function fields(): array
    {
        $shown = fn (Get $get): bool => ! $get('recurring') || ($get('series') && $get('scope') !== RecurringSeries::ONE);
        $repeats = fn (Get $get): bool => $shown($get) && in_array($get('repeat'), [RepeatRule::DAILY, RepeatRule::WEEKLY, RepeatRule::MONTHLY, RepeatRule::YEARLY], true);

        return [
            Hidden::make('recurring'),
            Hidden::make('series'),
            Hidden::make('custom'),
            Hidden::make('changed'),
            Fieldset::make(__('Repeat'))
                ->visible($shown)
                ->columns(1)
                ->schema([
                    Callout::make(__('Some occurrences were changed on their own'))
                        ->description(fn (Get $get): string => trans_choice(
                            ':count occurrence of this series was changed on its own. If the repeat rule changes and it no longer falls on it, it is removed.|:count occurrences of this series were changed on their own. If the repeat rule changes, those that no longer fall on it are removed.',
                            (int) $get('changed'),
                            ['count' => (int) $get('changed')],
                        ))
                        ->warning()
                        ->visible(fn (Get $get): bool => (int) $get('changed') > 0),
                    Select::make('repeat')
                        ->label(__('Repeats'))
                        ->options(fn (Get $get): array => [
                            RepeatRule::NONE => __('Does not repeat'),
                            RepeatRule::DAILY => __('Daily'),
                            RepeatRule::WEEKLY => __('Weekly'),
                            RepeatRule::MONTHLY => __('Monthly'),
                            RepeatRule::YEARLY => __('Yearly'),
                            ...($get('custom') ? [RepeatRule::CUSTOM => __('Custom rule (set in another app)')] : []),
                        ])
                        ->default(RepeatRule::NONE)
                        ->selectablePlaceholder(false)
                        ->live(),
                    TextInput::make('interval')
                        ->label(__('Every'))
                        ->integer()
                        ->minValue(1)
                        ->maxValue(999)
                        ->default(1)
                        ->suffix(fn (Get $get): string => match ($get('repeat')) {
                            RepeatRule::WEEKLY => __('weeks'),
                            RepeatRule::MONTHLY => __('months'),
                            RepeatRule::YEARLY => __('years'),
                            default => __('days'),
                        })
                        ->visible($repeats),
                    CheckboxList::make('weekdays')
                        ->label(__('On'))
                        ->options(self::weekdayNames())
                        ->columns(7)
                        ->visible(fn (Get $get): bool => $repeats($get) && $get('repeat') === RepeatRule::WEEKLY),
                    Radio::make('monthly')
                        ->label(__('On'))
                        ->options([
                            RepeatRule::BY_DAY => __('The same day of the month'),
                            RepeatRule::BY_WEEKDAY => __('The same weekday of the month, such as the second Tuesday'),
                            RepeatRule::BY_LAST_WEEKDAY => __('The last such weekday of the month'),
                        ])
                        ->default(RepeatRule::BY_DAY)
                        ->visible(fn (Get $get): bool => $repeats($get) && $get('repeat') === RepeatRule::MONTHLY),
                    Radio::make('ends')
                        ->label(__('Ends'))
                        ->options([
                            RepeatRule::ENDS_NEVER => __('Never'),
                            RepeatRule::ENDS_ON => __('On a date'),
                            RepeatRule::ENDS_AFTER => __('After a number of times'),
                        ])
                        ->default(RepeatRule::ENDS_NEVER)
                        ->live()
                        ->visible($repeats),
                    DatePicker::make('until')
                        ->label(__('Last day'))
                        ->required(fn (Get $get): bool => $repeats($get) && $get('ends') === RepeatRule::ENDS_ON)
                        ->visible(fn (Get $get): bool => $repeats($get) && $get('ends') === RepeatRule::ENDS_ON),
                    TextInput::make('count')
                        ->label(__('Times'))
                        ->integer()
                        ->minValue(1)
                        ->maxValue(999)
                        ->required(fn (Get $get): bool => $repeats($get) && $get('ends') === RepeatRule::ENDS_AFTER)
                        ->visible(fn (Get $get): bool => $repeats($get) && $get('ends') === RepeatRule::ENDS_AFTER),
                    Repeater::make('exceptions')
                        ->label(__('Skipped dates'))
                        ->simple(DatePicker::make('date')->required())
                        ->addActionLabel(__('Add a skipped date'))
                        ->defaultItems(0)
                        ->visible(fn (Get $get): bool => $shown($get) && $get('repeat') !== RepeatRule::NONE),
                ]),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function weekdayNames(): array
    {
        $names = [];
        $monday = CarbonImmutable::parse('2024-01-01')->locale(app()->getLocale());

        foreach (RepeatRule::WEEKDAYS as $index => $code) {
            $names[$code] = $monday->addDays($index)->isoFormat('ddd');
        }

        return $names;
    }
}
