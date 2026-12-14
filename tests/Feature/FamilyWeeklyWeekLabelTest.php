<?php

namespace Tests\Feature;

use App\Services\FamilyWeeklyService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * N-5: Wochenbezeichnung bei Monats- und Jahreswechsel.
 */
class FamilyWeeklyWeekLabelTest extends TestCase
{
    /** @test */
    public function week_label_handles_month_and_year_change(): void
    {
        Carbon::setLocale('de');

        $this->assertSame('KW 50: 07.–11. Dezember 2026',
            FamilyWeeklyService::weekLabel(Carbon::parse('2026-12-07'), Carbon::parse('2026-12-11')));
        $this->assertSame('KW 49: 30. November – 4. Dezember 2026',
            FamilyWeeklyService::weekLabel(Carbon::parse('2026-11-30'), Carbon::parse('2026-12-04')));
        $this->assertSame('KW 1: 29. Dezember 2025 – 2. Januar 2026',
            FamilyWeeklyService::weekLabel(Carbon::parse('2025-12-29'), Carbon::parse('2026-01-02')));
    }
}
