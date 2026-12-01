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
    public function urgent_post_is_released_and_mailed_immediately(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message']);

        $this->actingAs($author)->post('/posts', $this->payload(['released' => 0]))
            ->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'an 1 Benutzer'));

        Mail::assertQueued(DringendeInformationen::class, fn ($mail) => $mail->hasTo($this->parent->email));
        Mail::assertQueued(dringendeNachrichtStatus::class, fn ($mail) => $mail->hasTo($author->email));

        $post = Post::firstWhere('header', 'Schulschließung');
        $this->assertTrue((bool) $post->released);
        $this->assertNotNull($post->send_at);
    }

    #[Test]
    public function urgent_post_without_release_permission_is_still_released(): void
    {
        $author = $this->author(['create posts', 'send urgent message']);

        $this->actingAs($author)->post('/posts', $this->payload(['released' => 0]));

        $this->assertTrue((bool) Post::firstWhere('header', 'Schulschließung')->released);
        Mail::assertQueued(DringendeInformationen::class, 1);
    }

    #[Test]
    public function urgent_post_with_abfrage_is_mailed_first_then_goes_to_step_two(): void
    {
        $author = $this->author(['create posts', 'release posts', 'send urgent message', 'manage rueckmeldungen']);

        $response = $this->actingAs($author)->post('/posts', $this->payload(['rueckmeldung' => 'abfrage']));
        $post = Post::firstWhere('header', 'Schulschließung');

        $response->assertRedirect(url('rueckmeldung/create/'.$post->id.'/abfrage'));
        Mail::assertQueued(DringendeInformationen::class, 1);
        $this->assertTrue((bool) $post->released);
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
    public function editing_as_urgent_releases_and_mails_immediately_and_keeps_input_on_error(): void
    {
        $author = $this->author(['create posts', 'release posts', 'edit posts', 'send urgent message']);
        $post = Post::factory()->create(['author' => $author->id, 'released' => 0, 'header' => 'Alt']);
        $post->groups()->attach($this->group);

        $data = $this->payload(['header' => 'Neu', 'released' => 0, 'updated_at' => Carbon::now()->format('Y-m-d H:i:s')]);

        $this->actingAs($author)->from('/posts/edit/'.$post->id)->put('/posts/'.$post->id, array_merge($data, ['password' => 'falsch']))
            ->assertSessionHas('Meldung', 'Passwort falsch.')
            ->assertSessionHasInput('header', 'Neu');
        $this->assertSame('Alt', $post->fresh()->header);
        Mail::assertNothingQueued();

        $this->actingAs($author)->put('/posts/'.$post->id, $data);

        $this->assertTrue((bool) $post->fresh()->released);
        Mail::assertQueued(DringendeInformationen::class, 1);
    }
}
