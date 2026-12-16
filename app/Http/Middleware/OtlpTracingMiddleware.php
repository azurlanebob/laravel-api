<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Tracing\OtlpTracer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class OtlpTracingMiddleware
{
    public function __construct(
        private readonly OtlpTracer $tracer,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tracer->extractTraceParent($request->header('traceparent'));
        $root = $this->tracer->startRootSpan();

        /** @var Response $response */
        $response = $next($request);

        $routeUri = $request->route()?->uri() ?? ltrim($request->path(), '/');
        $spanName = $request->method().' /'.ltrim($routeUri, '/');

        $this->tracer->finishRootSpan(
            spanId: $root['span_id'],
            startNs: $root['start_ns'],
            name: $spanName,
            attributes: [
                'http.method' => $request->method(),
                'http.target' => '/'.ltrim($request->path(), '/'),
                'http.status_code' => $response->getStatusCode(),
                'engine' => 'laravel-swoole',
            ],
            httpStatus: $response->getStatusCode(),
        );

        $response->headers->set('X-Trace-Id', $this->tracer->traceId());

        return $response;
    }

    public function terminate(): void
    {
        $this->tracer->flush();
    }
}
