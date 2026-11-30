<?php

namespace Tests\Feature;

use App\Mail\DringendeInformationen;
use App\Mail\dringendeNachrichtStatus;
use App\Model\Group;
use App\Model\Post;
use App\Model\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Dringende Nachrichten: E-Mail erst nach Freigabe und nach Schritt 2 (Rückmeldung).
 */
class UrgentPostMailTest extends TestCase
{
    use RefreshDatabase;

    protected Group $group;

    protected User $parent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['create posts', 'release posts', 'edit posts', 'send urgent message', 'manage rueckmeldungen', 'create polls'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->group = Group::factory()->create();
        $this->parent = User::factory()->create(['password_changed_at' => now()]);
        $this->parent->groups()->attach($this->group);

        Mail::fake();
    }

    private function author(array $permissions): User
    {
        $user = User::factory()->create(['password_changed_at' => now()]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'header' => 'Schulschließung',
            'news' => 'Die Schule bleibt heute geschlossen.',
            'type' => 'info',
            'archiv_ab' => Carbon::now()->addWeek()->format('Y-m-d'),
            'released' => 1,
            'reactable' => 0,
            'gruppen' => [$this->group->id],
            'urgent' => 1,
            'password' => 'password',
        ], $overrides);
    }

    #[Test]
    public function released_urgent_post_without_step_two_is_mailed_immediately(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message']);

        $this->actingAs($author)->post('/posts', $this->payload())->assertRedirect();

        Mail::assertQueued(DringendeInformationen::class, fn ($mail) => $mail->hasTo($this->parent->email));
        Mail::assertQueued(dringendeNachrichtStatus::class, fn ($mail) => $mail->hasTo($author->email));

        $post = Post::firstWhere('header', 'Schulschließung');
        $this->assertNotNull($post->send_at);
        $this->assertNull($post->urgent_pending);
    }

    #[Test]
    public function unreleased_urgent_post_is_mailed_after_release(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message']);

        $this->actingAs($author)->post('/posts', $this->payload(['released' => 0]))
            ->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'sobald der Beitrag freigegeben ist'));

        Mail::assertNotQueued(DringendeInformationen::class);
        $post = Post::firstWhere('header', 'Schulschließung');
        $this->assertSame('release', $post->urgent_pending);

        $this->actingAs($author)->get('/posts/release/'.$post->id)
            ->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'dringende E-Mail wurde an 1'));

        Mail::assertQueued(DringendeInformationen::class, 1);
        $this->assertNull($post->fresh()->urgent_pending);
        $this->assertNotNull($post->fresh()->send_at);
    }

    #[Test]
    public function urgent_post_with_abfrage_is_mailed_after_step_two(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message', 'manage rueckmeldungen']);

        $this->actingAs($author)->post('/posts', $this->payload(['rueckmeldung' => 'abfrage']))
            ->assertRedirect();

        Mail::assertNotQueued(DringendeInformationen::class);
        $post = Post::firstWhere('header', 'Schulschließung');
        $this->assertSame('abfrage', $post->urgent_pending);

        $this->actingAs($author)->post('/rueckmeldung/'.$post->id.'/create/abfrage', [
            'description' => 'Wer holt ab?',
            'ende' => Carbon::now()->addDays(3)->format('Y-m-d'),
            'max_number' => 1,
            'options' => ['Mutter', 'Vater'],
            'types' => ['check', 'check'],
            'required' => [0, 0],
            'empfaenger' => $author->email,
        ])->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'dringende E-Mail wurde an 1'));

        Mail::assertQueued(DringendeInformationen::class, 1);
        $this->assertNull($post->fresh()->urgent_pending);
    }

    #[Test]
    public function wrong_password_keeps_input_and_saves_nothing(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message']);

        $this->actingAs($author)->from('/posts/create')->post('/posts', $this->payload(['password' => 'falsch']))
            ->assertRedirect('/posts/create')
            ->assertSessionHas('Meldung', 'Passwort falsch.')
            ->assertSessionHasInput('header', 'Schulschließung');

        $this->assertDatabaseMissing('posts', ['header' => 'Schulschließung']);
        Mail::assertNothingQueued();
    }

    #[Test]
    public function editing_unreleased_post_as_urgent_waits_for_release_and_keeps_input_on_error(): void
    {
        $author = $this->author(['create posts', 'release posts', 'edit posts', 'send urgent message']);
        $post = Post::factory()->create(['author' => $author->id, 'released' => 0, 'header' => 'Alt']);
        $post->groups()->attach($this->group);

        $data = $this->payload(['header' => 'Neu', 'released' => 0, 'updated_at' => Carbon::now()->format('Y-m-d H:i:s')]);

        $this->actingAs($author)->from('/posts/edit/'.$post->id)->put('/posts/'.$post->id, array_merge($data, ['password' => 'falsch']))
            ->assertSessionHas('Meldung', 'Passwort falsch.')
            ->assertSessionHasInput('header', 'Neu');
        $this->assertSame('Alt', $post->fresh()->header);

        $this->actingAs($author)->put('/posts/'.$post->id, $data);

        Mail::assertNotQueued(DringendeInformationen::class);
        $this->assertSame('release', $post->fresh()->urgent_pending);
    }

    #[Test]
    public function pending_mail_is_sent_when_another_rueckmeldung_type_is_added_later(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message', 'manage rueckmeldungen']);

        $this->actingAs($author)->post('/posts', $this->payload(['rueckmeldung' => 'poll']));
        $post = Post::firstWhere('header', 'Schulschließung');
        $this->assertSame('poll', $post->urgent_pending);
        Mail::assertNotQueued(DringendeInformationen::class);

        // Statt der Umfrage später eine Diskussion über „Bearbeiten“
        $this->actingAs($author)->get('rueckmeldungen/'.$post->id.'/createDiskussion')
            ->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'dringende E-Mail wurde an 1'));

        Mail::assertQueued(DringendeInformationen::class, 1);
    }
}
