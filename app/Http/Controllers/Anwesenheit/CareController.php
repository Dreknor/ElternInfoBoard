<?php

namespace App\Http\Controllers\Anwesenheit;

use App\Enums\GuardianRight;
use App\Exports\AnwesenheitsAbfrageExport;
use App\Http\Controllers\Controller;
use App\Jobs\AnwesenheitNotificationJob;
use App\Model\Child;
use App\Model\ChildCheckIn;
use App\Model\ChildMandate;
use App\Model\Groups;
use App\Model\Notification;
use App\Model\User;
use App\Model\ChildAttendanceEvent;
use App\Services\Attendance\AttendanceLog;
use App\Services\Family\FamilyResolver;
use App\Services\HolidayService;
use App\Services\LatePickupService;
use App\Notifications\AttendanceQueryNotification;
use App\Settings\CareSetting;
use App\Settings\SchickzeitenSetting;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class CareController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            'auth',
        ];
    }

    /**
     * Displays the attendance overview.
     *
     * @param bool \$showAll Decides whether to show all children or only those checked in.
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View Renders the attendance view.
     */
    /**
     * Ansicht der Anwesenheitsliste für dieses Gerät wählen (Cookie);
     * „standard“ kehrt zur Einstellung zurück.
     */
    public function setDeviceView(string $view)
    {
        $redirect = redirect()->route('anwesenheit.index');

        if (in_array($view, CareSetting::VIEW_MODES, true)) {
            return $redirect->withCookie(cookie()->forever(CareSetting::DEVICE_VIEW_COOKIE, $view));
        }

        return $redirect->withCookie(cookie()->forget(CareSetting::DEVICE_VIEW_COOKIE));
    }

    public function index($showAll = false)
    {
        $careSettings = new CareSetting;

        if ($showAll === 'expected') {
            return redirect()->route('anwesenheit.index')->withCookie(cookie()->forever('showAll', 'expected'));
        } elseif ($showAll == 1) {
            return redirect()->route('anwesenheit.index')->withCookie(cookie()->forever('showAll', '1'));
        } elseif ($showAll == 'off') {
            return redirect()->route('anwesenheit.index')->withCookie(cookie()->forever('showAll', ''));
        }

        $viewMode = request()->cookie('showAll');
        $viewMode = $viewMode === 'expected' && $careSettings->supportsExpectedMode()
            ? 'expected'
            : ($viewMode && $viewMode !== 'expected' ? 'all' : 'present');

        // Die Kachelansicht lädt immer alle Kinder und filtert den Anzeigemodus im Browser –
        // so stimmen die Zähler (z. B. „fehlt noch“) auch im Modus „nur anwesende“.
        $isBoard = $careSettings->viewMode() === 'board';

        $configuredGroupIds = array_values((array) ($careSettings->groups_list ?? []));
        $configuredClassIds = array_values((array) ($careSettings->class_list ?? []));

        $groups = Groups::query()->whereIn('id', $configuredGroupIds)->get();
        $classes = Groups::query()->whereIn('id', $configuredClassIds)->get();

        if (empty($configuredGroupIds) && empty($configuredClassIds)) {
            $childs = collect();
        } else {
            $childQuery = Child::query();

            if (!empty($configuredGroupIds)) {
                $childQuery->whereIn('group_id', $configuredGroupIds);
            }

            if (!empty($configuredClassIds)) {
                $childQuery->whereIn('class_id', $configuredClassIds);
            }

            if (! $isBoard && $careSettings->hide_childs_when_absent == true && $viewMode === 'present') {
                $childQuery->whereHas('checkIns', function ($query) {
                    $query
                        ->checkedIn()
                        ->whereDate('date', now()->toDateString());
                });
            } elseif (! $isBoard && $careSettings->hide_childs_when_absent == true && $viewMode === 'expected') {
                $childQuery->whereHas('checkIns', function ($query) {
                    $query
                        ->whereDate('date', now()->toDateString())
                        ->where(function ($q) {
                            $q->where('should_be', true)
                                ->orWhere(function ($q2) {
                                    $q2->checkedIn();
                                });
                        });
                });
            }

            $childs = $childQuery
                ->with([
                    'mandates',
                    'parents:id,name,email,phone,publicPhone,sorg2',
                    'checkIns' => function ($query) {
                        $query->whereDate('date', today());
                    },
                    'schickzeiten' => function ($query) {
                        $query->where('specific_date', today())
                            ->orderBy('specific_date', 'desc');
                    },
                    'regularSchickzeiten',
                    'krankmeldungen' => function ($query) {
                        $query->whereDate('start', '<=', today())
                            ->whereDate('ende', '>=', today());
                    },
                    'notice' => function ($query) {
                        $query->whereDate('date', today());
                    },
                    'arbeitsgemeinschaften' => function ($query) {
                        $query->where('end_date', '>', now())
                            ->where('weekday', now()->dayOfWeek)
                            ->where(function ($q) {
                                $q->whereDate('start_date', '<=', today())
                                    ->orWhereNull('start_date');
                            })
                            ->where(function ($q) {
                                $q->whereDate('end_date', '>=', today())
                                    ->orWhereNull('end_date');
                            });
                    }
                ])
                ->get();
        }

        $isFerientag = (new HolidayService())->isTodayHoliday();


        // Sorg2-Partner in einer einzigen Extra-Query laden (kein N+1). Nur im Legacy-Modus:
        // im kind-zentrierten Modell sind ausschließlich direkte Bezugspersonen Kontakte.
        $sorg2Ids = app(FamilyResolver::class)->mode() === FamilyResolver::MODE_LEGACY
            ? $childs->flatMap->parents->pluck('sorg2')->filter()->unique()->values()
            : collect();
        $sorg2Users = $sorg2Ids->isNotEmpty()
            ? User::whereIn('id', $sorg2Ids)->get(['id', 'name', 'email', 'phone', 'publicPhone'])->keyBy('id')
            : collect();

        // Kontakte je Kind für den Eltern-Tab (einfache Liste und Detailansicht)
        $parentContacts = $childs->mapWithKeys(fn (Child $child) => [
            $child->id => $child->parents
                ->flatMap(fn (User $parent) => array_filter([
                    $parent,
                    $parent->sorg2 ? $sorg2Users->get($parent->sorg2) : null,
                ]))
                ->map(fn (User $contact) => $contact->only(['name', 'email', 'phone', 'publicPhone']))
                ->unique('email')
                ->values()
                ->all(),
        ]);

        return view('anwesenheit.index', [
            'children' => $childs,
            'groups' => $groups,
            'classes' => $classes,
            'careSettings' => $careSettings,
            'isFerientag' => $isFerientag,
            'parentContacts' => $parentContacts,
            'schickzeitenSettings' => new SchickzeitenSetting,
            'attendanceMode' => $viewMode,
        ]);
    }

    /**
     * Marks a child as checked out and clears its cache entry.
     *
     * @param Child \$child Child model whose attendance is updated.
     * @return \Illuminate\Http\JsonResponse JSON response confirming success.
     */
    public function abmelden(Child $child, LatePickupService $latePickupService)
    {
        $checkIn = $child->checkIns()
            ->where('checked_in', true)
            ->where('checked_out', false)
            ->whereDate('date', now()->toDateString())
            ->first();

        $pickedUpAt = now();

        if ($checkIn) {
            $checkIn->update([
                'checked_out' => true,
            ]);

            app(AttendanceLog::class)->record($child, ChildAttendanceEvent::TYPE_CHECK_OUT, ChildAttendanceEvent::SOURCE_STAFF, $pickedUpAt, auth()->id());

            $latePickupService->detectAndRecord($child, $checkIn, $pickedUpAt);
        }

        $careSettings = new CareSetting;

        if ($careSettings->end_time != null and
            Carbon::parse($careSettings->end_time)->lt(now()) and
            $careSettings->info_to != null
        ) {
            try {
                $user = User::find($careSettings->info_to);
                if ($user) {
                    $notification = new Notification([
                        'user_id' => $user->id,
                        'type' => 'info',
                        'title' => 'Verspätete Abmeldung',
                        'message' => 'Das Kind '.$child->first_name.' '.$child->last_name.' wurde nicht rechtzeitig abgemeldet.',
                        // Hort-Ziel: Push-Text wird dadurch neutral (ohne Kindernamen), die Glocke behält ihn (M-5)
                        'url' => route('anwesenheit.index'),
                    ]);
                    $notification->save();

                    Log::info('Kind verspätet abgeholt', [
                        'child_id' => $child->id,
                        'user_id' => $user->id,
                    ]);
                }
            } catch (\Exception $e) {
                Log::error('Error sending notification: '.$e->getMessage());
            }

        }

        // Eltern nur benachrichtigen, wenn tatsächlich ein offener Check-In geschlossen wurde.
        // Ohne diese Prüfung lösten veraltete Listen (anderes Gerät, Doppelklick) eine
        // "abgemeldet"-Push aus, obwohl sich am Status nichts geändert hatte.
        if ($checkIn && $child->notification) {
            foreach ($this->notificationRecipients($child) as $recipient) {
                dispatch(new AnwesenheitNotificationJob($recipient, $child->first_name, 'checkOut', $child->id, $pickedUpAt));
            }
        }

        Cache::forget('checkedIn'.$child->id);

        return response()->json([
            'success' => true,
        ]);

    }

    /**
     * Marks a child as checked in and dispatches relevant notifications.
     *
     * @param Child \$child Child model whose attendance is updated.
     * @return \Illuminate\Http\JsonResponse JSON response confirming success.
     */
    public function anmelden(Child $child)
    {

        $checkIn = $child->checkIns()
            ->whereDate('date', now()->toDateString())
            ->first();

        if ($child->krankmeldungToday()) {
            $krankmeldung = $child->krankmeldungen()
                ->where(function ($query) {
                    $query->whereDate('start', '<=', today())
                        ->whereDate('ende', '>=', today());
                })
                ->first();
            $krankmeldung->update([
                'ende' => Carbon::now()->subDay(),
            ]);

        }

        // War das Kind bereits angemeldet, ändert sich nichts – dann auch keine Push an die Eltern.
        $statusChanged = ! $checkIn || ! $checkIn->checked_in || $checkIn->checked_out;

        if ($checkIn) {
            $checkIn->update([
                'checked_in' => true,
                'checked_out' => false,
            ]);

        } else {
            $child->checkIns()->create([
                'checked_in' => true,
                'checked_out' => false,
                'date' => now()->toDateString(),
            ]);
        }

        $checkedInAt = now();

        if ($statusChanged) {
            app(AttendanceLog::class)->record($child, ChildAttendanceEvent::TYPE_CHECK_IN, ChildAttendanceEvent::SOURCE_STAFF, $checkedInAt, auth()->id());
        }

        if ($statusChanged && $child->notification) {

            try {
                foreach ($this->notificationRecipients($child) as $recipient) {
                    dispatch(new AnwesenheitNotificationJob($recipient, $child->first_name, 'checkIn', $child->id, $checkedInAt));
                }
            } catch (\Exception $e) {
                Log::error('Error sending notification: '.$e->getMessage());
            }

        }

        Cache::forget('checkedIn'.$child->id);
        Cache::forget('should_be_today'.$child->id);

        return response()->json([
            'success' => true,
        ]);

    }

    /**
     * beim Aufruf wird für alle Kinder ein CheckIn erstellt
     *
     * @return void
     */
    public function dailyCheckIn()
    {

        if (now()->isWeekend()) {
            return;
        }

        $careSettings = new CareSetting;
        $holidayService = new HolidayService();
        $isHoliday = $holidayService->isTodayHoliday();

        // Je nach Ferien-/Schulzeit prüfen, ob der automatische Check-In laut Einstellungen aktiviert ist
        if ($isHoliday && ! $careSettings->auto_checkin_enabled_ferien) {
            return;
        }

        if (! $isHoliday && ! $careSettings->auto_checkin_enabled_schulzeit) {
            return;
        }

        $children = Child::query()
            ->where('auto_checkIn', true)
            ->with(['checkIns' => fn ($query) => $query->whereDate('date', today())])
            ->get();

        $checkIn = [];
        $autoCheckedIn = [];
        $now = now();
        foreach ($children as $child) {

            if ($child->krankmeldungToday() || ! $child->auto_checkIn) {
                continue;
            }

            // Je Kind und Tag nur ein Eintrag: besteht bereits einer (z. B. aus einer Anwesenheitsabfrage
            // oder einem früheren Lauf), wird dieser genutzt statt einen weiteren anzulegen.
            $existingCheckIn = $child->checkIns->first();
            if ($existingCheckIn) {
                if (! $existingCheckIn->checked_in && ! $existingCheckIn->checked_out && $existingCheckIn->should_be !== false) {
                    $existingCheckIn->update(['checked_in' => true]);
                    $autoCheckedIn[] = $child->id;
                }

                continue;
            }

            $checkIn[] = [
                'child_id' => $child->id,
                'checked_in' => true,
                'checked_out' => false,
                'date' => $now->toDateString(),
                'checked_in_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

        }

        ChildCheckIn::query()->insertOrIgnore($checkIn);

        // Verlauf: nur Kinder, deren Tageszeile jetzt tatsächlich durch diesen Lauf angemeldet ist
        // (insertOrIgnore überspringt Kinder, für die parallel ein Eintrag entstanden ist).
        $inserted = empty($checkIn) ? collect() : ChildCheckIn::query()
            ->whereIn('child_id', array_column($checkIn, 'child_id'))
            ->whereDate('date', $now->toDateString())
            ->where('checked_in', true)
            ->where('checked_in_at', $now)
            ->pluck('child_id');

        $log = app(AttendanceLog::class);
        foreach ($inserted->merge($autoCheckedIn)->unique() as $childId) {
            $log->record($childId, ChildAttendanceEvent::TYPE_CHECK_IN, ChildAttendanceEvent::SOURCE_AUTO, $now);
        }
    }

    public function destroyAbfrage($date)
    {
        if (! auth()->user()->can('manage attendance queries')) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Sie haben keine Berechtigung für diese Aktion.',
            ]);
        }

        try {
            $date = Carbon::parse($date);
        } catch (\Exception $e) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Das Datum konnte nicht gelesen werden.',
            ]);
        }

        ChildCheckIn::query()
            ->whereDate('date', $date->toDateString())
            ->delete();

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Die Abfrage wurde gelöscht.',
        ]);
    }

    public function storeAbfrage(Request $request)
    {
        if (! auth()->user()->can('manage attendance queries')) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Sie haben keine Berechtigung, Anwesenheitsabfragen zu erstellen.',
            ]);
        }

        $request->validate([
            'date_start'  => 'required|date',
            'date_end'    => 'nullable|date|after_or_equal:date_start',
            'lock_at'     => 'nullable|date',
            'target_type' => 'required|in:all,groups,classes,children',
            'target_ids'  => 'nullable|array',
            'target_ids.*'=> 'integer',
            'should_be'   => 'nullable|in:0,1,',
        ]);


        Log::debug('Anwesenheitsabfrage gespeichert.', [
            'request' => $request->all(),
            'user' => auth()->user()->name
        ]);

        $date_start  = Carbon::parse($request->date_start);
        $date_end    = $request->date_end ? Carbon::parse($request->date_end) : $date_start->copy();
        $lock_at     = $request->lock_at ? Carbon::parse($request->lock_at) : null;
        $targetType  = $request->input('target_type', 'all');
        $targetIds   = $request->input('target_ids', []);

        // should_be: '' => null, '1' => true, '0' => false
        $shouldBeRaw = $request->input('should_be', '');
        $shouldBeValue = ($shouldBeRaw === '' || $shouldBeRaw === null) ? null : (bool) $shouldBeRaw;

        $careSettings = new CareSetting;

        $childQuery = Child::query();

        switch ($targetType) {
            case 'groups':
                // Nur Kinder aus den gewählten Betreuungsgruppen
                $allowedGroups = !empty($careSettings->groups_list)
                    ? array_intersect($targetIds, $careSettings->groups_list)
                    : $targetIds;
                if (empty($allowedGroups)) {
                    return redirect()->back()->with([
                        'type'    => 'danger',
                        'Meldung' => 'Keine gültigen Gruppen ausgewählt.',
                    ]);
                }
                $childQuery->whereIn('group_id', $allowedGroups);
                break;

            case 'classes':
                // Nur Kinder aus den gewählten Klassen
                $allowedClasses = !empty($careSettings->class_list)
                    ? array_intersect($targetIds, $careSettings->class_list)
                    : $targetIds;
                if (empty($allowedClasses)) {
                    return redirect()->back()->with([
                        'type'    => 'danger',
                        'Meldung' => 'Keine gültigen Klassen ausgewählt.',
                    ]);
                }
                $childQuery->whereIn('class_id', $allowedClasses);
                break;

            case 'children':
                // Nur explizit gewählte Kinder
                if (empty($targetIds)) {
                    return redirect()->back()->with([
                        'type'    => 'danger',
                        'Meldung' => 'Keine Kinder ausgewählt.',
                    ]);
                }
                $childQuery->whereIn('id', $targetIds);
                break;



            default:
                // 'all' – alle Kinder in den konfigurierten Gruppen/Klassen
                if (!empty($careSettings->class_list)) {
                    $childQuery->whereIn('class_id', $careSettings->class_list);
                }
                if (!empty($careSettings->groups_list)) {
                    $childQuery->whereIn('group_id', $careSettings->groups_list);
                }
        }

        $children = $childQuery
            ->with([
                'checkIns' => function ($query) use ($date_start, $date_end) {
                    $query->whereDate('date', '>=', $date_start->toDateString())
                        ->whereDate('date', '<=', $date_end->toDateString());
                },
                'parents',
            ])
            ->get();

        $checkInsToCreate = [];
        $checkInsToUpdate = []; // IDs bestehender Einträge, die aktualisiert werden sollen
        $parentsToNotify = collect(); // Sammle Eltern, die benachrichtigt werden sollen
        $lockAtValue = $lock_at ? $lock_at->toDateString() : $date_start->copy()->subDay()->toDateString();
        $guardiansByChild = [];
        $checkInsSkipped = 0; // bestehende Einträge, die unverändert bleiben

        for ($date = $date_start->copy(); $date->lte($date_end); $date->addDay()) {
            foreach ($children as $child) {
                // Je Kind und Tag darf nur eine Abfrage bestehen. 'date' ist als Carbon gecastet,
                // ein Collection-where() gegen den Datums-String trifft daher nie.
                $existingCheckIn = $child->checkIns->first(
                    fn (ChildCheckIn $checkIn) => $checkIn->date?->isSameDay($date)
                );

                if ($existingCheckIn) {
                    // Bestehende Einträge nur aktualisieren, wenn ausdrücklich ein Wert vorgegeben wurde –
                    // sonst würden beim Nachtragen weiterer Kinder bereits abgegebene Rückmeldungen überschrieben.
                    if ($shouldBeValue !== null) {
                        $checkInsToUpdate[] = $existingCheckIn->id;
                    } else {
                        $checkInsSkipped++;
                    }
                    continue;
                }

                // Neue Einträge nur für Werktage erstellen (Wochenenden überspringen)
                if ($date->isWeekend()) {
                    continue;
                }

                $checkInsToCreate[] = [
                    'child_id' => $child->id,
                    'checked_in' => false,
                    'checked_out' => false,
                    'date' => $date->toDateString(),
                    'should_be' => $shouldBeValue,
                    'lock_at' => $lockAtValue,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                // Sammle Bezugspersonen mit Verwaltungsrecht (nur einmal pro Person)
                $guardiansByChild[$child->id] ??= app(FamilyResolver::class)->guardiansFor($child, GuardianRight::Manage);
                foreach ($guardiansByChild[$child->id] as $parent) {
                    if (!$parentsToNotify->contains('id', $parent->id)) {
                        $parentsToNotify->push($parent);
                    }
                }
            }
        }

        $created = 0;
        if (!empty($checkInsToCreate)) {
            // insertOrIgnore + Unique-Index (child_id, date) verhindert Duplikate auch bei parallelen Anfragen
            $created = ChildCheckIn::query()->insertOrIgnore($checkInsToCreate);

            // Benachrichtige alle betroffenen Eltern einmalig
            if ($created > 0) {
                $this->notifyParentsAboutNewAttendanceQuery($parentsToNotify, $date_start, $date_end, $lock_at);
            }
        }

        // Bestehende Abfragen aktualisieren: nur should_be setzen, lock_at bleibt unverändert
        if (!empty($checkInsToUpdate)) {
            ChildCheckIn::whereIn('id', $checkInsToUpdate)->update(['should_be' => $shouldBeValue]);
        }

        $updated = count($checkInsToUpdate);

        $parts = [];
        if ($created > 0) {
            $parts[] = "{$created} Abfrage(n) neu erstellt";
        }
        if ($updated > 0) {
            $parts[] = "{$updated} bestehende Abfrage(n) aktualisiert";
        }
        if ($checkInsSkipped > 0) {
            $parts[] = "{$checkInsSkipped} bereits bestehende Abfrage(n) unverändert gelassen";
        }

        $meldung = empty($parts)
            ? 'Es wurden keine Abfragen erstellt oder aktualisiert.'
            : implode(', ', $parts).'.';

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => $meldung,
        ]);
    }

    /**
     * Benachrichtigt Eltern über eine neue Anwesenheitsabfrage
     */
    private function notifyParentsAboutNewAttendanceQuery($parents, Carbon $dateStart, Carbon $dateEnd, ?Carbon $lockAt)
    {
        foreach ($parents as $parent) {
            $title = 'Neue Anwesenheitsabfrage';

            $dateRange = $dateStart->format('d.m.Y');
            if ($dateStart->toDateString() !== $dateEnd->toDateString()) {
                $dateRange .= ' bis ' . $dateEnd->format('d.m.Y');
            }

            $body = "Es liegt eine neue Anwesenheitsabfrage für Ihre Kinder vor ({$dateRange}).";

            if ($lockAt) {
                $body .= " Bitte antworten Sie bis zum " . $lockAt->format('d.m.Y') . ".";
            } else {
                $body .= " Bitte geben Sie Ihre Rückmeldung.";
            }

            // Sende Notification (enthält bereits 'database' und WebPush Channels)
            try {
                $parent->notify(new AttendanceQueryNotification($title, $body, url('schickzeiten')));
            } catch (\Exception $e) {
                Log::error("Fehler beim Senden der Anwesenheitsabfrage-Benachrichtigung an {$parent->name}: " . $e->getMessage());
            }
        }
    }

    public function downloadAbfrageAnwesenheit(Request $request)
    {
        $request->validate([
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
        ]);

        $dates = ChildCheckIn::query()
            ->whereBetween('date', [$request->date_start, $request->date_end])
            ->orderBy('date')
            ->pluck('date')
            ->unique();

        \App\Services\Security\SecurityLog::record('export.download', null, ['export' => 'anwesenheitsabfrage', 'format' => 'xlsx', 'rows' => $dates->count()]);

        return Excel::download(new AnwesenheitsAbfrageExport($request->date_start, $request->date_end, $dates), 'Anwesenheitsabfrage.xlsx');

    }

    public function getCheckIns(Child $child)
    {
        $checkIns = $child->checkIns()
            ->whereDate('date', '>=', now()->toDateString())
            ->where(function ($query) {
                $query->where('checked_in', false)
                    ->orWhere('checked_out', false);
            })
            ->orderBy('date')
            ->get();

        if ($checkIns) {
            return response()->json([
                'success' => true,
                'data' => $checkIns,
            ]);
        } else {
            return response()->json([
                'success' => false,
                'data' => null,
            ]);
        }
    }

    public function toogleShouldBe($checkIn)
    {

        if (! auth()->user()->can('edit schickzeiten')) {
            return response()->json([
                'success' => false,
                'message' => 'Sie haben keine Berechtigung für diese Aktion.',
            ]);
        }

        $checkIn = ChildCheckIn::query()
            ->where('id', $checkIn)
            ->first();

        if (! $checkIn) {
            return response()->json([
                'success' => false,
                'message' => 'CheckIn nicht gefunden.',
            ]);
        }

        $checkIn->update([
            'should_be' => ! $checkIn->should_be,
        ]);

        Cache::forget('should_be_today'.$checkIn->child_id);

        return response()->json([
            'success' => true,
            'data' => $checkIn,
        ]);
    }

    public function editMandates(Child $child)
    {
        Gate::authorize('edit schickzeiten');

        return view('child.editMandates', [
            'child' => $child,
            'mandates' => $child->mandates,
        ]);

    }

    public function updateMandates(Request $request, Child $child)
    {

        Gate::authorize('edit schickzeiten');

        $request->validate([
            'mandates' => 'nullable|string',
        ]);

        $Zeilen = preg_split('/\r\n|\r|\n/', $request->mandates);
        $mandates = array_filter(array_map('trim', $Zeilen));

        foreach ($mandates as $mandate) {
            $teile = explode(',', $mandate, 2);
            try {
                $child->mandates()->updateOrCreate([
                    'mandate_name' => trim($teile[0]),
                    'mandate_description' => isset($teile[1]) ? trim($teile[1]) : null,
                    'created_by' => auth()->id(),
                ]);
            } catch (\Exception $e) {
                Log::error('Error updating/creating mandate: '.$e->getMessage());

                return redirect()->back()->with([
                    'type' => 'danger',
                    'Meldung' => 'Fehler beim Speichern der Vollmacht.'.$e->getMessage(),
                ]);
            }
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Die Vollmachten wurden aktualisiert.',
        ]);
    }

    /** Alias, der von der Route aufgerufen wird (route-Name: child.mandates.destroy) */
    public function destroyMandate(Child $child, ChildMandate $childMandate)
    {
        return $this->deleteMandates($child, $childMandate);
    }

    public function deleteMandates(Child $child, ChildMandate $childMandate)
    {
        Gate::authorize('edit schickzeiten');

        if ($child->id !== $childMandate->child_id) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Die Vollmacht gehört nicht zu diesem Kind.',
            ]);
        }

        try {
            $childMandate->delete();
        } catch (\Exception $e) {
            Log::error('Error deleting mandate: '.$e->getMessage());

            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Fehler beim Löschen der Vollmacht.'.$e->getMessage(),
            ]);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Die Vollmacht wurde gelöscht.',
        ]);
    }

    /**
     * Liefert Statistiken für einen Zeitraum als JSON.
     * Feature 6E: Verwaltungs-Statistiken & Planungshilfe
     */
    public function attendanceStats(Request $request): JsonResponse
    {
        Gate::authorize('edit schickzeiten');

        $request->validate([
            'date_start' => 'required|date',
            'date_end'   => 'required|date|after_or_equal:date_start',
        ]);

        $start = Carbon::parse($request->date_start)->startOfDay();
        $end   = Carbon::parse($request->date_end)->endOfDay();

        $checkIns = ChildCheckIn::query()
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->with('child.group')
            ->get();

        $byDate = $checkIns
            ->groupBy(fn ($ci) => $ci->date->format('Y-m-d'))
            ->map(function ($group) {
                return [
                    'total'               => $group->count(),
                    'coming'              => $group->where('should_be', true)->count(),
                    'not_coming'          => $group->whereStrict('should_be', false)->count(),
                    'pending'             => $group->whereNull('should_be')->count(),
                    'actually_checked_in' => $group->where('checked_in', true)->count(),
                ];
            });

        $totalCheckIns = $checkIns->count();
        $totalComing   = $checkIns->where('should_be', true)->count();
        $uniqueDays    = $checkIns->pluck('date')->unique()->count();

        return response()->json([
            'by_date'               => $byDate,
            'by_group'              => $checkIns
                ->groupBy(fn ($ci) => $ci->child->group?->name ?? 'Ohne Gruppe')
                ->map(fn ($g) => [
                    'total_children'    => $g->pluck('child_id')->unique()->count(),
                    'avg_coming_per_day' => round(
                        $g->where('should_be', true)->count()
                        / max($g->pluck('date')->unique()->count(), 1),
                        1
                    ),
                ]),
            'response_rate'         => $totalCheckIns > 0
                ? round($checkIns->whereNotNull('should_be')->count() / $totalCheckIns * 100, 1)
                : 0,
            'forecast_max_children' => $byDate->max('coming') ?? 0,
            'avg_per_day'           => $uniqueDays > 0 ? round($totalComing / $uniqueDays, 1) : 0,
            'pending_count'         => $checkIns->whereNull('should_be')->count(),
            'total'                 => $totalCheckIns,
        ]);
    }

    /**
     * Erstellt und lädt einen Ferienplan als PDF herunter.
     * Feature 6E: PDF-Export für Ferienplan
     */
    public function exportFerienplan(Request $request)
    {
        Gate::authorize('edit schickzeiten');

        $request->validate([
            'date_start' => 'required|date',
            'date_end'   => 'required|date|after_or_equal:date_start',
        ]);

        $checkIns = ChildCheckIn::query()
            ->whereBetween('date', [$request->date_start, $request->date_end])
            ->where('should_be', true)
            ->with(['child.group', 'child.schickzeiten'])
            ->orderBy('date')
            ->get();

        $pdf = Pdf::loadView('pdf.ferienplan', [
            'checkIns' => $checkIns->groupBy(fn ($ci) => $ci->date->format('Y-m-d')),
            'start'    => Carbon::parse($request->date_start),
            'end'      => Carbon::parse($request->date_end),
        ]);

        $pdf->setPaper('A4', 'landscape');

        $filename = 'Ferienplan_'
            . Carbon::parse($request->date_start)->format('d.m.Y')
            . '_bis_'
            . Carbon::parse($request->date_end)->format('d.m.Y')
            . '.pdf';

        \App\Services\Security\SecurityLog::record('export.download', null, ['export' => 'ferienplan', 'format' => 'pdf', 'rows' => $checkIns->count()]);

        return $pdf->download($filename);
    }

    /**
     * Empfänger von An-/Abmelde-Benachrichtigungen: alle Bezugspersonen, die das
     * Kind verwalten dürfen (FamilyResolver, legacy inkl. sorg2-Partner).
     */
    private function notificationRecipients(Child $child): \Illuminate\Support\Collection
    {
        return app(FamilyResolver::class)->guardiansFor($child, GuardianRight::Manage)->values();
    }
}
