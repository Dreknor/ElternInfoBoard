<?php

namespace Tests\Feature;

use App\Model\Conversation;
use App\Model\Message;
use App\Model\User;
use App\Settings\MessengerSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * B-110: Lesestatus und Reaktionen im Messenger.
 */
class MessengerReadReactionsTest extends TestCase
{
    use RefreshDatabase;

    private User $parentA;

    private User $parentB;

    private User $parentC;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('use messenger', 'web');
        Permission::findOrCreate('moderate messages', 'web');
        DB::table('reactions')->insert([['name' => 'like'], ['name' => 'love'], ['name' => 'haha']]);

        foreach (['parentA', 'parentB', 'parentC', 'staff'] as $key) {
            $this->{$key} = User::factory()->create(['password_changed_at' => now()]);
            $this->{$key}->givePermissionTo('use messenger');
        }
        $this->staff->givePermissionTo('moderate messages');
    }

    private function conversation(string $type, User ...$members): Conversation
    {
        $conv = Conversation::create(['type' => $type, 'title' => $type === 'group' ? 'Klasse 3a' : null, 'created_by' => $members[0]->id, 'is_active' => true]);
        foreach ($members as $m) {
            $conv->users()->attach($m->id, ['joined_at' => now()->subHour()]);
        }

        return $conv;
    }

    private function message(Conversation $conv, User $sender, string $body = 'Hallo', $at = null): Message
    {
        $m = Message::create(['conversation_id' => $conv->id, 'sender_id' => $sender->id, 'body' => $body, 'type' => 'text']);
        if ($at) {
            $m->created_at = $at;
            $m->save();
        }

        return $m;
    }

    private function readAt(Conversation $conv, User $user, $at): void
    {
        $conv->users()->updateExistingPivot($user->id, ['last_read_at' => $at]);
    }

    #[Test]
    public function direct_chat_shows_read_status_for_own_messages_only(): void
    {
        $conv = $this->conversation('direct', $this->parentA, $this->parentB);
        $mine = $this->message($conv, $this->parentA, 'Von mir', now()->subMinutes(10));
        $theirs = $this->message($conv, $this->parentB, 'Von B', now()->subMinutes(9));

        Sanctum::actingAs($this->parentA);
        $res = $this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk();
        $byId = collect($res->json('data'))->keyBy('id');
        $this->assertSame(['count' => 0, 'total' => 1], $byId[$mine->id]['read']);
        $this->assertNull($byId[$theirs->id]['read']);
        $this->assertTrue($res->json('meta.read_receipts'));
        $this->assertTrue($res->json('meta.can_see_names'));

        // B öffnet den Chat → gelesen
        Sanctum::actingAs($this->parentB);
        $this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk();

        Sanctum::actingAs($this->parentA);
        $res = $this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk();
        $this->assertSame(['count' => 1, 'total' => 1], collect($res->json('data'))->firstWhere('id', $mine->id)['read']);
    }

    #[Test]
    public function group_counts_only_members_who_joined_before_the_message(): void
    {
        $conv = $this->conversation('group', $this->parentA, $this->parentB, $this->staff);
        $m = $this->message($conv, $this->parentA, 'Gruppe', now()->subMinutes(10));
        $this->readAt($conv, $this->parentB, now()->subMinutes(5));
        $this->readAt($conv, $this->staff, now()->subMinutes(20)); // vor dem Senden gelesen
        // C kommt später dazu und zählt nicht als Empfänger
        $conv->users()->attach($this->parentC->id, ['joined_at' => now()->subMinutes(2), 'last_read_at' => now()]);

        Sanctum::actingAs($this->parentA);
        $res = $this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk();
        $this->assertSame(['count' => 1, 'total' => 2], $res->json('data.0.read'));
        $this->assertFalse($res->json('meta.can_see_names'));
    }

    #[Test]
    public function names_in_group_chats_only_for_moderators(): void
    {
        $conv = $this->conversation('group', $this->parentA, $this->parentB, $this->staff);
        $m = $this->message($conv, $this->parentA, 'Gruppe', now()->subMinutes(10));
        $this->readAt($conv, $this->parentB, now());

        Sanctum::actingAs($this->parentA);
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'like'])->assertOk();
        $this->getJson("/api/v1/messenger/messages/{$m->id}/details")->assertForbidden();

        Sanctum::actingAs($this->staff);
        $res = $this->getJson("/api/v1/messenger/messages/{$m->id}/details")->assertOk();
        $this->assertSame([$this->parentB->name], array_column($res->json('data.read_by'), 'name'));
        $this->assertSame([$this->staff->name], array_column($res->json('data.unread_by'), 'name'));
        $this->assertSame([['id' => $this->parentA->id, 'name' => $this->parentA->name, 'can_message' => false, 'reaction' => 'like']], $res->json('data.reactions'));

        // Kein Mitglied → kein Zugriff, auch nicht als Moderator
        $other = User::factory()->create(['password_changed_at' => now()]);
        $other->givePermissionTo(['use messenger', 'moderate messages']);
        Sanctum::actingAs($other);
        $this->getJson("/api/v1/messenger/messages/{$m->id}/details")->assertForbidden();
    }

    #[Test]
    public function names_in_direct_chats_for_members(): void
    {
        $conv = $this->conversation('direct', $this->parentA, $this->parentB);
        $m = $this->message($conv, $this->parentA, 'Hi', now()->subMinute());

        Sanctum::actingAs($this->parentA);
        $this->getJson("/api/v1/messenger/messages/{$m->id}/details")->assertOk()
            ->assertJsonPath('data.unread_by.0.name', $this->parentB->name);
    }

    #[Test]
    public function one_reaction_per_person_replace_and_remove(): void
    {
        $conv = $this->conversation('group', $this->parentA, $this->parentB);
        $m = $this->message($conv, $this->parentA);

        Sanctum::actingAs($this->parentB);
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'like'])
            ->assertOk()->assertJsonPath('data.counts.like', 1)->assertJsonPath('data.mine', 'like');
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'love'])
            ->assertOk()->assertJsonPath('data.counts.love', 1)->assertJsonMissingPath('data.counts.like');
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'unbekannt'])->assertStatus(422);

        Sanctum::actingAs($this->parentA);
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'love'])->assertOk()
            ->assertJsonPath('data.counts.love', 2);
        $res = $this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk();
        $this->assertSame(['counts' => ['love' => 2], 'mine' => 'love'], $res->json('data.0.reactions'));
        $this->assertSame(['like', 'love', 'haha'], $res->json('meta.reactions.available'));

        $this->deleteJson("/api/v1/messenger/messages/{$m->id}/reactions")->assertOk()
            ->assertJsonPath('data.counts.love', 1)->assertJsonPath('data.mine', null);
    }

    #[Test]
    public function non_members_cannot_react(): void
    {
        $conv = $this->conversation('group', $this->parentA, $this->parentB);
        $m = $this->message($conv, $this->parentA);

        Sanctum::actingAs($this->parentC);
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'like'])->assertForbidden();
    }

    #[Test]
    public function settings_switch_features_off(): void
    {
        $settings = app(MessengerSetting::class);
        $settings->read_receipts = false;
        $settings->allow_reactions = false;
        $settings->save();

        $conv = $this->conversation('direct', $this->parentA, $this->parentB);
        $m = $this->message($conv, $this->parentA);

        Sanctum::actingAs($this->parentA);
        $res = $this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk();
        $this->assertNull($res->json('data.0.read'));
        $this->assertNull($res->json('data.0.reactions'));
        $this->assertFalse($res->json('meta.read_receipts'));
        $this->assertFalse($res->json('meta.reactions.enabled'));

        Sanctum::actingAs($this->parentB);
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'like'])->assertForbidden();
    }

    #[Test]
    public function sent_message_contains_read_and_reactions(): void
    {
        $conv = $this->conversation('group', $this->parentA, $this->parentB, $this->parentC);

        Sanctum::actingAs($this->parentA);
        $this->postJson("/api/v1/messenger/conversations/{$conv->id}/messages", ['body' => 'Neu'])
            ->assertCreated()
            ->assertJsonPath('data.read', ['count' => 0, 'total' => 2])
            ->assertJsonPath('data.reactions.mine', null);
    }

    #[Test]
    public function force_delete_removes_reactions(): void
    {
        $conv = $this->conversation('group', $this->parentA, $this->parentB);
        $m = $this->message($conv, $this->parentA);
        Sanctum::actingAs($this->parentB);
        $this->postJson("/api/v1/messenger/messages/{$m->id}/reactions", ['reaction' => 'like'])->assertOk();

        $m->forceDelete();
        $this->assertSame(0, DB::table('reactables')->where('reactable_type', Message::class)->count());
    }

    #[Test]
    public function web_view_shows_status_and_toggles_reaction(): void
    {
        $this->withoutVite();
        $conv = $this->conversation('group', $this->parentA, $this->parentB, $this->staff);
        $m = $this->message($conv, $this->parentA, 'Web', now()->subMinutes(10));
        $this->readAt($conv, $this->parentB, now());

        $this->actingAs($this->parentB)->post(route('messenger.react', $m), ['reaction' => 'haha'])
            ->assertRedirect(route('messenger.show', $conv).'#msg-'.$m->id);

        $this->actingAs($this->parentA)->get(route('messenger.show', $conv))->assertOk()
            ->assertSee('Gelesen von 1/2')
            ->assertSee('😄')
            ->assertDontSee('Gelesen von: '.$this->parentB->name);

        // Mitarbeitende sehen in Gruppen, wer reagiert hat (Tooltip)
        $this->actingAs($this->staff)->get(route('messenger.show', $conv))->assertOk()
            ->assertSee('title="'.e($this->parentB->name), false);

                // Gleiche Reaktion erneut → entfernt
        $this->actingAs($this->parentB)->post(route('messenger.react', $m), ['reaction' => 'haha']);
        $this->assertSame(0, DB::table('reactables')->count());
    }

    private function sharedGroup(User ...$users): void
    {
        $groupId = DB::table('groups')->insertGetId(['name' => 'Klasse 3a', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($users as $u) {
            DB::table('group_user')->insert(['group_id' => $groupId, 'user_id' => $u->id]);
        }
    }

    #[Test]
    public function sender_name_can_open_direct_chat_in_groups(): void
    {
        $this->sharedGroup($this->parentA, $this->parentB, $this->staff);
        $this->parentB->update(['messenger_discoverable' => true]);
        $this->staff->update(['messenger_discoverable' => false]);
        $conv = $this->conversation('group', $this->parentA, $this->parentB, $this->staff, $this->parentC);
        $fromB = $this->message($conv, $this->parentB, 'B');
        $fromStaff = $this->message($conv, $this->staff, 'Staff');
        $fromC = $this->message($conv, $this->parentC, 'C'); // keine gemeinsame Gruppe
        $mine = $this->message($conv, $this->parentA, 'A');

        Sanctum::actingAs($this->parentA);
        $byId = collect($this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($byId[$fromB->id]['sender']['can_message']);
        $this->assertFalse($byId[$fromStaff->id]['sender']['can_message']);
        $this->assertFalse($byId[$fromC->id]['sender']['can_message']);
        $this->assertFalse($byId[$mine->id]['sender']['can_message']);

        // Im Direktchat nie (man ist schon dort)
        $direct = $this->conversation('direct', $this->parentA, $this->parentB);
        $m = $this->message($direct, $this->parentB, 'Hi');
        $this->assertFalse($this->getJson("/api/v1/messenger/conversations/{$direct->id}/messages")->json('data.0.sender.can_message'));

        // Blockierung (in beide Richtungen) verhindert den Direktchat
        \App\Model\MessengerBlock::create(['user_id' => $this->parentB->id, 'blocked_user_id' => $this->parentA->id]);
        $this->assertFalse(collect($this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->json('data'))->firstWhere('id', $fromB->id)['sender']['can_message']);
        \App\Model\MessengerBlock::query()->delete();

                // Abgeschaltete Direktnachrichten
        $settings = app(MessengerSetting::class);
        $settings->allow_direct_messages = false;
        $settings->save();
        $this->assertFalse(collect($this->getJson("/api/v1/messenger/conversations/{$conv->id}/messages")->json('data'))->firstWhere('id', $fromB->id)['sender']['can_message']);
    }
}
