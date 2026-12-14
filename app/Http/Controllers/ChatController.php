<?php

namespace App\Http\Controllers;

use App\Services\CustomScripts\CustomScriptRenderer;
use App\Services\McpTokens;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Schlanke Seite, die nur die eigenen Skripte mit "Auf der Chat-Seite verwenden" (z. B. Chatbot) lädt.
 * Die App öffnet sie über auth/web-link im In-App-Browser.
 */
class ChatController extends Controller
{
    public function show(Request $request, CustomScriptRenderer $renderer): View
    {
        $snippet = $renderer->chatPageSnippet($request->user());

        abort_if($snippet === null, 404);

        return view('chat', ['snippet' => $snippet]);
    }

    /**
     * Kurzlebiges MCP-Token für den Chatbot des angemeldeten Nutzers.
     *
     * Aufruf aus dem Snippet per `fetch` mit CSRF-Token (Sitzung). Das Token gilt nur für
     * `POST /api/v1/mcp`, nur lesend, und läuft nach `mcp_server.token_lifetime` Minuten ab.
     * Andere Seiten können es nicht abholen: CSRF-Schutz und keine CORS-Freigabe für Web-Routen.
     */
    public function mcpToken(Request $request): JsonResponse
    {
        abort_unless(McpTokens::enabled(), 404);

        $token = McpTokens::create($request->user());

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'mcp_url' => url('api/v1/mcp'),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Sprach-Chat (ElevenLabs): signierte Gesprächs-URL + MCP-Token für den angemeldeten Nutzer.
     *
     * Der API-Key bleibt auf dem Server. Das Token wird erst erzeugt, wenn ElevenLabs die URL geliefert hat;
     * seine Laufzeit kommt aus `mcp_server.token_lifetime` (für den Sprach-Chat höchstens 30 Minuten setzen).
     */
    public function voiceSession(Request $request): JsonResponse
    {
        $config = config('services.elevenlabs');

        abort_unless(McpTokens::enabled() && filled($config['api_key'] ?? null) && filled($config['agent_id'] ?? null), 404);

        try {
            $response = Http::baseUrl($config['base_url'])
                ->withHeaders(['xi-api-key' => $config['api_key']])
                ->acceptJson()
                ->timeout(10)
                ->get('/v1/convai/conversation/get-signed-url', ['agent_id' => $config['agent_id']]);
            $signedUrl = $response->successful() ? $response->json('signed_url') : null;
            $status = $response->status();
        } catch (\Throwable) {
            $signedUrl = null;
            $status = 'keine Verbindung';
        }

        if (! is_string($signedUrl) || $signedUrl === '') {
            Log::warning('Sprach-Chat: signierte URL von ElevenLabs nicht erhalten', ['status' => $status]);

            return response()->json(['message' => 'Der Sprach-Chat ist gerade nicht erreichbar.'], 502);
        }

        $token = McpTokens::create($request->user());

        return response()->json([
            'signedUrl' => $signedUrl,
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }
}
