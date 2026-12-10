<?php

namespace App\Jobs;

use App\Enums\GuardianRight;
use App\Mail\ReminderEscalationMail;
use App\Mail\ReminderMail;
use App\Model\ChildCheckIn;
use App\Model\Notification;
use App\Model\Post;
use App\Model\ReadReceipts;
use App\Model\ReminderLog;
use App\Model\Rueckmeldungen;
use App\Model\User;
use App\Model\UserRueckmeldungen;
use App\Services\Family\FamilyResolver;
use App\Services\Notifications\NotificationCategory;
use App\Services\Notifications\NotificationPreferences;
use App\Services\Notifications\PushDispatcher;
use App\Services\Rueckmeldungen\RueckmeldungStatusService;
use App\Settings\ReminderSetting;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ProcessRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(ReminderSetting $settings): void
    {
        $now = now();

        Log::info('[ProcessRemindersJob] Starte Erinnerungsverarbeitung', [
            'time' => $now->toDateTimeString(),
        ]);

        $stats = ['rueckmeldungen' => 0, 'read_receipts' => 0, 'attendance' => 0];

        // ── TEIL A: Rückmeldungen (Pflicht) ──────────────────────
        if ($settings->include_rueckmeldungen) {
            $stats['rueckmeldungen'] = $this->processRueckmeldungen($settings, $now);
        }

        // ── TEIL B: Lesebestätigungen ─────────────────────────────
        if ($settings->include_read_receipts) {
            $stats['read_receipts'] = $this->processReadReceipts($settings, $now);
        }

        // ── TEIL C: Anwesenheitsabfragen ──────────────────────────
        if ($settings->include_attendance_queries) {
            $stats['attendance'] = $this->processAttendanceQueries($settings, $now);
        }

        Log::info('[ProcessRemindersJob] Erinnerungsverarbeitung abgeschlossen', $stats);
    }

    // ═══════════════════════════════════════════════════════════════
    //  TEIL A: Pflicht-Rückmeldungen
    // ═══════════════════════════════════════════════════════════════

    private function processRueckmeldungen(ReminderSetting $settings, Carbon $now): int
    {
        $count = 0;

        $window = $this->reminderWindow($settings, $now);
        if ($window === null) {
            return 0;
        }

        // Nur Fristen im Erinnerungsfenster laden – abgelaufene Rückmeldungen
        // samt Empfängern zu laden sprengt sonst das Speicherlimit des Workers.
        $rueckmeldungen = Rueckmeldungen::where('pflicht', true)
            ->nichtBeendet()
            ->whereNotNull('ende')
            ->whereBetween('ende', $window)
            ->whereHas('post', fn ($q) => $q->where('released', 1))
            ->with(['post.users', 'post.recipientUsers'])
            ->get();

        foreach ($rueckmeldungen as $rueckmeldung) {
            $deadline = $rueckmeldung->ende;
            $post = $rueckmeldung->post;

            if (!$post) {
                continue;
            }

            // Die Stufe hängt nur von der Frist ab – vor der teuren Empfänger-Auflösung prüfen
            $level = $this->determineLevel($settings, $deadline, $now);
            if ($level === null) {
                continue;
            }

            // Offene Empfänger je Scope (Person, Familie, Kind – E2/E7)
            $openRecipients = app(RueckmeldungStatusService::class)->openRecipients($post);
            $usersToEscalate = [];

            foreach ($openRecipients as $open) {
                $user = $open['user'];

                // Prüfe ob diese Stufe bereits gesendet wurde
                $alreadySent = ReminderLog::where('remindable_type', Rueckmeldungen::class)
                    ->where('remindable_id', $rueckmeldung->id)
                    ->where('user_id', $user->id)
                    ->where('level', $level)
                    ->exists();

                if ($alreadySent) {
                    continue;
                }

                // Erinnerung versenden
                $this->sendReminder($user, $post, $rueckmeldung, $level, $settings, $deadline, 'rueckmeldung');
                $count++;

                // Für Stufe 3: User für gebündelte Eskalation vormerken
                if ($level === 3 && $settings->level3_escalate_to_author) {
                    $usersToEscalate[] = $user;
                }
            }

            // Eine gebündelte Eskalations-E-Mail pro Post an den Autor senden
            if (!empty($usersToEscalate)) {
                $this->escalateToAuthorGrouped($post, $usersToEscalate, $deadline, 'rueckmeldung', $rueckmeldung);
            }
        }

        return $count;
    }

    // ═══════════════════════════════════════════════════════════════
    //  TEIL B: Lesebestätigungen
    // ═══════════════════════════════════════════════════════════════

    private function processReadReceipts(ReminderSetting $settings, Carbon $now): int
    {
        $count = 0;

        $window = $this->reminderWindow($settings, $now);
        if ($window === null) {
            return 0;
        }

        // Frist = read_receipt_deadline, ersatzweise archiv_ab – nur Fristen im Erinnerungsfenster laden
        $posts = Post::where('read_receipt', true)
            ->where('released', 1)
            ->where(function ($q) use ($window) {
                $q->whereBetween('read_receipt_deadline', $window)
                    ->orWhere(fn ($q) => $q->whereNull('read_receipt_deadline')->whereBetween('archiv_ab', $window));
            })
            ->with(['users', 'recipientUsers', 'receipts'])
            ->get();

        foreach ($posts as $post) {
            $deadline = $post->read_receipt_deadline ?? $post->archiv_ab;
            if (!$deadline) {
                continue;
            }

            $level = $this->determineLevel($settings, $deadline, $now);
            if ($level === null) {
                continue;
            }

            $allUsers = $post->recipients();
            $readReceiptStatus = app(\App\Services\ReadReceiptStatusService::class);
            $confirmedReceipts = $readReceiptStatus->confirmedReceipts($post);

            $usersToEscalate = [];

            foreach ($allUsers as $user) {
                // Erledigt je nach Modus: selbst, durch die Familie oder je Kind durch eine Bezugsperson
                if ($readReceiptStatus->isSatisfied($user, $post, $confirmedReceipts)) {
                    continue;
                }

                $alreadySent = ReminderLog::where('remindable_type', Post::class)
                    ->where('remindable_id', $post->id)
                    ->where('user_id', $user->id)
                    ->where('level', $level)
                    ->exists();

                if ($alreadySent) {
                    continue;
                }

                $this->sendReminder($user, $post, $post, $level, $settings, $deadline, 'lesebestaetigung');
                $count++;

                // Für Stufe 3: User für gebündelte Eskalation vormerken
                if ($level === 3 && $settings->level3_escalate_to_author) {
                    $usersToEscalate[] = $user;
                }
            }

            // Eine gebündelte Eskalations-E-Mail pro Post an den Autor senden
            if (!empty($usersToEscalate)) {
                $this->escalateToAuthorGrouped($post, $usersToEscalate, $deadline, 'lesebestaetigung', $post);
            }
        }

        return $count;
    }

    // ═══════════════════════════════════════════════════════════════
    //  TEIL C: Anwesenheitsabfragen
    // ═══════════════════════════════════════════════════════════════

    private function processAttendanceQueries(ReminderSetting $settings, Carbon $now): int
    {
        $count = 0;

        // Alle unbeantworteten Anwesenheitsabfragen innerhalb des Erinnerungsfensters
        $windowEnd = $now->copy()->addDays($settings->level1_days_before_deadline)->toDateString();
        $resolver = app(FamilyResolver::class);
        $guardiansByChild = [];
        $openCheckIns = ChildCheckIn::query()
            ->whereNull('should_be')
            ->whereNotNull('lock_at')
            ->where('lock_at', '>=', $now->toDateString())
            ->where('lock_at', '<=', $windowEnd)
            ->with('child')
            ->get()
            ->groupBy(function ($checkIn) use ($resolver, &$guardiansByChild) {
                // Gruppiere nach Bezugspersonen (mit Verwaltungsrecht) + lock_at Datum
                if ($checkIn->child) {
                    $guardiansByChild[$checkIn->child_id] ??= $resolver->guardiansFor($checkIn->child, GuardianRight::Manage);
                }
                $parentIds = isset($guardiansByChild[$checkIn->child_id])
                    ? $guardiansByChild[$checkIn->child_id]->pluck('id')->sort()->join('_')
                    : 'none';

                return $parentIds . '_' . $checkIn->lock_at->format('Y-m-d');
            });

        foreach ($openCheckIns as $groupKey => $checkIns) {
            $firstCheckIn = $checkIns->first();
            $deadline = $firstCheckIn->lock_at;

            if (!$firstCheckIn->child || empty($guardiansByChild[$firstCheckIn->child_id])) {
                continue;
            }

            $parents = $guardiansByChild[$firstCheckIn->child_id];

            foreach ($parents as $parent) {
                $level = $this->determineLevel($settings, $deadline, $now);
                if ($level === null) {
                    continue;
                }

                // Prüfe ob bereits erinnert für dieses Level
                $alreadySent = ReminderLog::where('remindable_type', ChildCheckIn::class)
                    ->where('remindable_id', $firstCheckIn->id)
                    ->where('user_id', $parent->id)
                    ->where('level', $level)
                    ->exists();

                if ($alreadySent) {
                    continue;
                }

                // Sammle Kindernamen für die Nachricht
                $childNames = $checkIns->pluck('child.first_name')->unique()->filter()->join(', ');
                $dateRange = $checkIns->min('date')->format('d.m.') . '–' . $checkIns->max('date')->format('d.m.Y');

                $this->sendAttendanceReminder($parent, $firstCheckIn, $level, $settings, $deadline, $childNames, $dateRange);
                $count++;
            }
        }

        return $count;
    }

    // ═══════════════════════════════════════════════════════════════
    //  Hilfsmethoden
    // ═══════════════════════════════════════════════════════════════

    /**
     * Zeitraum, in dem Fristen liegen müssen, damit überhaupt eine aktive Stufe greift:
     * von heute bis heute + größter Vorlauf der aktiven Stufen. Null, wenn keine Stufe aktiv ist.
     *
     * Untergrenze als reines Datum, damit date- und datetime-Spalten gleichermaßen passen.
     *
     * @return array{0: string, 1: string}|null
     */
    private function reminderWindow(ReminderSetting $s, Carbon $now): ?array
    {
        $days = collect([1, 2, 3])
            ->filter(fn (int $level) => $s->{"level{$level}_active"})
            ->map(fn (int $level) => (int) $s->{"level{$level}_days_before_deadline"});

        if ($days->isEmpty()) {
            return null;
        }

        return [
            $now->copy()->startOfDay()->toDateString(),
            $now->copy()->startOfDay()->addDays($days->max())->endOfDay()->toDateTimeString(),
        ];
    }

    /**
     * Bestimmt die aktuelle Erinnerungsstufe basierend auf dem Zeitpunkt.
     * Alle drei Stufen feuern VOR dem Fristablauf.
     * Gibt null zurück, wenn keine Stufe ausgelöst werden soll.
     *
     * Wichtig: Vergleich über startOfDay(), damit date-only Spalten (z.B. `rueckmeldungen.ende`,
     * `child_check_ins.lock_at`) korrekt behandelt werden. Diese werden als Mitternacht
     * zurückgegeben, weshalb ein datetime-basierter Vergleich falsche Werte liefern würde.
     */
    private function determineLevel(ReminderSetting $s, Carbon $deadline, Carbon $now): ?int
    {
        // Normalisierung auf Tagesbeginn: verhindert falsche Ergebnisse bei date-only Feldern
        // (z.B. Ende = "2026-04-10 00:00:00" wenn als date gespeichert, now = "2026-04-09 15:30")
        $daysUntilDeadline = (int) $now->copy()->startOfDay()->diffInDays(
            $deadline->copy()->startOfDay(),
            false  // negativ = Frist bereits überschritten
        );

        // Nach Fristablauf: keine Erinnerungen mehr
        if ($daysUntilDeadline < 0) {
            return null;
        }

        // Stufe 3: Am Fristtag (oder bis zu N Tage davor) – letzte Erinnerung + Eskalation
        // Wird zuerst geprüft, damit sie Vorrang vor Stufe 2 hat
        if ($s->level3_active && $daysUntilDeadline <= $s->level3_days_before_deadline) {
            return 3;
        }

        // Stufe 2: Kurz vor Ablauf
        if ($s->level2_active && $daysUntilDeadline <= $s->level2_days_before_deadline) {
            return 2;
        }

        // Stufe 1: Einige Tage vor Ablauf (nur wenn Stufe 2 noch nicht greift)
        if ($s->level1_active && $daysUntilDeadline <= $s->level1_days_before_deadline) {
            if (! $s->level2_active || $daysUntilDeadline > $s->level2_days_before_deadline) {
                return 1;
            }
        }

        return null;
    }

    /**
     * Versendet eine Erinnerung über die konfigurierten Kanäle.
     */
    private function sendReminder(
        User $user,
        Post $post,
        $remindable,
        int $level,
        ReminderSetting $s,
        Carbon $deadline,
        string $type
    ): void {
        $levelKey = "level{$level}";
        $channels = [];

        // In-App Benachrichtigung
        if ($s->{"{$levelKey}_in_app"}) {
            $this->sendInAppReminder($user, $post, $level, $deadline, $type);
            $channels[] = 'in_app';
        }

        // E-Mail (sofern der Nutzer E-Mails für Erinnerungen zulässt)
        if ($s->{"{$levelKey}_email"} && NotificationPreferences::allows($user, NotificationCategory::ERINNERUNGEN, 'mail')) {
            $this->sendEmailReminder($user, $post, $level, $deadline, $type);
            $channels[] = 'email';
        }

        // Push-Benachrichtigung – die In-App-Benachrichtigung löst bereits App-/Browser-Push aus
        if ($s->{"{$levelKey}_push"}) {
            if (! in_array('in_app', $channels, true)) {
                $this->sendPushReminder($user, $post, $level, $deadline, $type);
            }
            $channels[] = 'push';
        }


        // Log erstellen (ein Eintrag pro Kanal)
        foreach ($channels as $channel) {
            ReminderLog::create([
                'remindable_type' => get_class($remindable),
                'remindable_id' => $remindable->id,
                'user_id' => $user->id,
                'post_id' => $post->id,
                'level' => $level,
                'channel' => $channel,
                'sent_at' => now(),
            ]);
        }

        Log::info("[ProcessRemindersJob] Erinnerung gesendet", [
            'user' => $user->id,
            'post' => $post->id,
            'level' => $level,
            'type' => $type,
            'channels' => $channels,
        ]);
    }

    /**
     * Versendet eine Anwesenheitsabfrage-Erinnerung.
     */
    private function sendAttendanceReminder(
        User $parent,
        ChildCheckIn $checkIn,
        int $level,
        ReminderSetting $s,
        Carbon $deadline,
        string $childNames,
        string $dateRange
    ): void {
        $levelKey = "level{$level}";
        $channels = [];

        $title = match ($level) {
            1 => 'Anwesenheitsabfrage: Rückmeldung benötigt',
            2 => '⚠ Erinnerung: Anwesenheitsabfrage läuft bald ab',
            3 => '🔴 Letzte Chance: Anwesenheitsabfrage – Frist läuft heute ab',
        };

        $body = count(explode(', ', $childNames)) > 1
            ? "Die Anwesenheitsabfrage für Ihre Kinder ({$childNames}) für den Zeitraum {$dateRange} erfordert Ihre Rückmeldung bis {$deadline->format('d.m.Y')}."
            : "Die Anwesenheitsabfrage für {$childNames} für den Zeitraum {$dateRange} erfordert Ihre Rückmeldung bis {$deadline->format('d.m.Y')}.";

        // In-App
        if ($s->{"{$levelKey}_in_app"}) {
            Notification::create([
                'user_id' => $parent->id,
                'message' => $body,
                'title' => $title,
                'url' => url('schickzeiten'),
                'type' => 'Anwesenheitsabfrage',
            ]);
            $channels[] = 'in_app';
        }

        // E-Mail (sofern der Elternteil E-Mails für Hort & Krankmeldungen zulässt)
        if ($s->{"{$levelKey}_email"} && $parent->email
            && NotificationPreferences::allows($parent, NotificationCategory::HORT, 'mail')) {
            try {
                Mail::to($parent->email)->queue(new ReminderMail(
                    userName: $parent->name,
                    postTitle: "Anwesenheitsabfrage ({$childNames})",
                    postId: 0,
                    deadline: $deadline->format('d.m.Y'),
                    level: $level,
                    type: 'anwesenheit'
                ));
            } catch (\Exception $e) {
                Log::error("[ProcessRemindersJob] E-Mail-Fehler (Anwesenheit): " . $e->getMessage());
            }
            $channels[] = 'email';
        }

        // Push – die In-App-Benachrichtigung löst bereits App-/Browser-Push aus
        if ($s->{"{$levelKey}_push"}) {
            if (! in_array('in_app', $channels, true)) {
                PushDispatcher::dispatch([$parent->id], $title, $body, url('schickzeiten'), 'Anwesenheitsabfrage');
            }
            $channels[] = 'push';
        }

        // Log erstellen
        foreach ($channels as $channel) {
            ReminderLog::create([
                'remindable_type' => ChildCheckIn::class,
                'remindable_id' => $checkIn->id,
                'user_id' => $parent->id,
                'post_id' => null,
                'level' => $level,
                'channel' => $channel,
                'sent_at' => now(),
            ]);
        }

        Log::info("[ProcessRemindersJob] Anwesenheits-Erinnerung gesendet", [
            'parent' => $parent->id,
            'children' => $childNames,
            'level' => $level,
            'channels' => $channels,
        ]);
    }

    private function sendInAppReminder(User $user, Post $post, int $level, Carbon $deadline, string $type): void
    {
        $typeLabel = match ($type) {
            'lesebestaetigung' => 'Lesebestätigung',
            default => 'Rückmeldung',
        };

        $header = $post->header;
        $frist = $deadline->format('d.m.Y');

        $title = match ($level) {
            1 => 'Erinnerung: ' . $typeLabel . ' ausstehend',
            2 => 'Dringend: ' . $typeLabel . ' fehlt',
            3 => 'Letzte Erinnerung: ' . $typeLabel . ' fällig',
        };

        $message = match ($level) {
            1 => 'Bitte geben Sie Ihre ' . $typeLabel . ' für ' . $header . ' bis zum ' . $frist . ' ab.',
            2 => 'Die Frist für Ihre ' . $typeLabel . ' zu ' . $header . ' läuft am ' . $frist . ' ab!',
            3 => 'Die Frist für Ihre ' . $typeLabel . ' zu ' . $header . ' läuft heute (' . $frist . ') ab! Bitte antworten Sie jetzt.',
        };

        Notification::create([
            'user_id' => $user->id,
            'message' => $message,
            'title' => $title,
            'url' => url('post/' . $post->id),
            'type' => $typeLabel,
        ]);
    }

    private function sendEmailReminder(User $user, Post $post, int $level, Carbon $deadline, string $type): void
    {
        if (!$user->email) {
            return;
        }

        try {
            Mail::to($user->email)->queue(new ReminderMail(
                userName: $user->name,
                postTitle: $post->header,
                postId: $post->id,
                deadline: $deadline->format('d.m.Y'),
                level: $level,
                type: $type
            ));
        } catch (\Exception $e) {
            Log::error("[ProcessRemindersJob] E-Mail-Fehler: " . $e->getMessage(), [
                'user' => $user->id,
                'post' => $post->id,
            ]);
        }
    }

    private function sendPushReminder(User $user, Post $post, int $level, Carbon $deadline, string $type): void
    {
        $typeLabel = match ($type) {
            'lesebestaetigung' => 'Lesebestätigung',
            'anwesenheit' => 'Anwesenheitsabfrage',
            default => 'Rückmeldung',
        };

        $title = match ($level) {
            1 => "Erinnerung: {$typeLabel} ausstehend",
            2 => "Dringend: {$typeLabel} fehlt",
            3 => "Letzte Erinnerung: {$typeLabel} fällig",
        };

        $header = $post->header;
        $frist = $deadline->format('d.m.Y');

        $body = match ($level) {
            1 => $typeLabel . ' für „' . $header . '" bis ' . $frist . ' abgeben.',
            2 => 'Frist für ' . $typeLabel . ' zu „' . $header . '" läuft am ' . $frist . ' ab!',
            3 => 'Frist für ' . $typeLabel . ' zu „' . $header . '" läuft heute (' . $frist . ') ab!',
        };

        $actionUrl = $type === 'anwesenheit'
            ? url('schickzeiten')
            : url('post/' . $post->id);

        try {
            // Ohne Glocken-Eintrag: nur App-/Browser-Push nach den Kanälen des Nutzers
            PushDispatcher::dispatch([$user->id], $title, $body, $actionUrl, $typeLabel);
        } catch (\Exception $e) {
            Log::error("[ProcessRemindersJob] Push-Fehler: " . $e->getMessage(), [
                'user' => $user->id,
            ]);
        }
    }

    /**
     * Sendet eine gebündelte Eskalations-E-Mail an den Autor mit allen fehlenden Personen.
     * Verhindert, dass der Autor für jeden fehlenden User eine separate E-Mail erhält.
     *
     * @param Post   $post
     * @param User[] $users     Alle User, die noch nicht geantwortet haben
     * @param Carbon $deadline
     * @param string $type
     * @param mixed  $remindable  Das zugehörige Remindable-Objekt (für den ReminderLog)
     */
    private function escalateToAuthorGrouped(Post $post, array $users, Carbon $deadline, string $type, $remindable): void
    {
        $author = $post->autor;

        if (!$author || !$author->email) {
            return;
        }

        $typeLabel = match ($type) {
            'lesebestaetigung' => 'Lesebestätigung',
            default => 'Rückmeldung',
        };

        $count = count($users);
        $userNames = array_map(fn (User $u) => $u->name, $users);
        $frist = $deadline->format('d.m.Y');

        // In-App-Benachrichtigung an den Autor (eine für alle fehlenden User)
        Notification::create([
            'user_id' => $author->id,
            'message' => $count . ' ' . ($count === 1 ? 'Person hat' : 'Personen haben') . ' die ' . $typeLabel
                . ' für „' . $post->header . '" trotz mehrfacher Erinnerung bis heute (' . $frist . ') nicht eingereicht.',
            'title' => 'Erinnerung: ' . $typeLabel . ' fällig heute (' . $count . ' ausstehend)',
            'url' => url('post/' . $post->id),
            'type' => 'Eskalation',
            'important' => true,
        ]);

        // Eine zusammengefasste E-Mail an den Autor
        try {
            Mail::to($author->email)->queue(new ReminderEscalationMail(
                authorName: $author->name,
                postTitle: $post->header,
                postId: $post->id,
                userNames: $userNames,
                deadline: $frist,
                type: $type
            ));
        } catch (\Exception $e) {
            Log::error("[ProcessRemindersJob] Erinnerungs-E-Mail-Fehler: " . $e->getMessage());
        }

        // ReminderLog-Einträge pro User (damit die Deduplizierung greift)
        foreach ($users as $user) {
            ReminderLog::create([
                'remindable_type' => get_class($remindable),
                'remindable_id' => $remindable->id,
                'user_id' => $user->id,
                'post_id' => $post->id,
                'level' => 3,
                'channel' => 'escalation',
                'sent_at' => now(),
            ]);
        }
    }
}







