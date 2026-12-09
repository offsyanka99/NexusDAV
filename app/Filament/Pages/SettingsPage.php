<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\SettingsService;
use App\Support\LocaleCatalog;
use App\Support\PanelErrorTranslator;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/**
 * A form of panel settings. A setting whose environment variable is set is
 * shown read-only with a lock; saving never writes it.
 *
 * @property-read Schema $form
 */
abstract class SettingsPage extends Page
{
    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @return list<string>
     */
    abstract protected function settingKeys(): array;

    public function mount(): void
    {
        $this->fillForm();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            ...$this->beforeForm(),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->visible(fn (): bool => $this->showsForm())
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(__('Save'))
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                    ]),
                ]),
            ...$this->afterForm(),
        ]);
    }

    /**
     * Components shown above the settings form.
     *
     * @return list<Component>
     */
    protected function beforeForm(): array
    {
        return [];
    }

    protected function showsForm(): bool
    {
        return true;
    }

    /**
     * Components shown below the settings form and its Save button.
     *
     * @return list<Component>
     */
    protected function afterForm(): array
    {
        return [];
    }

    public function save(): void
    {
        $settings = app(SettingsService::class);
        $state = $this->form->getState();
        $values = [];
        $localeBefore = $this->panelLocale();
        $defaultBefore = app(LocaleCatalog::class)->default();

        foreach ($this->settingKeys() as $key) {
            if (array_key_exists($key, $state) && ! $settings->isLocked($key)) {
                // A secret is never sent to the page; left empty, it stays.
                if ($this->isSecret($key) && ($state[$key] === null || $state[$key] === '')) {
                    continue;
                }

                // An emptied text field arrives as null.
                $values[$key] = $state[$key] ?? (in_array(SettingsService::definitions()[$key]['type'], ['string', 'email'], true) ? '' : null);
            }
        }

        try {
            $settings->save($values);
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->danger()
                ->title(__('Could not save'))
                ->body(PanelErrorTranslator::translate($exception->getMessage()))
                ->send();

            return;
        }

        $this->fillForm();

        // A new server default language changes this admin's panel only if they
        // have no language of their own; reload so the whole panel switches, and
        // word the notification in the language it will be shown in.
        $localeAfter = $this->panelLocale();

        if ($localeAfter !== $localeBefore) {
            app()->setLocale($localeAfter);
        }

        $body = __('The change applies from the next request. No restart is needed.');
        $user = Filament::auth()->user();
        $catalog = app(LocaleCatalog::class);

        // A new server default does not change an admin who chose a language.
        if ($catalog->default() !== $defaultBefore && $user instanceof User && $catalog->supports($user->locale) && $user->locale !== $catalog->default()) {
            $body .= ' '.__('Your own language, :language, stays. Change it in the user menu.', ['language' => $catalog->all()[$user->locale]]);
        }

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->body($body)
            ->send();

        if ($localeAfter !== $localeBefore) {
            $this->redirect(static::getUrl(), navigate: false);
        }
    }

    protected function panelLocale(): string
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user->resolvedLocale() : app(LocaleCatalog::class)->default();
    }

    protected function adminName(): ?string
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user->username : null;
    }

    /**
     * A whole-number setting, within its definition's bounds.
     */
    protected function number(string $key, string $label): TextInput
    {
        $definition = SettingsService::DEFINITIONS[$key];

        return TextInput::make($key)
            ->label($label)
            ->integer()
            ->required()
            ->minValue($definition['min'] ?? null)
            ->maxValue($definition['max'] ?? null);
    }

    protected function fillForm(): void
    {
        $settings = app(SettingsService::class);
        $state = [];

        foreach ($this->settingKeys() as $key) {
            if ($this->isSecret($key)) {
                $state[$key] = null;

                continue;
            }

            $value = $settings->get($key);
            $state[$key] = is_int($value) && $this->usesStringOptions($key) ? (string) $value : $value;
        }

        $this->form->fill($state);
    }

    protected function isSecret(string $key): bool
    {
        return SettingsService::definitions()[$key]['secret'] ?? false;
    }

    /**
     * Select fields compare option keys as strings.
     */
    protected function usesStringOptions(string $key): bool
    {
        return false;
    }

    /**
     * Helper text under a field, with a warning below it while $shown is true.
     *
     * @param  Closure(): string  $helper
     * @param  Closure(Get): bool  $shown
     * @return Closure(Get): list<Text>
     */
    protected function helperWithWarning(Closure $helper, string $warning, Closure $shown): Closure
    {
        return fn (Get $get): array => [
            Text::make($helper()),
            ...($shown($get) ? [Text::make($warning)->color('warning')->icon(Heroicon::ExclamationTriangle)] : []),
        ];
    }

    /**
     * Read-only with a lock when the environment decides the value.
     *
     * @template TField of Field
     *
     * @param  TField  $field
     * @return TField
     */
    protected function lockable(Field $field, string $key): Field
    {
        $settings = app(SettingsService::class);

        if (! $settings->isLocked($key)) {
            return $field;
        }

        $field
            ->disabled()
            ->dehydrated(false)
            ->hint(__('Set by :name', ['name' => $settings->envName($key)]))
            ->hintIcon(Heroicon::LockClosed, tooltip: __('Set by environment'));

        return $field;
    }
}
