<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Antwortet beim Ratenlimit des MCP-Endpunkts mit einem JSON-RPC-Fehler statt `{"message":"Too Many Attempts."}`.
 *
 * MCP-Clients werten nur JSON-RPC aus; ein nackter 429 bricht die Sitzung ab. Die Antwort trägt
 * weiterhin `Retry-After`, `data.retry_after` nennt die Wartezeit in Sekunden.
 * Muss VOR `throttle:mcp` stehen.
 */
class McpRateLimitResponse
{
    public const CODE = -32029;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== Response::HTTP_TOO_MANY_REQUESTS) {
            return $response;
        }

        $retryAfter = (int) ($response->headers->get('Retry-After') ?? 60);
        $id = $request->json('id');

        $rpc = new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => is_string($id) || is_int($id) ? $id : null,
            'error' => [
                'code' => self::CODE,
                'message' => "Zu viele Anfragen. Bitte in {$retryAfter} Sekunden erneut versuchen.",
                'data' => ['retry_after' => $retryAfter],
            ],
        ], Response::HTTP_OK);

        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
            if ($response->headers->has($header)) {
                $rpc->headers->set($header, $response->headers->get($header));
            }
        }

        return $rpc;
    }
}
