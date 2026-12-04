<?php

namespace App\Filament\Widgets;

use App\Services\Mail\OutboundMail;
use App\Support\HealthEntries;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;

/**
 * Application, database, disk, queue, email and version (PR 94, PR 101).
 * The database check is the one behind GET /health, and a failure shows
 * only "Unavailable". Email is not part of /health: an SMTP server that is
 * down does not make the server unhealthy.
 */
class ServerStatusWidget extends SchemaWidget implements HasActions
{
    use InteractsWithActions;

    protected static ?int $sort = 1;

    /**
     * The result of the last Check on this page: null, or OutboundMail::CONNECT
     * or SIGN_IN.
     */
    public ?string $mailCheck = null;

    protected function heading(): string
    {
        return __('Server status');
    }

    protected function section(Section $section): Section
    {
        return $section->columns(['default' => 2, 'md' => 3, 'xl' => 6]);
    }

    protected function entries(): array
    {
        return [
            TextEntry::make('application')
                ->label(__('Application'))
                ->state(__('OK'))
                ->badge()
                ->color('success')
                ->icon(Heroicon::CheckCircle),
            ...HealthEntries::make(),
            HealthEntries::email(fn (): ?string => $this->mailCheck, $this->checkMailAction()),
            TextEntry::make('version')
                ->label(__('Version'))
                ->state('NexusDAV '.config('nexusdav.version', 'dev')),
        ];
    }

    public function checkMailAction(): Action
    {
        return Action::make('checkMail')
            ->label(__('Check'))
            ->link()
            ->size('sm')
            ->visible(fn (): bool => app(OutboundMail::class)->enabled())
            ->action(function (): void {
                $this->mailCheck = app(OutboundMail::class)->check();

                if ($this->mailCheck === null) {
                    Notification::make()->success()->title(__('The mail server answered and accepted the sign-in'))->send();

                    return;
                }

                Notification::make()->danger()
                    ->title($this->mailCheck === OutboundMail::SIGN_IN ? __('The sign-in was refused.') : __('Could not connect.'))
                    ->send();
            });
    }
}
