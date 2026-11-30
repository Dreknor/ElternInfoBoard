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
        if (! Gate::allows('create', Termin::class) || self::find($post) === null) {
            return null;
        }

        return redirect(url('termine/create/'.$post->id))->with([
            'type' => 'success',
            'Meldung' => trim($meldung.' Im Beitrag wurde ein Datum gefunden. Soll dafür ein Termin angelegt werden?'),
        ]);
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
