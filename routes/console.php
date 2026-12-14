<?php

use App\Model\Module;
use App\Settings\NotifySetting;
use App\Settings\ReminderSetting;
use App\Settings\UcsSetting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('db:create-password-resets', function () {
    if (!Schema::hasTable('password_resets')) {
        Schema::create('password_resets', function (Blueprint $table) {
            $table->string('email')->index();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        $this->info('Tabelle "password_resets" wurde erfolgreich erstellt.');
    } else {
        $this->info('Tabelle "password_resets" existiert bereits.');
    }
})->purpose('Create password_resets table if it does not exist');

// Only load settings and modules if tables exist (not during migrations)
try {
    if (Schema::hasTable('settings') && Schema::hasTable('settings_modules')) {
        $notifySetting = new NotifySetting;

        // Kinder einchecken
        $careModule = Module::where('setting', 'Anwesenheitsliste')->first();
        if ($careModule && $careModule->options['active'] == 1) {
            $careSetting = new \App\Settings\CareSetting;
            // Zeitpunkte für Schulzeit und Ferien werden getrennt über die Settings gesteuert;
            // die Entscheidung, ob und wann der Check-In tatsächlich ausgeführt wird, trifft dailyCheckIn() selbst.
            Schedule::call('App\Http\Controllers\Anwesenheit\CareController@dailyCheckIn')->weekdays()->at($careSetting->auto_checkin_time_schulzeit);
            if ($careSetting->auto_checkin_time_ferien !== $careSetting->auto_checkin_time_schulzeit) {
                Schedule::call('App\Http\Controllers\Anwesenheit\CareController@dailyCheckIn')->weekdays()->at($careSetting->auto_checkin_time_ferien);
            }
        }

        Schedule::call('App\Http\Controllers\NotificationController@clean_up')->dailyAt('00:00');
        Schedule::call('App\Http\Controllers\CleanupController@clean_up')->daily()->at('01:00');

        Schedule::call('App\Http\Controllers\NachrichtenController@emailDaily')->dailyAt($notifySetting->hour_send_information_mail.':00');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':00');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':05');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':10');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':15');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':20');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':50');
        Schedule::call('App\Http\Controllers\NachrichtenController@email')->weeklyOn($notifySetting->weekday_send_information_mail, $notifySetting->hour_send_information_mail.':55');

        $messengerModule = Module::where('setting', 'Krankmeldung')->first();
        if ($messengerModule && ($messengerModule->options['active'] ?? false)) {
            Schedule::call('App\Http\Controllers\KrankmeldungenController@dailyReport')->weekdays()->at($notifySetting->krankmeldungen_report_hour . ':' . $notifySetting->krankmeldungen_report_minute);
        }
        Schedule::call('App\Http\Controllers\SchickzeitenController@sendReminder')->weeklyOn($notifySetting->schickzeiten_report_weekday, $notifySetting->schickzeiten_report_hour.':00');

        Schedule::call('App\Http\Controllers\GroupsController@deletePrivateGroups')->yearlyOn(7, 31, '00:00');

        Schedule::call('App\Http\Controllers\SchickzeitenController@copyWeeklySchickzeitenToNextWeek')->weeklyOn(6, '00:00');


        // Unified Reminder Pipeline: Rückmeldungen + ReadReceipts + Anwesenheitsabfragen
        try {
            $reminderSetting = new ReminderSetting;
            Schedule::job(new \App\Jobs\ProcessRemindersJob)->dailyAt($reminderSetting->send_time);
        } catch (\Exception $e) {

        }

        // Reinigung: Erinnerung vor dem eigenen Reinigungseinsatz (Vorschlag 4 des Konzepts)
        try {
            $reinigungSetting = new \App\Settings\ReinigungSetting;
            if ($reinigungSetting->reminder_enabled) {
                Schedule::job(new \App\Jobs\ProcessReinigungRemindersJob)->dailyAt($reinigungSetting->reminder_time);
            }
        } catch (\Exception $e) {

        }

        // Elternabfragen: geplante Starts, Erinnerungen, Export- und Löschfristen
        Schedule::command('elternabfragen:process')->everyFifteenMinutes()->withoutOverlapping();
        // Erklärungsquittungen: Bestand nach dem Update einmalig nacherfassen (nur solange
        // Erklärungen ohne Quittung existieren – günstige EXISTS-Prüfung) und Kette wöchentlich prüfen
        Schedule::command('elternabfragen:quittungen-nacherfassen --limit=500')->hourlyAt(40)->withoutOverlapping(120)
            ->when(fn () => app(\App\Services\Elternabfragen\ReceiptBackfill::class)->hasPending());
        Schedule::command('elternabfragen:verify --all')->weeklyOn(0, '04:40')->withoutOverlapping()
            ->when(fn () => Schema::hasTable('inquiry_receipts'));

        // Elternrat Event Erinnerungen - stündlich prüfen
        Schedule::call('App\Http\Controllers\ElternratEventController@sendReminders')->hourly();

        // Alte Logs automatisch löschen (alle 7 Tage, Logs älter als 90 Tage)
        // Freigabeliste der ElternInfo-App vom Herausgeber holen (nur mit APP_SERVER_LIST_URL)
        Schedule::command('app:server-list')->dailyAt('04:17')->withoutOverlapping();

        Schedule::command('logs:cleanup --days=90')->weeklyOn(1, '02:00');

        // Alte CheckIns automatisch löschen (täglich, CheckIns älter als 3 Monate)
        Schedule::command('checkins:cleanup --months=3')->dailyAt('03:00');

        // An-/Abmeldeverlauf nach eingestellter Aufbewahrungsfrist löschen (Standard 6 Monate)
        Schedule::command('attendance:cleanup')->dailyAt('03:05');

        // Alte Schickzeiten mit spezifischem Datum löschen (täglich, älter als 2 Wochen)
        Schedule::command('schickzeiten:cleanup --weeks=2')->dailyAt('03:30');

        // Schickzeiten von Kindern löschen, die nicht mehr im Care-Modul sind
        Schedule::command('schickzeiten:cleanup-non-care')->dailyAt('03:35');

        // Alte Child Notices automatisch löschen (täglich, Child Notices älter als 3 Monate)
        Schedule::command('child-notices:cleanup --months=3')->dailyAt('03:45');

        // Audit-Trail (IP/User-Agent) auf 12 Monate begrenzen
        Schedule::command('audits:cleanup --days=365')->weeklyOn(1, '02:30');
        // Reminder-Logs auf 12 Monate begrenzen
        Schedule::command('reminder-logs:cleanup --days=365')->dailyAt('02:45');
        // Such-Protokolle auf 90 Tage begrenzen
        Schedule::command('search-logs:cleanup --days=90')->weeklyOn(1, '02:35');
        // Sicherheitsprotokoll: Aufbewahrung begrenzen, IP/User-Agent früh kürzen
        Schedule::command('security-log:cleanup')->dailyAt('02:40');
        // Lesebestätigungen auf 12 Monate / verwaiste entfernen
        Schedule::command('read-receipts:cleanup --days=365')->dailyAt('02:50');
        // Abgelaufene Sanctum-Tokens entfernen
        Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('02:55');
        // Krankmeldungen-Cleanup (täglich + zusätzlich harter Run am 1. 8.)
        Schedule::command('krankmeldungen:cleanup')->dailyAt('01:15');
        Schedule::command('krankmeldungen:cleanup')->yearlyOn(8, 1, '03:00');
        // Messenger: Schuljahresend-Löschung am 1. 8.
        Schedule::command('messenger:cleanup-school-year')->yearlyOn(8, 1, '02:15');
        // Pflichtstunden: Jahresabschluss zum Start des neuen Zeitraums
        Schedule::command('pflichtstunden:jahresabschluss')->yearlyOn(8, 1, '04:15');
        // User-Cleanup: Force-Delete soft-gelöschter User nach 400 Tagen
        Schedule::command('users:cleanup --purge-days=400')->dailyAt('04:00');
        // Monatlicher Inaktivitätsbericht an Administratoren
        Schedule::command('users:cleanup --report')->monthlyOn(1, '09:00');
        // Schülerkonten: ausgeschiedene Kinder sperren, Löschfrist, UCS-Anlage
        Schedule::command('schuelerkonten:pflege')->dailyAt('04:10');

        // ── UCS@school-Scheduler ─────────────────────────────────────────────
        // Läuft vollständig über den Scheduler (kein Queue-Worker / Supervisor nötig).
        // Funktioniert damit auch auf Shared-Hosting, das nur einen Cron-Job erlaubt.
        try {
            $ucsSetting = app(UcsSetting::class);

            // Bulk-Sync: Cron aus UcsSetting, Fallback 02:30 Uhr
            // Wird als Artisan-Command synchron ausgeführt – kein Queue-Worker erforderlich.
            Schedule::command('sync:ucs-parents')
                ->cron($ucsSetting->sync_cron ?: '30 2 * * *')
                ->when(fn () => $ucsSetting->enabled && $ucsSetting->sync_enabled)
                ->onOneServer()
                ->withoutOverlapping();

            // Hard-Purge verwaister Klassen-Gruppen: sonntags 03:00 Uhr
            Schedule::command('ucs:purge-stale-classes')
                ->weeklyOn(0, '03:00')
                ->when(fn () => $ucsSetting->enabled)
                ->onOneServer();
        } catch (\Exception $e) {
            // Silently ignore – UCS-Settings noch nicht migriert
        }

        $messengerModule = Module::where('setting', 'Eltern-Nachrichten')->first();
        if ($messengerModule && ($messengerModule->options['active'] ?? false)) {
            // Alte Nachrichten bereinigen (täglich 02:00)
            Schedule::job(new \App\Jobs\CleanupOldMessagesJob)->dailyAt('02:00');
            // Wöchentlicher Report ungelöster Meldungen (montags 09:00)
            Schedule::job(new \App\Jobs\SendUnresolvedReportsDigest)->weeklyOn(1, '09:00');
        }
    }
} catch (\Exception $e) {
    // Silently catch exceptions during migration/setup
}

// Online-Updater: über die Oberfläche angeforderte Updates ausführen (auch im
// Wartungsmodus, damit ein fehlgeschlagenes Update erneut gestartet werden kann)
if (config('updater.enabled')) {
    Schedule::command('updater:run --if-requested')
        ->everyMinute()
        ->when(fn () => app(\App\Services\Updater\UpdateService::class)->isRequested())
        ->evenInMaintenanceMode()
        ->withoutOverlapping(60)
        ->runInBackground();

    if (config('updater.check_cron')) {
        Schedule::command('updater:check')->cron(config('updater.check_cron'));
    }
}

// Demo-Server (H-5): nachts alle Demo-Daten neu anlegen, damit Store-Prüfer funktionierende
// Demo-Konten vorfinden. Nur mit DEMO_NIGHTLY_RESET=true und gesetzten Admin-Zugangsdaten –
// auf Schulservern ist das aus (Standard) und es passiert nichts.
if (config('demo.nightly_reset') && config('demo.admin_email') && config('demo.admin_password')) {
    Schedule::command('demo:setup', [
        '--force' => true,
        '--existing' => 'neu',
        '--admin-name' => config('demo.admin_name'),
        '--admin-email' => config('demo.admin_email'),
        '--admin-password' => config('demo.admin_password'),
    ])
        ->dailyAt(config('demo.reset_at'))
        ->withoutOverlapping(120);
}

// Wenn die Queue nicht über Supervisor läuft, dann wird sie hier gestartet
// Default ist die Queue über Supervisor zu starten
if (config('queue.use_cronjob')) {
    Schedule::command('queue:work --stop-when-empty --memory='.(int) config('queue.cronjob_memory'))
        ->withoutOverlapping();
}
