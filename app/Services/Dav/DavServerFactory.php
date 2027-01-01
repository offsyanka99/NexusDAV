<?php

namespace App\Services\Dav;

use App\Models\AppPassword;
use App\Services\Dav\Push\PushPlugin;
use App\Services\Portal\FileShares;
use App\Services\Push\PushChanges;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Sabre\CalDAV\Plugin as CalDavPlugin;
use Sabre\CalDAV\Xml\Request\CalendarMultiGetReport;
use Sabre\CalDAV\Xml\Request\CalendarQueryReport;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Locks\Backend\PDO as LockBackend;
use Sabre\DAV\Locks\Plugin as LockPlugin;
use Sabre\DAV\PropertyStorage\Plugin as PropertyPlugin;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\Sync\Plugin as SyncPlugin;
use Sabre\DAVACL\Plugin as AclPlugin;
use Sabre\DAVACL\PrincipalCollection;
use Sabre\HTTP\RequestInterface;
use Sabre\Uri;
use Throwable;

use function Sabre\HTTP\decodePath;

/**
 * Builds the sabre tree and plugins in one place.
 * Auth and owner-only DAVACL are loaded here.
 */
final class DavServerFactory
{
    /**
     * The app password scope each root needs. Any scope opens the server
     * root, principals and push.
     */
    private const SCOPE_ROOTS = [
        'calendars' => AppPassword::SCOPE_CALENDARS,
        'addressbooks' => AppPassword::SCOPE_CONTACTS,
        'files' => AppPassword::SCOPE_FILES,
    ];

    /**
     * The longest time range a calendar report may expand (PR 124).
     */
    public const MAX_EXPAND_YEARS = 10;

    /**
     * What a read-only app password may send. POST is only a push
     * registration here: no other plugin that takes POST is loaded.
     */
    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS', 'PROPFIND', 'REPORT', 'POST'];

    public function __construct(private DavAuthBackend $auth) {}

    public function make(): Server
    {
        $pdo = DB::connection()->getPdo();
        $principals = new OwnerOnlyPrincipalBackend(new PrincipalBackend, $this->auth);
        $nodes = [
            new PrincipalCollection($principals, 'principals'),
        ];

        if ($this->enabled('caldav')) {
            $nodes[] = new CalendarRoot($principals, new CalendarBackend($pdo), 'principals');
        }

        if ($this->enabled('carddav')) {
            $nodes[] = new AddressBookRoot($principals, new AddressBookBackend($pdo), 'principals');
        }

        $files = app(FileStorage::class);
        /** @var Server|null $server */
        $server = null;

        if ($this->enabled('files')) {
            // By reference: the server is made after its nodes. A COPY
            // writes its files through createFile() as a PUT does.
            $createOnly = function () use (&$server): bool {
                if (! $server instanceof Server) {
                    return false;
                }

                $request = $server->httpRequest;

                return trim((string) $request->getHeader('If-None-Match')) === '*'
                    || (strtoupper($request->getMethod()) === 'COPY' && strtoupper(trim((string) $request->getHeader('Overwrite'))) === 'F');
            };
            $nodes[] = new FilesRoot($principals, $files, 'principals', $createOnly);
        }

        $server = new Server($nodes);
        $server->setBaseUri('/dav/');

        $server->addPlugin(new AuthPlugin($this->auth));

        $acl = new AclPlugin;
        $acl->allowUnauthenticatedAccess = false;
        $acl->hideNodesFromListings = true;
        $acl->adminPrincipals = [];
        // CalendarRoot, AddressBookRoot, and the server root do not implement
        // IACL. sabre's default grants them {DAV:}all, so a depth-infinity LOCK
        // of those roots would make another user's PUT return 423. {DAV:}read
        // does not include write-content. Homes and calendars keep their ACLs.
        $acl->setDefaultAcl([
            [
                'principal' => '{DAV:}authenticated',
                'privilege' => '{DAV:}read',
                'protected' => true,
            ],
        ]);
        $server->addPlugin($acl);

        $server->addPlugin(app(PushPlugin::class));

        if ($this->enabled('caldav') || $this->enabled('carddav')) {
            $server->addPlugin(new SyncPlugin);
        }

        if ($this->enabled('caldav')) {
            $server->addPlugin(new CalDavPlugin);
            // Before the CalDAV plugin (priority 100) answers the report.
            $server->on('report', function (string $reportName, mixed $report): void {
                self::limitExpand($report);
            }, 90);
        }

        if ($this->enabled('carddav')) {
            $server->addPlugin(new CardDavPlugin);
        }

        $server->addPlugin(new LockPlugin(new LockBackend($pdo)));
        // Dead properties move with MOVE and go with DELETE in sabre's
        // plugin; COPY is added here. Locks stay with their URL: a MOVE
        // releases the source's locks (RFC 4918, 9.9.4). sabre's
        // TemporaryFileFilterPlugin is not loaded: it would keep ._*,
        // .DS_Store and editor swap files outside the data volume with no
        // cleanup. In a file home they are ordinary files.
        $properties = new PropertyStorageBackend($pdo);
        $propertyPlugin = new PropertyPlugin($properties);
        $server->addPlugin($propertyPlugin);
        $server->on('afterCopy', function (string $source, string $destination, int $depth) use ($server, $properties): void {
            $this->keepFileWithProperties($source, fn () => $properties->copy($source, $destination, $depth), fn () => $server->tree->delete($destination));
        });
        $server->removeListener('afterMove', [$propertyPlugin, 'afterMove']);
        $server->on('afterMove', function (string $source, string $destination) use ($server, $propertyPlugin): void {
            $this->keepFileWithProperties($source, fn () => $propertyPlugin->afterMove($source, $destination), fn () => $server->tree->move($destination, $source));
        });
        // A file or folder shared in the portal follows a MOVE and goes with
        // a DELETE (FileShares). After the properties: a failed move is undone there.
        $server->on('afterMove', function (string $source, string $destination): void {
            if (self::underFiles($source)) {
                app(FileShares::class)->davMoved($source, $destination);
            }
        });
        $server->on('afterUnbind', function (string $path): void {
            if (self::underFiles($path)) {
                app(FileShares::class)->davDeleted($path);
            }
        });

        // PROPFIND and REPORT are not privilege-checked by sabre's ACL plugin.
        // A calendar-query would otherwise return another user's events.
        $server->on('beforeMethod:PROPFIND', function (RequestInterface $request) use ($server): void {
            $this->requireReadIfPresent($server, $request);
        });
        $server->on('beforeMethod:REPORT', function (RequestInterface $request) use ($server): void {
            $this->requireReadIfPresent($server, $request);
        });

        // A switched-off service answers 403 with a reason, not 404. Its root
        // and plugin are not loaded, and the stored data is kept.
        $server->on('beforeMethod:*', function (RequestInterface $request) use ($server, $files): void {
            $this->refuseDisabledService($request);
            $this->refuseOutsideScopes($server, $request);
            $this->refuseOtherHomes($server, $request);
            $this->refuseWriteWhenReadOnly($request);
            $this->refuseCopyAcrossFiles($server, $request);
            $this->limitUpload($files, $request);
        });

        // A root the app password cannot open is left out of a listing (before
        // the ACL plugin, 20), and so is the home set it cannot use.
        $server->on('propFind', fn (PropFind $propFind): bool => $this->inScope($propFind->getPath()), 15);
        $server->on('propFind', function (PropFind $propFind): void {
            $this->omitHomesOutsideScopes($propFind);
        }, 200);

        // Shares are created in the admin panel. sabre's sharing plugins are
        // not loaded; a client share or invite-reply is still refused.
        $server->on('method:POST', function (RequestInterface $request): void {
            if ($this->clientShareRequest($request)) {
                throw new Forbidden('Sharing is not available from a client.');
            }
        });

        // sabre turns any exception into a response. Its own DAV exceptions
        // are expected client errors; anything else is a server bug that
        // would otherwise leave no trace. DavController logs a busy
        // database itself, once it has retried or given up.
        $server->on('exception', function (Throwable $exception): void {
            if (! $exception instanceof DavException && ! BusyDatabase::caused($exception)) {
                Log::error('DAV request failed', ['exception' => $exception]);
            }
        });
        $server->on('exception', function () use ($server): void {
            $this->removePartialCopy($server);
        });

        return $server;
    }

    /**
     * A folder COPY that fails part way, at a full quota say, would leave
     * the files copied so far. The folder this request made goes, outright:
     * it holds nothing that is not still at the source. A folder another
     * request made in the meantime stays.
     */
    private function removePartialCopy(Server $server): void
    {
        $request = $server->httpRequest;
        $destination = $request->getHeader('Destination');

        if (strtoupper($request->getMethod()) !== 'COPY' || ! self::underFiles($request->getPath()) || ! is_string($destination) || $destination === '') {
            return;
        }

        try {
            $target = $server->calculateUri($destination);
            $node = $server->tree->getNodeForPath($target);

            if ($node instanceof FileDirectory && $node->deleteIfMade()) {
                $server->tree->markDirty($target);
                app(PushChanges::class)->fileChanged($target, true);
            }
        } catch (DavException) {
            return;
        } catch (Throwable $exception) {
            Log::error('A partial COPY could not be removed', ['exception' => $exception]);
        }
    }

    private function clientShareRequest(RequestInterface $request): bool
    {
        $type = strtolower((string) $request->getHeader('Content-Type'));

        if (str_contains($type, 'application/davsharing+xml')) {
            return true;
        }

        if (! str_contains($type, 'xml')) {
            return false;
        }

        $body = $request->getBodyAsString();
        $request->setBody($body);

        return preg_match('/<(?:[A-Za-z0-9]+:)?(?:share-resource|invite-reply|publish-calendar|unpublish-calendar|share)\b/', $body) === 1;
    }

    private function refuseDisabledService(RequestInterface $request): void
    {
        $root = explode('/', trim($request->getPath(), '/'), 2)[0];

        if ($root === 'calendars' && ! $this->enabled('caldav')) {
            throw new Forbidden('CalDAV is turned off on this server.');
        }

        if ($root === 'addressbooks' && ! $this->enabled('carddav')) {
            throw new Forbidden('CardDAV is turned off on this server.');
        }

        if ($root === 'files' && ! $this->enabled('files')) {
            throw new Forbidden('Files is turned off on this server.');
        }
    }

    /**
     * The answer depends only on the first path segment, so it says nothing
     * about another user's home.
     */
    private function refuseOutsideScopes(Server $server, RequestInterface $request): void
    {
        $this->refuseOutsideScope($request->getPath());

        $destination = $request->getHeader('Destination');

        if (! in_array(strtoupper($request->getMethod()), ['COPY', 'MOVE'], true) || ! is_string($destination) || $destination === '') {
            return;
        }

        try {
            $target = $server->calculateUri($destination);
        } catch (DavException) {
            return;
        }

        $this->refuseOutsideScope($target);
    }

    private function refuseOutsideScope(string $path): void
    {
        if ($this->inScope($path)) {
            return;
        }

        throw new Forbidden(match (explode('/', trim($path, '/'), 2)[0]) {
            'calendars' => 'This app password cannot access calendars.',
            'addressbooks' => 'This app password cannot access contacts.',
            default => 'This app password cannot access files.',
        });
    }

    /**
     * A read-only app password reads, syncs and registers for push; every
     * method that changes data or takes a lock is refused. Leaving a push
     * subscription (DELETE /dav/push/<id>) is allowed.
     */
    private function refuseWriteWhenReadOnly(RequestInterface $request): void
    {
        if (! $this->auth->readOnly()) {
            return;
        }

        $method = strtoupper($request->getMethod());

        if (in_array($method, self::READ_METHODS, true)) {
            return;
        }

        if ($method === 'DELETE' && str_starts_with(trim($request->getPath(), '/').'/', 'push/')) {
            return;
        }

        throw new Forbidden('This app password can only read.');
    }

    private function inScope(string $path): bool
    {
        $scopes = $this->auth->scopes();
        $scope = self::SCOPE_ROOTS[explode('/', trim($path, '/'), 2)[0]] ?? null;

        return $scopes === null || $scope === null || in_array($scope, $scopes, true);
    }

    private function omitHomesOutsideScopes(PropFind $propFind): void
    {
        $scopes = $this->auth->scopes();

        if ($scopes === null) {
            return;
        }

        if (! in_array(AppPassword::SCOPE_CALENDARS, $scopes, true)) {
            $propFind->set('{'.CalDavPlugin::NS_CALDAV.'}calendar-home-set', null, 404);
        }

        if (! in_array(AppPassword::SCOPE_CONTACTS, $scopes, true)) {
            $propFind->set('{'.CardDavPlugin::NS_CARDDAV.'}addressbook-home-set', null, 404);
        }
    }

    /**
     * Another user's home answers 404 before sabre checks lock tokens: those
     * are stored by path, so a locked path there would otherwise answer 423
     * and show that it exists. A COPY or MOVE into another user's home fails
     * like one under a username that does not exist.
     */
    private function refuseOtherHomes(Server $server, RequestInterface $request): void
    {
        $own = $this->auth->username();

        if (! is_string($own) || $own === '') {
            return;
        }

        if (self::otherHome($request->getPath(), $own)) {
            throw new NotFound('Not found.');
        }

        $destination = $request->getHeader('Destination');

        if (! in_array(strtoupper($request->getMethod()), ['COPY', 'MOVE'], true) || ! is_string($destination) || $destination === '') {
            return;
        }

        try {
            $target = $server->calculateUri($destination);
        } catch (DavException) {
            return;
        }

        if (self::otherHome($target, $own)) {
            throw new Conflict('The destination node is not found');
        }
    }

    private static function otherHome(string $path, string $own): bool
    {
        $segments = explode('/', trim($path, '/'), 3);

        return in_array($segments[0], ['principals', 'calendars', 'addressbooks', 'files'], true)
            && ($segments[1] ?? '') !== ''
            && $segments[1] !== $own;
    }

    /**
     * Maximum upload size for a PUT to a file home: 413 at once when
     * Content-Length is over it, and a byte count while the body streams for
     * an upload without it. The announced length is checked too, so an
     * upload cut short leaves nothing. COPY is not an upload and has neither.
     */
    private function limitUpload(FileStorage $files, RequestInterface $request): void
    {
        $files->expectUpload(null, null);

        if (strtoupper($request->getMethod()) !== 'PUT' || ! self::underFiles($request->getPath())) {
            return;
        }

        $limit = max(1, (int) config('nexusdav.files.max_upload_mb', 128)) * 1048576;
        $header = $request->getHeader('Content-Length');
        $length = is_string($header) && ctype_digit($header) ? (int) $header : null;

        if ($length !== null && $length > $limit) {
            throw UploadTooLarge::forLimit($limit);
        }

        $files->expectUpload($limit, $length);
    }

    /**
     * A file is not a calendar object or a card, and the other way round:
     * COPY and MOVE stay on one side of /dav/files/.
     */
    private function refuseCopyAcrossFiles(Server $server, RequestInterface $request): void
    {
        $destination = $request->getHeader('Destination');

        if (! in_array(strtoupper($request->getMethod()), ['COPY', 'MOVE'], true) || ! is_string($destination) || $destination === '') {
            return;
        }

        try {
            $target = $server->calculateUri($destination);
        } catch (DavException) {
            return; // sabre answers a Destination outside /dav/ itself.
        }

        if (self::underFiles($request->getPath()) !== self::underFiles($target)) {
            throw new Forbidden('Files can only be copied or moved inside the file home.');
        }
    }

    /**
     * A calendar-query or calendar-multiget that expands recurrences over
     * more than MAX_EXPAND_YEARS is refused (PR 124): each occurrence is a
     * component in the answer.
     */
    private static function limitExpand(mixed $report): void
    {
        if (! $report instanceof CalendarQueryReport && ! $report instanceof CalendarMultiGetReport) {
            return;
        }

        $start = $report->expand['start'] ?? null;
        $end = $report->expand['end'] ?? null;

        if ($start instanceof DateTimeInterface && $end instanceof DateTimeInterface
            && DateTimeImmutable::createFromInterface($start)->modify('+'.self::MAX_EXPAND_YEARS.' years') < $end) {
            throw new Forbidden('An expanded time range cannot be longer than '.self::MAX_EXPAND_YEARS.' years.');
        }
    }

    /**
     * A file COPY or MOVE changes the disk before the dead properties follow
     * in their own transaction, and the disk is not rolled back with it. If
     * the properties fail, the file change is undone, so the bytes and their
     * properties stay together; the client gets the error. Calendar and
     * address-book paths roll back with the request's transaction.
     */
    private function keepFileWithProperties(string $source, Closure $properties, Closure $undo): void
    {
        if (! self::underFiles($source)) {
            $properties();

            return;
        }

        try {
            $properties();
        } catch (Throwable $exception) {
            try {
                $undo();
            } catch (Throwable $undoFailure) {
                Log::error('A file COPY or MOVE could not be undone after its properties failed', ['exception' => $undoFailure]);
            }

            throw $exception;
        }
    }

    public static function underFiles(string $path): bool
    {
        $path = trim($path, '/');

        return $path === 'files' || str_starts_with($path, 'files/');
    }

    /**
     * The path sabre will serve for a request URI, relative to /dav/ and
     * decoded, as Sabre\HTTP\Request::getPath() computes it: duplicate
     * slashes and dot segments removed first. Null outside /dav/.
     */
    public static function requestPath(string $requestUri): ?string
    {
        $path = explode('?', $requestUri, 2)[0];
        $uri = Uri\normalize(str_replace('//', '/', $path));

        if ($uri === '/dav') {
            return '';
        }

        if (! str_starts_with($uri, '/dav/')) {
            return null;
        }

        return trim(decodePath(substr($uri, strlen('/dav/'))), '/');
    }

    private function requireReadIfPresent(Server $server, RequestInterface $request): void
    {
        $acl = $server->getPlugin('acl');

        if (! $acl instanceof AclPlugin) {
            return;
        }

        if (! $server->tree->nodeExists($request->getPath())) {
            return;
        }

        $acl->checkPrivileges($request->getPath(), '{DAV:}read');
    }

    /**
     * @return array{caldav: bool, carddav: bool, tasks: bool, notes: bool}
     */
    public function features(): array
    {
        return [
            'caldav' => $this->enabled('caldav'),
            'carddav' => $this->enabled('carddav'),
            'tasks' => $this->enabled('tasks'),
            'notes' => $this->enabled('notes'),
        ];
    }

    private function enabled(string $feature): bool
    {
        return filter_var(config('nexusdav.features.'.$feature, $feature !== 'files'), FILTER_VALIDATE_BOOLEAN);
    }
}
