<?php

namespace App\Http\Middleware;

use App\Services\ResetFlag;
use App\Services\ResetGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While a factory reset runs, every request but the health checks answers
 * 503, before authentication, so no client or admin writes into a server
 * that is half reset. The request that runs the reset passed this before it
 * set the flag.
 *
 * A request enters the ResetGate before it checks the flag and leaves it
 * once its answer is sent, so a reset waits for the requests already past
 * this check.
 */
final class RefuseWhileResetting
{
    private const ALWAYS = ['/health', '/up'];

    public function __construct(private ResetFlag $flag, private ResetGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getPathInfo(), self::ALWAYS, true)) {
            return $next($request);
        }

        if ($this->gate->enter() && ! $this->flag->active()) {
            return $next($request);
        }

        $this->gate->leave();

        return response('The server is being reset. Try again in a minute.', 503, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Retry-After' => (string) ResetFlag::RETRY_AFTER_SECONDS,
        ]);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->gate->leave();
    }
}
