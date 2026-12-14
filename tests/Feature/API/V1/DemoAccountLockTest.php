<?php

namespace Tests\Feature\API\V1;

use App\Model\User;
use Laravel\Sanctum\Sanctum;

/**
 * H-5: Auf dem Demo-Server (DEMO_NIGHTLY_RESET) können Demo-Konten ihr Passwort nicht ändern.
 */
class DemoAccountLockTest extends AppApiTestCase
{
    private function demoUser(): User
    {
        return User::factory()->create(['email' => 'mueller@ev-schulzentrum-demo.de', 'changePassword' => false]);
    }

    /** @test */
    public function demo_account_cannot_change_password_while_nightly_reset_is_active(): void
    {
        config(['demo.nightly_reset' => true]);
        Sanctum::actingAs($this->demoUser());

        $this->putJson('/api/v1/me/password', [
            'current_password' => 'password',
            'password' => 'NeuesPasswort123',
            'password_confirmation' => 'NeuesPasswort123',
        ])->assertForbidden()->assertJsonPath('message', 'Im Demo-Zugang nicht möglich.');
    }

    /** @test */
    public function other_accounts_and_disabled_demo_mode_are_not_affected(): void
    {
        config(['demo.nightly_reset' => true]);
        Sanctum::actingAs(User::factory()->create(['email' => 'eltern@schule.de', 'changePassword' => false]));
        $this->putJson('/api/v1/me/password', [])->assertStatus(422);

        config(['demo.nightly_reset' => false]);
        Sanctum::actingAs($this->demoUser());
        $this->putJson('/api/v1/me/password', [])->assertStatus(422);
    }
}
