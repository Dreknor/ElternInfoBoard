<?php

namespace Tests\Feature;

use App\Model\Child;
use App\Model\Group;
use App\Model\Post;
use App\Model\Termin;
use App\Services\Family\FamilyResolver;
use App\Support\ListFilter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsFamilies;
use Tests\TestCase;

/**
 * Filter in „Alle Nachrichten“ und „Alle Termine“: Kinder, Gruppen, Art, Zeitraum, Suche.
 */
class ListFilterTest extends TestCase
{
    use BuildsFamilies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->useResolver(FamilyResolver::MODE_CHILD_CENTRIC);
    }

    #[Test]
    public function options_offer_each_child_with_its_groups_and_only_groups_of_listed_items(): void
    {
        $klasse1 = Group::factory()->create(['name' => 'Klasse 1a', 'protected' => false]);
        $klasse3 = Group::factory()->create(['name' => 'Klasse 3b', 'protected' => false]);
        $hort = Group::factory()->create(['name' => 'Hort', 'protected' => false]);
        $unused = Group::factory()->create(['name' => 'Chor', 'protected' => false]);

        $parent = $this->makeParent();
        $paul = Child::create(['first_name' => 'Paul', 'last_name' => 'Muster', 'class_id' => $klasse1->id, 'group_id' => $hort->id]);
        $lena = Child::create(['first_name' => 'Lena', 'last_name' => 'Muster', 'class_id' => $klasse3->id]);
        $paul->parents()->attach($parent->id);
        $lena->parents()->attach($parent->id);

        $a = $this->makePost([$klasse1]);
        $b = $this->makePost([$klasse3, $hort]);

        $options = ListFilter::options($parent, collect([$a, $b]));

        $this->assertSame(['Lena', 'Paul'], array_column($options['children'], 'label'));
        $paulOption = collect($options['children'])->firstWhere('label', 'Paul');
        $this->assertEqualsCanonicalizing([$klasse1->id, $hort->id], $paulOption['groups']);
        $this->assertSame('Klasse 1a', $paulOption['hint']);

        $groupNames = array_column($options['groups'], 'name');
        $this->assertSame(['Hort', 'Klasse 1a', 'Klasse 3b'], $groupNames);
        $this->assertNotContains($unused->name, $groupNames);
    }

    #[Test]
    public function children_with_the_same_first_name_are_distinguishable(): void
    {
        $parent = $this->makeParent();
        Child::create(['first_name' => 'Max', 'last_name' => 'Albrecht'])->parents()->attach($parent->id);
        Child::create(['first_name' => 'Max', 'last_name' => 'Berger'])->parents()->attach($parent->id);

        $labels = array_column(ListFilter::options($parent, collect())['children'], 'label');

        $this->assertSame(['Max A.', 'Max B.'], $labels);
    }

    #[Test]
    public function post_attributes_describe_groups_kinds_and_searchable_text(): void
    {
        $group = Group::factory()->create(['protected' => false]);
        $post = $this->makePost([$group], [
            'header' => 'Wandertag',
            'news' => '<p>Bitte <b>feste Schuhe</b> mitbringen.</p>',
            'type' => 'pflicht',
            'read_receipt' => true,
        ]);

        $html = (string) ListFilter::postAttributes($post);

        $this->assertStringContainsString('data-filter-groups="'.$group->id.'"', $html);
        $this->assertStringContainsString('data-filter-personal="0"', $html);
        $this->assertStringContainsString('data-filter-kinds="aufgabe lesebestaetigung neu"', $html);
        $this->assertStringContainsString('data-filter-text="wandertag bitte feste schuhe mitbringen."', $html);
        $this->assertStringContainsString('data-filter-countable', $html);
        $this->assertStringNotContainsString('data-filter-countable', (string) ListFilter::postAttributes($post, false));
    }

    #[Test]
    public function termin_attributes_carry_dates_and_multi_day_flag(): void
    {
        $termin = Termin::create([
            'terminname' => 'Skilager',
            'start' => now()->addDays(3)->startOfDay(),
            'ende' => now()->addDays(5)->endOfDay(),
            'fullDay' => true,
            'public' => false,
        ]);

        $html = (string) ListFilter::terminAttributes($termin->fresh('groups'));

        $this->assertStringContainsString('data-filter-start="'.now()->addDays(3)->format('Y-m-d').'"', $html);
        $this->assertStringContainsString('data-filter-end="'.now()->addDays(5)->format('Y-m-d').'"', $html);
        $this->assertStringContainsString('data-filter-kinds="mehrtaegig"', $html);
        $this->assertStringContainsString('data-filter-personal="1"', $html);
    }

    #[Test]
    public function news_page_renders_the_new_filter_with_child_chips(): void
    {
        $klasse = Group::factory()->create(['name' => 'Klasse 2c', 'protected' => false]);
        $parent = $this->makeParent();
        $parent->groups()->attach($klasse->id);
        Child::create(['first_name' => 'Ida', 'last_name' => 'Muster', 'class_id' => $klasse->id])->parents()->attach($parent->id);
        $this->makePost([$klasse], ['header' => 'Elternabend Klasse 2c']);

        $this->actingAs($parent)->get('/home')
            ->assertOk()
            ->assertSee('data-list-filter', false)
            ->assertSee('data-value="c', false)
            ->assertSee('Ida')
            ->assertSee('Nachrichten durchsuchen')
            ->assertSee('data-filter-groups="'.$klasse->id.'"', false)
            ->assertDontSee('filter_switch', false);
    }

    #[Test]
    public function termine_page_renders_the_filter_with_period_selection(): void
    {
        $klasse = Group::factory()->create(['name' => 'Klasse 4a', 'protected' => false]);
        $parent = $this->makeParent();
        $parent->groups()->attach($klasse->id);
        $termin = Termin::create([
            'terminname' => 'Sportfest',
            'start' => now()->addDays(2)->setTime(9, 0),
            'ende' => now()->addDays(2)->setTime(12, 0),
            'fullDay' => false,
            'public' => false,
        ]);
        DB::table('group_termine')->insert(['group_id' => $klasse->id, 'termin_id' => $termin->id]);

        $this->actingAs($parent)->get('/termine')
            ->assertOk()
            ->assertSee('data-list-filter', false)
            ->assertSee('Nächste Woche')
            ->assertSee('data-filter-section', false)
            ->assertSee('data-filter-groups="'.$klasse->id.'"', false)
            ->assertSee('Sportfest');
    }

    /**
     * @param  list<Group>  $groups
     */
    private function makePost(array $groups, array $attributes = []): Post
    {
        $post = Post::factory()->create($attributes + [
            'released' => 1,
            'author' => $this->makeParent()->id,
            'archiv_ab' => now()->addDays(10),
        ]);
        $post->groups()->attach(collect($groups)->pluck('id')->all());

        return $post->fresh(['groups']);
    }
}
