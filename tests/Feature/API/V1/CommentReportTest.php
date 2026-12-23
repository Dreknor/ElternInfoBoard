<?php

namespace Tests\Feature\API\V1;

use App\Model\Comment;
use App\Model\CommentReport;
use App\Model\Discussion;
use App\Model\Notification;
use App\Model\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

/**
 * Kommentare melden (B-113): App-API und Moderation im Web.
 */
class CommentReportTest extends AppApiTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Permission::findOrCreate('edit settings', 'web');
        Permission::findOrCreate('view elternrat', 'web');
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['changePassword' => false, 'is_active' => true]);
        $admin->givePermissionTo('edit settings');

        return $admin;
    }

    public function test_parent_reports_foreign_post_comment_and_admins_are_notified(): void
    {
        $group = $this->group();
        $author = $this->parentIn($group);
        $reporter = $this->parentIn($group);
        $admin = $this->admin();
        $post = $this->postIn($group);
        $comment = $post->comment(['body' => 'Unfreundlich'], $author);

        Sanctum::actingAs($reporter);
        $this->postJson("/api/v1/comments/{$comment->id}/report", ['reason' => 'Beleidigend'])->assertCreated();
        $this->postJson("/api/v1/comments/{$comment->id}/report", ['reason' => 'Nochmal'])->assertStatus(409);

        $this->assertDatabaseHas('comment_reports', ['comment_id' => $comment->id, 'reporter_id' => $reporter->id, 'reason' => 'Beleidigend']);
        $this->assertTrue(Notification::where('user_id', $admin->id)->where('type', 'Kommentarmeldung')->exists());
    }

    public function test_own_comment_cannot_be_reported_and_reason_is_required(): void
    {
        $group = $this->group();
        $author = $this->parentIn($group);
        $comment = $this->postIn($group)->comment(['body' => 'Meins'], $author);

        Sanctum::actingAs($author);
        $this->postJson("/api/v1/comments/{$comment->id}/report", ['reason' => 'x'])->assertStatus(422);
        $this->postJson("/api/v1/comments/{$comment->id}/report", [])->assertStatus(422);
        $this->assertSame(0, CommentReport::count());
    }

    public function test_comment_on_post_outside_own_groups_cannot_be_reported(): void
    {
        $group = $this->group();
        $author = $this->parentIn($group);
        $comment = $this->postIn($group)->comment(['body' => 'Text'], $author);

        Sanctum::actingAs($this->parentIn($this->group('Klasse 4b')));
        $this->postJson("/api/v1/comments/{$comment->id}/report", ['reason' => 'x'])->assertForbidden();
    }

    public function test_elternrat_comments_need_elternrat_permission(): void
    {
        $member = User::factory()->create(['changePassword' => false]);
        $member->givePermissionTo('view elternrat');
        $discussion = Discussion::create(['header' => 'Sommerfest', 'text' => '<p>A</p>', 'owner' => $member->id, 'sticky' => false]);
        $comment = $discussion->comment(['body' => 'Kommentar'], $member);

        Sanctum::actingAs(User::factory()->create(['changePassword' => false]));
        $this->postJson("/api/v1/comments/{$comment->id}/report", ['reason' => 'x'])->assertForbidden();

        $other = User::factory()->create(['changePassword' => false]);
        $other->givePermissionTo('view elternrat');
        Sanctum::actingAs($other);
        $this->postJson("/api/v1/comments/{$comment->id}/report", ['reason' => 'Spam'])->assertCreated();
    }

    public function test_moderation_lists_report_and_admin_can_resolve_or_delete(): void
    {
        $group = $this->group();
        $author = $this->parentIn($group);
        $reporter = $this->parentIn($group);
        $post = $this->postIn($group, ['header' => 'Sommerfest']);
        $first = $post->comment(['body' => 'Erster Kommentar'], $author);
        $second = $post->comment(['body' => 'Zweiter Kommentar'], $author);
        $r1 = CommentReport::create(['comment_id' => $first->id, 'reporter_id' => $reporter->id, 'reason' => 'Grund eins']);
        $r2 = CommentReport::create(['comment_id' => $second->id, 'reporter_id' => $reporter->id, 'reason' => 'Grund zwei']);

        $admin = $this->admin();
        $this->withoutVite();
        $this->actingAs($admin)
            ->get(route('moderation.index', ['tab' => 'kommentare']))
            ->assertOk()
            ->assertSee('Erster Kommentar')
            ->assertSee('Grund zwei')
            ->assertSee('Sommerfest');

        $this->actingAs($admin)->post(route('comment-reports.resolve', $r1))->assertRedirect();
        $this->assertNotNull($r1->fresh()->resolved_at);
        $this->assertNotNull(Comment::find($first->id));

        $this->actingAs($admin)->delete(route('comment-reports.destroy-comment', $r2))->assertRedirect();
        $this->assertNull(Comment::find($second->id));
    }

    public function test_moderation_actions_need_edit_settings(): void
    {
        $group = $this->group();
        $author = $this->parentIn($group);
        $comment = $this->postIn($group)->comment(['body' => 'Text'], $author);
        $report = CommentReport::create(['comment_id' => $comment->id, 'reporter_id' => $author->id, 'reason' => 'x']);

        $this->actingAs($this->parentIn($group))->delete(route('comment-reports.destroy-comment', $report))->assertForbidden();
        $this->assertNotNull(Comment::find($comment->id));
    }
}
