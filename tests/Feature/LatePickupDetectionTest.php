<?php

namespace Tests\Feature;

use App\Model\Child;
use App\Model\LatePickup;
use App\Model\Schickzeiten;
use App\Services\LatePickupService;
use App\Settings\CareSetting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Erfassung verspäteter Abholungen: Jedes Kind, das nach Betreuungsende
 * abgemeldet wird, muss in der Übersicht erscheinen.
 */
class LatePickupDetectionTest extends TestCase
{
    use RefreshDatabase;

    private LatePickupService $service;

    private Carbon $day;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = app(CareSetting::class);
        $settings->end_time = '16:00';
        $settings->save();

        $this->service = app(LatePickupService::class);
        $this->day = Carbon::parse('2026-11-25'); // Mittwoch
    }

    private function schickzeit(Child $child, array $attributes): void
    {
        Schickzeiten::create(array_merge(['child_id' => $child->id, 'child_name' => $child->first_name, 'users_id' => null], $attributes));
    }

    #[Test]
    public function kind_ohne_schickzeit_wird_nach_betreuungsende_erfasst(): void
    {
        $child = Child::factory()->create();

        $late = $this->service->detectAndRecord($child, null, $this->day->copy()->setTime(16, 20));

        $this->assertNotNull($late);
        $this->assertSame('16:00', $late->expected_time->format('H:i'));
        $this->assertSame(20, $late->delay_minutes);
    }

    #[Test]
    public function ab_zeit_ohne_spaetestens_wird_nach_betreuungsende_erfasst(): void
    {
        $child = Child::factory()->create();
        $this->schickzeit($child, ['weekday' => 3, 'type' => 'ab', 'time_ab' => '14:00:00']);

        $this->assertNotNull($this->service->detectAndRecord($child, null, $this->day->copy()->setTime(16, 10)));
    }

    #[Test]
    public function tagesaktuelle_schickzeit_ersetzt_die_des_wochentags(): void
    {
        $child = Child::factory()->create();
        $this->schickzeit($child, ['weekday' => 3, 'type' => 'genau', 'time' => '17:00:00']);
        $this->schickzeit($child, ['weekday' => 3, 'specific_date' => $this->day->toDateString(), 'type' => 'genau', 'time' => '14:00:00']);

        $late = $this->service->detectAndRecord($child, null, $this->day->copy()->setTime(16, 30));

        $this->assertNotNull($late);
        $this->assertSame('14:00', $late->expected_time->format('H:i'));
        $this->assertSame(150, $late->delay_minutes);
    }

    #[Test]
    public function abholung_vor_betreuungsende_wird_nicht_erfasst(): void
    {
        $child = Child::factory()->create();
        $this->schickzeit($child, ['weekday' => 3, 'type' => 'genau', 'time' => '14:00:00']);

        $this->assertNull($this->service->detectAndRecord($child, null, $this->day->copy()->setTime(15, 30)));
        $this->assertSame(0, LatePickup::count());
    }

    #[Test]
    public function wochenuebersicht_zeigt_alle_eintraege_der_woche(): void
    {
        $child = Child::factory()->create();

        foreach (['2026-11-23', '2026-11-25', '2026-11-29'] as $date) {
            $this->service->detectAndRecord($child, null, Carbon::parse($date.' 16:30'));
        }

        $overview = $this->service->weeklyOverview(Carbon::parse('2026-11-23')->startOfWeek(), Carbon::parse('2026-11-23')->endOfWeek());

        $this->assertSame(3, $overview->flatten()->count());
    }
}
