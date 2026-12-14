<?php

namespace Tests\Feature;

use App\Model\Group;
use App\Model\User;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Löschen von Gruppen – insbesondere privater Gruppen anderer Nutzer,
 * die durch den GetGroupsScope ausgeblendet werden.
 */
class GroupDeleteTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Permission::findOrCreate('delete groups', 'web');

        $this->admin = User::factory()->create(['password' => Hash::make('geheim123')]);
        $this->admin->givePermissionTo('delete groups');
    }

    #[Test]
    public function admin_can_delete_private_group_of_other_user(): void
    {
        $owner = User::factory()->create();
        $group = Group::factory()->create(['owner_id' => $owner->id]);

        $this->actingAs($this->admin)
            ->from('/groups?private=1')
            ->delete('/groups/'.$group->id.'/delete', ['passwort' => 'geheim123'])
            ->assertRedirect('/groups?private=1');

        $this->assertSoftDeleted('groups', ['id' => $group->id]);
    }

    #[Test]
    public function wrong_password_does_not_delete_group(): void
    {
        $owner = User::factory()->create();
        $group = Group::factory()->create(['owner_id' => $owner->id]);

        $this->actingAs($this->admin)
            ->from('/groups')
            ->delete('/groups/'.$group->id.'/delete', ['passwort' => 'falsch'])
            ->assertRedirect('/groups')
            ->assertSessionHas('type', 'danger');

        $this->assertNotSoftDeleted('groups', ['id' => $group->id]);
    }
}
