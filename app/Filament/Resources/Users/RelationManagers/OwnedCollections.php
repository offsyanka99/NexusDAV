<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Models\User;
use App\Services\Dav\CollectionService;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * The columns and fields the Calendars and Address books relation managers
 * share.
 */
trait OwnedCollections
{
    private function wrappedColumn(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->wrap()
            ->extraAttributes(['style' => 'word-break: normal; overflow-wrap: anywhere;']);
    }

    /**
     * @param  string  $home  calendars or addressbooks
     */
    private function davPathColumn(string $home): TextColumn
    {
        return TextColumn::make('dav_path')
            ->label(__('DAV path'))
            ->fontFamily(FontFamily::Mono)
            ->wrap()
            ->extraAttributes(['style' => 'overflow-wrap: anywhere;'])
            ->state(function (Model $record) use ($home): string {
                $owner = $this->getOwnerRecord();
                $username = $owner instanceof User ? $owner->username : '';

                return '/dav/'.$home.'/'.$username.'/'.$record->getAttribute('uri').'/';
            });
    }

    /**
     * @param  Closure(User): string  $suggested
     * @param  Closure(User, string): bool  $taken
     * @param  list<string>  $reserved
     */
    private function collectionUriField(bool $editing, string $fallback, Closure $suggested, Closure $taken, array $reserved = []): TextInput
    {
        $field = TextInput::make('uri')
            ->label(__('URI'))
            ->maxLength(200);

        if ($editing) {
            return $field
                ->disabled()
                ->dehydrated(false);
        }

        return $field
            ->required()
            ->trim()
            ->regex(CollectionService::SLUG_PATTERN)
            ->helperText(__('Lowercase letters, numbers, underscores, and hyphens. Unique for this user.'))
            ->default(function () use ($suggested, $fallback): string {
                $owner = $this->getOwnerRecord();

                return $owner instanceof User ? $suggested($owner) : $fallback;
            })
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($taken, $reserved): void {
                if (! is_string($value)) {
                    $fail(__('The URI must be lowercase and URL-safe.'));

                    return;
                }

                if (in_array($value, $reserved, true)) {
                    $fail(__('This name is reserved.'));

                    return;
                }

                $owner = $this->getOwnerRecord();

                if ($owner instanceof User && $taken($owner, $value)) {
                    $fail(__('That URI is already used.'));
                }
            });
    }

    private function displayNameField(): TextInput
    {
        return TextInput::make('display_name')
            ->label(__('Display name'))
            ->required()
            ->maxLength(255);
    }

    private function descriptionField(): Textarea
    {
        return Textarea::make('description')
            ->label(__('Description'))
            ->rows(3)
            ->maxLength(2000);
    }

    private function owner(): User
    {
        $owner = $this->getOwnerRecord();

        if (! $owner instanceof User) {
            throw new RuntimeException('Collections belong to a user.');
        }

        return $owner;
    }
}
