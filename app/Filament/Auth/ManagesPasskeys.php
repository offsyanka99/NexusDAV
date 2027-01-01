<?php

namespace App\Filament\Auth;

use App\Models\DiagnosticEvent;
use App\Models\Passkey;
use App\Models\User;
use App\Services\Auth\PasskeyRejected;
use App\Services\Auth\Passkeys;
use App\Services\Portal\CurrentPassword;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;

/**
 * The Passkeys section of the portal Account page and of the admin
 * Sign-in security page: the user's own passkeys, added after the current
 * password, renamed and deleted. Adding is two steps: the dialog checks the
 * password and sends the browser the options (the `nexusdav-passkey-create`
 * event), and the browser answers with registerPasskey().
 */
trait ManagesPasskeys
{
    public function passkeysSection(): Section
    {
        return Section::make(__('Passkeys'))
            ->description(__('Sign in with the fingerprint, face or PIN of a device, without the password and the code. Apps that sync with an app password are not affected.'))
            ->schema(function (): array {
                $passkeys = $this->passkeyOwner()->passkeys()->orderBy('id')->get();

                return [
                    View::make('filament.auth.passkeys')
                        ->viewData([
                            'passkeys' => $passkeys,
                            'origin' => app(Passkeys::class)->origin(),
                        ]),
                    ...$passkeys->map(fn (Passkey $passkey): Flex => Flex::make([
                        Group::make([
                            Text::make($passkey->name)->weight(FontWeight::Medium),
                            Text::make($this->passkeyUse($passkey))->color('neutral'),
                        ]),
                        Actions::make([
                            $this->renamePasskeyAction()->arguments(['passkey' => $passkey->getKey()]),
                            $this->deletePasskeyAction()->arguments(['passkey' => $passkey->getKey()]),
                        ])->grow(false)->key('passkey-'.$passkey->getKey()),
                    ])->verticallyAlignCenter())->all(),
                    Actions::make([$this->addPasskeyAction()])->key('passkeyActions'),
                ];
            });
    }

    private function passkeyUse(Passkey $passkey): string
    {
        $added = __('Added :time', ['time' => $passkey->created_at?->diffForHumans() ?? '']);

        return $passkey->last_used_at === null
            ? $added.' · '.__('never used')
            : $added.' · '.__('last used :time', ['time' => $passkey->last_used_at->diffForHumans()]);
    }

    private function renamePasskeyAction(): Action
    {
        return Action::make('renamePasskey')
            ->label(__('Rename'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->iconButton()
            ->color('gray')
            ->modalHeading(__('Rename the passkey'))
            ->fillForm(fn (array $arguments): array => ['name' => $this->ownPasskey($arguments)?->name])
            ->schema([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required()
                    ->maxLength(Passkeys::NAME_MAX_LENGTH),
            ])
            ->action(function (array $data, array $arguments): void {
                app(Passkeys::class)->rename($this->passkeyOwner(), (int) ($arguments['passkey'] ?? 0), (string) ($data['name'] ?? ''));

                Notification::make()
                    ->success()
                    ->title(__('Saved'))
                    ->send();
            });
    }

    private function deletePasskeyAction(): Action
    {
        return Action::make('deletePasskey')
            ->label(__('Delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->iconButton()
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('Delete the passkey ":name"?', ['name' => $this->ownPasskey($arguments)->name ?? '']))
            ->modalDescription(__('It no longer signs in here. Remove it from the device or password manager as well.'))
            ->modalSubmitActionLabel(__('Delete'))
            ->action(function (array $arguments): void {
                $user = $this->passkeyOwner();

                if (app(Passkeys::class)->delete($user, (int) ($arguments['passkey'] ?? 0))) {
                    Log::info('Passkey deleted', ['username' => $user->username]);
                }

                Notification::make()
                    ->success()
                    ->title(__('Passkey deleted'))
                    ->send();
            });
    }

    /**
     * What navigator.credentials.create() returned, as JSON.
     */
    public function registerPasskey(string $name, string $credential): void
    {
        $user = $this->passkeyOwner();

        try {
            app(Passkeys::class)->register($user, $name, $credential);
        } catch (PasskeyRejected $exception) {
            Notification::make()
                ->danger()
                ->title(__('No passkey was added'))
                ->body($exception->getMessage())
                ->send();

            return;
        }

        Log::info('Passkey added', ['username' => $user->username]);

        Notification::make()
            ->success()
            ->title(__('Passkey added'))
            ->body(__('Sign in with it from the sign-in page.'))
            ->send();
    }

    /**
     * The browser could not make a passkey (it was cancelled, timed out, or
     * the device already holds one).
     */
    public function passkeyNotCreated(): void
    {
        Notification::make()
            ->warning()
            ->title(__('No passkey was added'))
            ->body(__('The browser did not make one: it was cancelled or timed out, or this device already has a passkey for your account here.'))
            ->send();
    }

    private function addPasskeyAction(): Action
    {
        return Action::make('addPasskey')
            ->label(__('Add a passkey'))
            ->icon(Heroicon::OutlinedFingerPrint)
            ->modalHeading(__('Add a passkey'))
            ->modalDescription(__('After Continue, the browser asks where to keep the passkey: this device, a phone or a password manager.'))
            ->schema([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->placeholder(__('For example: Phone'))
                    ->required()
                    ->maxLength(Passkeys::NAME_MAX_LENGTH),
                TextInput::make('current_password')
                    ->label(__('Current password'))
                    ->password()
                    ->revealable()
                    ->required()
                    ->autocomplete('current-password')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $source = Filament::getCurrentOrDefaultPanel()->getId() === 'portal' ? DiagnosticEvent::SOURCE_PORTAL : DiagnosticEvent::SOURCE_ADMIN;

                        if (! app(CurrentPassword::class)->matches($this->passkeyOwner(), is_string($value) ? $value : '', $source)) {
                            $fail(__('The current password is not correct.'));
                        }
                    }),
            ])
            ->modalSubmitActionLabel(__('Continue'))
            ->disabled(fn (): bool => $this->passkeyOwner()->passkeys()->count() >= Passkeys::MAX_PER_USER)
            ->action(function (array $data): void {
                $this->dispatch(
                    'nexusdav-passkey-create',
                    options: app(Passkeys::class)->creationOptions($this->passkeyOwner()),
                    name: trim((string) ($data['name'] ?? '')),
                );
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function ownPasskey(array $arguments): ?Passkey
    {
        $passkey = $this->passkeyOwner()->passkeys()->whereKey((int) ($arguments['passkey'] ?? 0))->first();

        return $passkey instanceof Passkey ? $passkey : null;
    }

    private function passkeyOwner(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
