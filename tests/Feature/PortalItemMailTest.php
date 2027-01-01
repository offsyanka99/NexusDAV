<?php

namespace Tests\Feature;

use App\Filament\Portal\Contacts;
use App\Filament\Portal\Notes;
use App\Filament\Portal\Tasks;
use App\Jobs\SendMail;
use App\Models\User;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\SharingService;
use App\Services\Mail\ItemMail;
use App\Services\Portal\ContactReader;
use App\Services\Portal\Exceptions\NotSent;
use App\Services\Portal\StoredItem;
use App\Services\SettingsService;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Symfony\Component\Mime\Address;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * A contact, a task or a note sent by email from the portal: the item as
 * stored, attached as a .vcf or .ics file.
 */
class PortalItemMailTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private User $ada;

    private string $token;

    /**
     * @var list<array{message: string, context: array<string, mixed>}>
     */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save([
            'portal' => true,
            'mail' => true,
            'smtp_host' => 'smtp.example.com',
            'mail_from_address' => 'dav@example.com',
        ]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        Bus::fake([SendMail::class]);
        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = ['message' => $event->message, 'context' => $event->context];
        });

        $this->ada = $this->sender('ada', 'Ada Lovelace');
        $this->token = $this->token($this->ada);
        $this->actingAs($this->ada);
    }

    public function test_a_contact_goes_out_as_its_stored_vcard_with_the_message(): void
    {
        $this->putDav('/dav/addressbooks/ada/default/grace.vcf', $this->ada, $this->token, $this->card('grace', 'Grace Hopper'))->assertCreated();
        $key = $this->recordKey('grace.vcf');

        Livewire::test(Contacts::class)
            ->assertSee('Send by email')
            ->callAction(TestAction::make('emailContact')->table($key), data: ['to' => 'friend@example.net', 'message' => "Her card.\r\nCall her."])
            ->assertHasNoActionErrors()
            ->assertNotified('Email sent');

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $message = $mails[0]->message;
        $this->assertSame('friend@example.net', $message->to);
        $this->assertSame('ada@example.com', $message->replyTo);
        $this->assertSame('Ada Lovelace sent you the contact "Grace Hopper"', $message->subject);
        $this->assertSame("Ada Lovelace sent you the contact \"Grace Hopper\".\n\nHer card.\nCall her.\n\nThe contact is attached as a vCard file (.vcf). Open it to add it to your contacts.", $message->text);
        $this->assertSame(BinaryValue::toString(DB::table('cards')->where('uri', 'grace.vcf')->value('carddata')), $message->attachment);
        $this->assertSame('Grace Hopper.vcf', $message->attachmentName);

        $email = $message->toEmail(new Address('dav@example.com'));
        $this->assertCount(1, $email->getAttachments());
        $this->assertSame('Grace Hopper.vcf', $email->getAttachments()[0]->getFilename());
        $this->assertSame('text/vcard', $email->getAttachments()[0]->getContentType());
        $this->assertStringContainsString('FN:Grace Hopper', $email->getAttachments()[0]->getBody());

        $this->assertSame(['username' => 'ada', 'kind' => ItemMail::CONTACT, 'domain' => 'example.net'], $this->logLine('Portal item sent by email'));
        $this->assertStringNotContainsString('friend@', json_encode($this->logged, JSON_THROW_ON_ERROR));
    }

    public function test_tasks_and_notes_go_out_as_ics_also_from_a_shared_calendar_in_the_senders_language(): void
    {
        $this->putDav('/dav/calendars/ada/default/t.ics', $this->ada, $this->token, $this->task('t', 'Pay / rent'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/n.ics', $this->ada, $this->token, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//NexusDAV//test//EN\r\nBEGIN:VJOURNAL\r\nUID:n\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Minutes\r\nDESCRIPTION:Agreed\r\nEND:VJOURNAL\r\nEND:VCALENDAR\r\n")->assertCreated();

        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('emailTask')->table($this->recordKey('t.ics')), data: ['to' => 'team@example.org'])
            ->assertHasNoActionErrors();
        Livewire::test(Notes::class)
            ->callAction(TestAction::make('emailNote')->table($this->recordKey('n.ics')), data: ['to' => 'team@example.org', 'message' => ''])
            ->assertHasNoActionErrors();

        [$task, $note] = array_map(static fn (SendMail $job) => $job->message, $this->mails());
        $this->assertSame('Ada Lovelace sent you the task "Pay / rent"', $task->subject);
        $this->assertSame('Pay rent.ics', $task->attachmentName);
        $this->assertSame('text/calendar', $task->attachmentType);
        $this->assertStringContainsString("BEGIN:VTODO\r\nUID:t\r\n", (string) $task->attachment);
        $this->assertSame("Ada Lovelace sent you the note \"Minutes\".\n\nThe note is attached as an iCalendar file (.ics).", $note->text);
        $this->assertSame('Minutes.ics', $note->attachmentName);

        // A read-only sharee can send what they can read, in their language.
        $cleo = $this->sender('cleo', 'Клео', ['locale' => 'ru']);
        $this->shareCalendar($this->ada, $cleo, SharingService::READ);
        $this->flushSession();
        $this->actingAs($cleo);

        Livewire::test(Tasks::class)
            ->callAction(TestAction::make('emailTask')->table($this->recordKey('t.ics')), data: ['to' => 'team@example.org'])
            ->assertHasNoActionErrors();

        $mails = $this->mails();
        $this->assertCount(3, $mails);
        $this->assertSame('Клео делится с вами задачей «Pay / rent»', $mails[2]->message->subject);
        $this->assertSame('cleo@example.com', $mails[2]->message->replyTo);
    }

    public function test_the_action_is_hidden_while_mail_is_off_and_needs_a_valid_address(): void
    {
        $this->putDav('/dav/addressbooks/ada/default/grace.vcf', $this->ada, $this->token, $this->card('grace', 'Grace Hopper'))->assertCreated();
        $key = $this->recordKey('grace.vcf');

        Livewire::test(Contacts::class)
            ->callAction(TestAction::make('emailContact')->table($key), data: ['to' => 'not-an-address'])
            ->assertHasActionErrors(['to' => 'email']);

        app(SettingsService::class)->save(['mail' => false]);

        Livewire::test(Contacts::class)
            ->assertActionHidden(TestAction::make('emailContact')->table($key))
            ->assertDontSee('Send by email');

        $this->assertSame([], $this->mails());
    }

    public function test_the_service_refuses_a_bad_address_a_large_item_and_more_than_the_hourly_limit(): void
    {
        $this->putDav('/dav/addressbooks/ada/default/x.vcf', $this->ada, $this->token, $this->card('x', 'X'))->assertCreated();
        $mail = app(ItemMail::class);
        $item = app(ContactReader::class)->get($this->ada, $this->addressBookId($this->ada), 'x.vcf');

        $this->assertSame('Enter a valid email address.', $this->refusal(fn () => $mail->send($this->ada, ItemMail::CONTACT, $item, 'X', "friend@example.net\r\nBcc: all@example.org")));

        $large = new StoredItem($item->collection, 'x.vcf', '"e"', str_repeat('A', ItemMail::MAX_BYTES + 1));
        $this->assertSame('The item is larger than 10 MB, too large to send by email.', $this->refusal(fn () => $mail->send($this->ada, ItemMail::CONTACT, $large, 'X', 'friend@example.net')));

        for ($i = 0; $i < ItemMail::PER_HOUR; $i++) {
            $mail->send($this->ada, ItemMail::CONTACT, $item, 'X', 'friend@example.net');
        }

        $this->assertSame('You can send at most 20 items by email an hour. Try again later.', $this->refusal(fn () => $mail->send($this->ada, ItemMail::CONTACT, $item, 'X', 'friend@example.net')));
        $this->assertCount(ItemMail::PER_HOUR, $this->mails());
        $this->assertSame(['type' => ItemMail::TYPE, 'username' => 'ada', 'over' => 1], $this->logLine('Mail not sent: hourly limit of items sent by email'));

        // Another user has their own hour.
        $mail->send($this->sender('bob', 'Bob'), ItemMail::CONTACT, $item, 'X', 'friend@example.net');
        $this->assertCount(ItemMail::PER_HOUR + 1, $this->mails());

        app(SettingsService::class)->save(['mail' => false]);
        $this->assertSame('Email is off on this server.', $this->refusal(fn () => $mail->send($this->ada, ItemMail::CONTACT, $item, 'X', 'friend@example.net')));
    }

    public function test_another_users_contact_cannot_be_sent(): void
    {
        $this->putDav('/dav/addressbooks/ada/default/grace.vcf', $this->ada, $this->token, $this->card('grace', 'Grace Hopper'))->assertCreated();
        $key = $this->recordKey('grace.vcf');
        $this->flushSession();
        $this->actingAs($this->sender('bob', 'Bob'));

        // Bob's list has no such row, so the action cannot even be opened.
        try {
            Livewire::test(Contacts::class)
                ->callAction(TestAction::make('emailContact')->table($key), data: ['to' => 'friend@example.net']);
            $this->fail('The action ran for another user\'s contact.');
        } catch (ActionNotResolvableException $exception) {
            $this->assertSame('Record ['.$key.'] no longer exists.', $exception->getMessage());
        }

        $this->assertSame([], $this->mails());
    }

    /**
     * @return list<SendMail>
     */
    private function mails(): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === ItemMail::TYPE)->values()->all();
    }

    private function refusal(callable $send): string
    {
        try {
            $send();
        } catch (NotSent $exception) {
            return $exception->getMessage();
        }

        $this->fail('The mail was not refused.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function logLine(string $message): ?array
    {
        foreach ($this->logged as $line) {
            if ($line['message'] === $message) {
                return $line['context'];
            }
        }

        return null;
    }

    private function recordKey(string $uri): string
    {
        return (string) DB::table('item_index')->where('uri', $uri)->value('id');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sender(string $username, string $name, array $attributes = []): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1', 'display_name' => $name, ...$attributes])->save();

        return $user;
    }
}
