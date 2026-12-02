<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keine CORS-Freigabe für den MCP-Endpunkt.
 *
 * Die Standard-CORS-Konfiguration gibt `api/*` mit `Access-Control-Allow-Origin: *` frei. MCP-Clients
 * rufen den Endpunkt serverseitig mit Bearer-Token auf und brauchen das nicht. Steht global VOR
 * `HandleCors`, damit dessen Header hier wieder entfernt werden.
 */
class StripMcpCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is('api/v1/mcp', 'api/v1/mcp/*')) {
            foreach (array_keys($response->headers->all()) as $name) {
                if (str_starts_with($name, 'access-control-')) {
                    $response->headers->remove($name);
                }
            }
        }

        return $response;
    }
}
