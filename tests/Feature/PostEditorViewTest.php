<?php

namespace Tests\Feature;

use App\Model\Group;
use App\Model\User;
use App\Model\UserAppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesModules;
use Tests\TestCase;

/**
 * „Neue Mitteilung“: neue Standardansicht mit Rückweg zur klassischen Ansicht;
 * Felder erscheinen nur mit den passenden Rechten.
 */
class PostEditorViewTest extends TestCase
{
    use ActivatesModules;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        foreach (['create posts', 'release posts', 'send urgent message', 'create polls'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->activateModule('externe Angebote');
        $this->activateModule('Push to WordPress');
        Group::factory()->create(['name' => 'Klasse 3a']);
    }

    private function teacher(array $permissions = ['create posts']): User
    {
        $user = User::factory()->create(['password_changed_at' => now()]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    #[Test]
    public function new_view_is_default_and_respects_permissions(): void
    {
        $this->actingAs($this->teacher())->get('/posts/create')
            ->assertOk()
            ->assertSee('Zur klassischen Ansicht')
            ->assertSee('durch Leitung veröffentlichen')
            ->assertSee('Klasse 3a')
            ->assertDontSee('name="confidential"', false)
            ->assertDontSee('name="urgent"', false)
            ->assertDontSee('value="poll"', false)
            ->assertDontSee('später veröffentlichen');
    }

    #[Test]
    public function leadership_sees_release_confidential_urgent_and_poll(): void
    {
        $this->actingAs($this->teacher(['create posts', 'release posts', 'send urgent message', 'create polls']))
            ->get('/posts/create')
            ->assertOk()
            ->assertSee('später veröffentlichen')
            ->assertSee('name="confidential"', false)
            ->assertSee('name="urgent"', false)
            ->assertSee('name="password"', false)
            ->assertSee('value="poll"', false)
            ->assertSee('Externes Angebot');
    }

    #[Test]
    public function user_can_switch_to_classic_view_and_back(): void
    {
        $user = $this->teacher();

        $this->actingAs($user)->put('/einstellungen/beitragsansicht', ['post_editor' => 'classic'])
            ->assertRedirect(url('posts/create'));
        $this->assertSame('classic', UserAppSettings::firstWhere('user_id', $user->id)->settings['post_editor']);

        $this->actingAs($user)->get('/posts/create')
            ->assertOk()
            ->assertSee('Zur neuen Ansicht wechseln')
            ->assertSee('neue Mitteilung verfassen');

        $this->actingAs($user)->put('/einstellungen/beitragsansicht', ['post_editor' => 'neu']);
        $this->assertArrayNotHasKey('post_editor', UserAppSettings::firstWhere('user_id', $user->id)->settings);

        $this->actingAs($user)->get('/posts/create')->assertSee('Zur klassischen Ansicht');
    }

    #[Test]
    public function invalid_view_value_is_rejected(): void
    {
        $this->actingAs($this->teacher())->put('/einstellungen/beitragsansicht', ['post_editor' => 'egal'])
            ->assertSessionHasErrors('post_editor');
    }
}
