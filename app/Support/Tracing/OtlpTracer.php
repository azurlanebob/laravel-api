<?php

declare(strict_types=1);

namespace App\Support\Tracing;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lightweight, Swoole-safe per-request OpenTelemetry OTLP/HTTP JSON tracer.
 * Exports directly to New Relic (or Grafana Alloy/Tempo) with zero C-extension dependencies.
 */
final class OtlpTracer
{
    private string $traceId;

    private ?string $rootSpanId = null;

    /** @var list<array<string, mixed>> */
    private array $spans = [];

    public function __construct()
    {
        $this->traceId = bin2hex(random_bytes(16));
    }

    public function extractTraceParent(?string $traceparent): void
    {
        if ($traceparent === null || $traceparent === '') {
            return;
        }
        $parts = explode('-', trim($traceparent));
        if (count($parts) === 4 && strlen($parts[1]) === 32 && ctype_xdigit($parts[1])) {
            $this->traceId = strtolower($parts[1]);
        }
    }

    public function traceId(): string
    {
        return $this->traceId;
    }

    /**
     * Start a root server span and return its spanId + startTimeUnixNano.
     *
     * @return array{span_id: string, start_ns: string}
     */
    public function startRootSpan(): array
    {
        $spanId = bin2hex(random_bytes(8));
        $this->rootSpanId = $spanId;

        return [
            'span_id' => $spanId,
            'start_ns' => $this->nowUnixNano(),
        ];
    }

    /**
     * Measure a child operation as an OTLP span under the current root span.
     *
     * @template T
     * @param callable(): T $fn
     * @param array<string, scalar|bool> $attributes
     * @return T
     */
    public function traceChild(string $name, array $attributes, callable $fn, int $kind = 3): mixed
    {
        $spanId = bin2hex(random_bytes(8));
        $startNs = $this->nowUnixNano();
        $statusCode = 1; // OK
        $errorMsg = null;

        try {
            return $fn();
        } catch (Throwable $e) {
            $statusCode = 2; // ERROR
            $errorMsg = $e->getMessage();
            $attributes['error.message'] = $errorMsg;
            throw $e;
        } finally {
            $this->recordSpan(
                spanId: $spanId,
                parentSpanId: $this->rootSpanId,
                name: $name,
                kind: $kind,
                startNs: $startNs,
                endNs: $this->nowUnixNano(),
                attributes: $attributes,
                statusCode: $statusCode,
                statusMessage: $errorMsg,
            );
        }
    }

    /**
     * @param array<string, scalar|bool> $attributes
     */
    public function finishRootSpan(
        string $spanId,
        string $startNs,
        string $name,
        array $attributes,
        int $httpStatus,
    ): void {
        $this->recordSpan(
            spanId: $spanId,
            parentSpanId: null,
            name: $name,
            kind: 2, // SPAN_KIND_SERVER
            startNs: $startNs,
            endNs: $this->nowUnixNano(),
            attributes: $attributes,
            statusCode: $httpStatus >= 500 ? 2 : 1,
            statusMessage: null,
        );
    }

    public function flush(): void
    {
        if ($this->spans === []) {
            return;
        }

        $licenseKey = (string) env('NEW_RELIC_LICENSE_KEY', '');
        if ($licenseKey === '' || app()->environment('testing')) {
            $this->spans = [];

            return;
        }

        $endpoint = rtrim((string) env('OTEL_EXPORTER_OTLP_ENDPOINT', 'https://otlp.nr-data.net'), '/');
        $serviceName = (string) env('NEW_RELIC_APP_NAME', 'azurlanebob-laravel-api');

        $payload = [
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => $this->formatAttributes([
                            'service.name' => $serviceName,
                            'deployment.environment' => (string) config('app.env', 'production'),
                            'engine' => 'laravel-swoole',
                        ]),
                    ],
                    'scopeSpans' => [
                        [
                            'scope' => [
                                'name' => 'azurlanebob/laravel-api',
                                'version' => '1.0.0',
                            ],
                            'spans' => $this->spans,
                        ],
                    ],
                ],
            ],
        ];

        $this->spans = [];

        try {
            Http::timeout(2)
                ->withHeaders([
                    'api-key' => $licenseKey,
                    'Content-Type' => 'application/json',
                ])
                ->post("{$endpoint}/v1/traces", $payload);
        } catch (Throwable $e) {
            Log::warning('otel.export_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, scalar|bool> $attributes
     */
    private function recordSpan(
        string $spanId,
        ?string $parentSpanId,
        string $name,
        int $kind,
        string $startNs,
        string $endNs,
        array $attributes,
        int $statusCode,
        ?string $statusMessage,
    ): void {
        $span = [
            'traceId' => $this->traceId,
            'spanId' => $spanId,
            'name' => $name,
            'kind' => $kind,
            'startTimeUnixNano' => $startNs,
            'endTimeUnixNano' => $endNs,
            'attributes' => $this->formatAttributes($attributes),
            'status' => array_filter([
                'code' => $statusCode,
                'message' => $statusMessage,
            ], static fn (mixed $v): bool => $v !== null),
        ];

        if ($parentSpanId !== null) {
            $span['parentSpanId'] = $parentSpanId;
        }

        $this->spans[] = $span;
    }

    /**
     * @param array<string, scalar|bool> $attrs
     * @return list<array<string, mixed>>
     */
    private function formatAttributes(array $attrs): array
    {
        $out = [];
        foreach ($attrs as $key => $val) {
            if (is_bool($val)) {
                $out[] = ['key' => $key, 'value' => ['boolValue' => $val]];
            } elseif (is_int($val)) {
                $out[] = ['key' => $key, 'value' => ['intValue' => (string) $val]];
            } elseif (is_float($val)) {
                $out[] = ['key' => $key, 'value' => ['doubleValue' => $val]];
            } else {
                $out[] = ['key' => $key, 'value' => ['stringValue' => (string) $val]];
            }
        }

        return $out;
    }

    private function nowUnixNano(): string
    {
        $now = microtime(true);
        $sec = (int) floor($now);
        $nsec = (int) round(($now - $sec) * 1_000_000_000);

        return sprintf('%d%09d', $sec, $nsec);
    }
}
