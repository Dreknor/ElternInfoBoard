<?php

namespace Tests\Feature\API\V1;

use App\Model\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

/**
 * H-4: Nicht freigegebene Beiträge sind nur für Autor und Personen mit
 * Bearbeitungs-/Freigaberecht sichtbar – „view all“ allein reicht nicht.
 */
class UnreleasedPostAccessTest extends AppApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['view all', 'edit posts', 'release posts'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
    }

    /** @test */
    public function view_all_does_not_open_unreleased_posts(): void
    {
        $group = $this->group();
        $parent = $this->parentIn($group);
        $parent->givePermissionTo('view all');
        $draft = $this->postIn($group, ['released' => 0, 'header' => 'Entwurf']);
        $released = $this->postIn($group, ['header' => 'Freigegeben']);
        Sanctum::actingAs($parent);

        $this->getJson("/api/v1/posts/{$draft->id}")->assertForbidden();
        $this->getJson("/api/v1/posts/{$released->id}")->assertOk();
        $ids = collect($this->getJson('/api/v1/posts')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($draft->id, $ids);
        $this->assertContains($released->id, $ids);
    }

    /** @test */
    public function recipient_without_rights_cannot_open_unreleased_post(): void
    {
        $group = $this->group();
        $parent = $this->parentIn($group);
        $draft = $this->postIn($group, ['released' => 0]);
        Sanctum::actingAs($parent);

        $this->getJson("/api/v1/posts/{$draft->id}")->assertForbidden();
    }

    /** @test */
    public function author_and_editors_can_open_unreleased_posts(): void
    {
        $group = $this->group();
        $author = User::factory()->create(['changePassword' => false]);
        $editor = User::factory()->create(['changePassword' => false]);
        $editor->givePermissionTo('edit posts');
        $releaser = User::factory()->create(['changePassword' => false]);
        $releaser->givePermissionTo('release posts');
        $draft = $this->postIn($group, ['released' => 0, 'author' => $author->id]);

        foreach ([$author, $editor, $releaser] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/v1/posts/{$draft->id}")->assertOk();
        }
    }
}
