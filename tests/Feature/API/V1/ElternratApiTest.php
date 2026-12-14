<?php

namespace Tests\Feature\API\V1;

use App\Http\Controllers\API\V1\ElternratController;
use App\Model\Discussion;
use App\Model\ElternratEvent;
use App\Model\ElternratTask;
use App\Model\Group;
use App\Model\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Elternrat in der App-API (B-73): Themen, Kommentare, Termine, Aufgaben und Dateien
 * mit denselben Rechten wie im Web.
 */
class ElternratApiTest extends AppApiTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Permission::findOrCreate('view elternrat');
        Permission::findOrCreate('delete elternrat file');
        Role::findOrCreate('Elternrat')->givePermissionTo('view elternrat');
        config(['app.directories_elternrat' => ['Allgemein', 'Protokolle']]);
    }

    private function member(bool $manage = false): User
    {
        $user = User::factory()->create(['changePassword' => false]);
        $user->givePermissionTo($manage ? ['view elternrat', 'delete elternrat file'] : ['view elternrat']);

        return $user;
    }

    public function test_without_permission_everything_is_forbidden(): void
    {
        Sanctum::actingAs(User::factory()->create(['changePassword' => false]));

        $this->getJson('/api/v1/elternrat')->assertForbidden();
        $this->postJson('/api/v1/elternrat/discussions', ['header' => 'X', 'text' => 'Y'])->assertForbidden();
        $this->postJson('/api/v1/elternrat/tasks', ['title' => 'X', 'priority' => 'low'])->assertForbidden();
    }

    public function test_member_creates_and_edits_own_discussion_as_plain_text(): void
    {
        $user = $this->member();
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/v1/elternrat/discussions', [
            'header' => 'Sommerfest',
            'text' => "Erste Zeile\nzweite <b>Zeile</b>\n\nNeuer Absatz",
        ])->assertCreated()->json('data.id');

        $discussion = Discussion::findOrFail($id);
        $this->assertSame('<p>Erste Zeile<br>'."\n".'zweite &lt;b&gt;Zeile&lt;/b&gt;</p><p>Neuer Absatz</p>', $discussion->text);
        $this->assertSame($user->id, (int) $discussion->owner);

        $this->getJson("/api/v1/elternrat/discussions/{$id}")
            ->assertOk()
            ->assertJsonPath('data.text', "Erste Zeile\nzweite <b>Zeile</b>\n\nNeuer Absatz")
            ->assertJsonPath('data.text_editable', true)
            ->assertJsonPath('data.can_edit', true)
            ->assertJsonPath('data.can_delete', false);

        $this->putJson("/api/v1/elternrat/discussions/{$id}", ['header' => 'Sommerfest 2027', 'text' => 'Neu'])
            ->assertOk();
        $this->assertSame('<p>Neu</p>', $discussion->fresh()->text);

        // Löschen nur mit „delete elternrat file“
        $this->deleteJson("/api/v1/elternrat/discussions/{$id}")->assertForbidden();
    }

    public function test_foreign_or_formatted_discussions_cannot_be_edited_in_the_app(): void
    {
        $owner = $this->member();
        $formatted = Discussion::create(['header' => 'A', 'text' => '<p><strong>fett</strong></p>', 'owner' => $owner->id, 'sticky' => false]);

        Sanctum::actingAs($this->member());
        $this->putJson("/api/v1/elternrat/discussions/{$formatted->id}", ['header' => 'B', 'text' => 'C'])->assertForbidden();

        Sanctum::actingAs($owner);
        $this->getJson("/api/v1/elternrat/discussions/{$formatted->id}")->assertJsonPath('data.text_editable', false);
        $this->putJson("/api/v1/elternrat/discussions/{$formatted->id}", ['header' => 'B', 'text' => 'C'])->assertStatus(409);
        $this->assertSame('<p><strong>fett</strong></p>', $formatted->fresh()->text);
    }

    public function test_comments_can_be_deleted_by_author_or_manager_only(): void
    {
        $author = $this->member();
        $discussion = Discussion::create(['header' => 'A', 'text' => '<p>B</p>', 'owner' => $author->id, 'sticky' => false]);
        $comment = $discussion->comment(['body' => 'Mein Kommentar'], $author);

        Sanctum::actingAs($this->member());
        $this->deleteJson("/api/v1/elternrat/comments/{$comment->id}")->assertForbidden();

        Sanctum::actingAs($author);
        $this->getJson("/api/v1/elternrat/discussions/{$discussion->id}")->assertJsonPath('data.comments.0.can_delete', true);
        $this->deleteJson("/api/v1/elternrat/comments/{$comment->id}")->assertOk();
        $this->assertNull(\App\Model\Comment::find($comment->id));
    }

    public function test_comment_route_rejects_post_comments(): void
    {
        $manager = $this->member(true);
        $group = $this->group();
        $post = $this->postIn($group);
        $comment = $post->comment(['body' => 'Zur Nachricht'], $manager);

        Sanctum::actingAs($manager);
        $this->deleteJson("/api/v1/elternrat/comments/{$comment->id}")->assertNotFound();
    }

    public function test_tasks_lifecycle(): void
    {
        $creator = $this->member();
        $assignee = $this->member();
        Sanctum::actingAs($creator);

        $id = $this->postJson('/api/v1/elternrat/tasks', [
            'title' => 'Kuchen organisieren',
            'priority' => 'high',
            'assigned_to' => $assignee->id,
            'due_date' => now()->addWeek()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.assigned_to.id', $assignee->id)->json('data.id');

        $this->getJson('/api/v1/elternrat')
            ->assertOk()
            ->assertJsonPath('data.tasks.0.id', $id)
            ->assertJsonPath('data.tasks.0.can_delete', true)
            ->assertJsonCount(0, 'data.aufgaben');

        Sanctum::actingAs($assignee);
        $this->getJson('/api/v1/elternrat')->assertJsonPath('data.aufgaben.0.id', $id)->assertJsonPath('data.tasks.0.can_delete', false);
        $this->patchJson("/api/v1/elternrat/tasks/{$id}", ['status' => 'completed'])->assertOk();
        $this->assertNotNull(ElternratTask::find($id)->completed_at);
        $this->deleteJson("/api/v1/elternrat/tasks/{$id}")->assertForbidden();

        Sanctum::actingAs($creator);
        $this->deleteJson("/api/v1/elternrat/tasks/{$id}")->assertOk();
    }

    public function test_events_can_be_created_and_managed(): void
    {
        $creator = $this->member();
        Sanctum::actingAs($creator);

        $this->postJson('/api/v1/elternrat/events', [
            'title' => 'Sitzung',
            'start_time' => now()->addDay()->setTime(19, 0)->toIso8601String(),
            'end_time' => now()->addDay()->setTime(18, 0)->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('end_time');

        $id = $this->postJson('/api/v1/elternrat/events', [
            'title' => 'Sitzung',
            'location' => 'Raum 1',
            'start_time' => now()->addDay()->setTime(19, 0)->toIso8601String(),
            'end_time' => now()->addDay()->setTime(21, 0)->toIso8601String(),
        ])->assertCreated()->assertJsonPath('data.can_manage', true)->json('data.id');

        $other = $this->member();
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/elternrat')->assertJsonPath('data.termine.0.can_manage', false);
        $this->deleteJson("/api/v1/elternrat/events/{$id}")->assertForbidden();

        Sanctum::actingAs($creator);
        $this->deleteJson("/api/v1/elternrat/events/{$id}")->assertOk();
        $this->assertNull(ElternratEvent::find($id));
    }

    public function test_files_are_listed_uploaded_and_deleted_by_manager(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $group = Group::withoutGlobalScopes()->create(['name' => 'Elternrat', 'protected' => false]);

        $member = $this->member();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/elternrat/files', [
            'file' => UploadedFile::fake()->create('protokoll.pdf', 20, 'application/pdf'),
            'directory' => 'Unbekannt',
        ])->assertUnprocessable()->assertJsonValidationErrors('directory');

        $mediaId = $this->postJson('/api/v1/elternrat/files', [
            'file' => UploadedFile::fake()->create('protokoll.pdf', 20, 'application/pdf'),
            'directory' => 'Protokolle',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/elternrat')
            ->assertJsonPath('data.dateien.1.name', 'Protokolle')
            ->assertJsonPath('data.dateien.1.files.0.id', $mediaId)
            ->assertJsonPath('data.dateien.1.files.0.can_delete', false);

        // Download auch ohne Mitgliedschaft in der Gruppe „Elternrat“
        $media = $group->getMedia('Protokolle')->first();
        $this->assertTrue(\App\Services\App\MediaAccess::canView($member, $media));
        $this->assertFalse(\App\Services\App\MediaAccess::canView(User::factory()->create(), $media));

        $this->deleteJson("/api/v1/elternrat/files/{$mediaId}")->assertForbidden();
        Sanctum::actingAs($this->member(true));
        $this->deleteJson("/api/v1/elternrat/files/{$mediaId}")->assertOk();
        $this->assertCount(0, $group->fresh()->getMedia('Protokolle'));
    }

    public function test_plain_text_conversion_round_trip(): void
    {
        $html = ElternratController::toHtml("a & b\nc\n\n\n d ");
        $this->assertSame("<p>a &amp; b<br>\nc</p><p>d</p>", $html);
        $this->assertTrue(ElternratController::isSimple($html));
        $this->assertSame("a & b\nc\n\nd", ElternratController::toPlain($html));
        $this->assertFalse(ElternratController::isSimple('<ul><li>x</li></ul>'));
    }
}
