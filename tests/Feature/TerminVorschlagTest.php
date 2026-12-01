<?php

namespace Tests\Feature;

use App\Model\Group;
use App\Model\Post;
use App\Model\Termin;
use App\Model\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Nach dem Speichern wird ein Termin vorgeschlagen, wenn Überschrift oder Text ein Datum enthalten.
 */
class TerminVorschlagTest extends TestCase
{
    use RefreshDatabase;

    protected User $author;

    protected Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['create posts', 'release posts', 'create termine'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->author = User::factory()->create(['password_changed_at' => now()]);
        $this->author->givePermissionTo(['create posts', 'release posts', 'create termine']);
        $this->group = Group::factory()->create();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'header' => 'Theaterbesuch am 18.12.2026',
            'news' => '<p>Wir besuchen das Weihnachtsmärchen.</p>',
            'type' => 'info',
            'archiv_ab' => Carbon::now()->addWeek()->format('Y-m-d'),
            'released' => 1,
            'reactable' => 0,
            'gruppen' => [$this->group->id],
        ], $overrides);
    }

    #[Test]
    public function date_in_header_suggests_termin_with_prefilled_values(): void
    {
        $response = $this->actingAs($this->author)->post('/posts', $this->payload());

        $post = Post::firstWhere('header', 'Theaterbesuch am 18.12.2026');
        $response->assertRedirect(url('termine/create/'.$post->id));

        $this->withoutVite();
        $this->actingAs($this->author)->get('termine/create/'.$post->id)
            ->assertOk()
            ->assertSee('value="Theaterbesuch"', false)
            ->assertSee('2026-12-18T00:00', false);
    }

    #[Test]
    public function date_in_html_text_suggests_termin(): void
    {
        $response = $this->actingAs($this->author)->post('/posts', $this->payload([
            'header' => 'Elternabend',
            'news' => '<p>Der Elternabend findet am <strong>3.2.2027</strong> statt.</p>',
        ]));

        $post = Post::firstWhere('header', 'Elternabend');
        $response->assertRedirect(url('termine/create/'.$post->id));
    }

    #[Test]
    public function no_suggestion_without_permission_or_date(): void
    {
        $this->author->revokePermissionTo('create termine');

        $response = $this->actingAs($this->author)->post('/posts', $this->payload());
        $post = Post::firstWhere('header', 'Theaterbesuch am 18.12.2026');
        $response->assertRedirect(url('post/'.$post->id));

        $this->author->givePermissionTo('create termine');
        $response = $this->actingAs($this->author)->post('/posts', $this->payload(['header' => 'Ohne Datum', 'news' => 'Nichts']));
        $post = Post::firstWhere('header', 'Ohne Datum');
        $response->assertRedirect(url('post/'.$post->id));
    }

    #[Test]
    public function no_suggestion_when_termin_already_exists(): void
    {
        Termin::create(['terminname' => 'theaterbesuch', 'start' => '2026-12-18 09:00:00', 'ende' => '2026-12-18 12:00:00', 'fullDay' => false, 'public' => false]);

        $response = $this->actingAs($this->author)->post('/posts', $this->payload());
        $post = Post::firstWhere('header', 'Theaterbesuch am 18.12.2026');
        $response->assertRedirect(url('post/'.$post->id));

        // Auch der direkte Aufruf bietet ihn nicht noch einmal an
        $this->actingAs($this->author)->get('termine/create/'.$post->id)
            ->assertRedirect(url('post/'.$post->id))
            ->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'bereits'));
    }

    #[Test]
    public function submitting_the_same_termin_twice_creates_it_once(): void
    {
        $data = [
            'terminname' => 'Theaterbesuch',
            'start' => '2026-12-18T00:00',
            'ende' => '2026-12-18T23:59',
            'fullDay' => 1,
            'gruppen' => [$this->group->id],
        ];

        $this->actingAs($this->author)->post('/termine', $data)->assertSessionHas('Meldung', 'Termin erstellt.');
        $this->actingAs($this->author)->post('/termine', $data)->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'gibt es bereits'));

        $this->assertSame(1, Termin::withoutGlobalScope('date')->where('terminname', 'Theaterbesuch')->count());
    }
}
