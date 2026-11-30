<?php

namespace App\Support;

use App\Model\Post;
use App\Model\Termin;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Findet ein Datum (TT.MM.JJJJ oder TT.MM.) in Überschrift oder Text eines Beitrags,
 * damit nach dem Speichern ein Termin vorgeschlagen werden kann.
 *
 * Früher war das Muster mit ^…$ verankert und prüfte den HTML-Text – der Vorschlag kam
 * dadurch nur, wenn die Überschrift ausschließlich aus einem Datum bestand.
 */
class PostDateDetector
{
    private const PATTERN = '/(?<![\d.])(0?[1-9]|[12]\d|3[01])\.(0?[1-9]|1[0-2])\.((?:19|20)\d{2})?(?![\d])/u';

    /**
     * @return array{date: Carbon, match: string, in_header: bool}|null
     */
    public static function find(Post $post, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();

        foreach (['header' => true, 'news' => false] as $field => $inHeader) {
            $text = self::plainText((string) $post->{$field});

            if (! preg_match_all(self::PATTERN, $text, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $date = self::toDate((int) $match[1], (int) $match[2], $match[3] ?? '', $now);

                if ($date !== null) {
                    return ['date' => $date, 'match' => $match[0], 'in_header' => $inHeader];
                }
            }
        }

        return null;
    }

    /**
     * Weiterleitung zum Terminvorschlag, wenn ein Datum gefunden wurde und die Person Termine anlegen darf.
     */
    public static function suggestionRedirect(Post $post, string $meldung): ?RedirectResponse
    {
        if (! Gate::allows('create', Termin::class)) {
            return null;
        }

        $found = self::find($post);

        // Keinen Termin vorschlagen, den es schon gibt
        if ($found === null || self::existingTermin(self::suggestedName($post, $found), $found['date']) !== null) {
            return null;
        }

        return redirect(url('termine/create/'.$post->id))->with([
            'type' => 'success',
            'Meldung' => trim($meldung.' Im Beitrag wurde ein Datum gefunden. Soll dafür ein Termin angelegt werden?'),
        ]);
    }

    /**
     * Terminname aus der Überschrift ohne das gefundene Datum („Theaterbesuch am 18.12.2026“ → „Theaterbesuch“).
     *
     * @param  array{date: Carbon, match: string, in_header: bool}  $found
     */
    public static function suggestedName(Post $post, array $found): string
    {
        $name = (string) $post->header;

        if ($found['in_header']) {
            $name = trim(preg_replace('/\s*(am|vom|ab|bis)?\s*'.preg_quote($found['match'], '/').'\s*/iu', ' ', $name) ?? $name);
        }

        $name = trim($name, " \t\n\r\0\x0B-–:,");

        return $name === '' ? (string) $post->header : $name;
    }

    /**
     * Gibt es am selben Tag schon einen Termin mit diesem Namen (Groß-/Kleinschreibung egal)?
     */
    public static function existingTermin(string $name, Carbon $date): ?Termin
    {
        $normalized = self::normalizeName($name);

        return Termin::withoutGlobalScope('date')
            ->whereDate('start', '<=', $date->toDateString())
            ->whereDate('ende', '>=', $date->toDateString())
            ->get()
            ->first(fn (Termin $termin) => self::normalizeName((string) $termin->terminname) === $normalized);
    }

    public static function normalizeName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    private static function plainText(string $value): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ' ', $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    private static function toDate(int $day, int $month, string $year, Carbon $now): ?Carbon
    {
        $explicitYear = $year !== '';
        $yearValue = $explicitYear ? (int) $year : $now->year;

        if (! checkdate($month, $day, $yearValue)) {
            return null;
        }

        $date = Carbon::create($yearValue, $month, $day, 0, 0, 0, $now->getTimezone());

        // „18.12.“ ohne Jahr: liegt der Tag schon zurück, ist das nächste Jahr gemeint
        if (! $explicitYear && $date->lt($now->copy()->startOfDay())) {
            $nextYear = $yearValue + 1;
            if (! checkdate($month, $day, $nextYear)) {
                return null;
            }
            $date = Carbon::create($nextYear, $month, $day, 0, 0, 0, $now->getTimezone());
        }

        return $date;
    }
}
