<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Models\ItemIndex;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\ContactFields;
use App\Services\Portal\ContactReader;
use App\Services\Portal\ContactStore;
use App\Services\Portal\ItemEditor;
use App\Services\Portal\PortalCollections;
use App\Services\Portal\StoredItem;

/**
 * The contact tools of the agent endpoint, through the portal's services.
 * Emails, phones and addresses are replaced as a list when given; an entry
 * with a stored value keeps its type and the parts the tools do not show.
 */
final class ContactTools
{
    public function __construct(
        private PortalCollections $collections,
        private ContactReader $reader,
        private ContactStore $store,
        private Targets $targets,
    ) {}

    /**
     * @return list<AgentTool>
     */
    public function tools(): array
    {
        $scope = AppPassword::SCOPE_CONTACTS;
        $book = ['type' => 'integer', 'description' => 'The address book id from list_address_books.'];
        $uri = ['type' => 'string', 'description' => 'The contact uri from search_contacts.'];
        $entries = static fn (string $what, array $types): array => [
            'type' => 'array',
            'description' => 'The whole list of '.$what.'; replaces the stored one.',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'value' => ['type' => 'string'],
                    'type' => ['type' => 'string', 'enum' => $types],
                ],
                'required' => ['value'],
            ],
        ];
        $fields = [
            'display_name' => ['type' => 'string', 'description' => 'Default: the given and family name.'],
            'given_name' => ['type' => 'string'],
            'family_name' => ['type' => 'string'],
            'organization' => ['type' => 'string'],
            'job_title' => ['type' => 'string'],
            'emails' => $entries('email addresses', ContactFields::EMAIL_TYPES),
            'phones' => $entries('phone numbers', ContactFields::PHONE_TYPES),
            'addresses' => [
                'type' => 'array',
                'description' => 'The whole list of postal addresses; replaces the stored one.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ContactFields::ADDRESS_TYPES],
                        'street' => ['type' => 'string'],
                        'city' => ['type' => 'string'],
                        'region' => ['type' => 'string'],
                        'postal_code' => ['type' => 'string'],
                        'country' => ['type' => 'string'],
                    ],
                ],
            ],
            'birthday' => ['type' => 'string', 'description' => 'A date, 1990-04-21. An empty string removes it.'],
            'note' => ['type' => 'string'],
        ];

        return [
            new AgentTool(
                'list_address_books',
                'List address books',
                "The user's address books: id, name and whether they can be changed.",
                $scope,
                false,
                [],
                [],
                fn (AgentSession $session, Args $args): array => ['address_books' => array_map(
                    static fn (CollectionRef $ref): array => AgentOutput::collection($ref),
                    $this->collections->addressBooks($session->user),
                )],
            ),
            new AgentTool(
                'search_contacts',
                'Search contacts',
                'Contacts whose name, organization, email, phone or address contains every word of the query, by name. Without a query, all contacts by name.',
                $scope,
                false,
                [
                    'query' => ['type' => 'string'],
                    'address_book_id' => $book,
                    'limit' => ['type' => 'integer', 'description' => 'At most this many (1-200, default 50).'],
                    'offset' => ['type' => 'integer', 'description' => 'Skip this many, for the next page.'],
                ],
                [],
                fn (AgentSession $session, Args $args): array => $this->search($session, $args),
            ),
            new AgentTool(
                'get_contact',
                'Get a contact',
                'One contact with all its details.',
                $scope,
                false,
                ['address_book_id' => $book, 'uri' => $uri],
                ['address_book_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->describe($this->item($session, $args)),
            ),
            new AgentTool(
                'create_contact',
                'Create a contact',
                'Creates a contact. It needs a name, an organization or an email. Without address_book_id it goes to the first address book the user can change.',
                $scope,
                true,
                ['address_book_id' => $book, ...$fields],
                [],
                fn (AgentSession $session, Args $args): array => $this->create($session, $args),
            ),
            new AgentTool(
                'update_contact',
                'Change a contact',
                'Changes the given fields of a contact; the others stay.',
                $scope,
                true,
                ['address_book_id' => $book, 'uri' => $uri, ...$fields],
                ['address_book_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->update($session, $args),
            ),
            new AgentTool(
                'delete_contact',
                'Delete a contact',
                'Deletes a contact. It goes to the Trash of its owner.',
                $scope,
                true,
                ['address_book_id' => $book, 'uri' => $uri],
                ['address_book_id', 'uri'],
                fn (AgentSession $session, Args $args): array => $this->delete($session, $args),
                destructive: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function search(AgentSession $session, Args $args): array
    {
        $bookId = $args->int('address_book_id');
        $limit = (int) $args->int('limit', 50, 1, 200);
        $offset = (int) $args->int('offset', 0, 0, 1_000_000);
        $query = trim((string) $args->string('query', 200));
        $books = [];

        foreach ($this->collections->addressBooks($session->user) as $ref) {
            if ($bookId === null || $ref->id === $bookId) {
                $books[$ref->id] = $ref;
            }
        }

        if ($books === []) {
            return ['contacts' => [], 'total' => 0];
        }

        $rows = ItemIndex::query()->inCollections(array_values($books))->ofKind(ItemIndex::CONTACT);

        if ($query !== '') {
            $rows->search($query);
        }

        $total = (clone $rows)->count();
        $contacts = [];

        foreach ($rows->orderByRaw('CASE WHEN sort_name IS NULL THEN 1 ELSE 0 END')->orderBy('sort_name')->orderBy('id')->skip($offset)->take($limit)->get() as $row) {
            $contacts[] = [
                'address_book_id' => (int) $row->addressbook_id,
                'uri' => (string) $row->uri,
                'name' => (string) $row->title,
                'organization' => $row->organization,
                'email' => $row->email,
                'phone' => $row->phone,
            ];
        }

        return ['contacts' => $contacts, 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    private function create(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $ref = $this->targets->addressBook($user, $args->int('address_book_id'));
        $data = $this->values($args, [
            'display' => '', 'given' => '', 'family' => '', 'organization' => '', 'title' => '',
            'emails' => [], 'phones' => [], 'addresses' => [], 'birthday' => null, 'note' => '',
        ]);
        $result = $this->store->createFromForm($user, $ref->id, ContactFields::create($data));

        return $this->describe($this->reader->get($user, $ref->id, $result->uri));
    }

    /**
     * @return array<string, mixed>
     */
    private function update(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        $item = $this->item($session, $args);
        $card = $item->card();
        $stored = ContactFields::read($card);

        // Without a new display name, one made from the old names follows the new ones.
        if (! $args->has('display_name') && ($args->has('given_name') || $args->has('family_name')) && $stored['display'] === trim($stored['given'].' '.$stored['family'])) {
            $stored['display'] = '';
        }

        $editor = ItemEditor::forCard($card);
        ContactFields::apply($editor, $this->values($args, $stored));
        $editor->touch();
        $this->store->update($user, $item->collection->id, $item->uri, $editor->serialize(), $item->etag);

        return $this->describe($this->reader->get($user, $item->collection->id, $item->uri));
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(AgentSession $session, Args $args): array
    {
        $item = $this->item($session, $args);
        $this->store->delete($session->user, $item->collection->id, $item->uri, $item->etag);

        return ['deleted' => true];
    }

    /**
     * The form's values with the arguments given. A given email or phone
     * that is already stored keeps its type and position unless a type is
     * given.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(Args $args, array $data): array
    {
        foreach (['display_name' => 'display', 'given_name' => 'given', 'family_name' => 'family', 'organization' => 'organization', 'job_title' => 'title'] as $name => $field) {
            if ($args->has($name)) {
                $data[$field] = (string) $args->string($name, 255);
            }
        }

        if ($args->has('note')) {
            $data['note'] = (string) $args->string('note', 20000);
        }

        if ($args->has('birthday')) {
            $data['birthday'] = $args->date('birthday')?->format('Y-m-d');
        }

        foreach (['emails' => 'home', 'phones' => 'cell'] as $name => $default) {
            $given = $args->objects($name);

            if ($given === null) {
                continue;
            }

            /** @var list<array{value: string, type: string, index: int}> $stored */
            $stored = $data[$name];
            $list = [];

            foreach ($given as $entry) {
                $value = is_string($entry['value'] ?? null) ? trim($entry['value']) : '';

                if (mb_strlen($value) > 255) {
                    throw new ToolError('An entry of '.$name.' is too long.');
                }

                $match = null;

                foreach ($stored as $old) {
                    if (mb_strtolower($old['value']) === mb_strtolower($value)) {
                        $match = $old;

                        break;
                    }
                }

                $type = is_string($entry['type'] ?? null) ? strtolower($entry['type']) : ($match['type'] ?? $default);
                $list[] = ['value' => $value, 'type' => $type, 'index' => $match['index'] ?? null];
            }

            $data[$name] = $list;
        }

        $addresses = $args->objects('addresses', 20);

        if ($addresses !== null) {
            $data['addresses'] = array_map(static function (array $entry): array {
                $address = ['type' => is_string($entry['type'] ?? null) ? strtolower($entry['type']) : 'home'];

                foreach (['street', 'city', 'region', 'postal_code', 'country'] as $part) {
                    $value = is_string($entry[$part] ?? null) ? $entry[$part] : '';

                    if (mb_strlen($value) > 255) {
                        throw new ToolError('An entry of addresses is too long.');
                    }

                    $address[$part] = $value;
                }

                return $address;
            }, $addresses);
        }

        return $data;
    }

    private function item(AgentSession $session, Args $args): StoredItem
    {
        return $this->reader->get($session->user, $args->requiredInt('address_book_id'), $args->requiredString('uri'));
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(StoredItem $item): array
    {
        $values = ContactFields::read($item->card());
        $strip = static fn (array $entries): array => array_map(static fn (array $entry): array => array_diff_key($entry, ['index' => true]), $entries);

        return [
            'address_book_id' => $item->collection->id,
            'uri' => $item->uri,
            'display_name' => $values['display'],
            'given_name' => $values['given'],
            'family_name' => $values['family'],
            'organization' => $values['organization'],
            'job_title' => $values['title'],
            'emails' => $strip($values['emails']),
            'phones' => $strip($values['phones']),
            'addresses' => $strip($values['addresses']),
            'birthday' => $values['birthday'] ?? $values['birthday_text'],
            'note' => $values['note'],
            'writable' => $item->collection->isWritable(),
        ];
    }
}
