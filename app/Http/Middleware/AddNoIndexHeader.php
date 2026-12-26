<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AddNoIndexHeader
{
    public const HEADER_VALUE = 'noindex, nofollow, noarchive';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('iclock', 'iclock/*')) {
            $response->headers->set('X-Robots-Tag', self::HEADER_VALUE);
        }

        return $response;
    }
}
