<?php

namespace Tests\Feature;

use App\Jobs\ProcessRemindersJob;
use App\Model\Group;
use App\Model\Post;
use App\Model\Rueckmeldungen;
use App\Model\User;
use App\Model\UserRueckmeldungen;
use App\Services\App\FeedbackService;
use App\Services\App\TodoService;
use App\Settings\ReminderSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ActivatesModules;
use Tests\TestCase;

/**
 * Rückmeldungen beenden: Eine nicht mehr benötigte Rückmeldung wird beendet statt gelöscht.
 * Antworten bleiben erhalten, Eltern können nicht mehr antworten und werden nicht mehr erinnert.
 */
class RueckmeldungBeendenTest extends TestCase
{
    use ActivatesModules;
    use RefreshDatabase;

    private User $author;

    private User $parent;

    private Group $group;

    private Post $post;

    private Rueckmeldungen $rueckmeldung;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['edit posts', 'manage rueckmeldungen', 'view rueckmeldungen'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->author = User::factory()->create(['password_changed_at' => now(), 'changePassword' => false]);
        $this->parent = User::factory()->create(['password_changed_at' => now(), 'changePassword' => false]);
        $this->group = Group::factory()->create(['protected' => false]);
        $this->parent->groups()->attach($this->group);

        $this->post = Post::factory()->create([
            'author' => $this->author->id,
            'released' => 1,
            'external' => 0,
            'header' => 'Ausflug Zoo',
            'type' => 'info',
            'no_header' => false,
            'read_receipt' => false,
            'archiv_ab' => now()->addDays(10),
        ]);
        $this->post->groups()->attach($this->group);

        $this->rueckmeldung = Rueckmeldungen::factory()->create([
            'post_id' => $this->post->id,
            'type' => 'email',
            'commentable' => false,
            'pflicht' => true,
            'empfaenger' => 'schule@example.org',
            'ende' => now()->addDays(4),
            'text' => 'Nimmt Ihr Kind teil?',
        ]);
    }

    private function antwort(): UserRueckmeldungen
    {
        return UserRueckmeldungen::factory()->create([
            'post_id' => $this->post->id,
            'users_id' => $this->parent->id,
            'text' => 'Ja',
        ]);
    }

    #[Test]
    public function author_can_end_and_reactivate_feedback(): void
    {
        $this->actingAs($this->author)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/beenden')
            ->assertRedirect();

        $beendet = $this->rueckmeldung->fresh();
        $this->assertTrue($beendet->isBeendet());
        $this->assertSame($this->author->id, (int) $beendet->beendet_von);
        $this->assertFalse($beendet->isOffen());
        $this->assertFalse($beendet->active);
        $this->assertFalse(FeedbackService::isOpen($beendet));
        // Ursprüngliche Frist bleibt erhalten
        $this->assertTrue($beendet->ende->isSameDay(now()->addDays(4)));

        $this->actingAs($this->author)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/reaktivieren')
            ->assertRedirect();

        $aktiv = $this->rueckmeldung->fresh();
        $this->assertFalse($aktiv->isBeendet());
        $this->assertNull($aktiv->beendet_von);
        $this->assertTrue($aktiv->isOffen());
    }

    #[Test]
    public function manager_can_end_feedback_of_foreign_post(): void
    {
        $manager = User::factory()->create(['password_changed_at' => now(), 'changePassword' => false]);
        $manager->givePermissionTo('manage rueckmeldungen');

        $this->actingAs($manager)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/beenden')
            ->assertRedirect();

        $this->assertTrue($this->rueckmeldung->fresh()->isBeendet());
    }

    #[Test]
    public function parents_cannot_end_or_reactivate_feedback(): void
    {
        $this->actingAs($this->parent)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/beenden')
            ->assertForbidden();
        $this->assertFalse($this->rueckmeldung->fresh()->isBeendet());

        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();

        $this->actingAs($this->parent)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/reaktivieren')
            ->assertForbidden();
        $this->assertTrue($this->rueckmeldung->fresh()->isBeendet());
    }

    #[Test]
    public function discussions_cannot_be_ended(): void
    {
        $this->rueckmeldung->update(['type' => 'commentable', 'commentable' => true]);

        $this->actingAs($this->author)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/beenden')
            ->assertRedirect();

        $this->assertFalse($this->rueckmeldung->fresh()->isBeendet());
    }

    #[Test]
    public function feedback_with_answers_cannot_be_deleted_but_ended(): void
    {
        $this->antwort();

        $this->actingAs($this->author)
            ->deleteJson('/rueckmeldung/'.$this->rueckmeldung->id)
            ->assertStatus(422);
        $this->assertNotSoftDeleted($this->rueckmeldung);

        $this->actingAs($this->author)
            ->put('/rueckmeldung/'.$this->rueckmeldung->id.'/beenden')
            ->assertRedirect();
        $this->assertTrue($this->rueckmeldung->fresh()->isBeendet());
        $this->assertSame(1, UserRueckmeldungen::where('post_id', $this->post->id)->count());
    }

    #[Test]
    public function feedback_without_answers_can_still_be_deleted(): void
    {
        $this->actingAs($this->author)
            ->deleteJson('/rueckmeldung/'.$this->rueckmeldung->id)
            ->assertOk();

        $this->assertSoftDeleted($this->rueckmeldung);
    }

    #[Test]
    public function abfrage_with_answers_cannot_be_deleted(): void
    {
        $this->rueckmeldung->update(['type' => 'abfrage']);
        $this->antwort();

        $this->actingAs($this->author)
            ->delete('/rueckmeldungen/'.$this->post->id)
            ->assertRedirect();

        $this->assertNotSoftDeleted($this->rueckmeldung);
    }

    #[Test]
    public function parents_cannot_answer_or_edit_ended_feedback(): void
    {
        $antwort = $this->antwort();
        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();

        $andererElternteil = User::factory()->create(['password_changed_at' => now(), 'changePassword' => false]);
        $andererElternteil->groups()->attach($this->group);

        $this->actingAs($andererElternteil)
            ->post('/rueckmeldung/'.$this->post->id, ['text' => 'Nein'])
            ->assertRedirect()
            ->assertSessionHas('Meldung', 'Diese Rückmeldung wird nicht mehr benötigt.');
        $this->assertSame(0, UserRueckmeldungen::where('users_id', $andererElternteil->id)->count());

        $this->actingAs($this->parent)
            ->put('/userrueckmeldung/'.$antwort->id, ['text' => 'Doch nicht'])
            ->assertRedirect()
            ->assertSessionHas('Meldung', 'Diese Rückmeldung wird nicht mehr benötigt.');
        $this->assertSame('Ja', $antwort->fresh()->text);
    }

    #[Test]
    public function ended_feedback_sends_no_reminders(): void
    {
        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();

        (new ProcessRemindersJob)->handle(new ReminderSetting);

        $this->assertDatabaseMissing('reminder_logs', [
            'remindable_type' => Rueckmeldungen::class,
            'remindable_id' => $this->rueckmeldung->id,
        ]);
    }

    #[Test]
    public function reminders_resume_after_reactivation(): void
    {
        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();
        $this->rueckmeldung->forceFill(['beendet_am' => null, 'beendet_von' => null])->save();

        (new ProcessRemindersJob)->handle(new ReminderSetting);

        $this->assertDatabaseHas('reminder_logs', [
            'remindable_type' => Rueckmeldungen::class,
            'remindable_id' => $this->rueckmeldung->id,
            'user_id' => $this->parent->id,
        ]);
    }

    #[Test]
    public function ended_feedback_is_no_todo_in_app(): void
    {
        $vorher = collect(app(TodoService::class)->forUser($this->parent))->where('type', 'feedback');
        $this->assertCount(1, $vorher);

        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();

        $nachher = collect(app(TodoService::class)->forUser($this->parent))->where('type', 'feedback');
        $this->assertCount(0, $nachher);
    }
    #[Test]
    public function parents_see_hint_instead_of_form_for_ended_feedback(): void
    {
        $this->withoutVite();
        $this->actingAs($this->parent)->get('/nachrichten')
            ->assertOk()
            ->assertSee('id="rueckmeldeForm_', false)
            ->assertDontSee('Diese Rückmeldung wird nicht mehr benötigt.');

        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();

        $this->actingAs($this->parent)->get('/nachrichten')
            ->assertOk()
            ->assertSee('Diese Rückmeldung wird nicht mehr benötigt.')
            ->assertDontSee('id="rueckmeldeForm_', false)
            ->assertDontSee('Beendet am');
    }

    #[Test]
    public function edit_view_offers_end_and_reactivate_and_hides_delete_once_answered(): void
    {
        $this->withoutVite();
        $this->activateModule('externe Angebote');
        $this->activateModule('Push to WordPress');
        $this->author->givePermissionTo('edit posts');

        $this->actingAs($this->author)->get('/posts/edit/'.$this->post->id)
            ->assertOk()
            ->assertSee('Rückmeldung beenden')
            ->assertSee('id="rueckmeldungLoeschen"', false);

        $this->antwort();

        $this->actingAs($this->author)->get('/posts/edit/'.$this->post->id)
            ->assertOk()
            ->assertSee('Rückmeldung beenden')
            ->assertDontSee('id="rueckmeldungLoeschen"', false);

        $this->rueckmeldung->forceFill(['beendet_am' => now(), 'beendet_von' => $this->author->id])->save();

        $this->actingAs($this->author)->get('/posts/edit/'.$this->post->id)
            ->assertOk()
            ->assertSee('Wieder aktivieren')
            ->assertSee('Beendet am');
    }
}
