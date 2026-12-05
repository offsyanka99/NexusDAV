<?php

namespace App\Filament\Auth;

use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\Portal\CurrentPassword;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Filament's authenticator-app sign-in (PR 107), with the gaps closed: every
 * password in its dialogs goes through CurrentPassword, so a wrong one
 * counts toward the sign-in limit; Regenerate needs a current code as well;
 * turning it on signs out the user's other sessions.
 */
class TwoFactorAuthentication extends AppAuthentication
{
    /**
     * The section on the portal Account page and on the admin Two-factor page.
     */
    public static function section(): Section
    {
        $provider = Filament::getMultiFactorAuthenticationProviders()['app'] ?? null;

        return Section::make(__('Two-factor sign-in'))
            ->description(__('After the password, a code from an authenticator app. Apps that sync with an app password are not affected.'))
            ->schema(fn (): array => $provider instanceof self ? $provider->getManagementSchemaComponents() : []);
    }

    /**
     * @return array<Component|Action>
     */
    public function getManagementSchemaComponents(): array
    {
        $user = Filament::auth()->user();
        $components = parent::getManagementSchemaComponents();

        foreach ($components as $component) {
            if ($component instanceof Actions) {
                $component->key('twoFactorActions');
            }
        }

        return [
            ...$components,
            Text::make(function () use ($user): string {
                $left = $user instanceof User ? count($user->getAppAuthenticationRecoveryCodes() ?? []) : 0;

                return trans_choice(':count recovery code left|:count recovery codes left', $left, ['count' => Number::format($left)]);
            })
                ->color('neutral')
                ->visible(fn (): bool => $user instanceof User && $this->isEnabled($user)),
        ];
    }

    /**
     * @return array<Action>
     */
    public function getActions(): array
    {
        $actions = parent::getActions();

        foreach ($actions as $action) {
            $name = $action->getName();

            $action->beforeFormValidated(function (HasActions&HasSchemas $livewire) use ($name): void {
                $schemaName = $livewire->getMountedActionSchemaName();
                $schema = $schemaName === null ? null : $livewire->getSchema($schemaName);

                $this->checkPassword(self::field($schema, 'password'));

                if ($name === 'regenerateAppAuthenticationRecoveryCodes') {
                    $this->requireCode(self::field($schema, 'code'));
                }
            });

            if ($name === 'setUpAppAuthentication') {
                $action
                    ->modifyWizardUsing(function (Wizard $wizard): Wizard {
                        foreach ($wizard->getDefaultChildComponents() as $step) {
                            if ($step instanceof Step) {
                                $step->beforeValidation(fn (Step $component) => $this->checkPassword(self::field($component->getChildSchema(), 'password')));

                                break;
                            }
                        }

                        return $wizard->hiddenHeader();
                    })
                    ->after(fn () => $this->signOutOtherSessions());
            }
        }

        return $actions;
    }

    private static function field(?Schema $schema, string $name): ?Field
    {
        $field = $schema?->getComponent(fn (mixed $component): bool => $component instanceof Field && $component->getName() === $name);

        return $field instanceof Field ? $field : null;
    }

    private function checkPassword(mixed $input): void
    {
        if (! $input instanceof TextInput) {
            throw new LogicException('The password field of the two-factor dialog was not found.');
        }

        $password = $input->getState();

        if (! is_string($password) || $password === '') {
            throw self::required($input);
        }

        $user = Filament::auth()->user();
        $source = Filament::getCurrentOrDefaultPanel()->getId() === 'portal' ? DiagnosticEvent::SOURCE_PORTAL : DiagnosticEvent::SOURCE_ADMIN;

        if ($user instanceof User && app(CurrentPassword::class)->matches($user, $password, $source)) {
            return;
        }

        throw ValidationException::withMessages([
            $input->getStatePath() => __('The current password is not correct.'),
        ]);
    }

    private function requireCode(mixed $input): void
    {
        if (! $input instanceof Field || filled($input->getState())) {
            return;
        }

        throw self::required($input);
    }

    private static function required(Field $input): ValidationException
    {
        return ValidationException::withMessages([
            $input->getStatePath() => Lang::get('validation.required', ['attribute' => $input->getValidationAttribute()]),
        ]);
    }

    /**
     * This session stays; the user's other sessions were signed in without
     * a code. With the database session driver their rows are removed.
     */
    private function signOutOtherSessions(): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || config('session.driver') !== 'database') {
            return;
        }

        DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->where('id', '!=', session()->getId())
            ->delete();
    }
}
