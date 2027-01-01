<?php

namespace App\Services\Agents;

use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\PortalLog;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * The Model Context Protocol (JSON-RPC 2.0) of the agent endpoint: one
 * message per POST, tools only. A tool's refusal is a result with isError,
 * in the words of the portal's services; anything else is logged with the
 * tool's name and the exception's class only, never with arguments.
 */
final class McpServer
{
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    public function __construct(private AgentTools $tools) {}

    /**
     * The answer to one message body, or null for a notification or a
     * response (HTTP 202 without a body).
     *
     * @return array<string, mixed>|null
     */
    public function handle(AgentSession $session, string $body): ?array
    {
        try {
            $message = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::error(null, self::PARSE_ERROR, 'Parse error');
        }

        if (! is_array($message) || array_is_list($message)) {
            return self::error(null, self::INVALID_REQUEST, 'Send one JSON-RPC message per request.');
        }

        $id = $message['id'] ?? null;

        if (! is_string($id) && ! is_int($id)) {
            $id = null;
        }

        if (($message['jsonrpc'] ?? null) !== '2.0') {
            return self::error($id, self::INVALID_REQUEST, 'Invalid Request');
        }

        // A notification (no id) or a response to us: nothing to answer.
        if (! array_key_exists('id', $message) || ! isset($message['method'])) {
            return null;
        }

        $method = $message['method'];
        $params = $message['params'] ?? [];

        if (! is_string($method) || ! is_array($params)) {
            return self::error($id, self::INVALID_REQUEST, 'Invalid Request');
        }

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params)),
            'ping' => self::result($id, new \stdClass),
            'tools/list' => self::result($id, ['tools' => array_values(array_map(
                static fn (AgentTool $tool): array => $tool->describe(),
                $this->tools->available($session),
            ))]),
            'tools/call' => $this->call($session, $id, $params),
            default => self::error($id, self::METHOD_NOT_FOUND, 'Method not found'),
        };
    }

    /**
     * The protocol version to answer with for the one the client asked for.
     */
    public static function version(mixed $asked): string
    {
        return is_string($asked) && in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        return [
            'protocolVersion' => self::version($params['protocolVersion'] ?? null),
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'NexusDAV', 'title' => 'NexusDAV', 'version' => (string) config('nexusdav.version')],
            'instructions' => 'NexusDAV holds this user\'s calendars, tasks, notes, contacts and files. '
                .'Times are ISO 8601; without an offset they are in the user\'s time zone (list_calendars names it). '
                .'Ids and uris come from the list and search tools. Deleted items go to the Trash of their owner.',
        ];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function call(AgentSession $session, string|int|null $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        $tools = $this->tools->available($session);

        if (! is_string($name) || ! isset($tools[$name])) {
            return self::error($id, self::INVALID_PARAMS, 'Unknown tool');
        }

        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return self::error($id, self::INVALID_PARAMS, 'The arguments must be an object.');
        }

        $tool = $tools[$name];
        $unknown = array_diff(array_keys($arguments), array_keys($tool->properties));

        if ($unknown !== []) {
            return self::result($id, self::toolResult(['error' => 'Unknown argument: '.implode(', ', array_map('strval', $unknown)).'.'], true));
        }

        PortalLog::info('Agent tool used', ['username' => $session->user->username, 'tool' => $tool->name]);

        try {
            $output = ($tool->handler)($session, new Args($arguments));
        } catch (ToolError|PortalException $exception) {
            return self::result($id, self::toolResult(['error' => $exception->getMessage()], true));
        } catch (Throwable $exception) {
            Log::error('Agent tool failed', ['username' => $session->user->username, 'tool' => $tool->name, 'exception' => $exception::class]);

            return self::result($id, self::toolResult(['error' => 'The tool failed. Try again later.'], true));
        }

        return self::result($id, self::toolResult($output, false));
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private static function toolResult(array $output, bool $error): array
    {
        $json = json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);

        return [
            'content' => [['type' => 'text', 'text' => $json === false ? '{}' : $json]],
            'structuredContent' => $output === [] ? new \stdClass : $output,
            'isError' => $error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(string|int|null $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    public static function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
