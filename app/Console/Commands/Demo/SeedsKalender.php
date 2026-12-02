<?php

namespace App\Console\Commands\Demo;

use App\Model\Holiday;
use App\Settings\CareSetting;
use Carbon\Carbon;

/**
 * Demo-Daten (demo:setup). Wird in App\Console\Commands\DemoSetup eingebunden.
 *
 * Kalenderlogik der Demo: Schuljahr (1.8.–31.7.) und Ferien werden relativ zum
 * heutigen Datum bestimmt, alle Demo-Termine (Ausflüge, Feste, Zeugnisse,
 * Vertretungen …) liegen auf Schultagen außerhalb der Ferien. Referenz für die
 * Ferien ist die Tabelle `holidays` (vorhandene Daten, z. B. aus der Ferien-API,
 * haben Vorrang); fehlen sie, legt createHolidays() Sachsen-Ferien an.
 */
trait SeedsKalender
{
    /** @var array<string, Carbon> */
    private array $demoDates = [];

    /**
     * Bekannte Ferien Sachsen (Jahr = Jahr des Ferienbeginns, wie HolidayService).
     * Für andere Jahre greift demoFerienRegel().
     */
    private const DEMO_FERIEN_SACHSEN = [
        2025 => [
            'Winterferien' => ['2025-02-17', '2025-03-01'],
            'Osterferien' => ['2025-04-18', '2025-04-25'],
            'Pfingstferien' => ['2025-05-30', '2025-05-30'],
            'Sommerferien' => ['2025-06-28', '2025-08-08'],
            'Herbstferien' => ['2025-10-06', '2025-10-18'],
            'Weihnachtsferien' => ['2025-12-22', '2026-01-02'],
        ],
        2026 => [
            'Winterferien' => ['2026-02-09', '2026-02-21'],
            'Osterferien' => ['2026-04-03', '2026-04-10'],
            'Pfingstferien' => ['2026-05-15', '2026-05-15'],
            'Sommerferien' => ['2026-07-04', '2026-08-14'],
            'Herbstferien' => ['2026-10-12', '2026-10-24'],
            'Weihnachtsferien' => ['2026-12-23', '2027-01-02'],
        ],
        2027 => [
            'Winterferien' => ['2027-02-08', '2027-02-19'],
            'Osterferien' => ['2027-03-26', '2027-04-02'],
            'Pfingstferien' => ['2027-05-15', '2027-05-18'],
            'Sommerferien' => ['2027-07-10', '2027-08-20'],
            'Herbstferien' => ['2027-10-11', '2027-10-23'],
            'Weihnachtsferien' => ['2027-12-23', '2028-01-01'],
        ],
    ];

    /** Suchmuster je Ferienart (Namen aus Demo bzw. Ferien-API, z. B. „pfingsferien sachsen 2027“). */
    private const DEMO_FERIEN_MUSTER = [
        'winter' => '%winter%',
        'ostern' => '%oster%',
        'pfingsten' => '%pfings%',
        'sommer' => '%sommer%',
        'herbst' => '%herbst%',
        'weihnachten' => '%weihnacht%',
    ];

    // =========================================================================
    // Schuljahr
    // =========================================================================

    /** Startjahr des Schuljahres, das heute umfasst (Schuljahr ab August). */
    private function demoSchuljahrStart(): int
    {
        return now()->month >= 8 ? now()->year : now()->year - 1;
    }

    /** z. B. „2026/27“ */
    private function demoSchuljahrLabel(): string
    {
        $start = $this->demoSchuljahrStart();

        return $start.'/'.substr((string) ($start + 1), -2);
    }

    /** Erster Schultag nach den Sommerferien des laufenden Schuljahres. */
    private function demoSchuljahrBeginn(): Carbon
    {
        $sommer = $this->demoFerien('sommer', $this->demoSchuljahrStart());
        $from = $sommer ? $sommer[1]->copy()->addDay() : Carbon::create($this->demoSchuljahrStart(), 8, 1);

        return $this->demoSchoolDayFrom($from);
    }

    /** Letzter Schultag vor den Sommerferien am Ende des laufenden Schuljahres. */
    private function demoSchuljahrEnde(): Carbon
    {
        $sommer = $this->demoFerien('sommer', $this->demoSchuljahrStart() + 1);
        $from = $sommer ? $sommer[0]->copy()->subDay() : Carbon::create($this->demoSchuljahrStart() + 1, 7, 31);

        return $this->demoSchoolDayFrom($from, -1);
    }

    // =========================================================================
    // Ferien
    // =========================================================================

    private function demoBundesland(): string
    {
        try {
            return app(CareSetting::class)->bundesland ?: 'SN';
        } catch (\Throwable) {
            return 'SN';
        }
    }

    /**
     * Ferien Sachsen für das laufende und das nächste Kalenderjahr des Schuljahres
     * anlegen – nur für Jahre, zu denen noch keine Ferien gespeichert sind
     * (sonst haben die vorhandenen Daten, z. B. aus der Ferien-API, Vorrang).
     */
    private function createHolidays(): void
    {
        $bundesland = $this->demoBundesland();
        $start = $this->demoSchuljahrStart();

        foreach ([$start, $start + 1] as $year) {
            if (Holiday::query()->where('year', $year)->where('bundesland', $bundesland)->exists()) {
                continue;
            }
            foreach ($this->demoFerienPlan($year) as $name => [$von, $bis]) {
                Holiday::firstOrCreate([
                    'year' => $year,
                    'bundesland' => $bundesland,
                    'name' => $name,
                    'start' => $von->toDateString(),
                    'end' => $bis->toDateString(),
                ]);
            }
        }
    }

    /**
     * @return array<string, array{0: Carbon, 1: Carbon}>
     */
    private function demoFerienPlan(int $year): array
    {
        if (isset(self::DEMO_FERIEN_SACHSEN[$year])) {
            return array_map(
                fn (array $p) => [Carbon::parse($p[0]), Carbon::parse($p[1])],
                self::DEMO_FERIEN_SACHSEN[$year],
            );
        }

        return $this->demoFerienRegel($year);
    }

    /**
     * Näherung der sächsischen Ferien für Jahre ohne hinterlegte Daten.
     *
     * @return array<string, array{0: Carbon, 1: Carbon}>
     */
    private function demoFerienRegel(int $year): array
    {
        $ostern = $this->demoOstersonntag($year);
        $winter = Carbon::create($year, 2, 8);
        $winter = $winter->isMonday() ? $winter : $winter->next(Carbon::MONDAY);
        $sommer = Carbon::create($year, 7, 4);
        $sommer = $sommer->isSaturday() ? $sommer : $sommer->next(Carbon::SATURDAY);
        $herbst = Carbon::create($year, 10, 6);
        $herbst = $herbst->isMonday() ? $herbst : $herbst->next(Carbon::MONDAY);
        $weihnachten = Carbon::create($year, 12, 22);
        $weihnachten = $weihnachten->isWeekend() ? $weihnachten->next(Carbon::MONDAY) : $weihnachten;

        return [
            'Winterferien' => [$winter, $winter->copy()->addDays(12)],
            'Osterferien' => [$ostern->copy()->subDays(2), $ostern->copy()->addDays(5)],
            // Sachsen: unterrichtsfreier Freitag nach Christi Himmelfahrt
            'Pfingstferien' => [$ostern->copy()->addDays(40), $ostern->copy()->addDays(40)],
            'Sommerferien' => [$sommer, $sommer->copy()->addDays(41)],
            'Herbstferien' => [$herbst, $herbst->copy()->addDays(12)],
            'Weihnachtsferien' => [$weihnachten, Carbon::create($year + 1, 1, 2)],
        ];
    }

    /** Ostersonntag (gregorianisch, Gaußsche Osterformel) – ohne ext-calendar. */
    private function demoOstersonntag(int $year): Carbon
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return Carbon::create($year, $month, $day)->startOfDay();
    }

    /**
     * Ferienzeitraum einer Art im Kalenderjahr (Jahr des Ferienbeginns), bevorzugt aus
     * der Datenbank (längster passender Zeitraum), sonst aus dem Demo-Ferienplan.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function demoFerien(string $art, int $year): ?array
    {
        $holiday = Holiday::query()
            ->where('bundesland', $this->demoBundesland())
            ->where('name', 'like', self::DEMO_FERIEN_MUSTER[$art])
            ->whereYear('start', $year)
            ->get()
            ->sortByDesc(fn (Holiday $h) => $h->start->diffInDays($h->end))
            ->first();
        if ($holiday) {
            return [$holiday->start->copy()->startOfDay(), $holiday->end->copy()->startOfDay()];
        }

        $name = [
            'winter' => 'Winterferien', 'ostern' => 'Osterferien', 'pfingsten' => 'Pfingstferien',
            'sommer' => 'Sommerferien', 'herbst' => 'Herbstferien', 'weihnachten' => 'Weihnachtsferien',
        ][$art];

        return $this->demoFerienPlan($year)[$name] ?? null;
    }

    /** Liegt der Tag in Ferien (Wochenenden zählen nicht als Ferientag)? */
    private function demoInFerien(Carbon $day): bool
    {
        return Holiday::query()
            ->whereDate('start', '<=', $day->toDateString())
            ->whereDate('end', '>=', $day->toDateString())
            ->exists();
    }

    /** Nächster Schultag ab $day (inkl.), mit $direction = -1 rückwärts. */
    private function demoSchoolDayFrom(Carbon $day, int $direction = 1): Carbon
    {
        $d = $day->copy()->startOfDay();
        for ($i = 0; $i < 90 && ! $this->demoIsSchoolDay($d); $i++) {
            $d->addDays($direction);
        }

        return $d;
    }

    /** Nächster Schultag mit dem ISO-Wochentag $weekday ab $from (inkl.). */
    private function demoSchoolWeekdayFrom(Carbon $from, int $weekday): Carbon
    {
        $d = $from->copy()->startOfDay();
        for ($i = 0; $i < 120; $i++, $d->addDay()) {
            if ($d->dayOfWeekIso === $weekday && $this->demoIsSchoolDay($d)) {
                return $d;
            }
        }

        return $d;
    }

    /** Wochentag + Datum auf Deutsch, z. B. „Donnerstag, 10.12.“ */
    private function demoWochentag(Carbon $day, string $format = 'l, d.m.'): string
    {
        return $day->copy()->locale('de')->translatedFormat($format);
    }

    /** „morgen“, wenn $day morgen ist, sonst „am Montag, 04.01.“ */
    private function demoWann(Carbon $day): string
    {
        return $day->isSameDay(Carbon::tomorrow()) ? 'morgen' : 'am '.$this->demoWochentag($day);
    }

    // =========================================================================
    // Demo-Termine (einmal berechnet, überall gleich verwendet)
    // =========================================================================

    private function demoDate(string $key): Carbon
    {
        return ($this->demoDates[$key] ??= $this->demoComputeDate($key))->copy();
    }

    private function demoComputeDate(string $key): Carbon
    {
        $today = Carbon::today();
        $sj = $this->demoSchuljahrStart();

        return match ($key) {
            // Vertretungsplan: Frau Hoffmann krank am nächsten, Herr Berger auf Fortbildung am übernächsten Schultag
            'krank' => $this->demoSchoolDayFrom($today->copy()->addDay()),
            'fortbildung' => $this->demoSchoolDayFrom($this->demoDate('krank')->addDay()),
            // Fototermin 1a am nächsten Schultag (Herr Berger ist da)
            'fototermin' => $this->demoDate('krank'),
            'elternabend_1a' => $this->demoSchoolDayFrom($today->copy()->addWeeks(2)),
            'elterngespraeche_3b' => $this->demoSchoolDayFrom($today->copy()->addDays(8)),
            'ausflug_3b' => (function () use ($today) {
                $d = $this->demoSchoolDayFrom($today->copy()->addWeeks(3), -1);

                return $d->lt($today->copy()->addDays(15)) ? $this->demoSchoolDayFrom($today->copy()->addWeeks(3)) : $d;
            })(),
            // Zoo-Ausflug 1a an einem Freitag nach Ablauf der Elternabfrage (Frist heute + 6 Tage)
            'zoo' => $this->demoSchoolWeekdayFrom($today->copy()->addDays(8), Carbon::FRIDAY),
            'elternrat' => $this->demoSchoolWeekdayFrom($today->copy()->addDays(2), Carbon::THURSDAY),
            'arbeitstreffen' => $this->demoSchoolDayFrom($today->copy()->addWeeks(4)),
            'tag_der_offenen_tuer' => $this->demoFirstFuture(function (int $year) {
                // Samstag ab Mitte Januar, nicht in Ferien
                $d = Carbon::create($year, 1, 9);
                $d = $d->isSaturday() ? $d : $d->next(Carbon::SATURDAY);
                while ($this->demoInFerien($d)) {
                    $d->addWeek();
                }

                return $d;
            }, $sj + 1),
            'konzert' => $this->demoFirstFuture(function (int $year) {
                // Donnerstag gut eine Woche vor den Osterferien
                $ostern = $this->demoFerien('ostern', $year)[0] ?? $this->demoOstersonntag($year);

                return $this->demoSchoolDayFrom($ostern->copy()->previous(Carbon::THURSDAY)->subWeek(), -1);
            }, $sj + 1),
            'sommerfest' => $this->demoFirstFuture(function (int $year) {
                // Samstag zwei Wochen vor dem letzten Samstag vor den Sommerferien (Mitte/Ende Juni)
                $sommer = $this->demoFerien('sommer', $year)[0] ?? Carbon::create($year, 7, 4);

                return $sommer->copy()->previous(Carbon::SATURDAY)->subWeeks(2);
            }, $sj + 1),
            'pfingstferien' => $this->demoFirstFuture(
                fn (int $year) => $this->demoFerien('pfingsten', $year)[0] ?? $this->demoOstersonntag($year)->addDays(40),
                $sj + 1,
            ),
            default => throw new \InvalidArgumentException("Unbekanntes Demo-Datum: {$key}"),
        };
    }

    /** Erstes Datum ab heute aus $forYear($year), $forYear($year + 1), … */
    private function demoFirstFuture(callable $forYear, int $year): Carbon
    {
        for ($y = $year; $y < $year + 3; $y++) {
            $d = $forYear($y);
            if ($d->gte(Carbon::today())) {
                return $d;
            }
        }

        return $d;
    }

    /**
     * Nächste Zeugnisausgabe in Sachsen: Halbjahresinformation am letzten Schultag vor den
     * Winterferien, Jahreszeugnis am letzten Schultag vor den Sommerferien.
     *
     * @return array{0: string, 1: Carbon}
     */
    private function demoZeugnisausgabe(): array
    {
        $year = $this->demoSchuljahrStart() + 1;
        for ($y = $year; $y < $year + 2; $y++) {
            foreach (['winter' => 'Ausgabe der Halbjahresinformationen', 'sommer' => 'Zeugnisausgabe (Jahreszeugnisse)'] as $art => $name) {
                $ferien = $this->demoFerien($art, $y);
                if (! $ferien) {
                    continue;
                }
                $tag = $this->demoSchoolDayFrom($ferien[0]->copy()->subDay(), -1);
                if ($tag->gte(Carbon::today())) {
                    return [$name, $tag];
                }
            }
        }

        return ['Zeugnisausgabe (Jahreszeugnisse)', $this->demoSchuljahrEnde()];
    }
}
