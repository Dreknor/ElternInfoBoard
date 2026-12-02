<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Resources\V1\ChildResource;
use App\Mail\NeuerTeilnehmerMail;
use App\Model\Arbeitsgemeinschaft;
use App\Model\Child;
use App\Model\Group;
use App\Model\Reinigung;
use App\Model\ReinigungsTask;
use App\Model\Vertretung;
use App\Model\VertretungsplanAbsence;
use App\Model\VertretungsplanNews;
use App\Model\VertretungsplanWeek;
use App\Services\App\Family;
use App\Services\App\KrankmeldungService;
use App\Services\FamilyWeeklyService;
use App\Services\StundenplanDataProvider;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * @group Familie
 */
class ParentController extends ApiController
{
    /**
     * Kind krankmelden (nur eigene Kinder, Datum `Y-m-d`, idempotent).
     *
     * @bodyParam child_id int required
     * @bodyParam start date required Example: 2026-09-25
     * @bodyParam ende date required Example: 2026-09-26
     * @bodyParam kommentar string
     * @bodyParam disease_id int Meldepflichtige Erkrankung.
     */
    public function storeKrankmeldung(Request $request, KrankmeldungService $service): JsonResponse
    {
        $data = $request->validate([
            'child_id' => 'required|integer|exists:children,id',
            'start' => 'required|date_format:Y-m-d|after_or_equal:'.today()->subDays(14)->toDateString(),
            'ende' => 'required|date_format:Y-m-d|after_or_equal:start',
            'kommentar' => 'nullable|string|max:2000',
            'disease_id' => 'nullable|integer|exists:diseases,id',
            'files' => 'nullable|array|max:5',
            'files.*' => \App\Support\Uploads::fileRules(10240),
        ]);
        $user = $request->user();
        abort_unless(Family::mayManage($user, (int) $data['child_id']), 403, 'Sie können nur Kinder krankmelden, für die Sie berechtigt sind.');

        $krankmeldung = $service->create(
            $user,
            Child::findOrFail($data['child_id']),
            null,
            Carbon::createFromFormat('Y-m-d', $data['start']),
            Carbon::createFromFormat('Y-m-d', $data['ende']),
            trim((string) ($data['kommentar'] ?? '')) ?: 'Krank',
            $data['disease_id'] ?? null,
            $request->file('files', []),
        );

        return response()->json(['data' => [
            'id' => $krankmeldung->id,
            'child_id' => $krankmeldung->child_id,
            'start' => $krankmeldung->start->toDateString(),
            'ende' => $krankmeldung->ende->toDateString(),
            'kommentar' => $krankmeldung->kommentar,
            'readmission_hint' => $service->readmissionHint($krankmeldung->disease_id),
        ], 'message' => 'Krankmeldung gesendet.'], 201);
    }

    /**
     * Einstellungen je Kind ändern (Benachrichtigung bei Check-in/-out).
     *
     * @bodyParam notification boolean required
     */
    public function updateChild(Request $request, Child $child): JsonResponse
    {
        abort_unless(Family::mayManage($request->user(), $child), 403);
        $request->validate(['notification' => 'required|boolean']);
        $child->update(['notification' => $request->boolean('notification')]);

        return response()->json(['data' => new ChildResource($child->fresh(['group', 'class']))]);
    }

    /**
     * Stundenplan eines Kindes für eine Woche.
     *
     * @queryParam week string ISO-Woche `YYYY-Www`. Example: 2026-W40
     */
    public function stundenplan(Request $request, Child $child, FamilyWeeklyService $weekly, StundenplanDataProvider $provider): JsonResponse
    {
        $user = $request->user();
        abort_unless(Family::ownsChild($user, $child), 403);
        $request->validate(['week' => ['nullable', 'regex:/^\d{4}-W\d{1,2}$/']]);

        $weekStart = null;
        if ($week = $request->input('week')) {
            [$y, $w] = explode('-W', $week);
            $weekStart = now()->setISODate((int) $y, (int) $w)->startOfWeek();
        }
        $data = $weekly->getWeeklyData($user, $weekStart);
        $entry = $data['children']->first(fn ($c) => $c['child']->id === $child->id);

        $klasse = $entry['klasse'] ?? null;

        return response()->json(['data' => [
            'klasse' => $klasse,
            // false: Klasse nicht im Stundenplan gefunden – die App bietet die Auswahl an.
            'klasse_gefunden' => $klasse !== null && in_array($klasse, array_column($provider->klassen(), 'kurzform'), true),
            'klasse_auswahl' => $child->stundenplan_klasse,
            'week_start' => $data['week_start']->toDateString(),
            'days' => collect($entry['days'] ?? [])->map(fn ($d, $day) => [
                'day' => $day,
                'date' => $d['date']->toDateString(),
                'is_holiday' => (bool) $d['is_holiday'],
                'holiday_name' => $d['holiday_name'],
                'lessons' => array_values($d['stundenplan'] ?? []),
                'vertretungen' => $d['vertretungen']->values(),
            ])->values(),
        ]]);
    }

    /**
     * Klassen des aktiven Stundenplans (Auswahl, wenn die Klasse eines Kindes
     * nicht über seine Gruppen gefunden wird).
     */
    public function stundenplanKlassen(StundenplanDataProvider $provider): JsonResponse
    {
        return response()->json(['data' => $provider->klassen()]);
    }

    /**
     * Stundenplan-Klasse eines Kindes festlegen; `null` hebt die Auswahl auf
     * (dann gilt wieder die Zuordnung über die Gruppen).
     *
     * @bodyParam klasse string Kurzform aus `parent/stundenplan/klassen`. Example: 1Frue
     */
    public function updateStundenplanKlasse(Request $request, Child $child, StundenplanDataProvider $provider): JsonResponse
    {
        abort_unless(Family::mayManage($request->user(), $child), 403, 'Sie sind für dieses Kind nicht berechtigt.');
        $data = $request->validate(['klasse' => ['present', 'nullable', 'string', 'max:50']]);
        $klasse = $data['klasse'];
        if ($klasse !== null && ! in_array($klasse, array_column($provider->klassen(), 'kurzform'), true)) {
            throw ValidationException::withMessages(['klasse' => 'Diese Klasse gibt es im Stundenplan nicht.']);
        }

        $child->update(['stundenplan_klasse' => $klasse]);

        return response()->json(['data' => ['klasse_auswahl' => $klasse], 'message' => 'Klasse gespeichert.']);
    }

    /**
     * Arbeitsgemeinschaften, für die die eigenen Kinder in Frage kommen.
     */
    public function ags(Request $request): JsonResponse
    {
        $children = Family::children($request->user());
        $groupIds = $children->pluck('group_id')->merge($children->pluck('class_id'))->filter()->unique();

        $ags = Arbeitsgemeinschaft::query()
            ->with(['manager:id,name', 'groups:id', 'participants:id'])
            ->where('end_date', '>', now())
            ->whereHas('groups', fn ($q) => $q->withoutGlobalScopes()->whereIn('groups.id', $groupIds))
            ->orderBy('weekday')->orderBy('start_time')
            ->get();

        return response()->json(['data' => $ags->map(function (Arbeitsgemeinschaft $ag) use ($children) {
            $agGroups = $ag->groups->pluck('id');
            $eligible = $children->filter(fn ($c) => $agGroups->contains($c->group_id) || $agGroups->contains($c->class_id));

            return [
                'id' => $ag->id,
                'name' => $ag->name,
                'description' => $ag->description,
                'weekday' => (int) $ag->weekday,
                'start_time' => $ag->start_time?->format('H:i'),
                'end_time' => $ag->end_time?->format('H:i'),
                'start_date' => $ag->start_date?->toDateString(),
                'end_date' => $ag->end_date?->toDateString(),
                'manager' => $ag->manager?->name,
                'max_participants' => (int) $ag->max_participants,
                'participants_count' => $ag->participants->count(),
                'eligible_children' => $eligible->pluck('id')->values(),
                'enrolled_children' => $eligible->pluck('id')->intersect($ag->participants->pluck('id'))->values(),
            ];
        })->values()]);
    }

    /**
     * Kind für eine AG anmelden (gegen Überbuchung gesperrt).
     *
     * @bodyParam child_id int required
     */
    public function enroll(Request $request, Arbeitsgemeinschaft $ag): JsonResponse
    {
        $request->validate(['child_id' => 'required|integer']);
        $user = $request->user();
        abort_unless(Family::mayManage($user, (int) $request->child_id), 403, 'Sie sind für dieses Kind nicht berechtigt.');
        $child = Child::findOrFail($request->child_id);
        $agGroups = $ag->groups()->withoutGlobalScopes()->pluck('groups.id');
        abort_unless($agGroups->contains($child->group_id) || $agGroups->contains($child->class_id), 422, 'Das Kind gehört nicht zu einer der erlaubten Gruppen.');
        abort_if($ag->end_date && $ag->end_date->isPast(), 410, 'Die AG ist bereits beendet.');

        $result = DB::transaction(function () use ($ag, $child, $user) {
            $count = DB::table('arbeitsgemeinschaften_participants')->where('ag_id', $ag->id)->lockForUpdate()->count();
            if (DB::table('arbeitsgemeinschaften_participants')->where('ag_id', $ag->id)->where('participant_id', $child->id)->exists()) {
                return 'exists';
            }
            if ($ag->max_participants && $count >= $ag->max_participants) {
                return 'full';
            }
            $ag->participants()->attach($child->id, ['user_id' => $user->id]);

            return 'ok';
        });

        if ($result === 'exists') {
            return response()->json(['message' => 'Das Kind ist bereits angemeldet.'], 409);
        }
        if ($result === 'full') {
            return response()->json(['message' => 'Die maximale Teilnehmerzahl ist bereits erreicht.'], 409);
        }

        // Wie im Web: Eltern in die AG-Gruppe aufnehmen, AG-Leitung informieren.
        if ($agGroup = Group::withoutGlobalScopes()->where('name', $ag->name)->first()) {
            // Abgeleitete Mitgliedschaft der Bezugspersonen (wie Web, FAM-06)
            app(\App\Services\Family\GroupMembershipService::class)->syncForChild($child, [$agGroup->id]);
        }
        try {
            if ($ag->manager?->email) {
                Mail::to($ag->manager->email)->queue(new NeuerTeilnehmerMail($ag, $child));
            }
        } catch (\Throwable $e) {
            Log::error('AG-Anmeldung (App): Mail an AG-Leitung fehlgeschlagen: '.$e->getMessage());
        }

        return response()->json(['message' => 'Das Kind wurde angemeldet.'], 201);
    }

    /**
     * Reinigungsplan der Familie.
     */
    public function reinigung(Request $request): JsonResponse
    {
        $family = Family::userIds($request->user());
        $termine = Reinigung::query()
            ->whereIn('users_id', $family)
            ->whereDate('datum', '>=', today()->startOfWeek())
            ->orderBy('datum')
            ->get(['bereich', 'aufgabe', 'datum', 'bemerkung']);

        return response()->json(['data' => [
            'eigene' => $termine->map(fn ($r) => [
                'datum' => Carbon::parse($r->getRawOriginal('datum'))->toDateString(),
                'woche_bis' => Carbon::parse($r->getRawOriginal('datum'))->endOfWeek()->toDateString(),
                'bereich' => $r->bereich,
                'aufgabe' => $r->aufgabe,
                'bemerkung' => $r->bemerkung,
            ])->values(),
            'aufgaben' => ReinigungsTask::query()->pluck('task'),
        ]]);
    }

    /**
     * Vertretungsplan der eigenen Klassen (bzw. alle mit `view vertretungsplan all`).
     * `klasse` ist der Anzeigename – die Tabelle speichert nur die Gruppen-ID bzw. Kurzform.
     */
    public function vertretungsplan(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('view vertretungsplan'), 403, 'Sie haben keine Berechtigung, den Vertretungsplan anzuzeigen.');

        $query = $user->can('view vertretungsplan all')
            ? Vertretung::query()->orderBy('date')
            : $user->vertretungen()->orderBy('vertretungen.date');
        $vertretungen = $query->orderBy('stunde')->with('group:id,name')->get();

        return response()->json(['data' => [
            'vertretungen' => $vertretungen->map(fn (Vertretung $v) => [
                'date' => Carbon::parse($v->getRawOriginal('date'))->toDateString(),
                'klasse' => $v->group?->name ?? $v->klasse_kurzform,
                'stunde' => $v->stunde,
                'altFach' => $v->altFach,
                'neuFach' => $v->neuFach,
                'lehrer' => $v->lehrer,
                'comment' => $v->comment,
            ])->values(),
            'news' => VertretungsplanNews::where('end', '>=', today())->get(['start', 'end', 'news']),
            'week' => VertretungsplanWeek::where('week', today()->startOfWeek()->toDateString())->first(['type', 'week']),
            'absences' => VertretungsplanAbsence::query()
                ->whereDate('start_date', '<=', today()->endOfWeek())
                ->whereDate('end_date', '>=', today()->startOfWeek())
                // Ohne Abwesenheitsgrund – personenbezogen, gehört nicht in App oder MCP.
                ->get(['name', 'start_date', 'end_date']),
        ]]);
    }
}
