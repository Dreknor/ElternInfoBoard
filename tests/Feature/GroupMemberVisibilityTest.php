<?php

namespace Tests\Feature;

use App\Model\Group;
use App\Model\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Sichtbarkeit von Kontaktdaten der Gruppenmitglieder:
 * Eltern sehen nur öffentliche Daten, Mitarbeiter („edit groups“) zusätzlich
 * die Konto-E-Mail, wenn keine öffentliche E-Mail hinterlegt ist.
 */
class GroupMemberVisibilityTest extends TestCase
{
    private Group $group;

    private User $withPublicMail;

    private User $withoutPublicData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['view groups', 'edit groups', 'create own group'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->group = Group::factory()->create(['active' => true, 'name' => 'Klassengruppe Zebra 7']);

        $this->withPublicMail = User::factory()->create([
            'email' => 'konto-a@example.org',
            'publicMail' => 'oeffentlich-a@example.org',
            'publicPhone' => '0351 123',
        ]);
        $this->withoutPublicData = User::factory()->create([
            'name' => 'Ohne Öffentliche Daten',
            'email' => 'konto-b@example.org',
            'publicMail' => null,
            'publicPhone' => null,
        ]);

        $this->group->users()->attach([$this->withPublicMail->id, $this->withoutPublicData->id]);
    }

    private function parent(): User
    {
        $parent = User::factory()->create();
        $parent->givePermissionTo(['view groups', 'create own group']);
        $this->group->users()->attach($parent->id);

        return $parent;
    }

    private function staff(): User
    {
        $staff = User::factory()->create();
        $staff->givePermissionTo(['view groups', 'edit groups', 'create own group']);

        return $staff;
    }

    #[Test]
    public function parents_only_see_public_data_of_group_members(): void
    {
        $this->actingAs($this->parent())->get('groups')
            ->assertOk()
            ->assertSee('oeffentlich-a@example.org')
            ->assertSee('0351 123')
            ->assertSee('Ohne Öffentliche Daten')
            ->assertDontSee('konto-a@example.org')
            ->assertDontSee('konto-b@example.org')
            ->assertDontSee('Konto-E-Mail, nicht öffentlich');
    }

    #[Test]
    public function staff_see_account_mail_only_when_no_public_mail_exists(): void
    {
        $this->actingAs($this->staff())->get('groups')
            ->assertOk()
            ->assertSee('oeffentlich-a@example.org')
            ->assertDontSee('konto-a@example.org')
            ->assertSee('konto-b@example.org')
            ->assertSee('Konto-E-Mail, nicht öffentlich');
    }

    #[Test]
    public function parents_adding_users_to_own_group_do_not_see_private_data(): void
    {
        $parent = $this->parent();
        $ownGroup = Group::factory()->create(['owner_id' => $parent->id]);

        $this->actingAs($parent)->get("groups/{$ownGroup->id}/add")
            ->assertOk()
            ->assertSee('oeffentlich-a@example.org')
            ->assertSee('Ohne Öffentliche Daten')
            ->assertDontSee('konto-a@example.org')
            ->assertDontSee('konto-b@example.org')
            ->assertDontSee('Konto-E-Mail, nicht öffentlich')
            ->assertDontSee($this->group->name);
    }

    #[Test]
    public function staff_adding_users_see_account_mail_as_fallback(): void
    {
        $staff = $this->staff();
        $ownGroup = Group::factory()->create(['owner_id' => $staff->id]);

        $this->actingAs($staff)->get("groups/{$ownGroup->id}/add")
            ->assertOk()
            ->assertSee('oeffentlich-a@example.org')
            ->assertDontSee('konto-a@example.org')
            ->assertSee('konto-b@example.org')
            ->assertSee('Konto-E-Mail, nicht öffentlich');
    }
}
