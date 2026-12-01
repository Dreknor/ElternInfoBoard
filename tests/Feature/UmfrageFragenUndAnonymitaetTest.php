<?php

namespace Tests\Feature;

use App\Model\Group;
use App\Model\Poll;
use App\Model\Post;
use App\Model\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Umfragen mit mehreren Fragen, anonym oder namentlich – Web, App-API v1 und Elternansicht.
 */
class UmfrageFragenUndAnonymitaetTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected User $parent;

    protected Post $post;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['create polls', 'create posts'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $group = Group::factory()->create(['protected' => false, 'owner_id' => null]);
        $this->teacher = User::factory()->create(['password_changed_at' => now()]);
        $this->teacher->givePermissionTo(['create polls', 'create posts']);
        $this->parent = User::factory()->create(['password_changed_at' => now()]);
        $this->parent->groups()->attach($group);

        $this->post = Post::factory()->create(['released' => 1, 'author' => $this->teacher->id, 'archiv_ab' => now()->addDays(10)]);
        $this->post->groups()->attach($group);
    }

    private function createPoll(bool $anonymous): Poll
    {
        $this->actingAs($this->teacher)->post("poll/{$this->post->id}/create", [
            'poll_name' => 'Sommerfest',
            'description' => 'Bitte abstimmen',
            'ends' => Carbon::now()->addDays(5)->format('Y-m-d'),
            'anonymous' => $anonymous ? 1 : 0,
            'questions' => [
                ['question' => 'Welcher Tag?', 'max_number' => 1, 'options' => ['Freitag', 'Samstag', '']],
                ['question' => 'Was bringen Sie mit?', 'max_number' => 2, 'options' => ['Kuchen', 'Salat', 'Getränke']],
            ],
        ])->assertSessionHasNoErrors();

        return Poll::where('post_id', $this->post->id)->firstOrFail();
    }

    private function option(Poll $poll, string $label): int
    {
        return (int) $poll->options()->where('option', $label)->value('id');
    }

    #[Test]
    public function teacher_creates_poll_with_several_questions(): void
    {
        $poll = $this->createPoll(false);

        $this->assertFalse($poll->anonymous);
        $this->assertSame(['Welcher Tag?', 'Was bringen Sie mit?'], $poll->questions->pluck('question')->all());
        $this->assertSame([2, 3], $poll->questions->map(fn ($q) => $q->options()->count())->all());
    }

    #[Test]
    public function creation_rejects_too_few_options_and_too_high_maximum(): void
    {
        $this->actingAs($this->teacher)->post("poll/{$this->post->id}/create", [
            'poll_name' => 'X',
            'ends' => Carbon::now()->addDays(5)->format('Y-m-d'),
            'questions' => [
                ['question' => 'A?', 'max_number' => 1, 'options' => ['nur eine']],
                ['question' => 'B?', 'max_number' => 3, 'options' => ['1', '2']],
            ],
        ])->assertSessionHasErrors(['questions.0.options', 'questions.1.max_number']);
    }

    #[Test]
    public function anonymous_vote_only_counts_and_stores_nothing_linkable(): void
    {
        $poll = $this->createPoll(true);

        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [
                $poll->questions[0]->id => [$this->option($poll, 'Samstag')],
                $poll->questions[1]->id => [$this->option($poll, 'Kuchen'), $this->option($poll, 'Salat')],
            ],
        ])->assertSessionHas('type', 'success');

        $this->assertSame(1, (int) DB::table('poll_options')->where('option', 'Samstag')->value('votes_count'));
        $this->assertSame(0, DB::table('poll_answers')->count());
        $vote = DB::table('votes')->where('poll_id', $poll->id)->first();
        $this->assertSame($this->parent->id, (int) $vote->author_id);
        $this->assertNull($vote->created_at);

        // zweite Stimme wird abgelehnt
        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [$poll->questions[0]->id => [$this->option($poll, 'Freitag')], $poll->questions[1]->id => [$this->option($poll, 'Kuchen')]],
        ])->assertSessionHas('Meldung', 'Sie haben bereits abgestimmt.');
        $this->assertSame(0, (int) DB::table('poll_options')->where('option', 'Freitag')->value('votes_count'));
    }

    #[Test]
    public function every_question_must_be_answered_within_its_maximum(): void
    {
        $poll = $this->createPoll(true);

        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [$poll->questions[0]->id => [$this->option($poll, 'Samstag')]],
        ])->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'jede Frage'));

        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [
                $poll->questions[0]->id => [$this->option($poll, 'Samstag'), $this->option($poll, 'Freitag')],
                $poll->questions[1]->id => [$this->option($poll, 'Kuchen')],
            ],
        ])->assertSessionHas('Meldung', fn ($m) => str_contains($m, 'nur eine Antwort'));

        // Antwort einer anderen Frage
        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [
                $poll->questions[0]->id => [$this->option($poll, 'Kuchen')],
                $poll->questions[1]->id => [$this->option($poll, 'Salat')],
            ],
        ])->assertSessionHas('Meldung', 'Ungültige Antwortoption.');

        $this->assertSame(0, DB::table('votes')->count());
    }

    #[Test]
    public function named_poll_shows_names_to_the_author_only(): void
    {
        $poll = $this->createPoll(false);

        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [
                $poll->questions[0]->id => [$this->option($poll, 'Freitag')],
                $poll->questions[1]->id => [$this->option($poll, 'Getränke')],
            ],
        ])->assertSessionHas('type', 'success');
        $this->assertSame(2, DB::table('poll_answers')->where('user_id', $this->parent->id)->count());

        $this->actingAs($this->teacher);
        $html = view('nachrichten.footer.poll_anonym', ['nachricht' => $this->post->fresh()])->render();
        $this->assertStringContainsString(e($this->parent->name), $html);
        $this->assertStringContainsString('namentlich', $html);

        $this->actingAs($this->parent);
        $html = view('nachrichten.footer.poll_anonym', ['nachricht' => $this->post->fresh()])->render();
        $this->assertStringNotContainsString('fa-user mr-1', $html);
    }

    #[Test]
    public function app_api_supports_questions_and_legacy_option_ids(): void
    {
        $poll = $this->createPoll(true);
        Sanctum::actingAs($this->parent);

        $data = $this->getJson("/api/v1/posts/{$this->post->id}/poll")->assertOk()->json('data');
        $this->assertTrue($data['anonymous']);
        $this->assertCount(2, $data['questions']);
        $this->assertSame('Welcher Tag?', $data['questions'][0]['question']);
        // ältere App-Versionen: Antworten der ersten Frage
        $this->assertSame(['Freitag', 'Samstag'], array_column($data['options'], 'option'));

        // Flache Liste (ältere App): Fragen werden zugeordnet
        $this->postJson("/api/v1/posts/{$this->post->id}/poll/vote", [
            'option_ids' => [$this->option($poll, 'Samstag'), $this->option($poll, 'Salat')],
        ])->assertCreated()->assertJsonPath('data.has_voted', true);

        $this->assertSame(1, (int) DB::table('poll_options')->where('option', 'Salat')->value('votes_count'));
    }

    #[Test]
    public function app_api_vote_with_answers_per_question(): void
    {
        $poll = $this->createPoll(false);
        Sanctum::actingAs($this->parent);

        $this->postJson("/api/v1/posts/{$this->post->id}/poll/vote", [
            'answers' => [(string) $poll->questions[0]->id => [$this->option($poll, 'Freitag')]],
        ])->assertStatus(422);

        $this->postJson("/api/v1/posts/{$this->post->id}/poll/vote", [
            'answers' => [
                (string) $poll->questions[0]->id => [$this->option($poll, 'Freitag')],
                (string) $poll->questions[1]->id => [$this->option($poll, 'Kuchen'), $this->option($poll, 'Salat')],
            ],
        ])->assertCreated()->assertJsonPath('data.questions.1.options.0.votes', 1);
    }

    #[Test]
    public function questions_are_locked_after_the_first_vote(): void
    {
        $poll = $this->createPoll(true);
        $this->actingAs($this->parent)->post("poll/{$this->post->id}/vote", [
            'answers' => [
                $poll->questions[0]->id => [$this->option($poll, 'Freitag')],
                $poll->questions[1]->id => [$this->option($poll, 'Kuchen')],
            ],
        ]);

        $this->actingAs($this->teacher)->put("poll/{$poll->id}/update", [
            'poll_name' => 'Sommerfest 2027',
            'ends' => Carbon::now()->addDays(6)->format('Y-m-d'),
        ])->assertSessionHasNoErrors();

        $poll->refresh();
        $this->assertSame('Sommerfest 2027', $poll->poll_name);
        $this->assertSame(2, $poll->questions()->count());
        $this->assertTrue($poll->anonymous);
    }
}
