<?php

namespace App\Portal;

use App\Services\Mail\ItemMail;
use App\Services\Mail\MailMessage;
use App\Services\Portal\PortalLog;
use App\Services\Portal\StoredItem;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Throwable;

/**
 * "Send by email" on a contact, a task or a note (ItemMail): an address
 * and an optional message. Shown while outbound email is on, for every item
 * the user can read.
 */
trait EmailsItems
{
    /**
     * @param  array<string, mixed>  $record
     */
    abstract private function item(array $record): StoredItem;

    /**
     * @param  ItemMail::CONTACT|ItemMail::TASK|ItemMail::NOTE  $kind
     * @param  string  $nameKey  the record key that holds the item's name
     */
    private function emailItemAction(string $name, string $kind, string $nameKey): Action
    {
        return Action::make($name)
            ->label(__('Send by email'))
            ->icon('heroicon-o-envelope')
            ->iconButton()
            ->visible(fn (): bool => app(ItemMail::class)->enabled())
            ->modalHeading(fn (array $record): string => __('Send ":name" by email', ['name' => (string) $record[$nameKey]]))
            ->modalDescription(__('The recipient gets it as a file to open in their app. A reply goes to the email address of your account.'))
            ->modalSubmitActionLabel(__('Send'))
            ->schema([
                TextInput::make('to')
                    ->label(__('To'))
                    ->email()
                    ->required()
                    ->maxLength(254),
                Textarea::make('message')
                    ->label(__('Message'))
                    ->rows(4)
                    ->maxLength(ItemMail::MESSAGE_LENGTH),
            ])
            ->action(function (array $data, array $record) use ($kind, $nameKey): void {
                $user = $this->user();
                $to = (string) ($data['to'] ?? '');

                try {
                    app(ItemMail::class)->send($user, $kind, $this->item($record), (string) $record[$nameKey], $to, (string) ($data['message'] ?? ''));
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal item sent by email', ['username' => $user->username, 'kind' => $kind, 'domain' => MailMessage::domainOf($to)]);
                Notification::make()->success()->title(__('Email sent'))->body(__('It goes out in a moment.'))->send();
            });
    }
}
