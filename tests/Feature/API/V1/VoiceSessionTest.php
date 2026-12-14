<?php

namespace Tests\Feature\API\V1;

use App\Services\McpTokens;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/**
 * Sprach-Chat (ElevenLabs): `POST /chat/voice-session` liefert eine signierte URL und ein MCP-Token –
 * nur auf freigeschalteten Instanzen und nur, wenn ElevenLabs die URL geliefert hat.
 */
class VoiceSessionTest extends AppApiTestCase
{
    private const SIGNED_URL = 'wss://api.elevenlabs.io/v1/convai/conversation?agent_id=agent_123&conversation_signature=sig';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mcp_server.enabled' => true,
            'mcp_server.token_lifetime' => 30,
            'services.elevenlabs' => [
                'api_key' => 'sk_test',
                'agent_id' => 'agent_123',
                'base_url' => 'https://api.elevenlabs.io',
            ],
        ]);
    }

    /** @test */
    public function returns_signed_url_and_read_only_mcp_token(): void
    {
        Http::fake(['api.elevenlabs.io/*' => Http::response(['signed_url' => self::SIGNED_URL])]);
        $user = $this->parentIn($this->group());

        $response = $this->actingAs($user)->postJson('/chat/voice-session')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(self::SIGNED_URL, $response->json('signedUrl'));
        $this->assertNotEmpty($response->json('token'));
        $this->assertNotEmpty($response->json('expires_at'));

        $stored = $user->tokens()->latest('id')->first();
        $this->assertSame([McpTokens::ABILITY, McpTokens::READ], $stored->abilities);
        $this->assertEqualsWithDelta(now()->addMinutes(30)->timestamp, $stored->expires_at->timestamp, 5);

        Http::assertSent(fn (ClientRequest $request) => $request->hasHeader('xi-api-key', 'sk_test')
            && str_starts_with($request->url(), 'https://api.elevenlabs.io/v1/convai/conversation/get-signed-url')
            && $request['agent_id'] === 'agent_123');
    }

    /** @test */
    public function is_hidden_unless_mcp_and_elevenlabs_are_configured(): void
    {
        Http::fake();
        $user = $this->parentIn($this->group());

        $this->postJson('/chat/voice-session')->assertUnauthorized();

        config(['services.elevenlabs.agent_id' => null]);
        $this->actingAs($user)->postJson('/chat/voice-session')->assertNotFound();

        config(['services.elevenlabs.agent_id' => 'agent_123', 'mcp_server.enabled' => false]);
        $this->actingAs($user)->postJson('/chat/voice-session')->assertNotFound();

        Http::assertNothingSent();
        $this->assertSame(0, $user->tokens()->count());
    }

    /** @test */
    public function creates_no_token_when_elevenlabs_fails(): void
    {
        Http::fake(['api.elevenlabs.io/*' => Http::response(['detail' => 'invalid api key'], 401)]);
        $user = $this->parentIn($this->group());

        $this->actingAs($user)->postJson('/chat/voice-session')
            ->assertStatus(502)
            ->assertJson(['message' => 'Der Sprach-Chat ist gerade nicht erreichbar.'])
            ->assertJsonMissingPath('token');

        $this->assertSame(0, $user->tokens()->count());
    }
}
