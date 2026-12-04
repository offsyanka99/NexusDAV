<?php

namespace Tests\Feature;

use App\Exceptions\MailNotSentException;
use App\Filament\Portal\Calendar;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\AddressBooksRelationManager;
use App\Filament\Resources\Users\RelationManagers\CalendarsRelationManager;
use App\Jobs\SendMail;
use App\Models\AddressBook;
use App\Models\CalendarInstance;
use App\Models\User;
use App\Services\Dav\SharingService;
use App\Services\Mail\OutboundMail;
use App\Services\Mail\ShareMail;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\PortalSharing;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 97: a user gets one email when a calendar or an address book is newly
 * shared with them, from the portal or the admin panel.
 */
class ShareMailTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private User $ada;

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

        $this->ada = $this->sharer('ada', 'Ada Lovelace');
        $this->actingAs($this->ada);
    }

    public function test_a_new_portal_share_mails_the_sharee_once(): void
    {
        $bob = $this->sharer('bob', 'Bob');
        $cleo = $this->sharer('cleo', 'Cleo', ['locale' => 'ru']);
        $calendar = $this->calendarId($this->ada);
        $arguments = ['type' => CollectionRef::CALENDAR, 'id' => $calendar];
        DB::table('calendarinstances')->where('principaluri', 'principals/ada')->where('uri', 'default')->update(['displayname' => 'Work']);
        $this->offer(CollectionRef::CALENDAR, $calendar, ['bob', 'cleo']);

        Livewire::test(Calendar::class)
            ->callAction('shareCollection', data: ['users' => [(int) $bob->getKey(), (int) $cleo->getKey()], 'access' => SharingService::READ_WRITE], arguments: $arguments)
            ->assertHasNoActionErrors()
            ->assertNotified('Shared');

        $mails = $this->mails();
        $this->assertCount(2, $mails);
        $this->assertSame(['bob@example.com', 'cleo@example.com'], array_map(fn (SendMail $job): string => $job->message->to, $mails));
        $this->assertSame('A calendar was shared with you', $mails[0]->message->subject);
        $this->assertStringContainsString('Ada Lovelace (ada) shared the calendar "Work" with you, read and write.', $mails[0]->message->text);
        $this->assertSame('Вам открыт доступ к календарю', $mails[1]->message->subject);
        $this->assertStringContainsString('Ada Lovelace (ada) открыл вам доступ к календарю «Work»: чтение и запись.', $mails[1]->message->text);

        // A change of access, a removal, or sharing again with someone who has it sends nothing.
        $sharing = app(PortalSharing::class);
        $sharing->changeAccess($this->ada, CollectionRef::CALENDAR, $calendar, (int) $bob->getKey(), SharingService::READ);
        $sharing->share($this->ada, CollectionRef::CALENDAR, $calendar, [(int) $bob->getKey()], SharingService::READ);
        $sharing->unshare($this->ada, CollectionRef::CALENDAR, $calendar, (int) $cleo->getKey());
        $this->assertCount(2, $this->mails());

        // Shared again after the removal: a new share, a new mail.
        $sharing->share($this->ada, CollectionRef::CALENDAR, $calendar, [(int) $cleo->getKey()], SharingService::READ);
        $this->assertCount(3, $this->mails());
    }

    public function test_a_portal_address_book_share_names_the_access(): void
    {
        $bob = $this->sharer('bob', 'Bob');
        $book = $this->addressBookId($this->ada);
        $this->offer(CollectionRef::ADDRESS_BOOK, $book, ['bob']);

        app(PortalSharing::class)->share($this->ada, CollectionRef::ADDRESS_BOOK, $book, [(int) $bob->getKey()], SharingService::READ);

        $mail = $this->mails()[0] ?? null;
        $this->assertNotNull($mail);
        $this->assertSame('An address book was shared with you', $mail->message->subject);
        $this->assertMatchesRegularExpression('/^Ada Lovelace \(ada\) shared the address book ".+" with you, read only\.\n\nThe address book shows up/', $mail->message->text);
    }

    public function test_a_new_share_from_the_admin_panel_mails_the_sharee(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $bob = $this->sharer('bob', 'Bob');
        $calendar = CalendarInstance::query()->where('principaluri', 'principals/ada')->where('uri', 'default')->firstOrFail();
        $book = AddressBook::query()->where('principaluri', 'principals/ada')->where('uri', 'default')->firstOrFail();

        foreach ([[CalendarsRelationManager::class, $calendar], [AddressBooksRelationManager::class, $book]] as [$manager, $record]) {
            Livewire::test($manager, ['ownerRecord' => $this->ada, 'pageClass' => EditUser::class])
                ->callTableAction('share', $record, data: ['sharee_ids' => [$bob->getKey()], 'share_access' => SharingService::READ])
                ->assertHasNoTableActionErrors()
                ->assertNotified('Shares saved');
        }

        $mails = $this->mails();
        $this->assertCount(2, $mails);
        $this->assertSame(['bob@example.com', 'bob@example.com'], [$mails[0]->message->to, $mails[1]->message->to]);
        $this->assertStringStartsWith('Ada Lovelace (ada) shared the calendar', $mails[0]->message->text);
        $this->assertStringStartsWith('Ada Lovelace (ada) shared the address book', $mails[1]->message->text);

        // Access changes in the panel go through changeAccess and send nothing.
        app(SharingService::class)->changeAccess($calendar, $bob, SharingService::READ_WRITE);
        $this->assertCount(2, $this->mails());
    }

    public function test_with_mail_off_the_share_is_saved_and_the_sharer_is_told(): void
    {
        app(SettingsService::class)->save(['mail' => false]);
        $bob = $this->sharer('bob', 'Bob');
        $calendar = $this->calendarId($this->ada);
        $this->offer(CollectionRef::CALENDAR, $calendar, ['bob']);

        Livewire::test(Calendar::class)
            ->callAction('shareCollection', data: ['users' => [(int) $bob->getKey()], 'access' => SharingService::READ], arguments: ['type' => CollectionRef::CALENDAR, 'id' => $calendar])
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()->success()->title('Shared')->body('No email was sent: outbound email is off.'));

        $this->assertSame(1, CalendarInstance::query()->where('calendarid', $calendar)->where('principaluri', 'principals/bob')->count());
        Bus::assertNotDispatched(SendMail::class);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]));
        $cleo = $this->sharer('cleo', 'Cleo');

        Livewire::test(CalendarsRelationManager::class, ['ownerRecord' => $this->ada, 'pageClass' => EditUser::class])
            ->callTableAction('share', CalendarInstance::query()->where('principaluri', 'principals/ada')->where('uri', 'default')->firstOrFail(), data: ['sharee_ids' => [$cleo->getKey()], 'share_access' => SharingService::READ])
            ->assertNotified(Notification::make()->success()->title('Shares saved')->body('No email was sent: outbound email is off.'));

        $this->assertSame(1, CalendarInstance::query()->where('calendarid', $calendar)->where('principaluri', 'principals/cleo')->count());
        Bus::assertNotDispatched(SendMail::class);
    }

    public function test_a_failed_mail_leaves_the_share_in_place(): void
    {
        $bob = $this->sharer('bob', 'Bob');
        $calendar = $this->calendarId($this->ada);
        $this->offer(CollectionRef::CALENDAR, $calendar, ['bob']);
        app(PortalSharing::class)->share($this->ada, CollectionRef::CALENDAR, $calendar, [(int) $bob->getKey()], SharingService::READ);
        $job = $this->mails()[0];

        $this->app->instance(OutboundMail::class, new class extends OutboundMail
        {
            public function transport(?int $timeout = null): TransportInterface
            {
                return new class implements TransportInterface
                {
                    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
                    {
                        throw new TransportException('Connection refused');
                    }

                    public function __toString(): string
                    {
                        return 'failing://';
                    }
                };
            }
        });

        try {
            $job->handle(app(OutboundMail::class));
            $this->fail('The mail should have failed.');
        } catch (MailNotSentException) {
        }

        $this->assertSame(1, CalendarInstance::query()->where('calendarid', $calendar)->where('principaluri', 'principals/bob')->count());
    }

    public function test_a_disabled_sharee_gets_no_mail_and_the_hourly_cap_holds(): void
    {
        $bob = $this->sharer('bob', 'Bob');
        $calendar = CalendarInstance::query()->where('principaluri', 'principals/ada')->where('uri', 'default')->firstOrFail();
        $mail = app(ShareMail::class);

        $bob->forceFill(['is_active' => false])->save();
        $this->assertFalse($mail->shared($calendar, $bob, SharingService::READ));

        $bob->forceFill(['is_active' => true])->save();

        for ($i = 0; $i < ShareMail::PER_HOUR; $i++) {
            $this->assertTrue($mail->shared($calendar, $bob, SharingService::READ));
        }

        $this->assertFalse($mail->shared($calendar, $bob, SharingService::READ));
        $this->assertCount(ShareMail::PER_HOUR, $this->mails());

        $this->travel(61)->minutes();
        $this->assertTrue($mail->shared($calendar, $bob, SharingService::READ));
    }

    /**
     * @return list<SendMail>
     */
    private function mails(): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === ShareMail::TYPE)->values()->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sharer(string $username, string $name, array $attributes = []): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1', 'display_name' => $name, 'email' => $username.'@example.com', ...$attributes])->save();

        return $user;
    }
}
