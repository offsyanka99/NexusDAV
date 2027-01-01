<?php

namespace App\Services\External;

use App\Services\Push\PushEndpoint;

/**
 * Sends one GET for a feed to an address the SSRF guard checked. Tests
 * bind a fake.
 */
interface FeedTransport
{
    /**
     * @param  array<string, string>  $headers
     *
     * @throws FeedFailed when the server cannot be reached
     */
    public function get(PushEndpoint $endpoint, string $url, array $headers): FeedResponse;
}
