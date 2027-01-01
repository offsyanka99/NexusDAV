<?php

namespace Tests\Feature;

use App\Models\AppPassword;
use App\Models\DiagnosticEvent;
use App\Models\User;
use App\Services\AppPasswordService;
use App\Services\Dav\BinaryValue;
use App\Services\Dav\CollectionService;
use App\Services\Dav\DavAuthBackend;
use App\Services\Dav\FileStorage;
use App\Services\Dav\SharingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * The AI agent endpoint (/mcp): sign-in with an agent token only, the
 * Model Context Protocol messages, and the tools on the user's own data.
 */
class AgentMcpTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $base = sys_get_temp_dir().'/nexusdav-agent-'.bin2hex(random_bytes(6));
        mkdir($base);
        $this->root = $base.'/files';

        config([
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.files' => true,
            'nexusdav.features.ai_agents' => true,
            'nexusdav.features.push' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        $this->fakeDelivery();
        $this->ada = $this->user('ada');
        $this->ada->forceFill(['timezone' => 'Europe/Berlin'])->save();
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree(dirname($this->root));

        parent::tearDown();
    }

    public function test_the_endpoint_answers_404_while_the_setting_is_off(): void
    {
        $token = $this->agentToken($this->ada);
        config(['nexusdav.features.ai_agents' => false]);

        $this->mcp($token, $this->request('ping'))->assertStatus(404);
        $this->call('GET', '/mcp')->assertStatus(404);
    }

    public function test_only_an_agent_token_sent_as_a_bearer_token_signs_in(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        $agent = $this->agentToken($this->ada);
        $dav = $this->token($this->ada);
        $revoked = app(AppPasswordService::class)->issue($this->ada, 'old', null, AppPassword::SCOPES, false, AppPassword::KIND_AGENT);
        app(AppPasswordService::class)->revoke($revoked['app_password']);

        $missing = $this->mcp(null, $this->request('ping'));
        $missing->assertStatus(401);
        $this->assertSame('Bearer realm="NexusDAV"', $missing->headers->get('WWW-Authenticate'));
        $this->assertSame(-32600, $missing->json('error.code'));

        $basic = $this->call('POST', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode('ada:'.$agent), 'CONTENT_TYPE' => 'application/json'], (string) json_encode($this->request('ping')));
        $basic->assertStatus(401);

        $this->mcp($dav, $this->request('ping'))->assertStatus(401);
        $this->assertTrue(DiagnosticEvent::query()->where('source', DiagnosticEvent::SOURCE_AGENT)->where('reason', 'dav password used')->where('username', 'ada')->exists());

        $this->mcp('nope.nope', $this->request('ping'))->assertStatus(401);
        $this->mcp($revoked['token'], $this->request('ping'))->assertStatus(401);
        $this->assertTrue(DiagnosticEvent::query()->where('source', DiagnosticEvent::SOURCE_AGENT)->where('reason', 'revoked')->exists());

        $ok = $this->mcp($agent, $this->request('ping'));
        $ok->assertOk();
        $this->assertSame(['jsonrpc' => '2.0', 'id' => 1, 'result' => []], $ok->json());
        $this->assertFalse($ok->headers->has('Set-Cookie'));
        $this->assertNotNull(AppPassword::query()->where('kind', AppPassword::KIND_AGENT)->where('name', 'assistant')->value('last_used_at'));

        // The agent token does not open DAV.
        $this->dav('PROPFIND', '/dav/', 'ada', $agent, ['Depth' => '0'])->assertStatus(401);
        $this->assertSame(DavAuthBackend::AGENT_TOKEN, app(DavAuthBackend::class)->failureReason());

        $encoded = implode("\n", $logged);
        $this->assertStringNotContainsString($agent, $encoded);
        $this->assertStringNotContainsString(explode('.', $agent, 2)[1], $encoded);
    }

    public function test_other_methods_and_foreign_origins_are_refused(): void
    {
        $token = $this->agentToken($this->ada);

        $get = $this->call('GET', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        $get->assertStatus(405);
        $this->assertSame('POST', $get->headers->get('Allow'));
        $this->call('DELETE', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token])->assertStatus(405);

        $this->mcp($token, $this->request('ping'), ['Origin' => 'https://evil.example.com'])->assertStatus(403);
        $this->mcp($token, $this->request('ping'), ['Origin' => 'http://dav.example.org'])->assertStatus(403);
        $this->mcp($token, $this->request('ping'), ['Origin' => 'https://dav.example.org'])->assertOk();
    }

    public function test_failed_sign_ins_are_throttled_with_retry_after(): void
    {
        $publicId = explode('.', $this->agentToken($this->ada), 2)[0];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->mcp($publicId.'.wrong-secret', $this->request('ping'))->assertStatus(401);
        }

        $throttled = $this->mcp($publicId.'.wrong-secret', $this->request('ping'));
        $throttled->assertStatus(429);
        $this->assertGreaterThan(0, (int) $throttled->headers->get('Retry-After'));
    }

    public function test_initialize_negotiates_the_version_and_protocol_errors_are_json_rpc(): void
    {
        $token = $this->agentToken($this->ada);

        $init = $this->mcp($token, $this->request('initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1']]));
        $init->assertOk();
        $this->assertSame('2025-03-26', $init->json('result.protocolVersion'));
        $this->assertSame('NexusDAV', $init->json('result.serverInfo.name'));
        $this->assertFalse($init->json('result.capabilities.tools.listChanged'));

        $newer = $this->mcp($token, $this->request('initialize', ['protocolVersion' => '2099-01-01']));
        $this->assertSame('2025-06-18', $newer->json('result.protocolVersion'));

        // A notification has no answer.
        $this->mcp($token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

        $this->assertSame(-32700, $this->mcp($token, '{not json')->json('error.code'));
        $this->assertSame(-32600, $this->mcp($token, [$this->request('ping')])->json('error.code'));
        $this->assertSame(-32600, $this->mcp($token, ['id' => 1, 'method' => 'ping'])->json('error.code'));
        $this->assertSame(-32601, $this->mcp($token, $this->request('resources/list'))->json('error.code'));
        $this->assertSame(-32602, $this->mcp($token, $this->request('tools/call', ['name' => 'no_such_tool']))->json('error.code'));
        $this->assertSame(-32602, $this->mcp($token, $this->request('tools/call', ['name' => 'list_calendars', 'arguments' => [1, 2]]))->json('error.code'));
        $this->mcp($token, $this->request('ping'), ['MCP-Protocol-Version' => '1999-01-01'])->assertStatus(400);
        $this->mcp($token, $this->request('ping'), ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();

        $unknown = $this->tool('list_calendars', $token, ['colour' => 'red']);
        $this->assertTrue($unknown['isError']);
        $this->assertSame('Unknown argument: colour.', $unknown['structuredContent']['error']);
    }

    public function test_the_tools_follow_the_scopes_the_access_and_the_switches(): void
    {
        $all = $this->toolNames($this->agentToken($this->ada));
        $this->assertContains('create_event', $all);
        $this->assertContains('update_task', $all);
        $this->assertContains('delete_note', $all);
        $this->assertContains('search_contacts', $all);
        $this->assertContains('write_file', $all);

        $readOnly = $this->toolNames($this->agentToken($this->ada, AppPassword::SCOPES, true));
        $this->assertContains('list_events', $readOnly);
        $this->assertContains('read_file', $readOnly);
        $this->assertNotContains('create_event', $readOnly);
        $this->assertNotContains('delete_file', $readOnly);
        $this->assertNotContains('update_contact', $readOnly);

        $contactsOnly = $this->toolNames($this->agentToken($this->ada, [AppPassword::SCOPE_CONTACTS]));
        $this->assertContains('get_contact', $contactsOnly);
        $this->assertNotContains('list_calendars', $contactsOnly);
        $this->assertNotContains('list_files', $contactsOnly);

        config(['nexusdav.features.tasks' => false, 'nexusdav.features.files' => false]);
        $switched = $this->toolNames($this->agentToken($this->ada));
        $this->assertContains('list_events', $switched);
        $this->assertContains('list_notes', $switched);
        $this->assertNotContains('list_tasks', $switched);
        $this->assertNotContains('list_files', $switched);

        // A tool outside the token is unknown, even by name.
        $readToken = $this->agentToken($this->ada, AppPassword::SCOPES, true);
        $this->assertSame(-32602, $this->mcp($readToken, $this->request('tools/call', ['name' => 'create_event', 'arguments' => ['title' => 'x', 'start' => '2027-01-15']]))->json('error.code'));
    }

    public function test_events_are_created_listed_changed_and_deleted_in_the_users_time_zone(): void
    {
        $token = $this->agentToken($this->ada);
        $calendars = $this->ok('list_calendars', $token);
        $this->assertSame('Europe/Berlin', $calendars['timezone']);
        $calendarId = $calendars['calendars'][0]['id'];
        $this->assertSame($this->calendarId($this->ada), $calendarId);

        $created = $this->ok('create_event', $token, ['title' => 'Dentist', 'start' => '2027-01-15T09:30', 'location' => 'Main St']);
        $this->assertSame($calendarId, $created['calendar_id']);
        $this->assertSame('2027-01-15T09:30:00+01:00', $created['start']);
        $this->assertSame('2027-01-15T10:30:00+01:00', $created['end']);
        $this->assertFalse($created['all_day']);
        $this->assertSame('Main St', $created['location']);
        $this->assertIndexed(true, $calendarId, $created['uri'], ['title' => 'Dentist']);

        $stored = BinaryValue::toString(DB::table('calendarobjects')->where('calendarid', $calendarId)->where('uri', $created['uri'])->value('calendardata'));
        $this->assertStringContainsString('DTSTART;TZID=Europe/Berlin:20270115T093000', $stored);

        $listed = $this->ok('list_events', $token, ['start' => '2027-01-15', 'end' => '2027-01-16']);
        $this->assertSame(['Dentist'], array_column($listed['events'], 'title'));
        $this->assertFalse($listed['truncated']);

        $found = $this->ok('search_events', $token, ['query' => 'dent']);
        $this->assertSame($created['uri'], $found['events'][0]['uri']);
        $this->assertSame('2027-01-15T09:30:00+01:00', $found['events'][0]['start']);

        // A new start keeps the length; an explicit zone is kept.
        $moved = $this->ok('update_event', $token, ['calendar_id' => $calendarId, 'uri' => $created['uri'], 'start' => '2027-01-16T08:00', 'timezone' => 'America/New_York']);
        $this->assertSame('Dentist', $moved['title']);
        $this->assertSame('Main St', $moved['location']);
        $this->assertSame('2027-01-16T14:00:00+01:00', $moved['start']);
        $this->assertSame('2027-01-16T15:00:00+01:00', $moved['end']);
        $this->assertSame('America/New_York', $moved['timezone']);

        $allDay = $this->ok('create_event', $token, ['title' => 'Trip', 'start' => '2027-02-01', 'end' => '2027-02-03']);
        $this->assertTrue($allDay['all_day']);
        $this->assertSame('2027-02-01', $allDay['start']);
        $this->assertSame('2027-02-03', $allDay['end']);

        $renamed = $this->ok('update_event', $token, ['calendar_id' => $calendarId, 'uri' => $allDay['uri'], 'title' => 'Holiday', 'start' => '2027-02-10']);
        $this->assertSame('2027-02-10', $renamed['start']);
        $this->assertSame('2027-02-12', $renamed['end']);

        $this->assertSame('A timed event needs a start with a time, such as 2027-01-15T09:30.', $this->fails('create_event', $token, ['title' => 'x', 'start' => '2027-01-15', 'all_day' => false]));
        $this->assertSame('The range can be at most 366 days.', $this->fails('list_events', $token, ['start' => '2027-01-01', 'end' => '2029-01-01']));
        $this->assertSame('The argument timezone must be an IANA time zone, such as Europe/Berlin.', $this->fails('create_event', $token, ['title' => 'x', 'start' => '2027-01-15T10:00', 'timezone' => 'Mars/Olympus']));

        $subscription = $this->subscribe('/dav/calendars/ada/default/', 'ada', $this->token($this->ada));
        Queue::fake();
        DB::table('push_outbox')->delete();
        $this->assertSame(['deleted' => true], $this->ok('delete_event', $token, ['calendar_id' => $calendarId, 'uri' => $created['uri']]));
        $this->assertSame('Not found.', $this->fails('get_event', $token, ['calendar_id' => $calendarId, 'uri' => $created['uri']]));
        $this->assertPushQueued($subscription->topic);
    }

    public function test_tasks_and_notes_are_kept_in_a_calendar_that_takes_them(): void
    {
        app(CollectionService::class)->createCalendar($this->ada, 'work', 'Work', null, '#3366ff', true, true);
        $listId = $this->calendarId($this->ada, 'work');
        $token = $this->agentToken($this->ada);

        $parent = $this->ok('create_task', $token, ['list_id' => $listId, 'title' => 'Move', 'due' => '2027-03-01']);
        $this->assertSame('2027-03-01', $parent['due']);
        $this->assertFalse($parent['completed']);
        $child = $this->ok('create_task', $token, ['list_id' => $listId, 'title' => 'Pack', 'due' => '2027-02-27T18:00', 'parent_uri' => $parent['uri']]);
        $this->assertSame('2027-02-27T18:00:00+01:00', $child['due']);
        $this->assertSame($parent['uid'], $child['parent_uid']);

        $listed = $this->ok('list_tasks', $token, ['list_id' => $listId]);
        $this->assertSame(['Move', 'Pack'], array_column($listed['tasks'], 'title'));
        $this->assertSame([0, 1], array_column($listed['tasks'], 'depth'));

        $done = $this->ok('update_task', $token, ['list_id' => $listId, 'uri' => $child['uri'], 'completed' => true, 'due' => '']);
        $this->assertTrue($done['completed']);
        $this->assertNull($done['due']);
        $this->assertSame(['Move'], array_column($this->ok('list_tasks', $token, ['list_id' => $listId])['tasks'], 'title'));

        $deleted = $this->ok('delete_task', $token, ['list_id' => $listId, 'uri' => $parent['uri']]);
        $this->assertSame(['deleted' => true, 'subtasks_deleted' => 1], $deleted);
        $this->assertSame([], $this->ok('list_tasks', $token, ['list_id' => $listId, 'include_completed' => true])['tasks']);

        $note = $this->ok('create_note', $token, ['list_id' => $listId, 'title' => 'Ideas', 'text' => "One\nTwo", 'date' => '2027-01-02']);
        $this->assertSame($listId, $note['list_id']);
        $this->assertSame("One\nTwo", $note['text']);
        $this->assertSame('2027-01-02', $note['date']);

        $changed = $this->ok('update_note', $token, ['list_id' => $listId, 'uri' => $note['uri'], 'date' => '']);
        $this->assertSame('Ideas', $changed['title']);
        $this->assertNull($changed['date']);
        $this->assertSame(['Ideas'], array_column($this->ok('list_notes', $token, ['search' => 'idea'])['notes'], 'title'));

        $this->ok('delete_note', $token, ['list_id' => $listId, 'uri' => $note['uri']]);
        $this->assertSame([], $this->ok('list_notes', $token)['notes']);
    }

    public function test_contacts_are_searched_created_changed_and_deleted(): void
    {
        $token = $this->agentToken($this->ada, [AppPassword::SCOPE_CONTACTS]);
        $bookId = $this->ok('list_address_books', $token)['address_books'][0]['id'];

        $created = $this->ok('create_contact', $token, [
            'given_name' => 'Grace',
            'family_name' => 'Hopper',
            'emails' => [['value' => 'grace@example.com', 'type' => 'work'], 'g@example.org'],
            'phones' => ['+1 555 0100'],
            'birthday' => '1906-12-09',
        ]);
        $this->assertSame('Grace Hopper', $created['display_name']);
        $this->assertSame([['value' => 'grace@example.com', 'type' => 'work'], ['value' => 'g@example.org', 'type' => 'home']], $created['emails']);
        $this->assertSame('1906-12-09', $created['birthday']);

        $found = $this->ok('search_contacts', $token, ['query' => 'hopper']);
        $this->assertSame(1, $found['total']);
        $this->assertSame($created['uri'], $found['contacts'][0]['uri']);

        // A kept email keeps its type; a new family name renames the contact.
        $changed = $this->ok('update_contact', $token, ['address_book_id' => $bookId, 'uri' => $created['uri'], 'family_name' => 'Murray', 'emails' => ['GRACE@example.com']]);
        $this->assertSame('Grace Murray', $changed['display_name']);
        $this->assertSame([['value' => 'GRACE@example.com', 'type' => 'work']], $changed['emails']);
        $this->assertSame([['value' => '+1 555 0100', 'type' => 'cell']], $changed['phones']);

        $this->ok('delete_contact', $token, ['address_book_id' => $bookId, 'uri' => $created['uri']]);
        $this->assertSame(0, $this->ok('search_contacts', $token)['total']);
    }

    public function test_files_are_written_read_moved_and_deleted(): void
    {
        $token = $this->agentToken($this->ada, [AppPassword::SCOPE_FILES]);

        $this->ok('create_folder', $token, ['path' => 'Docs']);
        $written = $this->ok('write_file', $token, ['path' => 'Docs/todo.txt', 'content' => 'milk']);
        $this->assertSame('Docs/todo.txt', $written['path']);
        $this->assertSame(4, $written['size']);
        $this->assertSame('A file or folder with this name already exists.', $this->fails('write_file', $token, ['path' => '/Docs/todo.txt', 'content' => 'eggs']));
        $this->ok('write_file', $token, ['path' => 'Docs/todo.txt', 'content' => 'eggs', 'overwrite' => true]);

        $read = $this->ok('read_file', $token, ['path' => 'Docs/todo.txt']);
        $this->assertSame(['text', 'eggs'], [$read['encoding'], $read['content']]);

        $this->ok('write_file', $token, ['path' => 'bin.dat', 'content' => base64_encode("\x00\xff"), 'encoding' => 'base64']);
        $binary = $this->ok('read_file', $token, ['path' => 'bin.dat']);
        $this->assertSame(['base64', base64_encode("\x00\xff")], [$binary['encoding'], $binary['content']]);

        $this->assertSame(['Docs', 'bin.dat'], array_column($this->ok('list_files', $token)['entries'], 'name'));
        $this->ok('move_file', $token, ['path' => 'bin.dat', 'folder' => 'Docs']);
        $this->ok('rename_file', $token, ['path' => 'Docs/bin.dat', 'name' => 'data.bin']);
        $this->assertSame(['data.bin', 'todo.txt'], array_column($this->ok('list_files', $token, ['path' => 'Docs'])['entries'], 'name'));
        $this->assertSame(['todo.txt'], array_column($this->ok('search_files', $token, ['query' => 'todo'])['entries'], 'name'));

        $this->ok('delete_file', $token, ['path' => 'Docs/todo.txt']);
        $this->assertSame('Not found.', $this->fails('read_file', $token, ['path' => 'Docs/todo.txt']));
        $this->assertSame('Not found.', $this->fails('list_files', $token, ['path' => '../outside']));
    }

    public function test_another_users_data_stays_hidden_and_a_read_only_share_refuses_changes(): void
    {
        $bob = $this->user('bob');
        $token = $this->agentToken($this->ada);
        $bobCalendar = $this->calendarId($bob);
        $this->putDav('/dav/calendars/bob/default/secret.ics', $bob, $this->token($bob), $this->event('secret', 'Bob Secret'))->assertStatus(201);

        $this->assertSame('Not found.', $this->fails('get_event', $token, ['calendar_id' => $bobCalendar, 'uri' => 'secret.ics']));
        $this->assertSame('Not found.', $this->fails('delete_event', $token, ['calendar_id' => $bobCalendar, 'uri' => 'secret.ics']));
        $this->assertSame([], $this->ok('search_events', $token, ['query' => 'secret'])['events']);
        $this->assertNotContains($bobCalendar, array_column($this->ok('list_calendars', $token)['calendars'], 'id'));

        $this->shareCalendar($bob, $this->ada, SharingService::READ);
        $shared = collect($this->ok('list_calendars', $token)['calendars'])->firstWhere('id', $bobCalendar);
        $this->assertIsArray($shared);
        $this->assertFalse($shared['writable']);
        $this->assertSame('Bob Secret', $this->ok('get_event', $token, ['calendar_id' => $bobCalendar, 'uri' => 'secret.ics'])['title']);

        $refusal = $this->fails('update_event', $token, ['calendar_id' => $bobCalendar, 'uri' => 'secret.ics', 'title' => 'Mine']);
        $this->assertNotSame('', $refusal);
        $this->assertNotSame('The tool failed. Try again later.', $refusal);
        $this->fails('create_event', $token, ['calendar_id' => $bobCalendar, 'title' => 'Mine', 'start' => '2027-01-15T10:00']);
        $this->assertSame('Bob Secret', $this->ok('get_event', $token, ['calendar_id' => $bobCalendar, 'uri' => 'secret.ics'])['title']);
    }

    public function test_a_read_only_dav_app_password_reads_but_cannot_write(): void
    {
        $token = app(AppPasswordService::class)->issue($this->ada, 'tablet', null, AppPassword::SCOPES, true)['token'];

        $this->dav('PROPFIND', '/dav/calendars/ada/default/', 'ada', $token, ['Depth' => '0'])->assertStatus(207);
        $this->putDav('/dav/calendars/ada/default/new.ics', $this->ada, $token, $this->event('new'))->assertStatus(403);
        $this->dav('MKCOL', '/dav/files/ada/Docs', 'ada', $token)->assertStatus(403);
        $this->assertSame(0, DB::table('calendarobjects')->where('uri', 'new.ics')->count());
    }

    private function agentToken(User $user, array $scopes = AppPassword::SCOPES, bool $readOnly = false): string
    {
        return app(AppPasswordService::class)->issue($user, 'assistant', null, $scopes, $readOnly, AppPassword::KIND_AGENT)['token'];
    }

    /**
     * @param  array<string, mixed>|list<mixed>|string  $message
     * @param  array<string, string>  $headers
     */
    private function mcp(?string $token, array|string $message, array $headers = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];

        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/mcp', [], [], [], $server, is_string($message) ? $message : (string) json_encode($message));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, ...($params === [] ? [] : ['params' => $params])];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $tool, string $token, array $arguments = []): array
    {
        $response = $this->mcp($token, $this->request('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new \stdClass : $arguments]));
        $response->assertOk();
        $result = $response->json('result');
        $this->assertIsArray($result, (string) $response->getContent());
        $this->assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true));

        return $result;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function ok(string $tool, string $token, array $arguments = []): array
    {
        $result = $this->tool($tool, $token, $arguments);
        $this->assertFalse($result['isError'], $tool.': '.json_encode($result['structuredContent']));

        return $result['structuredContent'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function fails(string $tool, string $token, array $arguments = []): string
    {
        $result = $this->tool($tool, $token, $arguments);
        $this->assertTrue($result['isError'], $tool.' did not fail: '.json_encode($result['structuredContent']));

        return (string) $result['structuredContent']['error'];
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $token): array
    {
        $response = $this->mcp($token, $this->request('tools/list'));
        $response->assertOk();

        return array_column((array) $response->json('result.tools'), 'name');
    }
}
