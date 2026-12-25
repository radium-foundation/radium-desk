<?php

namespace App\Http\Middleware;

use App\Services\ShortLinks\ShortLinkService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsolateShortLinkDomain
{
    public function __construct(
        private readonly ShortLinkService $shortLinks,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shortLinks->hostIsShortDomain($request->getHost())) {
            return $next($request);
        }

        $path = trim($request->path(), '/');
        if ($path === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $path) === 1) {
            return $next($request);
        }

        abort(404);
    }
}
