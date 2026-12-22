<?php

declare(strict_types=1);

namespace App\Modules\World\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class InternalTokenMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('services.internal.token', ''));
        $provided = trim((string) $request->header('X-Internal-Token', ''));

        if ($provided === '' && ($bearer = $request->bearerToken()) !== null) {
            $provided = trim($bearer);
        }

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'message' => 'Internal API authorization required.',
                'code' => 'INTERNAL_AUTH_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
