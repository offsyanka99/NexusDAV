<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\Mail\AccountMail;
use App\Services\UserService;
use App\Support\PanelErrorTranslator;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()
            ->label(__('Create & Add Another'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $sendLink = (bool) ($data['send_password_link'] ?? false);
        unset($data['send_password_link']);

        try {
            $user = app(UserService::class)->create($data);
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->danger()
                ->title(__('Could not create the user'))
                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                ->send();

            throw new Halt;
        }

        if ($sendLink && ! $user->hasPassword()) {
            $this->sendPasswordLink($user);
        }

        return $user;
    }

    /**
     * Email a sign-in link (PR 96): the new user chooses a password in the
     * portal.
     */
    private function sendPasswordLink(User $user): void
    {
        if (app(AccountMail::class)->sendPasswordLink($user, 'portal', newAccount: true)) {
            Notification::make()
                ->success()
                ->title(__('Sign-in link sent'))
                ->body(__('The user can choose a password from the link for 60 minutes.'))
                ->send();

            return;
        }

        Notification::make()
            ->warning()
            ->title(__('No sign-in link was sent'))
            ->body(__('Set a password for the user instead.'))
            ->send();
    }
}
