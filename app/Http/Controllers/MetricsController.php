<?php

namespace App\Http\Controllers;

use App\Services\AuthThrottle;
use App\Services\PrometheusMetrics;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GET /metrics for Prometheus. Off (404) until NEXUSDAV_METRICS_TOKEN has at
 * least 16 characters; the token is read from the Bearer header only.
 */
class MetricsController extends Controller
{
    public const MIN_TOKEN_LENGTH = 16;

    private const THROTTLE = 'metrics';

    public function __invoke(Request $request, AuthThrottle $throttle, PrometheusMetrics $metrics): Response
    {
        $token = self::token();

        if ($token === null) {
            return new Response('', 404);
        }

        if ($this->tooMany($throttle)) {
            return new Response('', 429, ['Retry-After' => (string) $throttle->decaySeconds()]);
        }

        $sent = $request->bearerToken();

        if (! is_string($sent) || ! hash_equals(hash('sha256', $token), hash('sha256', $sent))) {
            $this->hit($throttle);

            return new Response('', 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return new Response($metrics->render(), 200, [
            'Content-Type' => PrometheusMetrics::CONTENT_TYPE,
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The configured token, or null when it is empty or too short.
     */
    public static function token(): ?string
    {
        $token = config('nexusdav.metrics.token');

        return is_string($token) && strlen($token) >= self::MIN_TOKEN_LENGTH ? $token : null;
    }

    /**
     * The limiter lives in the cache, which is in the database: with the
     * database down it cannot count, and the scrape still has to answer.
     */
    private function tooMany(AuthThrottle $throttle): bool
    {
        try {
            return $throttle->tooMany(self::THROTTLE, '') || $throttle->tooManyFromAddress();
        } catch (Throwable) {
            return false;
        }
    }

    private function hit(AuthThrottle $throttle): void
    {
        try {
            $throttle->hit(self::THROTTLE, '');
            $throttle->hitAddress();
        } catch (Throwable) {
        }
    }
}
