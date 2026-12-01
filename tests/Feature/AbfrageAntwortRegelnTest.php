<?php

namespace Tests\Feature;

use App\Model\AbfrageAntworten;
use App\Model\AbfrageOptions;
use App\Model\Group;
use App\Model\Post;
use App\Model\Rueckmeldungen;
use App\Model\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Abfragen: Mindest- und Höchstzahl angekreuzter Auswahl-Antworten, Pflicht-Texteingaben,
 * nur Optionen dieser Abfrage – im Web-Formular genauso wie in der App.
 */
class AbfrageAntwortRegelnTest extends TestCase
{
    use RefreshDatabase;

    protected Post $post;

    protected Rueckmeldungen $abfrage;

    protected User $parent;

    /** @var array<string, AbfrageOptions> */
    protected array $opt = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $group = Group::factory()->create(['protected' => false, 'owner_id' => null]);
        $this->parent = User::factory()->create(['password_changed_at' => now()]);
        $this->parent->groups()->attach($group);

        $this->post = Post::factory()->create(['released' => 1, 'archiv_ab' => now()->addDays(10)]);
        $this->post->groups()->attach($group);

        $this->abfrage = Rueckmeldungen::factory()->create([
            'post_id' => $this->post->id, 'type' => 'abfrage', 'multiple' => false, 'scope' => 'person',
            'ende' => now()->addDays(3), 'empfaenger' => 'schule@example.com',
            'min_answers' => 1, 'max_answers' => 2, 'text' => 'Welche Tage?',
        ]);

        foreach (['mo' => 'Montag', 'di' => 'Dienstag', 'mi' => 'Mittwoch'] as $key => $label) {
            $this->opt[$key] = AbfrageOptions::create(['rueckmeldung_id' => $this->abfrage->id, 'type' => 'check', 'option' => $label, 'required' => 0]);
        }
        $this->opt['hinweis'] = AbfrageOptions::create(['rueckmeldung_id' => $this->abfrage->id, 'type' => 'text', 'option' => 'Name des Kindes', 'required' => 1]);
    }

    private function send(array $checked, ?string $hinweis = 'Ben')
    {
        $answers = ['options' => array_map(fn ($k) => $this->opt[$k]->id, $checked)];
        if ($hinweis !== null) {
            $answers['text'] = [$this->opt['hinweis']->id => $hinweis];
        }

        return $this->actingAs($this->parent)->post("userrueckmeldung/{$this->abfrage->id}", ['answers' => $answers]);
    }

    #[Test]
    public function web_rejects_too_few_too_many_and_missing_required_text(): void
    {
        $this->send([])->assertSessionHas('Meldung', 'Bitte wählen Sie mindestens eine Antwort aus.');
        $this->send(['mo', 'di', 'mi'])->assertSessionHas('Meldung', 'Bitte wählen Sie höchstens 2 Antworten aus.');
        $this->send(['mo'], '')->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'Pflichtfelder'));
        $this->assertSame(0, AbfrageAntworten::count());

        $this->send(['mo', 'di'])->assertSessionHas('type', 'success');
        $this->assertSame(3, AbfrageAntworten::count());
    }

    #[Test]
    public function web_rejects_options_of_another_abfrage(): void
    {
        $other = Rueckmeldungen::factory()->create(['post_id' => Post::factory()->create()->id, 'type' => 'abfrage']);
        $foreign = AbfrageOptions::create(['rueckmeldung_id' => $other->id, 'type' => 'check', 'option' => 'Fremd', 'required' => 0]);

        $this->actingAs($this->parent)->post("userrueckmeldung/{$this->abfrage->id}", [
            'answers' => ['options' => [$this->opt['mo']->id, $foreign->id], 'text' => [$this->opt['hinweis']->id => 'Ben']],
        ])->assertSessionHas('Meldung', 'Ungültige Antwortoption.');

        $this->assertSame(0, AbfrageAntworten::count());
    }

    #[Test]
    public function app_api_applies_the_same_rules(): void
    {
        Sanctum::actingAs($this->parent);

        $this->postJson("/api/v1/posts/{$this->post->id}/abfrage", [
            'answers' => [$this->opt['hinweis']->id => 'Ben'],
        ])->assertStatus(422)->assertJsonFragment(['message' => 'Bitte wählen Sie mindestens eine Antwort aus.']);

        $this->postJson("/api/v1/posts/{$this->post->id}/abfrage", [
            'answers' => [$this->opt['mo']->id => '1', $this->opt['hinweis']->id => 'Ben'],
        ])->assertSuccessful();
    }

    #[Test]
    public function creating_an_abfrage_checks_min_and_max_against_the_options(): void
    {
        Permission::firstOrCreate(['name' => 'create posts', 'guard_name' => 'web']);
        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        $teacher = User::factory()->create(['password_changed_at' => now()]);
        $teacher->givePermissionTo('create posts');
        $post = Post::factory()->create(['author' => $teacher->id]);

        $base = [
            'description' => 'Frage',
            'ende' => Carbon::now()->addDays(5)->format('Y-m-d'),
            'options' => ['Ja', 'Nein', 'Bemerkung'],
            'types' => ['check', 'check', 'text'],
            'required' => [1, 0, 1],
            'empfaenger' => $teacher->email,
        ];

        $this->actingAs($teacher)->post("/rueckmeldung/{$post->id}/create/abfrage", $base + ['max_number' => 3, 'min_number' => 0])
            ->assertSessionHasErrors('max_number');
        $this->actingAs($teacher)->post("/rueckmeldung/{$post->id}/create/abfrage", $base + ['max_number' => 1, 'min_number' => 2])
            ->assertSessionHasErrors('min_number');

        $this->actingAs($teacher)->post("/rueckmeldung/{$post->id}/create/abfrage", $base + ['max_number' => 1, 'min_number' => 1])
            ->assertSessionHasNoErrors();

        $created = Rueckmeldungen::where('post_id', $post->id)->firstOrFail();
        $this->assertSame(1, (int) $created->min_answers);
        // „Pflicht“ gilt nur für Texteingaben
        $this->assertSame([0, 0, 1], $created->options()->orderBy('id')->pluck('required')->map(fn ($v) => (int) $v)->all());
    }
}
