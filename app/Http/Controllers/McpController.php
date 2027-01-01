<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequestLog;
use App\Services\Agents\AgentAuth;
use App\Services\Agents\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /mcp: the AI agent endpoint, Model Context Protocol over Streamable HTTP
 * without streams (one JSON answer per POST, no sessions). Signs in with an
 * agent token as a Bearer token only (AgentAuth). Answers 404 while the AI
 * agents setting is off, so the endpoint does not show.
 */
final class McpController
{
    public function __invoke(Request $request, AgentAuth $auth, McpServer $server): Response
    {
        if (! (bool) config('nexusdav.features.ai_agents')) {
            return new Response('', 404);
        }

        // A browser page on another site must not reach the endpoint (DNS rebinding).
        $origin = $request->headers->get('Origin');

        if (is_string($origin) && $origin !== '' && ! $this->sameOrigin($origin)) {
            return new Response('', 403);
        }

        if (! $request->isMethod('POST')) {
            return new Response('', 405, ['Allow' => 'POST']);
        }

        $session = $auth->authenticate($request);

        if ($auth->throttled) {
            return new Response('', 429, ['Retry-After' => (string) $auth->retryAfter]);
        }

        if ($session === null) {
            return new JsonResponse(
                McpServer::error(null, McpServer::INVALID_REQUEST, 'Sign in with an agent token as a Bearer token.'),
                401,
                ['WWW-Authenticate' => 'Bearer realm="NexusDAV"'],
            );
        }

        $request->attributes->set(RequestLog::USER_ATTRIBUTE, $session->user->username);
        auth()->setUser($session->user);

        $version = $request->headers->get('MCP-Protocol-Version');

        if (is_string($version) && $version !== '' && ! in_array($version, McpServer::VERSIONS, true)) {
            return new JsonResponse(McpServer::error(null, McpServer::INVALID_REQUEST, 'Unsupported MCP protocol version.'), 400);
        }

        $answer = $server->handle($session, $request->getContent());

        if ($answer === null) {
            return new Response('', 202);
        }

        return new JsonResponse($answer, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function sameOrigin(string $origin): bool
    {
        $own = parse_url((string) config('app.url'));
        $given = parse_url($origin);

        if (! is_array($own) || ! is_array($given)) {
            return false;
        }

        return strtolower((string) ($own['host'] ?? '')) === strtolower((string) ($given['host'] ?? ''))
            && strtolower((string) ($own['scheme'] ?? '')) === strtolower((string) ($given['scheme'] ?? ''));
    }
}
