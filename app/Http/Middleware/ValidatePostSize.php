<?php

namespace App\Http\Middleware;

use App\Services\Dav\DavServerFactory;
use App\Services\RequestBody;
use Closure;
use Illuminate\Http\Middleware\ValidatePostSize as BaseValidatePostSize;
use Illuminate\Http\Request;

/**
 * Laravel refuses any request whose Content-Length is over PHP's
 * post_max_size, whatever its method. An upload to a file home has its own
 * limit (Maximum upload size, checked while it streams), so it may be larger.
 * Other bodies keep the PHP limit, also when they come without a
 * Content-Length: those are copied with the cap before anything reads them.
 */
class ValidatePostSize extends BaseValidatePostSize
{
    public function __construct(private readonly RequestBody $body) {}

    public function handle($request, Closure $next)
    {
        if ($this->isFileUpload($request)) {
            return $next($request);
        }

        $length = $request->server('CONTENT_LENGTH');

        if ($length === null || $length === '') {
            $this->body->buffer($request);

            return $next($request);
        }

        return parent::handle($request, $next);
    }

    protected function getPostMaxSize()
    {
        return $this->body->maxBytes();
    }

    /**
     * Decided on the path sabre will serve, after dot segments: a raw
     * /dav/files/../calendars/... path is a calendar write.
     */
    private function isFileUpload(Request $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'PUT') {
            return false;
        }

        $path = DavServerFactory::requestPath($request->getRequestUri());

        return $path !== null && DavServerFactory::underFiles($path);
    }
}
