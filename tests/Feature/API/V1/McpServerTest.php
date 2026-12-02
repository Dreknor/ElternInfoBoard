<?php

namespace Tests\Feature\API\V1;

use App\Mcp\ToolCatalog;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

class McpServerTest extends AppApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mcp_server.enabled' => true]);
    }

    private function rpc(string $method, array $params = [], int $id = 1)
    {
        return $this->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], [
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    private function tool(string $tool, array $arguments = [])
    {
        return $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
    }

    /** @test */
    public function requires_authentication(): void
    {
        $this->rpc('tools/list')->assertUnauthorized();
    }

    /** @test */
    public function blocks_users_that_must_change_their_password(): void
    {
        Sanctum::actingAs($this->parentIn($this->group(), ['changePassword' => true]), ['*']);

        $this->rpc('tools/list')->assertForbidden();
    }

    /** @test */
    public function every_tool_maps_to_an_existing_get_only_api_route(): void
    {
        foreach (ToolCatalog::all() as $tool) {
            $path = (new \ReflectionProperty($tool, 'path'))->getValue($tool);
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $path);

            $this->assertNotNull($route, "Route fehlt für {$tool->name()}: {$path}");
            $this->assertSame([], array_diff($route->methods(), ['GET', 'HEAD']), "{$tool->name()} ist nicht readonly");
        }
    }

    /** @test */
    public function lists_only_read_only_tools(): void
    {
        Sanctum::actingAs($this->parentIn($this->group()), ['*']);

        $tools = $this->rpc('tools/list', ['per_page' => 100])->assertOk()->json('result.tools');

        $this->assertNotEmpty($tools);
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
        }
    }

    /** @test */
    public function posts_are_limited_to_the_users_groups(): void
    {
        $group = $this->group();
        $user = $this->parentIn($group);
        $visible = $this->postIn($group);
        $hidden = $this->postIn($this->group('Andere'));
        Sanctum::actingAs($user, ['*']);

        $list = $this->tool('list_posts')->assertOk()->json('result');
        $this->assertFalse($list['isError'] ?? false);
        $ids = array_column(json_decode($list['content'][0]['text'], true)['data'], 'id');
        $this->assertSame([$visible->id], $ids);

        $denied = $this->tool('get_post', ['post' => $hidden->id])->json('result');
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('403', $denied['content'][0]['text']);
    }

    /** @test */
    public function reading_does_not_modify_data_and_context_is_restored(): void
    {
        $group = $this->group();
        $user = $this->parentIn($group);
        $post = $this->postIn($group, ['read_receipt' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->tool('get_post', ['post' => $post->id])->assertOk();

        $this->assertDatabaseMissing('read_receipts', ['post_id' => $post->id, 'user_id' => $user->id]);
        $this->assertSame($user->id, auth('sanctum')->id());
    }

    /** @test */
    public function rejects_unknown_and_invalid_arguments(): void
    {
        Sanctum::actingAs($this->parentIn($this->group()), ['*']);

        $this->assertTrue($this->tool('list_posts', ['foo' => 'bar'])->json('result.isError'));
        $this->assertTrue($this->tool('get_post', ['post' => '../../me'])->json('result.isError'));
        $this->assertTrue($this->tool('get_post')->json('result.isError'));
    }

    /** @test */
    public function child_data_is_limited_to_own_children(): void
    {
        $group = $this->group();
        $user = $this->parentIn($group);
        $own = $this->childOf($user, $group);
        $foreign = $this->childOf($this->parentIn($group), $group);
        Sanctum::actingAs($user, ['*']);

        $this->assertFalse($this->tool('get_stundenplan', ['child' => $own->id])->json('result.isError') ?? false);
        $this->assertTrue($this->tool('get_stundenplan', ['child' => $foreign->id])->json('result.isError'));
    }

    /** @test */
    public function vertretungsplan_omits_absence_reasons(): void
    {
        $user = $this->parentIn($this->group());
        \Spatie\Permission\Models\Permission::findOrCreate('view vertretungsplan', 'web');
        \Spatie\Permission\Models\Permission::findOrCreate('view vertretungsplan all', 'web');
        $user->givePermissionTo('view vertretungsplan');
        \App\Model\VertretungsplanAbsence::create(['absence_id' => 1, 'name' => 'Frau X', 'start_date' => today(), 'end_date' => today(), 'reason' => 'Krank']);
        Sanctum::actingAs($user, ['*']);

        $result = $this->tool('get_vertretungsplan')->assertOk()->json('result');

        $this->assertFalse($result['isError'] ?? false);
        $absences = json_decode($result['content'][0]['text'], true)['data']['absences'];
        $this->assertSame('Frau X', $absences[0]['name']);
        $this->assertArrayNotHasKey('reason', $absences[0]);
        $this->assertStringNotContainsString('Krank', $result['content'][0]['text']);

        // Auch die App bekommt den Grund nicht.
        $this->assertArrayNotHasKey('reason', $this->getJson('/api/v1/vertretungsplan')->assertOk()->json('data.absences.0'));
        $this->assertArrayNotHasKey('reason', $this->getJson('/api/vertretungsplan')->assertOk()->json('absences.0'));
    }

    /** @test */
    public function messenger_messages_are_readable_without_marking_them_as_read(): void
    {
        $group = $this->group();
        $user = $this->parentIn($group);
        $other = $this->parentIn($group);
        \Spatie\Permission\Models\Permission::findOrCreate('use messenger', 'web');
        $user->givePermissionTo('use messenger');

        $conversation = \App\Model\Conversation::create(['type' => 'direct', 'created_by' => $other->id, 'is_active' => true]);
        $conversation->users()->attach([$user->id => ['joined_at' => now()->subDay()], $other->id => ['joined_at' => now()->subDay()]]);
        $message = $conversation->messages()->create(['sender_id' => $other->id, 'body' => 'Hallo', 'type' => 'file']);
        $message->addMediaFromString('inhalt')->usingFileName('Elternbrief.pdf')->toMediaCollection('message-attachments');
        Sanctum::actingAs($user, ['*']);

        $result = $this->tool('get_messenger_messages', ['conversation' => $conversation->id])->assertOk()->json('result');

        $this->assertFalse($result['isError'] ?? false);
        $data = json_decode($result['content'][0]['text'], true)['data'];
        $this->assertSame('Hallo', $data[0]['body']);
        $this->assertSame('Elternbrief.pdf', $data[0]['attachment']['filename']);
        $this->assertNull($conversation->users()->find($user->id)->pivot->last_read_at);

        $foreign = \App\Model\Conversation::create(['type' => 'direct', 'created_by' => $other->id, 'is_active' => true]);
        $foreign->users()->attach([$other->id => ['joined_at' => now()]]);
        $this->assertTrue($this->tool('get_messenger_messages', ['conversation' => $foreign->id])->json('result.isError'));
    }

    /** @test */
    public function post_attachment_names_are_included(): void
    {
        $group = $this->group();
        $user = $this->parentIn($group);
        $post = $this->postIn($group);
        $post->addMediaFromString('inhalt')->usingFileName('Plan.pdf')->toMediaCollection('files');
        Sanctum::actingAs($user, ['*']);

        $result = $this->tool('get_post', ['post' => $post->id])->json('result');

        $this->assertFalse($result['isError'] ?? false);
        $this->assertStringContainsString('Plan.pdf', $result['content'][0]['text']);
    }

    /** @test */
    public function responses_carry_structured_content_in_a_uniform_envelope(): void
    {
        Sanctum::actingAs($this->parentIn($this->group()), ['*']);

        $tool = collect($this->rpc('tools/list')->json('result.tools'))->firstWhere('name', 'get_profile');
        $this->assertSame(['data'], $tool['outputSchema']['required']);

        $result = $this->tool('get_profile')->assertOk()->json('result');
        $this->assertArrayHasKey('data', $result['structuredContent']);
        $this->assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true));

        $this->assertSame(['data' => ['losung' => 'x']], \App\Mcp\Tools\ApiEndpointTool::normalize(['losung' => 'x']));
        $this->assertSame(['data' => [1, 2]], \App\Mcp\Tools\ApiEndpointTool::normalize([1, 2]));
        $this->assertSame(['data' => ['a' => 1], 'count' => 1], \App\Mcp\Tools\ApiEndpointTool::normalize(['success' => true, 'data' => ['a' => 1], 'count' => 1]));
    }

    /** @test */
    public function all_tools_are_listed_on_one_page(): void
    {
        Sanctum::actingAs($this->parentIn($this->group()), ['*']);

        $result = $this->rpc('tools/list')->assertOk()->json('result');

        $this->assertCount(count(ToolCatalog::tools()), $result['tools']);
        $this->assertArrayNotHasKey('nextCursor', $result);
    }

    /** @test */
    public function links_use_the_host_of_the_mcp_request(): void
    {
        $group = $this->group();
        $user = $this->parentIn($group);
        $post = $this->postIn($group);
        $post->addMediaFromString('inhalt')->usingFileName('Plan.pdf')->toMediaCollection('files');
        Sanctum::actingAs($user, ['*']);

        $text = $this->postJson('https://eltern.example.org/api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_post', 'arguments' => ['post' => $post->id]],
        ], ['Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.content.0.text');

        $this->assertStringContainsString('https:\/\/eltern.example.org\/', json_encode(json_decode($text, true), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('localhost', $text);
    }

    /** @test */
    public function mcp_endpoint_sends_no_cors_headers(): void
    {
        Sanctum::actingAs($this->parentIn($this->group()), ['*']);

        $response = $this->withHeader('Origin', 'https://evil.example')->rpc('tools/list')->assertOk();

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('X-Powered-By'));
    }

    /** @test */
    public function rate_limit_answers_with_a_json_rpc_error(): void
    {
        $request = \Illuminate\Http\Request::create('/api/v1/mcp', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list']));
        $limited = new \Illuminate\Http\JsonResponse(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => 42]);

        $response = (new \App\Http\Middleware\McpRateLimitResponse)->handle($request, fn () => $limited);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('42', $response->headers->get('Retry-After'));
        $body = json_decode($response->getContent(), true);
        $this->assertSame(7, $body['id']);
        $this->assertSame(\App\Http\Middleware\McpRateLimitResponse::CODE, $body['error']['code']);
        $this->assertSame(42, $body['error']['data']['retry_after']);
    }

    /** @test */
    public function validation_errors_are_german_and_prefixed(): void
    {
        Sanctum::actingAs($this->parentIn($this->group()), ['*']);

        $result = $this->tool('list_termine', ['from' => 'gestern'])->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('Fehler 422: Das Format von Startdatum ist ungültig.', $result['content'][0]['text']);
    }
}
