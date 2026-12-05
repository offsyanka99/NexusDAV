<?php

namespace App\Filament\Resources\Users\Pages;

use App\Exceptions\LastActiveAdminException;
use App\Filament\Resources\Users\UserResource;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\DiagnosticEventWriter;
use App\Services\Portal\CurrentPassword;
use App\Services\UserService;
use App\Support\PanelErrorTranslator;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Alignment;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    public function getTitle(): string
    {
        return __('Edit User');
    }

    public function getFormActionsAlignment(): Alignment
    {
        return Alignment::End;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['password']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof User) {
            throw new InvalidArgumentException('Expected a user.');
        }

        try {
            return app(UserService::class)->update($record, $data);
        } catch (LastActiveAdminException $exception) {
            Notification::make()
                ->danger()
                ->title(__('Cannot change the last active admin'))
                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                ->send();

            throw new Halt;
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->danger()
                ->title(__('Could not save the user'))
                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                ->send();

            throw new Halt;
        }
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->clearTwoFactorAction(),
            UserResource::deleteAction(),
        ];
    }

    /**
     * For a user who lost the authenticator app and the recovery codes. Not
     * for the admin's own account, which has its own dialog.
     */
    private function clearTwoFactorAction(): Action
    {
        return Action::make('clearTwoFactor')
            ->label(__('Turn off two-factor'))
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('danger')
            ->visible(fn (): bool => $this->record instanceof User
                && $this->record->hasTwoFactor()
                && $this->record->getKey() !== Filament::auth()->id())
            ->requiresConfirmation()
            ->modalHeading(fn (): string => __('Turn off two-factor sign-in for :user?', ['user' => $this->userRecord()->username]))
            ->modalDescription(__('The user signs in with the password alone until they set it up again. Their recovery codes stop working.'))
            ->schema([
                TextInput::make('admin_password')
                    ->label(__('Your password'))
                    ->password()
                    ->revealable()
                    ->required()
                    ->autocomplete('current-password')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $admin = Filament::auth()->user();

                        if (! $admin instanceof User || ! app(CurrentPassword::class)->matches($admin, is_string($value) ? $value : '', DiagnosticEvent::SOURCE_ADMIN)) {
                            $fail(__('The current password is not correct.'));
                        }
                    }),
            ])
            ->modalSubmitActionLabel(__('Turn off'))
            ->action(function (): void {
                $user = $this->userRecord();
                $admin = Filament::auth()->user();

                $user->clearTwoFactor();

                app(DiagnosticEventWriter::class)->recordAccountChange(
                    $admin instanceof User ? $admin->username : '',
                    $user->username,
                    DiagnosticEvent::REASON_TWO_FACTOR_CLEARED,
                );

                Notification::make()
                    ->success()
                    ->title(__('Two-factor sign-in turned off'))
                    ->send();
            });
    }

    private function userRecord(): User
    {
        if (! $this->record instanceof User) {
            throw new InvalidArgumentException('Expected a user.');
        }

        return $this->record;
    }
}
