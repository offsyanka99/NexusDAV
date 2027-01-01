<?php

namespace App\Services\Agents;

use App\Models\AppPassword;
use App\Portal\PortalTime;
use App\Services\Portal\Exceptions\AlreadyExists;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FileStore;

/**
 * The file tools of the agent endpoint, in the user's own home only, through
 * the portal's FileStore (locks, quota, trash and push as there).
 */
final class FileTools
{
    /**
     * The largest file read_file returns.
     */
    public const READ_LIMIT = 1048576;

    /**
     * The largest file write_file takes.
     */
    public const WRITE_LIMIT = 10485760;

    public function __construct(private FileStore $files) {}

    /**
     * @return list<AgentTool>
     */
    public function tools(): array
    {
        $scope = AppPassword::SCOPE_FILES;
        $path = ['type' => 'string', 'description' => 'A path in the user\'s files, such as "Documents/report.txt". "" is the top folder.'];

        return [
            new AgentTool(
                'list_files',
                'List a folder',
                'The files and folders in a folder, folders first.',
                $scope,
                false,
                ['path' => $path],
                [],
                fn (AgentSession $session, Args $args): array => $this->list($session, $args),
            ),
            new AgentTool(
                'search_files',
                'Search files',
                'Files and folders anywhere whose name contains every word of the query.',
                $scope,
                false,
                [
                    'query' => ['type' => 'string'],
                    'limit' => ['type' => 'integer', 'description' => 'At most this many (1-100, default 50).'],
                ],
                ['query'],
                fn (AgentSession $session, Args $args): array => $this->search($session, $args),
            ),
            new AgentTool(
                'read_file',
                'Read a file',
                'The content of a file of at most 1 MB: as text when it is UTF-8 text, else base64.',
                $scope,
                false,
                ['path' => $path],
                ['path'],
                fn (AgentSession $session, Args $args): array => $this->read($session, $args),
            ),
            new AgentTool(
                'write_file',
                'Write a file',
                'Creates a file of at most 10 MB in an existing folder. An existing file is replaced only with overwrite.',
                $scope,
                true,
                [
                    'path' => $path,
                    'content' => ['type' => 'string'],
                    'encoding' => ['type' => 'string', 'enum' => ['text', 'base64'], 'description' => 'Default: text.'],
                    'overwrite' => ['type' => 'boolean', 'description' => 'Replace an existing file. Default: false.'],
                ],
                ['path', 'content'],
                fn (AgentSession $session, Args $args): array => $this->write($session, $args),
            ),
            new AgentTool(
                'create_folder',
                'Create a folder',
                'Creates a folder in an existing folder.',
                $scope,
                true,
                ['path' => $path],
                ['path'],
                fn (AgentSession $session, Args $args): array => $this->createFolder($session, $args),
            ),
            new AgentTool(
                'move_file',
                'Move a file or folder',
                'Moves a file or folder into another folder, keeping its name.',
                $scope,
                true,
                ['path' => $path, 'folder' => ['type' => 'string', 'description' => 'The folder to move it into. "" is the top folder.']],
                ['path', 'folder'],
                fn (AgentSession $session, Args $args): array => $this->output($session, $this->files->move($session->user, self::path($args->requiredString('path', 4096)), self::path((string) $args->string('folder', 4096)))),
            ),
            new AgentTool(
                'rename_file',
                'Rename a file or folder',
                'Gives a file or folder a new name in the same folder.',
                $scope,
                true,
                ['path' => $path, 'name' => ['type' => 'string', 'description' => 'The new name, without a folder.']],
                ['path', 'name'],
                fn (AgentSession $session, Args $args): array => $this->output($session, $this->files->rename($session->user, self::path($args->requiredString('path', 4096)), $args->requiredString('name'))),
            ),
            new AgentTool(
                'delete_file',
                'Delete a file or folder',
                'Moves a file or folder with its content to the Trash.',
                $scope,
                true,
                ['path' => $path],
                ['path'],
                fn (AgentSession $session, Args $args): array => $this->delete($session, $args),
                destructive: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function list(AgentSession $session, Args $args): array
    {
        $timezone = PortalTime::timezone($session->user);
        $entries = $this->files->list($session->user, self::path((string) $args->string('path', 4096)));

        return ['entries' => array_map(static fn (FileEntry $entry): array => AgentOutput::file($entry, $timezone), $entries)];
    }

    /**
     * @return array<string, mixed>
     */
    private function search(AgentSession $session, Args $args): array
    {
        $query = trim($args->requiredString('query', 200));
        $timezone = PortalTime::timezone($session->user);
        $found = $this->files->search($session->user, $query, (int) $args->int('limit', 50, 1, 100), 3.0);

        return [
            'entries' => array_map(static fn (FileEntry $entry): array => AgentOutput::file($entry, $timezone), $found['entries']),
            'complete' => $found['complete'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(AgentSession $session, Args $args): array
    {
        $path = self::path($args->requiredString('path', 4096));
        $entry = $this->files->entryAt($session->user, $path);

        if ($entry->folder) {
            throw new ToolError('This is a folder; use list_files.');
        }

        if (($entry->size ?? 0) > self::READ_LIMIT) {
            throw new ToolError('The file is larger than 1 MB.');
        }

        $stream = $this->files->read($session->user, $path);

        try {
            $content = (string) stream_get_contents($stream, self::READ_LIMIT + 1);
        } finally {
            fclose($stream);
        }

        if (strlen($content) > self::READ_LIMIT) {
            throw new ToolError('The file is larger than 1 MB.');
        }

        $text = mb_check_encoding($content, 'UTF-8') && ! str_contains($content, "\0");

        return [
            ...$this->output($session, $entry),
            'encoding' => $text ? 'text' : 'base64',
            'content' => $text ? $content : base64_encode($content),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function write(AgentSession $session, Args $args): array
    {
        $user = $session->user;
        [$folder, $name] = self::split($args->requiredString('path', 4096));
        $encoding = $args->string('encoding', 10) ?? 'text';
        $content = $args->string('content', (int) (self::WRITE_LIMIT * 1.4), false) ?? throw new ToolError('The argument content is required.');

        if ($encoding === 'base64') {
            $decoded = base64_decode($content, true);
            $content = $decoded === false ? throw new ToolError('The argument content is not valid base64.') : $decoded;
        } elseif ($encoding !== 'text') {
            throw new ToolError('The argument encoding must be text or base64.');
        }

        if (strlen($content) > self::WRITE_LIMIT) {
            throw new ToolError('The file is larger than 10 MB.');
        }

        if (! (bool) $args->bool('overwrite', false)) {
            try {
                $this->files->entryAt($user, $folder === '' ? $name : $folder.'/'.$name);

                throw new AlreadyExists(true, 'A file or folder with this name already exists.');
            } catch (NotFound) {
                // A new name.
            }
        }

        return $this->output($session, $this->files->write($user, $folder, $name, $content, strlen($content)));
    }

    /**
     * @return array<string, mixed>
     */
    private function createFolder(AgentSession $session, Args $args): array
    {
        [$parent, $name] = self::split($args->requiredString('path', 4096));

        return $this->output($session, $this->files->createFolder($session->user, $parent, $name));
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(AgentSession $session, Args $args): array
    {
        $this->files->delete($session->user, self::path($args->requiredString('path', 4096)));

        return ['deleted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function output(AgentSession $session, FileEntry $entry): array
    {
        return AgentOutput::file($entry, PortalTime::timezone($session->user));
    }

    private static function path(string $path): string
    {
        return trim(str_replace('\\', '/', $path), '/');
    }

    /**
     * The folder and the name of a path.
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $path): array
    {
        $path = self::path($path);

        if ($path === '') {
            throw new ToolError('The argument path must name a file or folder.');
        }

        $slash = strrpos($path, '/');

        return $slash === false ? ['', $path] : [substr($path, 0, $slash), substr($path, $slash + 1)];
    }
}
