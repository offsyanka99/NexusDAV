<?php

namespace App\Filament\Portal;

use App\Models\User;
use App\Portal\PortalPage;
use App\Services\Portal\ContactDuplicates;
use App\Services\Portal\ContactMerge;
use App\Services\Portal\Exceptions\ChangedElsewhere;
use App\Services\Portal\MergeMember;
use App\Services\Portal\PortalErrors;
use App\Services\Portal\PortalLog;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Throwable;

/**
 * Duplicate contacts of the Contacts app (PR 91): groups of contacts that
 * share an email, or a phone number and a name, in the address books the
 * user can read (ContactDuplicates). Merge keeps one card and deletes the
 * copies the user can change (ContactMerge). The groups are found again on
 * each request; a group is known by the index ids of its contacts.
 */
class ContactsDuplicates extends PortalPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'contacts/duplicates';

    protected string $view = 'filament.portal.contacts.duplicates';

    /**
     * @var array<string, list<MergeMember>>
     */
    private array $members = [];

    public function getTitle(): string
    {
        return __('Duplicate contacts');
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading(__('No duplicates found'))
            ->emptyStateDescription(__('Contacts that share an email, or a phone number and a name, are listed here.'))
            ->emptyStateIcon('heroicon-o-users')
            ->columns([
                TextColumn::make('contacts')
                    ->label(__('Contacts'))
                    ->listWithLineBreaks()
                    ->description(fn (array $record): ?string => $record['too_large'] ? __('Too many contacts to merge at once (more than :max).', ['max' => ContactDuplicates::MAX_GROUP]) : null)
                    ->wrap(),
                TextColumn::make('books')
                    ->label(__('Address book'))
                    ->listWithLineBreaks(),
            ])
            ->recordActions([$this->mergeAction()]);
    }

    private function mergeAction(): Action
    {
        return Action::make('merge')
            ->label(__('Merge'))
            ->icon('heroicon-o-arrows-pointing-in')
            ->visible(fn (array $record): bool => ! $record['too_large'] && $record['writable'])
            ->modalHeading(__('Merge contacts'))
            ->modalDescription(__('One contact is kept with the values chosen below; the others are deleted on every device.'))
            ->modalSubmitActionLabel(__('Merge'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(function (array $record): array {
                try {
                    $members = $this->members($record);
                } catch (Throwable $exception) {
                    $this->notifyFailure($exception);

                    return [];
                }

                $merge = app(ContactMerge::class);
                $keeper = $merge->keeper($members);
                $options = $merge->options($members);
                $etags = [];

                foreach ($members as $member) {
                    $etags[$member->key] = $member->item->etag;
                }

                $data = ['keeper' => $keeper?->key, 'etags' => json_encode($etags)];

                if ($keeper !== null) {
                    $data = [...$data, ...$merge->defaults($members, $keeper)];
                }

                foreach (ContactMerge::LISTS as $list) {
                    $data[$list] = array_keys($options[$list]);
                }

                return $data;
            })
            ->schema(fn (array $record): array => $this->mergeSchema($record))
            ->action(function (array $data, array $record): void {
                $user = $this->user();

                try {
                    $members = $this->members($record);
                    $etags = json_decode((string) ($data['etags'] ?? ''), true);
                    $choices = array_intersect_key($data, array_flip([...ContactMerge::FIELDS, ...ContactMerge::LISTS]));
                    $result = app(ContactMerge::class)->merge($user, $members, (string) ($data['keeper'] ?? ''), $choices, is_array($etags) ? $etags : []);
                } catch (Throwable $exception) {
                    $this->refusal($exception);

                    throw new Halt;
                }

                PortalLog::info('Portal contacts merged', ['username' => $user->username]);
                unset($this->members[$record['__key'] ?? '']);
                $this->flushCachedTableRecords();

                if ($result['failed'] > 0) {
                    Notification::make()->warning()
                        ->title(__('Contact merged'))
                        ->body(trans_choice(':count copy changed meanwhile and was not deleted.|:count copies changed meanwhile and were not deleted.', $result['failed'], ['count' => $result['failed']]))
                        ->send();

                    return;
                }

                Notification::make()->success()->title(__('Contact merged'))->send();
            });
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<Component>
     */
    private function mergeSchema(array $record): array
    {
        try {
            $members = $this->members($record);
        } catch (Throwable) {
            return [];
        }

        $options = app(ContactMerge::class)->options($members);
        $writable = array_values(array_filter($members, static fn (MergeMember $member): bool => $member->writable()));
        $readOnly = array_values(array_filter($members, static fn (MergeMember $member): bool => ! $member->writable()));
        $labels = [
            'name' => __('Name'),
            'organization' => __('Organization'),
            'title' => __('Job title'),
            'birthday' => __('Birthday'),
            'note' => __('Note'),
            'photo' => __('Photo'),
            'emails' => __('Emails'),
            'phones' => __('Phones'),
            'addresses' => __('Addresses'),
        ];

        $schema = [
            Radio::make('keeper')
                ->label(__('Keep'))
                ->options(array_combine(
                    array_map(static fn (MergeMember $member): string => $member->key, $writable),
                    array_map(static fn (MergeMember $member): string => $member->label(), $writable),
                ))
                ->required(),
        ];

        if ($readOnly !== []) {
            $schema[] = Placeholder::make('read_only')
                ->hiddenLabel()
                ->content(__('Also in an address book you cannot change: :contacts. That copy is not deleted.', [
                    'contacts' => implode(', ', array_map(static fn (MergeMember $member): string => $member->label(), $readOnly)),
                ]));
        }

        foreach (ContactMerge::FIELDS as $field) {
            if ($options[$field] !== []) {
                $schema[] = Radio::make($field)->label($labels[$field])->options($options[$field])->required();
            }
        }

        foreach (ContactMerge::LISTS as $list) {
            if ($options[$list] !== []) {
                $schema[] = CheckboxList::make($list)->label($labels[$list])->options($options[$list]);
            }
        }

        $schema[] = Hidden::make('etags');

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return ['contactsUrl' => Contacts::getUrl(), 'capped' => app(ContactDuplicates::class)->capped($this->user())];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rows(): array
    {
        $rows = [];

        foreach (app(ContactDuplicates::class)->groups($this->user()) as $group) {
            $key = implode('-', array_column($group, 'id'));
            $tooLarge = count($group) > ContactDuplicates::MAX_GROUP;
            $shown = $tooLarge ? array_slice($group, 0, 5) : $group;
            $contacts = array_map(static fn (array $contact): string => implode(' · ', array_filter([$contact['name'], $contact['email'], $contact['phone']], 'filled')), $shown);
            $books = array_map(static fn (array $contact): string => $contact['book']->isWritable() ? $contact['book']->name : __(':name (read only)', ['name' => $contact['book']->name]), $shown);

            if ($tooLarge) {
                $contacts[] = trans_choice('and :count more|and :count more', count($group) - 5, ['count' => count($group) - 5]);
            }

            $rows[$key] = [
                'ids' => array_column($group, 'id'),
                'contacts' => $contacts,
                'books' => $books,
                'too_large' => $tooLarge,
                'writable' => array_filter($group, static fn (array $contact): bool => $contact['book']->isWritable()) !== [],
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<MergeMember>
     */
    private function members(array $record): array
    {
        $key = (string) ($record['__key'] ?? implode('-', $record['ids']));

        return $this->members[$key] ??= app(ContactMerge::class)->members($this->user(), array_map('intval', $record['ids']));
    }

    private function refusal(Throwable $exception): void
    {
        if (! $exception instanceof ChangedElsewhere) {
            $this->notifyFailure($exception);

            return;
        }

        PortalErrors::notification($exception)
            ->actions([Action::make('reload')->label(__('Reload'))->button()->url(static::getUrl())])
            ->persistent()
            ->send();
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
