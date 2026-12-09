<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reads the trusted proxies from config at request time, so the value
 * survives a cached config. bootstrap/app.php runs before config exists.
 */
class TrustProxies extends BaseTrustProxies
{
    public const NOTICE_SECONDS = 3600;

    /**
     * @return void
     */
    protected function setTrustedProxyIpAddresses(Request $request)
    {
        parent::setTrustedProxyIpAddresses($request);

        $this->noticeUntrustedForwarding($request);
    }

    /**
     * A reverse proxy that is not listed makes every client look like the
     * proxy. Said once an hour per peer, with the peer address only.
     */
    private function noticeUntrustedForwarding(Request $request): void
    {
        $peer = (string) $request->server->get('REMOTE_ADDR');

        if ($peer === '' || ! $request->headers->has('X-Forwarded-For') || $request->isFromTrustedProxy()) {
            return;
        }

        if (! Cache::add('nexusdav-untrusted-forwarding:'.hash('sha256', $peer), true, self::NOTICE_SECONDS)) {
            return;
        }

        Log::notice('X-Forwarded-For from a peer not in TRUSTED_PROXIES is ignored. If this peer is your reverse proxy, add its address to TRUSTED_PROXIES.', ['peer' => $peer]);
    }

    /**
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        $value = config('nexusdav.trusted_proxies');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
