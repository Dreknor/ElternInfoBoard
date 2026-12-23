<?php

namespace App\Http\Controllers;

use App\Jobs\SyncUcsSchoolJob;
use App\Mail\TestEmail;
use App\Model\Group;
use App\Model\Groups;
use App\Model\Module;
use App\Model\User;
use App\Rules\CronExpression;
use App\Services\HolidayService;
use App\Services\Ucs\KelvinClient;
use App\Settings\CareSetting;
use App\Settings\EmailSetting;
use App\Settings\GeneralSetting;
use App\Settings\KeycloakSetting;
use App\Settings\MessengerSetting;
use App\Settings\NotifySetting;
use App\Settings\PflichtstundenSetting;
use App\Settings\ReinigungSetting;
use App\Settings\ReminderSetting;
use App\Settings\CustomThemeSetting;
use App\Settings\SchickzeitenSetting;
use App\Settings\StundenplanSetting;
use App\Themes\ThemeRegistry;
use App\Settings\UcsSetting;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

class SettingsController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            'auth',
            ['permission:edit settings'],
        ];
    }

    /**
     * Vorschau der Pflichtstunden-Berechnung mit geänderter Grundlage (ohne Speichern).
     */
    public function pflichtstundenPreview(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'pflichtstunden_basis' => 'nullable|in:family,child',
            'pflichtstunden_geteilte_kinder' => 'nullable|in:combined,split,separate',
            'pflichtstunden_max_kinder' => 'nullable|integer|min:1',
            'pflichtstunden_kinder_gruppen' => 'nullable|array',
            'pflichtstunden_anzahl' => 'nullable|integer|min:1',
        ]);

        $current = new PflichtstundenSetting;
        $preview = new PflichtstundenSetting;
        $basis = $this->pflichtstundenBasisFromRequest($request, $current);
        $preview->pflichtstunden_basis = $basis['basis'];
        $preview->pflichtstunden_geteilte_kinder = $basis['geteilte_kinder'];
        $preview->pflichtstunden_max_kinder = $basis['max_kinder'];
        $preview->pflichtstunden_kinder_gruppen = $basis['kinder_gruppen'];
        if ($request->filled('pflichtstunden_anzahl')) {
            $preview->pflichtstunden_anzahl = (int) $request->input('pflichtstunden_anzahl');
        }

        $resolver = app(\App\Services\Family\FamilyResolver::class);
        $summarize = function (PflichtstundenSetting $settings) use ($resolver) {
            $stats = (new \App\Services\Pflichtstunden\PflichtstundenService($resolver, $settings))->overview()['stats'];

            return [
                'einheiten' => $stats['totalFamilies'],
                'soll_stunden' => round($stats['totalHoursRequired'], 1),
                'ist_stunden' => round($stats['totalHoursCompleted'], 1),
                'offen_stunden' => round($stats['totalHoursMissing'], 1),
                'beitrag' => round($stats['totalBeitrag'], 2),
            ];
        };

        return response()->json([
            'aktuell' => $summarize($current),
            'neu' => $summarize($preview),
        ]);
    }

    /**
     * @return array{basis: string, geteilte_kinder: string, max_kinder: ?int, kinder_gruppen: list<int>}
     */
    private function pflichtstundenBasisFromRequest(Request $request, PflichtstundenSetting $fallback): array
    {
        return [
            'basis' => $request->input('pflichtstunden_basis', $fallback->pflichtstunden_basis),
            'geteilte_kinder' => $request->input('pflichtstunden_geteilte_kinder', $fallback->pflichtstunden_geteilte_kinder),
            'max_kinder' => $request->filled('pflichtstunden_max_kinder') ? (int) $request->input('pflichtstunden_max_kinder') : null,
            'kinder_gruppen' => array_values(array_map('intval', (array) $request->input('pflichtstunden_kinder_gruppen', []))),
        ];
    }

    /**
     * @return array{basis: string, geteilte_kinder: string, max_kinder: ?int, kinder_gruppen: list<int>}
     */
    private function pflichtstundenBasisOf(PflichtstundenSetting $settings): array
    {
        return [
            'basis' => $settings->pflichtstunden_basis,
            'geteilte_kinder' => $settings->pflichtstunden_geteilte_kinder,
            'max_kinder' => $settings->pflichtstunden_max_kinder,
            'kinder_gruppen' => array_values(array_map('intval', $settings->pflichtstunden_kinder_gruppen ?? [])),
        ];
    }

    public function index()
    {
        $settings = new GeneralSetting;
        $mailSettings = new EmailSetting;
        $notifySettings = new NotifySetting;
        $schickzeitenSetting = new SchickzeitenSetting;
        $careSettings = new CareSetting;
        $pflichtstundenSetting = new PflichtstundenSetting;
        $stundenplanSettings = new StundenplanSetting;
        $reminderSettings = new ReminderSetting;
        $messengerSettings = new MessengerSetting;
        $keycloakSettings = new KeycloakSetting;
        $reinigungSettings = new ReinigungSetting;

        $groups = Group::active()->get();
        $roles = Role::all();

        $reinigungBereiche = Group::query()
            ->whereNotNull('bereich')
            ->where('bereich', '!=', 'Aufnahme')
            ->pluck('bereich')
            ->unique()
            ->values();

        // Theme-Liste für Design-Tab
        $themes = app(ThemeRegistry::class)->all();
        $customThemeSettings = new CustomThemeSetting;

        $users = User::query()
            ->whereHas('roles', function ($query) {
                $query->where('name', '=', 'Mitarbeiter');
            })
            ->orderBy('name')
            ->get();

        return view('settings.index', [
            'settings' => $settings,
            'mailSettings' => $mailSettings,
            'notifySettings' => $notifySettings,
            'schickzeitenSettings' => $schickzeitenSetting,
            'careSettings' => $careSettings,
            // Geladene Ferien (nur Datenbank, kein Abruf) – Anzeige im Reiter „Care“
            'ferien' => \App\Model\Holiday::query()
                ->where('bundesland', $careSettings->bundesland)
                ->whereDate('end', '>=', now()->subMonths(2))
                ->orderBy('start')
                ->get(),
            'pflichtstundenSettings' => $pflichtstundenSetting,
            'stundenplanSettings' => $stundenplanSettings,
            'reminderSettings' => $reminderSettings,
            'messengerSettings' => $messengerSettings,
            'keycloakSettings' => $keycloakSettings,
            'reinigungSettings' => $reinigungSettings,
            'reinigungBereiche' => $reinigungBereiche,
            'ucsSettings' => new UcsSetting,
            'groups' => Groups::query()->where('protected', 0)->get(),
            'allGroups' => Group::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']),
            'pflichtstundenBasisChangedBy' => $pflichtstundenSetting->pflichtstunden_basis_changed_by
                ? User::find($pflichtstundenSetting->pflichtstunden_basis_changed_by)
                : null,
            'users' => $users,
            'roles' => $roles,
            'themes'              => $themes,
            'customThemeSettings' => $customThemeSettings,
        ]);
    }

    public function update(Request $request, $group): RedirectResponse
    {
        switch ($group) {
            case 'care':
                $validated = $request->validate([
                    'view_detailed_care' => 'nullable|boolean',
                    'view_mode' => 'nullable|in:'.implode(',', CareSetting::VIEW_MODES),
                    'hide_childs_when_absent' => 'nullable|boolean',
                    'groups_list' => 'nullable|array',
                    'class_list' => 'nullable|array',
                    'hide_groups_when_empty' => 'nullable|boolean',
                    'show_message_on_empty_group' => 'nullable|boolean',
                    'days_before_lock' => 'integer|min:1',
                    'info_to' => 'nullable|exists:users,id',
                    'end_time' => 'nullable|date_format:H:i',
                    'bundesland' => 'required|string|in:' . implode(',', array_keys(HolidayService::bundeslaender())),
                    'mandate_notification_enabled' => 'nullable|boolean',
                    'mandate_notification_email' => 'nullable|email',
                    'show_mandates' => 'nullable|boolean',
                    'show_parents' => 'nullable|boolean',
                    'auto_checkin_enabled_schulzeit' => 'nullable|boolean',
                    'auto_checkin_time_schulzeit' => 'required|date_format:H:i',
                    'auto_checkin_enabled_ferien' => 'nullable|boolean',
                    'auto_checkin_time_ferien' => 'required|date_format:H:i',
                    'attendance_history_months' => 'nullable|integer|min:1|max:60',
                ]);

                $careSettings = new CareSetting;

                // Wenn Bundesland geändert wurde, Ferien-Cache invalidieren und alte Daten löschen
                $oldBundesland = $careSettings->bundesland;
                $newBundesland = $validated['bundesland'];
                if ($oldBundesland !== $newBundesland) {
                    // Alten Cache entfernen
                    $oldService = new HolidayService($oldBundesland);
                    $oldService->clearCache();

                    // Holidays des alten Bundeslandes löschen damit neue geladen werden
                    \App\Model\Holiday::where('bundesland', $oldBundesland)->delete();
                }

                $careSettings->view_mode = $validated['view_mode']
                    ?? (($validated['view_detailed_care'] ?? false) ? 'detailed' : 'simple');
                $careSettings->view_detailed_care = $careSettings->view_mode === 'detailed';
                $careSettings->hide_childs_when_absent = $validated['hide_childs_when_absent'] ?? false;
                $careSettings->groups_list = $validated['groups_list'] ?? [];
                $careSettings->class_list = $validated['class_list'] ?? [];
                $careSettings->hide_groups_when_empty = $validated['hide_groups_when_empty'] ?? false;
                $careSettings->show_message_on_empty_group = $validated['show_message_on_empty_group'] ?? false;
                $careSettings->days_before_lock = $validated['days_before_lock'] ?? 7;
                $careSettings->info_to = $validated['info_to'] ?? null;
                $careSettings->end_time = $validated['end_time'] ?? null;
                $careSettings->bundesland = $newBundesland;
                $careSettings->mandate_notification_enabled = $validated['mandate_notification_enabled'] ?? false;
                $careSettings->mandate_notification_email = $validated['mandate_notification_email'] ?? null;
                $careSettings->show_mandates = $validated['show_mandates'] ?? false;
                $careSettings->show_parents = $validated['show_parents'] ?? false;
                $careSettings->auto_checkin_enabled_schulzeit = $validated['auto_checkin_enabled_schulzeit'] ?? false;
                $careSettings->auto_checkin_time_schulzeit = $validated['auto_checkin_time_schulzeit'];
                $careSettings->auto_checkin_enabled_ferien = $validated['auto_checkin_enabled_ferien'] ?? false;
                $careSettings->auto_checkin_time_ferien = $validated['auto_checkin_time_ferien'];
                $careSettings->attendance_history_months = (int) ($validated['attendance_history_months'] ?? $careSettings->attendance_history_months);

                $careSettings->save();

                // Schickzeiten von Kindern löschen, die durch die neue Konfiguration
                // nicht mehr im Care-Modul sind
                $newGroups = $careSettings->groups_list;
                $newClasses = $careSettings->class_list;

                if (! empty($newGroups) && ! empty($newClasses)) {
                    $nonCareChildren = \App\Model\Child::query()
                        ->where(function ($query) use ($newGroups, $newClasses) {
                            $query->whereNotIn('group_id', $newGroups)
                                ->orWhereNotIn('class_id', $newClasses)
                                ->orWhereNull('group_id')
                                ->orWhereNull('class_id');
                        })
                        ->whereHas('schickzeiten')
                        ->get();

                    $deletedTotal = 0;
                    foreach ($nonCareChildren as $nonCareChild) {
                        $count = \App\Model\Schickzeiten::where('child_id', $nonCareChild->id)->count();
                        \App\Model\Schickzeiten::where('child_id', $nonCareChild->id)->each(function ($sz) {
                            $sz->delete();
                        });
                        $deletedTotal += $count;
                        \Illuminate\Support\Facades\Log::info(
                            "Schickzeiten für Kind {$nonCareChild->first_name} {$nonCareChild->last_name} (ID: {$nonCareChild->id}) gelöscht – Care-Einstellungen geändert.",
                            ['deleted_count' => $count]
                        );
                    }

                    if ($deletedTotal > 0) {
                        return redirect()->back()->with([
                            'Meldung' => "Einstellungen gespeichert. Es wurden {$deletedTotal} Schickzeit(en) von " . $nonCareChildren->count() . " Kind(ern) gelöscht, die nicht mehr im Care-Modul sind.",
                            'type' => 'warning',
                        ]);
                    }
                }

                break;
            case 'schickzeiten':
                $validated = $request->validate([
                    'schicken_ab' => 'required|date_format:H:i|before:schicken_bis',
                    'schicken_bis' => 'required|date_format:H:i|after:schicken_ab',
                    'schicken_text' => 'required|string',
                    'schicken_intervall' => 'required|numeric|min:1|max:60',
                    'schicken_erlaube_zeitraum' => 'sometimes|boolean',
                ]);

                $schickzeitenSetting = new SchickzeitenSetting;
                $schickzeitenSetting->schicken_ab = $validated['schicken_ab'];
                $schickzeitenSetting->schicken_bis = $validated['schicken_bis'];
                $schickzeitenSetting->schicken_text = $validated['schicken_text'];
                $schickzeitenSetting->schicken_intervall = $validated['schicken_intervall'];
                $schickzeitenSetting->schicken_erlaube_zeitraum = $request->boolean('schicken_erlaube_zeitraum');
                $schickzeitenSetting->save();
                break;

            case 'notifications':
                $validated = $request->validate([
                    'hour_send_information_mail' => 'required|numeric|max:23|min:0',
                    'weekday_send_information_mail' => 'required|numeric|max:6|min:1',
                    'hour_send_reminder_mail' => 'required|numeric|max:23|min:0',
                    'krankmeldungen_report_time' => 'required|date_format:H:i',
                    'schickzeiten_report_hour' => 'required|numeric',
                    'schickzeiten_report_weekday' => 'required|numeric',
                    'krankmeldung_notify_guardians' => 'nullable|boolean',
                ]);

                $krankmeldungen_report_time = explode(':', $validated['krankmeldungen_report_time']);

                $notifySettings = new NotifySetting;
                $notifySettings->hour_send_information_mail = $validated['hour_send_information_mail'];
                $notifySettings->weekday_send_information_mail = $validated['weekday_send_information_mail'];
                $notifySettings->hour_send_reminder_mail = $validated['hour_send_reminder_mail'];
                $notifySettings->krankmeldungen_report_hour = $krankmeldungen_report_time[0];
                $notifySettings->krankmeldungen_report_minute = $krankmeldungen_report_time[1];
                $notifySettings->schickzeiten_report_hour = $validated['schickzeiten_report_hour'];
                $notifySettings->schickzeiten_report_weekday = $validated['schickzeiten_report_weekday'];
                $notifySettings->krankmeldung_notify_guardians = $request->boolean('krankmeldung_notify_guardians');
                $notifySettings->save();

                break;
            case 'general':
                $validated = $request->validate([
                    'app_name' => 'required|max:255',
                    // Feldname im Formular ist „app_logo“ – vorher wurde „logo“ validiert und die Datei damit gar nicht geprüft
                    'app_logo' => 'sometimes|nullable|mimes:jpeg,png,jpg,gif,svg,webp|max:2048',
                    'favicon' => 'sometimes|nullable|mimes:jpeg,png,jpg,gif,svg,ico|max:2048',
                    'login_tracking_mode' => 'required|in:user,always,never',
                    'protected_roles' => 'sometimes|array',
                    'protected_roles.*' => 'string|exists:roles,name',
                    'allow_individual_recipients' => 'nullable|boolean',
                    'public_termine_enabled' => 'sometimes|boolean',
                    'public_termine_location_name' => 'nullable|string|max:255',
                    'public_termine_location_street' => 'nullable|string|max:255',
                    'public_termine_location_postal_code' => 'nullable|string|max:20',
                    'public_termine_location_city' => 'nullable|string|max:255',
                ]);

                $settings = new GeneralSetting;
                $settings->app_name = $validated['app_name'];

                if ($request->hasFile('app_logo')) {
                    // Alte Logo-Datei löschen (außer Standard-Logo)
                    if ($settings->logo && $settings->logo !== 'app_logo.png' && Storage::disk('public')->exists('img/'.$settings->logo)) {
                        Storage::disk('public')->delete('img/'.$settings->logo);
                    }

                    $file = request()->file('app_logo');
                    $ext = $file->extension();
                    $name = Carbon::now()->format('YmdHis').'_logo'.'.'.$ext;

                    Storage::disk('public')->put('img/'.$name, file_get_contents($file));
                    $settings->logo = $name;

                }
                if ($request->hasFile('favicon')) {
                    // Alte Favicon-Datei löschen (außer Standard-Favicon)
                    if ($settings->favicon && $settings->favicon !== 'app_logo.png' && Storage::disk('public')->exists('img/'.$settings->favicon)) {
                        Storage::disk('public')->delete('img/'.$settings->favicon);
                    }

                    $file = request()->file('favicon');
                    $ext = $file->extension();
                    $name = Carbon::now()->format('YmdHis').'_favicon'.'.'.$ext;

                    Storage::disk('public')->put('img/'.$name, file_get_contents($file));
                    $settings->favicon = $name;
                }
                    $settings->login_tracking_mode = $validated['login_tracking_mode'];
                    $settings->protected_roles = $validated['protected_roles'] ?? [];
                    $settings->allow_individual_recipients = $request->boolean('allow_individual_recipients');
                    $settings->public_termine_enabled = $request->boolean('public_termine_enabled');
                    $settings->public_termine_location_name = $validated['public_termine_location_name'] ?? null;
                    $settings->public_termine_location_street = $validated['public_termine_location_street'] ?? null;
                    $settings->public_termine_location_postal_code = $validated['public_termine_location_postal_code'] ?? null;
                    $settings->public_termine_location_city = $validated['public_termine_location_city'] ?? null;
                    $settings->save();

                    break;

            case 'email':
                    $validated = $request->validate([
                    'mail_server' => 'required|max:255',
                    'mail_port' => 'required|max:255',
                    'mail_username' => 'required|max:255',
                    'mail_password' => 'required|max:255',
                    'mail_encryption' => 'required|max:255',
                    'mail_from_address' => 'required|max:255',
                    'mail_from_name' => 'required|max:255',
                    'new_user_welcome_text' => 'required|string|max:1000',
                    'verein_access_notice' => 'nullable|string|max:1000',
                    'verein_added_text' => 'nullable|string|max:255',
                    'verein_removed_text' => 'nullable|string|max:255',
                    'log_sent_emails' => 'nullable|boolean',
                    'contact_default_name' => 'required|max:255',
                    'contact_default_email' => 'nullable|email|max:255',
                ]);

                $mailSettings = new EmailSetting;
                $mailSettings->mail_server = $validated['mail_server'];
                $mailSettings->mail_port = $validated['mail_port'];
                $mailSettings->mail_username = $validated['mail_username'];
                $mailSettings->mail_password = $validated['mail_password'];
                $mailSettings->mail_encryption = $validated['mail_encryption'];
                $mailSettings->mail_from_address = $validated['mail_from_address'];
                $mailSettings->mail_from_name = $validated['mail_from_name'];
                $mailSettings->new_user_welcome_text = $validated['new_user_welcome_text'];
                $mailSettings->verein_access_notice = $validated['verein_access_notice'] ?? null;
                $mailSettings->verein_added_text = $validated['verein_added_text'] ?? null;
                $mailSettings->verein_removed_text = $validated['verein_removed_text'] ?? null;
                $mailSettings->log_sent_emails = $validated['log_sent_emails'] ?? false;
                $mailSettings->contact_default_name = $validated['contact_default_name'];
                $mailSettings->contact_default_email = $validated['contact_default_email'] ?? null;
                $mailSettings->save();

                config([
                    'mail.mailers.smtp.host' => $mailSettings->mail_server,
                    'mail.mailers.smtp.port' => $mailSettings->mail_port,
                    'mail.mailers.smtp.username' => $mailSettings->mail_username,
                    'mail.mailers.smtp.password' => $mailSettings->mail_password,
                    'mail.mailers.smtp.encryption' => $mailSettings->mail_encryption,
                    'mail.from.address' => $mailSettings->mail_from_address,
                    'mail.from.name' => $mailSettings->mail_from_name,
                ]);

                Artisan::call('config:clear');
                Artisan::call('cache:clear');

                try {
                    Mail::to(auth()->user())->send(new TestEmail);

                    return redirect()->back()->with([
                        'type' => 'success',
                        'Meldung' => 'Testmail wurde erfolgreich versendet',
                    ]);

                } catch (\Exception $e) {
                    return redirect()->back()->with([
                        'type' => 'danger',
                        'Meldung' => 'Fehler beim Versenden der Testmail. Bitte überprüfen Sie die Einstellungen. '.$e->getMessage(),
                    ]);
                }
                break;
            case 'pflichtstunden':
                $validated = $request->validate([
                    'pflichtstunden_start' => 'required|string',
                    'pflichtstunden_ende' => 'required|string',
                    'pflichtstunden_text' => 'required|string',
                    'pflichtstunden_anzahl' => 'required|integer|min:1',
                    'pflichtstunden_anzahl_ermaessigt' => 'required|integer|min:0',
                    'listen_autocreate' => 'nullable|boolean',
                    'pflichtstunden_betrag' => 'required|numeric|min:0',
                    'pflichtstunden_betrag_ermaessigt' => 'required|numeric|min:0',
                    'konto_uebertrag_aktiv' => 'nullable|boolean',
                    'konto_uebertrag_max_stunden' => 'nullable|numeric|min:0',
                    'gamification_show_progress' => 'nullable|boolean',
                    'gamification_show_ranking' => 'nullable|boolean',
                    'gamification_show_comparison' => 'nullable|boolean',
                    'pflichtstunden_bereiche' => 'nullable|string',
                    'pflichtstunden_basis' => 'nullable|in:family,child',
                    'pflichtstunden_geteilte_kinder' => 'nullable|in:combined,split,separate',
                    'pflichtstunden_max_kinder' => 'nullable|integer|min:1',
                    'pflichtstunden_kinder_gruppen' => 'nullable|array',
                    'pflichtstunden_kinder_gruppen.*' => 'integer|exists:groups,id',
                ]);

                try {
                    $start = Carbon::createFromFormat('m-d', $validated['pflichtstunden_start']);
                } catch (\Exception $e) {
                    return redirect()->back()->with([
                        'type' => 'danger',
                        'Meldung' => 'Falsches Datumsformat beim Startdatum',
                    ]);
                }

                try {
                    $end = Carbon::createFromFormat('m-d', $validated['pflichtstunden_ende']);
                } catch (\Exception $e) {
                    return redirect()->back()->with([
                        'type' => 'danger',
                        'Meldung' => 'Falsches Datumsformat beim Enddatum',
                    ]);
                }

                // Bereiche verarbeiten - HTML-Tags entfernen und bereinigen
                $bereiche = [];
                if (! empty($validated['pflichtstunden_bereiche'])) {
                    // HTML-Tags entfernen
                    $cleanText = strip_tags($validated['pflichtstunden_bereiche']);
                    // HTML-Entities dekodieren
                    $cleanText = html_entity_decode($cleanText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    // In Zeilen aufteilen und bereinigen
                    $lines = explode("\n", $cleanText);
                    foreach ($lines as $line) {
                        // Whitespace entfernen und nur nicht-leere Zeilen hinzufügen
                        $trimmed = trim($line);
                        if (! empty($trimmed)) {
                            $bereiche[] = $trimmed;
                        }
                    }
                }

                $pflichtstundenSetting = new PflichtstundenSetting;
                $pflichtstundenSetting->pflichtstunden_start = $start->format('m-d');
                $pflichtstundenSetting->pflichtstunden_ende = $end->format('m-d');
                $pflichtstundenSetting->pflichtstunden_text = $validated['pflichtstunden_text'];
                $pflichtstundenSetting->pflichtstunden_anzahl = $validated['pflichtstunden_anzahl'];
                $pflichtstundenSetting->pflichtstunden_anzahl_ermaessigt = $validated['pflichtstunden_anzahl_ermaessigt'];
                $pflichtstundenSetting->listen_autocreate = $request->has('listen_autocreate');
                $pflichtstundenSetting->pflichtstunden_betrag = $validated['pflichtstunden_betrag'];
                $pflichtstundenSetting->pflichtstunden_betrag_ermaessigt = $validated['pflichtstunden_betrag_ermaessigt'];
                $pflichtstundenSetting->konto_uebertrag_aktiv = $request->has('konto_uebertrag_aktiv');
                $pflichtstundenSetting->konto_uebertrag_max_stunden = $validated['konto_uebertrag_max_stunden'] ?? null;
                $pflichtstundenSetting->gamification_show_progress = $request->has('gamification_show_progress');
                $pflichtstundenSetting->gamification_show_ranking = $request->has('gamification_show_ranking');
                $pflichtstundenSetting->gamification_show_comparison = $request->has('gamification_show_comparison');
                $pflichtstundenSetting->pflichtstunden_bereiche = $bereiche;

                // Berechnungsgrundlage (E1) – Änderungen wirken ab sofort für den
                // laufenden Zeitraum und werden protokolliert (E8).
                $basis = $this->pflichtstundenBasisFromRequest($request, $pflichtstundenSetting);
                if ($basis !== $this->pflichtstundenBasisOf($pflichtstundenSetting)) {
                    $pflichtstundenSetting->pflichtstunden_basis_changed_at = now()->toDateTimeString();
                    $pflichtstundenSetting->pflichtstunden_basis_changed_by = $request->user()->id;
                }
                $pflichtstundenSetting->pflichtstunden_basis = $basis['basis'];
                $pflichtstundenSetting->pflichtstunden_geteilte_kinder = $basis['geteilte_kinder'];
                $pflichtstundenSetting->pflichtstunden_max_kinder = $basis['max_kinder'];
                $pflichtstundenSetting->pflichtstunden_kinder_gruppen = $basis['kinder_gruppen'];

                $pflichtstundenSetting->save();
                break;

            case 'stundenplan':
                $validated = $request->validate([
                    'allow_web_import' => 'nullable|boolean',
                    'allow_api_import' => 'nullable|boolean',
                    'show_absent_teachers' => 'nullable|boolean',
                ]);

                $stundenplanSetting = new StundenplanSetting;
                $stundenplanSetting->allow_web_import = $request->has('allow_web_import');
                $stundenplanSetting->allow_api_import = $request->has('allow_api_import');
                $stundenplanSetting->show_absent_teachers = $request->has('show_absent_teachers');
                $stundenplanSetting->save();

                // Clear cache
                Cache::forget('stundenplan_data');
                break;

            case 'messenger':
                $validated = $request->validate([
                    'auto_delete_days'      => 'required|integer|min:7|max:3650',
                    'max_message_length'    => 'required|integer|min:100|max:10000',
                    'allow_direct_messages' => 'nullable|boolean',
                    'allow_file_uploads'    => 'nullable|boolean',
                    'max_file_size_mb'      => 'required|integer|min:1|max:50',
                    'read_receipts'         => 'nullable|boolean',
                    'allow_reactions'       => 'nullable|boolean',
                ]);

                $messengerSetting = new MessengerSetting;
                $messengerSetting->auto_delete_days      = $validated['auto_delete_days'];
                $messengerSetting->max_message_length    = $validated['max_message_length'];
                $messengerSetting->allow_direct_messages = $request->has('allow_direct_messages');
                $messengerSetting->allow_file_uploads    = $request->has('allow_file_uploads');
                $messengerSetting->max_file_size_mb      = $validated['max_file_size_mb'];
                $messengerSetting->read_receipts         = $request->has('read_receipts');
                $messengerSetting->allow_reactions       = $request->has('allow_reactions');
                $messengerSetting->save();
                break;

            case 'reminder':
                $validated = $request->validate([
                    'send_time' => 'required|date_format:H:i',
                    'level1_active' => 'nullable|boolean',
                    'level1_days_before_deadline' => 'required|integer|min:1|max:30',
                    'level1_in_app' => 'nullable|boolean',
                    'level1_email' => 'nullable|boolean',
                    'level1_push' => 'nullable|boolean',
                    'level2_active' => 'nullable|boolean',
                    'level2_days_before_deadline' => 'required|integer|min:1|max:30',
                    'level2_in_app' => 'nullable|boolean',
                    'level2_email' => 'nullable|boolean',
                    'level2_push' => 'nullable|boolean',
                    'level3_active' => 'nullable|boolean',
                    'level3_days_before_deadline' => 'required|integer|min:0|max:30',
                    'level3_in_app' => 'nullable|boolean',
                    'level3_email' => 'nullable|boolean',
                    'level3_push' => 'nullable|boolean',
                    'level3_escalate_to_author' => 'nullable|boolean',
                    'include_rueckmeldungen' => 'nullable|boolean',
                    'include_read_receipts' => 'nullable|boolean',
                    'include_attendance_queries' => 'nullable|boolean',
                ]);

                $reminderSettings = new ReminderSetting;
                $reminderSettings->send_time = $validated['send_time'];
                $reminderSettings->level1_active = $request->has('level1_active');
                $reminderSettings->level1_days_before_deadline = $validated['level1_days_before_deadline'];
                $reminderSettings->level1_in_app = $request->has('level1_in_app');
                $reminderSettings->level1_email = $request->has('level1_email');
                $reminderSettings->level1_push = $request->has('level1_push');
                $reminderSettings->level2_active = $request->has('level2_active');
                $reminderSettings->level2_days_before_deadline = $validated['level2_days_before_deadline'];
                $reminderSettings->level2_in_app = $request->has('level2_in_app');
                $reminderSettings->level2_email = $request->has('level2_email');
                $reminderSettings->level2_push = $request->has('level2_push');
                $reminderSettings->level3_active = $request->has('level3_active');
                $reminderSettings->level3_days_before_deadline = $validated['level3_days_before_deadline'];
                $reminderSettings->level3_in_app = $request->has('level3_in_app');
                $reminderSettings->level3_email = $request->has('level3_email');
                $reminderSettings->level3_push = $request->has('level3_push');
                $reminderSettings->level3_escalate_to_author = $request->has('level3_escalate_to_author');
                $reminderSettings->include_rueckmeldungen = $request->has('include_rueckmeldungen');
                $reminderSettings->include_read_receipts = $request->has('include_read_receipts');
                $reminderSettings->include_attendance_queries = $request->has('include_attendance_queries');
                $reminderSettings->save();
                break;

            case 'keycloak':
                $validated = $request->validate([
                    'enabled' => 'nullable|boolean',
                    'client_id' => 'nullable|string|max:255',
                    'client_secret' => 'nullable|string|max:255',
                    'realm' => 'nullable|string|max:255',
                    'redirect_uri' => 'nullable|string|max:500',
                    'base_url' => 'nullable|string|max:500',
                    'maildomain' => 'nullable|string|max:255',
                    'student_roles' => 'nullable|string|max:255',
                    'auto_create_users' => 'nullable|boolean',
                ]);

                $keycloakSettings = new KeycloakSetting;
                $keycloakSettings->enabled = $request->has('enabled');
                $keycloakSettings->client_id = $validated['client_id'] ?? null;
                $keycloakSettings->client_secret = $validated['client_secret'] ?? null;
                $keycloakSettings->realm = $validated['realm'] ?? 'master';
                $keycloakSettings->redirect_uri = $validated['redirect_uri'] ?? null;
                $keycloakSettings->base_url = $validated['base_url'] ?? null;
                $keycloakSettings->maildomain = $validated['maildomain'] ?? '*';
                $keycloakSettings->student_roles = isset($validated['student_roles']) ? trim($validated['student_roles']) ?: null : null;
                $keycloakSettings->auto_create_users = $request->has('auto_create_users');
                $keycloakSettings->save();

                Artisan::call('config:clear');
                Artisan::call('cache:clear');
                break;

            case 'reinigung':
                $validated = $request->validate([
                    'separate_bereiche' => 'nullable|boolean',
                    'combined_exclude_bereiche' => 'nullable|array',
                    'combined_exclude_bereiche.*' => 'nullable|string',
                    'skip_holidays' => 'nullable|boolean',
                    'reminder_enabled' => 'nullable|boolean',
                    'reminder_days_before' => 'required|integer|min:0|max:30',
                    'reminder_email' => 'nullable|boolean',
                    'reminder_push' => 'nullable|boolean',
                    'reminder_time' => 'required|date_format:H:i',
                ]);

                $reinigungSettings = new ReinigungSetting;
                $reinigungSettings->separate_bereiche = $request->has('separate_bereiche');
                $reinigungSettings->combined_exclude_bereiche = $validated['combined_exclude_bereiche'] ?? [];
                $reinigungSettings->skip_holidays = $request->has('skip_holidays');
                $reinigungSettings->reminder_enabled = $request->has('reminder_enabled');
                $reinigungSettings->reminder_days_before = $validated['reminder_days_before'];
                $reinigungSettings->reminder_email = $request->has('reminder_email');
                $reinigungSettings->reminder_push = $request->has('reminder_push');
                $reinigungSettings->reminder_time = $validated['reminder_time'];
                $reinigungSettings->save();
                break;

            case 'ucs':
                $validated = $request->validate([
                    'enabled'           => 'nullable|boolean',
                    'kelvin_base_url'   => 'nullable|url|max:255',
                    'school'            => 'nullable|string|max:255',
                    'kelvin_username'   => 'nullable|string|max:255',
                    'kelvin_password'   => 'nullable|string|max:255',
                    'kelvin_page_size'  => 'required|integer|min:1|max:1000',
                    'kelvin_timeout'    => 'required|integer|min:5|max:300',
                    'kelvin_token_ttl'  => 'required|integer|min:60|max:86400',
                    'sync_enabled'      => 'nullable|boolean',
                    'sync_cron'         => ['required', 'string', new CronExpression],
                    'on_login_fallback' => 'nullable|boolean',
                    'on_login_timeout'  => 'required|integer|min:1|max:60',
                    'purge_after_days'  => 'required|integer|min:1|max:365',
                ]);

                $ucsSettings = new UcsSetting;
                $ucsSettings->enabled           = $request->has('enabled');
                $ucsSettings->kelvin_base_url   = $validated['kelvin_base_url'] ?? null;
                $ucsSettings->school            = $validated['school'] ?? null;
                $ucsSettings->kelvin_page_size  = (int) $validated['kelvin_page_size'];
                $ucsSettings->kelvin_timeout    = (int) $validated['kelvin_timeout'];
                $ucsSettings->kelvin_token_ttl  = (int) $validated['kelvin_token_ttl'];
                $ucsSettings->sync_enabled      = $request->has('sync_enabled');
                $ucsSettings->sync_cron         = $validated['sync_cron'];
                $ucsSettings->on_login_fallback = $request->has('on_login_fallback');
                $ucsSettings->on_login_timeout  = (int) $validated['on_login_timeout'];
                $ucsSettings->purge_after_days  = (int) $validated['purge_after_days'];

                // Credentials nur überschreiben, wenn tatsächlich eingegeben
                if ($request->filled('kelvin_username')) {
                    $ucsSettings->kelvin_username = $validated['kelvin_username'];
                }
                if ($request->filled('kelvin_password')) {
                    $ucsSettings->kelvin_password = $validated['kelvin_password'];
                }

                $ucsSettings->save();
                break;
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Einstellungen gespeichert',
        ]);
    }

    /**
     * Verbindungstest zur Kelvin API.
     */
    public function ucsTestConnection(KelvinClient $client): RedirectResponse
    {
        try {
            $schools = $client->ping();

            Log::debug("Kelvin-Verbindungstest erfolgreich.", ['schools' => $schools]);

            $schoolName = $schools['display_name'] ?? $schools['name'] ?? null;

            return redirect()->back()->with([
                'type'    => 'success',
                'Meldung' => $schoolName
                    ? "Verbindung OK – Schule „{$schoolName}\" gefunden."
                    : 'Verbindung OK.',
            ]);
        } catch (\Throwable $e) {

            Log::error("Verbindungsfehler bei Kelvin-Verbindungstest: " . $e->getMessage(), ['exception' => $e]);

            return redirect()->back()->with([
                'type'    => 'danger',
                'Meldung' => 'Verbindungsfehler: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Manuellen UCS-Sync in die Queue stellen.
     */
    public function ucsRunSync(): RedirectResponse
    {

        SyncUcsSchoolJob::dispatch();

        Log::info("UCS-Sync manuell gestartet.");

        return redirect()->back()->with([
            'type'    => 'success',
            'Meldung' => 'Sync wurde in die Warteschlange gestellt',
        ]);
    }

    /**
     * Regenerate Stundenplan API Key
     */
    public function regenerateStundenplanApiKey(Request $request): RedirectResponse
    {
        $stundenplanSetting = new StundenplanSetting;
        $stundenplanSetting->import_api_key = \Illuminate\Support\Str::random(64);
        $stundenplanSetting->save();

        Log::info("Stundenplan API Key erneuert.",[
            'user' => auth()->user()->name,
        ]);

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Neuer API-Key erfolgreich generiert',
        ]);
    }

    /**
     * @return View
     */
    public function module()
    {
        $module = Module::available()->orderBy('sort_order')->orderBy('id')->get();

        return view('settings.module', [
            'module' => $module,
        ]);
    }

    /**
     * Reihenfolge der Module speichern (AJAX)
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function reorder(Request $request)
    {
        $request->validate([
            'order'   => 'required|array',
            'order.*' => 'integer|exists:settings_modules,id',
        ]);

        foreach ($request->order as $position => $id) {
            Module::available()->where('id', $id)->update(['sort_order' => $position + 1]);
        }

        Cache::forget('modules');

        return response()->json(['success' => true]);
    }

    /**
     * @return RedirectResponse
     */
    /**
     * Kernmodule, die nicht deaktiviert werden dürfen.
     * Das Settings-Modul würde sonst seinen eigenen Sidebar-Link entfernen.
     */
    private const PROTECTED_MODULES = ['Settings'];

    public function change_status(string $modulname)
    {
        $modul = Module::available()->where('setting', $modulname)->first();

        if (! $modul) {
            return redirect()->back()->with([
                'type'    => 'danger',
                'Meldung' => 'Modul nicht gefunden.',
            ]);
        }

        // Kernmodule dürfen nicht deaktiviert werden
        if (in_array($modul->setting, self::PROTECTED_MODULES, true) && $modul->options['active'] == 1) {
            return redirect()->back()->with([
                'type'    => 'warning',
                'Meldung' => 'Das Modul "' . $modul->setting . '" kann nicht deaktiviert werden, da es für den Zugriff auf die Einstellungen benötigt wird.',
            ]);
        }

        $options = $modul->options;
        if ($modul->options['active'] == 1) {
            $options['active'] = '0';
        } else {
            $options['active'] = '1';
        }
        $modul->options = $options;
        $modul->save();

        Log::debug("Modul '{$modulname}' Status geändert.", [
            'modul' => $modulname,
            'active' => $options['active'],
            'user' => auth()->user()->name,
        ]);

        Cache::forget('modules');

        return redirect()->back()->with([
            'type'    => 'success',
            'Meldung' => 'Status geändert',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function change_nav(string $modulname)
    {
        $modul = Module::available()->where('setting', $modulname)->first();
        if (! $modul) {
            return redirect()->back()->with([
                'type'    => 'danger',
                'Meldung' => 'Modul nicht gefunden.',
            ]);
        }
        $options = $modul->options;
        if (array_key_exists('nav', $modul->options)) {
            if (array_key_exists('bottom-nav', $options['nav']) and $options['nav']['bottom-nav'] == 'true') {
                $options['nav']['bottom-nav'] = 'false';
            } else {
                $options['nav']['bottom-nav'] = 'true';
            }
            $modul->options = $options;
            $modul->save();
            Cache::forget('modules');

            return redirect()->back()->with([
                'type' => 'success',
                'Meldung' => 'Status geändert',
            ]);
        }

        return redirect()->back()->with([
            'type' => 'danger',
            'Meldung' => 'Fehlgeschlagen',
        ]);
    }

    /**
     * Ferien des laufenden und des nächsten Jahres neu laden (Reiter „Care“).
     */
    public function refreshHolidays(): RedirectResponse
    {
        $service = app(HolidayService::class);
        $year = now()->year;
        $count = $service->refresh($year) + $service->refresh($year + 1);

        return redirect()->to(url('settings#care'))->with($count > 0
            ? ['type' => 'success', 'Meldung' => "Ferien neu geladen ({$count} Zeiträume)."]
            : ['type' => 'danger', 'Meldung' => 'Die Ferien konnten nicht geladen werden. Die Ferien-Dienste sind nicht erreichbar – bitte später erneut versuchen.']);
    }
}
