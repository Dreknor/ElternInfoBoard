<?php

namespace Tests\Feature;

use App\Http\Controllers\MailUnsubscribeController;
use App\Mail\AktuelleInformationen;
use App\Model\User;
use App\Services\Notifications\NotificationCategory;
use App\Services\Notifications\NotificationPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Abbestellen der E-Mail-Zusammenfassung über den Link/List-Unsubscribe-Header:
 * täglich → wöchentlich → (nur mit „disable news mail“) keine Mail.
 */
class NewsDigestUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function user(string $rhythmus, bool $darfAbbestellen = false): User
    {
        $user = User::factory()->create(['benachrichtigung' => $rhythmus, 'changePassword' => false]);

        if ($darfAbbestellen) {
            Permission::firstOrCreate(['name' => NotificationCategory::DISABLE_NEWS_MAIL_PERMISSION, 'guard_name' => 'web']);
            $user->givePermissionTo(NotificationCategory::DISABLE_NEWS_MAIL_PERMISSION);
        }

        return $user->fresh();
    }

    private function mailAllowed(User $user): bool
    {
        return NotificationPreferences::allows($user->fresh(), NotificationCategory::NACHRICHTEN, 'mail');
    }

    /** @test */
    public function link_without_valid_signature_is_rejected(): void
    {
        $user = $this->user('daily');

        $this->get('mail/abbestellen/'.$user->id)->assertForbidden();
        $this->post('mail/abbestellen/'.$user->id)->assertForbidden();
        $this->post(MailUnsubscribeController::urlFor($user).'x')->assertForbidden();

        $this->assertSame('daily', $user->fresh()->benachrichtigung);
    }

    /** @test */
    public function get_only_shows_confirmation_without_changing_anything(): void
    {
        $user = $this->user('daily');

        $this->get(MailUnsubscribeController::urlFor($user))
            ->assertOk()
            ->assertSee('wöchentlich');

        $this->assertSame('daily', $user->fresh()->benachrichtigung);
    }

    /** @test */
    public function daily_is_switched_to_weekly_by_one_click(): void
    {
        $user = $this->user('daily', darfAbbestellen: true);

        $this->post(MailUnsubscribeController::urlFor($user), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk();

        $this->assertSame('weekly', $user->fresh()->benachrichtigung);
        $this->assertTrue($this->mailAllowed($user), 'erste Stufe schaltet die Mail nicht ganz ab');
    }

    /** @test */
    public function weekly_without_permission_stays_weekly(): void
    {
        $user = $this->user('weekly');

        $this->post(MailUnsubscribeController::urlFor($user), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk();

        $this->assertSame('weekly', $user->fresh()->benachrichtigung);
        $this->assertTrue($this->mailAllowed($user));
    }

    /** @test */
    public function weekly_with_permission_disables_digest(): void
    {
        $user = $this->user('weekly', darfAbbestellen: true);

        $this->post(MailUnsubscribeController::urlFor($user))
            ->assertOk()
            ->assertSee('keine Zusammenfassung mehr');

        $this->assertFalse($this->mailAllowed($user));
    }

    /** @test */
    public function header_is_only_set_when_unsubscribing_changes_something(): void
    {
        $daily = $this->user('daily');
        $weekly = $this->user('weekly');
        $weeklyAllowed = $this->user('weekly', darfAbbestellen: true);

        $headers = fn (User $u) => (new AktuelleInformationen(collect(), 'Eltern', [], collect(), collect(), [], null, $u->id))->headers()->text;

        $this->assertArrayHasKey('List-Unsubscribe', $headers($daily));
        $this->assertSame('List-Unsubscribe=One-Click', $headers($daily)['List-Unsubscribe-Post']);
        $this->assertArrayHasKey('List-Unsubscribe', $headers($weeklyAllowed));
        $this->assertArrayNotHasKey('List-Unsubscribe', $headers($weekly));

        // Testmail ohne Empfänger-ID: kein Header
        $this->assertSame([], (new AktuelleInformationen(collect(), 'Eltern', [], collect(), collect(), []))->headers()->text);
    }

    /** @test */
    public function footer_contains_unsubscribe_link(): void
    {
        $user = $this->user('daily');

        $html = (new AktuelleInformationen(collect(), 'Eltern', [], collect(), collect(), [], null, $user->id))->render();

        $this->assertStringContainsString('Nur noch wöchentlich erhalten', $html);
        $this->assertStringContainsString('mail/abbestellen/'.$user->id, $html);
    }
}
