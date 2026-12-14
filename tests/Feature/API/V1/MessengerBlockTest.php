<?php

namespace Tests\Feature\API\V1;

use App\Model\Conversation;
use App\Model\MessengerBlock;
use App\Model\Notification;
use App\Model\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ActivatesModules;

/**
 * B-2: Personen im Messenger blockieren (Apple-Richtlinie 1.2).
 */
class MessengerBlockTest extends AppApiTestCase
{
    use ActivatesModules;

    private User $me;

    private User $other;

    private User $third;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('use messenger', 'web');
        DB::table('settings')->where('group', 'messenger')->delete();
        DB::table('settings')->insert([
            ['group' => 'messenger', 'name' => 'auto_delete_days', 'payload' => json_encode(90)],
            ['group' => 'messenger', 'name' => 'max_message_length', 'payload' => json_encode(2000)],
            ['group' => 'messenger', 'name' => 'allow_direct_messages', 'payload' => json_encode(true)],
            ['group' => 'messenger', 'name' => 'allow_file_uploads', 'payload' => json_encode(true)],
            ['group' => 'messenger', 'name' => 'max_file_size_mb', 'payload' => json_encode(10)],
        ]);

        $group = $this->group();
        $this->me = $this->parentIn($group, ['name' => 'Anna Ich', 'messenger_discoverable' => true]);
        $this->other = $this->parentIn($group, ['name' => 'Bernd Bauer', 'messenger_discoverable' => true]);
        $this->third = $this->parentIn($group, ['name' => 'Bettina Dritte', 'messenger_discoverable' => true]);
        foreach ([$this->me, $this->other, $this->third] as $user) {
            $user->givePermissionTo('use messenger');
        }
    }

    private function direct(User $a, User $b): Conversation
    {
        $conversation = Conversation::create(['type' => 'direct', 'created_by' => $a->id, 'is_active' => true]);
        $conversation->users()->attach([$a->id, $b->id]);

        return $conversation;
    }

    private function groupChat(User ...$users): Conversation
    {
        $conversation = Conversation::create(['type' => 'group', 'title' => 'Klassenchat', 'created_by' => $users[0]->id, 'is_active' => true]);
        $conversation->users()->attach(collect($users)->pluck('id')->all());

        return $conversation;
    }

    /** @test */
    public function block_list_block_and_unblock(): void
    {
        Sanctum::actingAs($this->me);

        $this->getJson('/api/v1/messenger/blocks')->assertOk()->assertExactJson(['data' => []]);

        $this->postJson("/api/v1/messenger/users/{$this->other->id}/block")
            ->assertStatus(201)->assertExactJson(['message' => 'Person blockiert.']);
        // idempotent
        $this->postJson("/api/v1/messenger/users/{$this->other->id}/block")
            ->assertStatus(201)->assertExactJson(['message' => 'Person blockiert.']);
        $this->assertSame(1, MessengerBlock::count());

        $this->getJson('/api/v1/messenger/blocks')->assertOk()
            ->assertExactJson(['data' => [['id' => $this->other->id, 'name' => 'Bernd Bauer']]]);

        $this->deleteJson("/api/v1/messenger/users/{$this->other->id}/block")
            ->assertOk()->assertExactJson(['message' => 'Blockierung aufgehoben.']);
        $this->getJson('/api/v1/messenger/blocks')->assertOk()->assertExactJson(['data' => []]);
    }

    /** @test */
    public function blocking_oneself_is_rejected(): void
    {
        Sanctum::actingAs($this->me);

        $this->postJson("/api/v1/messenger/users/{$this->me->id}/block")->assertStatus(422);
        $this->assertSame(0, MessengerBlock::count());
    }

    /** @test */
    public function messages_of_blocked_person_are_hidden_and_not_unread(): void
    {
        $chat = $this->groupChat($this->me, $this->other, $this->third);
        $chat->messages()->create(['sender_id' => $this->third->id, 'body' => 'Hallo zusammen', 'type' => 'text']);
        $chat->messages()->create(['sender_id' => $this->other->id, 'body' => 'Unfreundlich', 'type' => 'text']);
        MessengerBlock::create(['user_id' => $this->me->id, 'blocked_user_id' => $this->other->id]);
        Sanctum::actingAs($this->me);

        $this->getJson('/api/v1/messenger/conversations')->assertOk()
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('meta.unread', 1)
            ->assertJsonPath('data.0.partner', null)
            ->assertJsonPath('data.0.blocked', false)
            ->assertJsonPath('data.0.latest_message.body', null)
            ->assertJsonPath('data.0.latest_message.sender', 'Bernd Bauer');
        $this->getJson('/api/v1/messenger/unread-count')->assertJsonPath('data.unread', 1);

        $this->getJson("/api/v1/messenger/conversations/{$chat->id}/messages")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Hallo zusammen');

        // Die blockierte Person sieht weiterhin alles
        Sanctum::actingAs($this->other);
        $this->getJson("/api/v1/messenger/conversations/{$chat->id}/messages")->assertOk()->assertJsonCount(2, 'data');
    }

    /** @test */
    public function conversations_contain_partner_and_blocked_flag(): void
    {
        $chat = $this->direct($this->me, $this->other);
        MessengerBlock::create(['user_id' => $this->me->id, 'blocked_user_id' => $this->other->id]);

        Sanctum::actingAs($this->me);
        $this->getJson('/api/v1/messenger/conversations')->assertOk()
            ->assertJsonPath('data.0.id', $chat->id)
            ->assertJsonPath('data.0.partner', ['id' => $this->other->id, 'name' => 'Bernd Bauer'])
            ->assertJsonPath('data.0.blocked', true);

        // Gegenseite: blockiert ist nur, wen ich selbst blockiert habe
        Sanctum::actingAs($this->other);
        $this->getJson('/api/v1/messenger/conversations')->assertOk()
            ->assertJsonPath('data.0.partner.id', $this->me->id)
            ->assertJsonPath('data.0.blocked', false);
    }

    /** @test */
    public function no_messages_in_blocked_direct_chat_in_both_directions(): void
    {
        $chat = $this->direct($this->me, $this->other);
        MessengerBlock::create(['user_id' => $this->me->id, 'blocked_user_id' => $this->other->id]);

        Sanctum::actingAs($this->other);
        $this->postJson("/api/v1/messenger/conversations/{$chat->id}/messages", ['body' => 'Hallo?'])
            ->assertStatus(403)->assertJsonPath('message', 'Sie können dieser Person keine Nachrichten senden.');

        Sanctum::actingAs($this->me);
        $this->postJson("/api/v1/messenger/conversations/{$chat->id}/messages", ['body' => 'Hallo?'])
            ->assertStatus(403)->assertJsonPath('message', 'Sie können dieser Person keine Nachrichten senden.');
        $this->postJson("/api/v1/messenger/direct/{$this->other->id}")
            ->assertStatus(403)->assertJsonPath('message', 'Sie können dieser Person keine Nachrichten senden.');

        $this->deleteJson("/api/v1/messenger/users/{$this->other->id}/block")->assertOk();
        $this->postJson("/api/v1/messenger/conversations/{$chat->id}/messages", ['body' => 'Wieder da'])->assertStatus(201);
    }

    /** @test */
    public function search_hides_blocked_people_in_both_directions(): void
    {
        MessengerBlock::create(['user_id' => $this->other->id, 'blocked_user_id' => $this->me->id]);
        Sanctum::actingAs($this->me);

        $names = collect($this->getJson('/api/v1/messenger/users?q=B')->assertOk()->json('data'))->pluck('name');
        $this->assertSame([], $names->all(), 'Suche mit nur einem Zeichen liefert nichts');

        $names = collect($this->getJson('/api/v1/messenger/users?q=Be')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Bettina Dritte'], $names);

        Sanctum::actingAs($this->other);
        $names = collect($this->getJson('/api/v1/messenger/users?q=An')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame([], $names);
    }

    /** @test */
    public function blocked_sender_triggers_no_notification(): void
    {
        $this->activateModule('Eltern-Nachrichten');
        $chat = $this->groupChat($this->me, $this->other, $this->third);
        MessengerBlock::create(['user_id' => $this->me->id, 'blocked_user_id' => $this->other->id]);

        Sanctum::actingAs($this->other);
        $this->postJson("/api/v1/messenger/conversations/{$chat->id}/messages", ['body' => 'Hallo'])->assertStatus(201);

        $this->assertSame(0, Notification::where('user_id', $this->me->id)->where('type', 'messenger')->count());
        $this->assertSame(1, Notification::where('user_id', $this->third->id)->where('type', 'messenger')->count());
    }

    /** @test */
    public function web_messenger_can_block_and_unblock_in_direct_chat(): void
    {
        $chat = $this->direct($this->me, $this->other);
        $chat->messages()->create(['sender_id' => $this->other->id, 'body' => 'Unfreundliche Nachricht', 'type' => 'text']);
        $this->me->forceFill(['password_changed_at' => now()])->save();
        $this->withoutVite();
        $this->actingAs($this->me);

        $this->get(route('messenger.show', $chat))->assertOk()
            ->assertSee('Blockieren')->assertSee('Unfreundliche Nachricht');

        $this->post(route('messenger.block', $this->other->id))->assertRedirect();
        $this->assertTrue(MessengerBlock::isBlocked($this->me->id, $this->other->id));

        $this->get(route('messenger.show', $chat))->assertOk()
            ->assertSee('Freigeben')
            ->assertDontSee('Unfreundliche Nachricht')
            ->assertSee('Sie können dieser Person keine Nachrichten senden.');
        $this->post(route('messenger.send', $chat), ['body' => 'Hallo'])->assertForbidden();

        $this->delete(route('messenger.unblock', $this->other->id))->assertRedirect();
        $this->assertFalse(MessengerBlock::isBlocked($this->me->id, $this->other->id));
    }
}
