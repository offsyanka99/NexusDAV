<?php

namespace App\Support;

use App\Services\Mail\OutboundMail;
use App\Services\ServerHealth;
use App\Services\WorkerStatus;
use Closure;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Number;

/**
 * The health entries the Dashboard's Server status and the Diagnostics
 * Health section share, so both use the same words. No host, path or error
 * text.
 */
final class HealthEntries
{
    /**
     * @return list<TextEntry>
     */
    public static function make(): array
    {
        return [self::database(), self::disk(), self::queue()];
    }

    public static function database(): TextEntry
    {
        $database = app(DatabaseHealth::class);
        $up = $database->isUp();

        return TextEntry::make('database')
            ->label(__('Database'))
            ->state($up ? __('OK').' ('.$database->label().')' : __('Unavailable'))
            ->badge()
            ->color($up ? 'success' : 'danger')
            ->icon($up ? Heroicon::CheckCircle : Heroicon::XCircle);
    }

    public static function disk(): TextEntry
    {
        $disk = app(ServerHealth::class)->disk();
        $entry = TextEntry::make('disk')->label(__('Disk'))->badge();

        if ($disk['state'] === ServerHealth::UNAVAILABLE) {
            return $entry->state(__('Unavailable'))->color('danger')->icon(Heroicon::XCircle);
        }

        $low = $disk['state'] === ServerHealth::LOW;

        return $entry
            ->state($low ? __('Low') : __('OK'))
            ->color($low ? 'warning' : 'success')
            ->icon($low ? Heroicon::ExclamationTriangle : Heroicon::CheckCircle)
            ->helperText(__(':free free of :total', ['free' => Number::fileSize((int) $disk['free'], 1), 'total' => Number::fileSize((int) $disk['total'], 1)]));
    }

    public static function queue(): TextEntry
    {
        $queue = app(ServerHealth::class)->queue();
        $running = $queue['state'] === WorkerStatus::RUNNING;
        $entry = TextEntry::make('queue')
            ->label(__('Queue'))
            ->state($running ? __('Running') : __('Not running'))
            ->badge()
            ->color($running ? 'success' : 'warning')
            ->icon($running ? Heroicon::CheckCircle : Heroicon::ExclamationTriangle);

        if ($queue['waiting'] !== null && $queue['failed'] !== null) {
            $entry->helperText(__(':waiting waiting, :failed failed', ['waiting' => Number::format($queue['waiting']), 'failed' => Number::format($queue['failed'])]));
        }

        return $entry;
    }

    /**
     * Outbound email, for the Dashboard: Off, OK with the last message sent,
     * or Unavailable after a failed Check. $check gives the result of the
     * last Check on the page (null: none, or it worked); it is read when
     * the card renders, so a Check shows at once. $action goes below the
     * line under the badge.
     *
     * @param  Closure(): ?string  $check
     */
    public static function email(Closure $check, ?Action $action = null): TextEntry
    {
        $mail = app(OutboundMail::class);
        $state = static fn (): string => match (true) {
            ! $mail->enabled() => 'off',
            $check() !== null => 'failed',
            default => 'ok',
        };
        $line = static fn (): ?string => match ($state()) {
            'off' => null,
            'failed' => $check() === OutboundMail::SIGN_IN ? __('The sign-in was refused.') : __('Could not connect.'),
            default => ($sent = $mail->lastSent()) === null
                ? __('No message sent yet')
                : __('Last sent :time', ['time' => $sent->diffForHumans()]),
        };

        return TextEntry::make('email')
            ->label(__('Email'))
            ->badge()
            ->state(static fn (): string => match ($state()) {
                'off' => __('Off'),
                'failed' => __('Unavailable'),
                default => __('OK'),
            })
            ->color(static fn (): string => match ($state()) {
                'off' => 'gray',
                'failed' => 'danger',
                default => 'success',
            })
            ->icon(static fn (): ?Heroicon => match ($state()) {
                'off' => null,
                'failed' => Heroicon::XCircle,
                default => Heroicon::CheckCircle,
            })
            ->belowContent([
                Text::make(static fn (): string => (string) $line())->visible(static fn (): bool => $line() !== null),
                ...($action === null ? [] : [$action]),
            ]);
    }
}
