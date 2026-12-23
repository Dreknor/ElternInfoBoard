<?php

use App\Http\Controllers\Auth\UcsLoginController;
use App\Http\Controllers\ActiveDiseaseController;
use App\Http\Controllers\Anwesenheit\ChildNoticeController;
use App\Http\Controllers\Arbeitsgemeinschaften\ArbeitsgemeinschaftController;
use App\Http\Controllers\Arbeitsgemeinschaften\GTAController;
use App\Http\Controllers\Auth\ExpiredPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\BenutzerController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\ChildController;
use App\Http\Controllers\DatenschutzController;
use App\Http\Controllers\DiseaseController;
use App\Http\Controllers\ElternratController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\GroupsController;
use App\Http\Controllers\ICalController;
use App\Http\Controllers\FamilyWeeklyController;
use App\Http\Controllers\MessengerAdminController;
use App\Http\Controllers\MessengerController;
use App\Http\Controllers\ModerationController;
use App\Http\Controllers\PostReportController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\KrankmeldungenController;
use App\Http\Controllers\KrankmeldungExpressController;
use App\Http\Controllers\ListenController;
use App\Http\Controllers\ListenEintragungenController;
use App\Http\Controllers\ListenTerminController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\LosungController;
use App\Http\Controllers\NachrichtenController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PollController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\ReactionController;
use App\Http\Controllers\ReadReceiptsController;
use App\Http\Controllers\ReinigungController;
use App\Http\Controllers\ReinigungsTaskController;
use App\Http\Controllers\RolesController;
use App\Http\Controllers\RueckmeldungenController;
use App\Http\Controllers\SchickzeitenController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UcsLinkCandidateController;
use App\Http\Controllers\SiteBlockController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\TerminController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserRueckmeldungenController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\UpdaterController;
use App\Http\Controllers\VertretungsplanController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('login/keycloak', [LoginController::class, 'redirectToKeycloak'])->name('login.keycloak');
Route::get('login/keycloak/callback', [LoginController::class, 'handleKeycloakCallback']);

// ── UCS@school OIDC-Login (Paket 06) ─────────────────────────────────────────
Route::get('/auth/ucs/redirect', [UcsLoginController::class, 'redirect'])
     ->name('auth.ucs.redirect');
Route::get('/auth/ucs/callback', [UcsLoginController::class, 'callback'])
     ->middleware('throttle:ucs-jit')
     ->name('auth.ucs.callback');
Route::get('/auth/ucs/pending', [UcsLoginController::class, 'pending'])
     ->name('auth.ucs.pending');
Route::post('/auth/ucs/logout', [UcsLoginController::class, 'logout'])
     ->middleware('auth')
     ->name('auth.ucs.logout');

Auth::routes(['register' => false]);

// POST-Login mit Rate-Limit (schützt vor Brute-Force und Magic-Link-Spam). Muss NACH Auth::routes()
// stehen, sonst überschreibt dessen ungedrosselte POST-login-Route diese. Name bleibt am GET-Formular.
Route::post('login', [LoginController::class, 'login'])->middleware('throttle:login');

// Eltern-App: Anmelde-Link aus der E-Mail öffnet die App (einmaliger Code, 15 min gültig).
Route::get('app/anmelden/{code}', function (string $code) {
    abort_unless(preg_match('/^[A-Za-z0-9]{48}$/', $code), 404);

    return view('app.open', [
        'appUrl' => config('services.app.scheme').'://auth?'.http_build_query(['code' => $code, 'type' => 'magic']),
    ]);
})->middleware('throttle:30,1')->name('app.login.open');
// Eltern-App: öffentliche Datenschutzerklärung (Pflicht-URL für Play Store / App Store)
Route::get('app/datenschutz', fn () => view('app.datenschutz', [
    'stand' => '15.10.2026',
    'publisher' => str_replace('\n', "\n", (string) config('services.app.privacy_publisher')),
    'contact' => str_replace('\n', "\n", (string) config('services.app.privacy_contact')),
]))->name('app.privacy');
// Eltern-App: öffentliche Hilfe- und Kontaktseite (Support-URL für Play Store / App Store)
Route::get('app/support', fn () => view('app.support', [
    'publisher' => str_replace('\n', "\n", (string) config('services.app.privacy_publisher')),
    'contact' => str_replace('\n', "\n", (string) config('services.app.privacy_contact')),
]))->name('app.support');
// E-Mail-Zusammenfassung abbestellen (Link/List-Unsubscribe in der Mail, ohne Anmeldung, signierte URL).
// POST ist von der CSRF-Prüfung ausgenommen (bootstrap/app.php), damit One-Click der Mailprogramme funktioniert.
Route::middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('mail/abbestellen/{user}', [\App\Http\Controllers\MailUnsubscribeController::class, 'show'])->name('mail.unsubscribe');
    Route::post('mail/abbestellen/{user}', [\App\Http\Controllers\MailUnsubscribeController::class, 'unsubscribe']);
});
Route::get('image/{media_id}', [ImageController::class, 'getImage']);
Route::get('{uuid}/ical', [ICalController::class, 'createICal'])->middleware('throttle:30,1');
Route::get('ical/publicEvents', [ICalController::class, 'publicICal']);
// Öffentliche Termine als HTML-Seite (muss vor Route::resource('termine') stehen)
Route::get('termine/oeffentlich', [ICalController::class, 'publicHtml'])->middleware('throttle:60,1')->name('termine.public');

// API-Dokumentation nur für Admins zugänglich (enthält alle Endpunkte, Auth-Details etc.)
Route::middleware(['auth', 'permission:edit settings'])->group(function () {
    Route::get('docs', function () {
        return response()->file(public_path('docs/index.html'));
    })->name('docs.index');
    Route::get('docs/{any}', function (string $any) {
        $base = realpath(public_path('docs'));
        $path = realpath(public_path('docs/'.$any));
        // realpath löst „../“ auf – nur Dateien unterhalb von public/docs ausliefern
        if ($base && $path && str_starts_with($path, $base.DIRECTORY_SEPARATOR) && is_file($path)) {
            return response()->file($path);
        }
        abort(404);
    })->where('any', '.*');
});

// Apple Touch Icon
Route::get('apple-touch-icon-precomposed.png', function () {
    return response()->file(public_path('img/'.config('app.logo_small')));
});
Route::get('apple-touch-icon.png', function () {
    return response()->file(public_path('img/'.config('app.logo_small')));
});

// Hinweis: GET-Routen, die Daten ändern, tragen die Middleware „same_origin“ (CSRF-Schutz, siehe RequireSameOrigin).
Route::middleware('auth')->group(function () {

    Route::get('password/expired', [ExpiredPasswordController::class, 'expired'])
        ->name('password.expired');
    Route::post('password/post_expired', [ExpiredPasswordController::class, 'postExpired'])
        ->name('password.post_expired');

    // Hilfe & Anleitungen
    Route::get('hilfe', [HelpController::class, 'index'])->name('help.index');
    Route::get('hilfe/{slug}', [HelpController::class, 'show'])->name('help.show');

    Route::middleware(['password_expired'])->group(function () {
        // Eigenständige Chat-Seite für das instanzspezifische Snippet (u. a. für die App)
        Route::get('chat', [\App\Http\Controllers\ChatController::class, 'show'])->name('chat');
        // Kurzlebiges, nur lesendes MCP-Token für den Chatbot des angemeldeten Nutzers (nur mit MCP_ENABLED)
        Route::post('chat/mcp-token', [\App\Http\Controllers\ChatController::class, 'mcpToken'])
            ->middleware('throttle:10,1')->name('chat.mcp-token');
        // Sprach-Chat (ElevenLabs): signierte URL + MCP-Token (nur mit MCP_ENABLED und ElevenLabs-Konfiguration)
        Route::post('chat/voice-session', [\App\Http\Controllers\ChatController::class, 'voiceSession'])
            ->middleware('throttle:10,1')->name('chat.voice-session');

        Route::get('settings/scan', [FileController::class, 'showScan'])->middleware('can:scan files');
        Route::delete('settings/removeFiles', [FileController::class, 'removeOldFiles'])->middleware('can:scan files');
        Route::delete('settings/removeUnusedFiles', [FileController::class, 'deleteUnusedFiles'])->middleware('can:scan files');
        Route::delete('settings/file/{file}/destroy', [FileController::class, 'destroy'])->middleware('can:scan files');
        Route::delete('settings/post/{post}/destroy', [NachrichtenController::class, 'deleteTrashed'])->middleware('can:scan files');

        // Online-Updater
        Route::middleware('permission:manage updates')->prefix('settings/updater')->name('updater.')->group(function () {
            Route::get('/', [UpdaterController::class, 'index'])->name('index');
            Route::get('status', [UpdaterController::class, 'status'])->name('status');
            Route::post('check', [UpdaterController::class, 'check'])->name('check');
            Route::post('start', [UpdaterController::class, 'start'])->name('start');
            Route::post('cancel', [UpdaterController::class, 'cancel'])->name('cancel');
            Route::post('up', [UpdaterController::class, 'up'])->name('up');
        });

        // Routen für die Verwaltung der Rückmeldungen
        // Berechtigung wird im Controller geprüft (manage, Autor oder view rueckmeldungen)
        Route::get('rueckmeldungen/{rueckmeldung}/show', [RueckmeldungenController::class, 'show']);
        Route::get('rueckmeldungen/{rueckmeldung}/download/{user_id}', [RueckmeldungenController::class, 'download']);
        Route::get('rueckmeldungen/{rueckmeldung}/download', [RueckmeldungenController::class, 'downloadAll']);

        Route::middleware('permission:manage rueckmeldungen')->group(function () {
            Route::get('rueckmeldungen', [RueckmeldungenController::class, 'index']);
        });

        // Vertretungsplan
        Route::get('vertretungsplan', [VertretungsplanController::class, 'index'])->middleware('can:view vertretungsplan');

        // Stundenplan
        Route::get('stundenplan', [\App\Http\Controllers\StundenplanController::class, 'index'])->middleware('can:view stundenplan')->name('stundenplan.index');
        Route::get('stundenplan/klassen/{class}', [\App\Http\Controllers\StundenplanController::class, 'klassenAnsicht'])->middleware('can:view stundenplan')->name('stundenplan.klassen');
        Route::get('stundenplan/lehrer/{teacher}', [\App\Http\Controllers\StundenplanController::class, 'lehrerAnsicht'])->middleware('can:view stundenplan teacher')->name('stundenplan.lehrer');
        Route::get('stundenplan/import', [\App\Http\Controllers\StundenplanController::class, 'showImport'])->middleware('permission:edit settings')->name('stundenplan.import');
        Route::post('stundenplan/import', [\App\Http\Controllers\StundenplanController::class, 'processImport'])->middleware('permission:edit settings')->name('stundenplan.import.process');
        Route::get('stundenplan/import/status', [\App\Http\Controllers\API\StundenplanImportController::class, 'status'])->middleware('permission:edit settings')->name('stundenplan.import.status');


        Route::middleware('permission:edit Pflichtstunden')->group(function () {
            Route::get('verwaltung/pflichtstunden/export', [\App\Http\Controllers\PflichtstundeController::class, 'export'])->name('pflichtstunden.export');
            Route::get('verwaltung/pflichtstunden/report', [\App\Http\Controllers\PflichtstundeController::class, 'reportPdf'])->name('pflichtstunden.report');
            Route::get('verwaltung/pflichtstunden/report-pdf', [\App\Http\Controllers\PflichtstundeController::class, 'reportPdf'])->name('pflichtstunden.report.pdf');
            Route::post('verwaltung/pflichtstunden/store', [\App\Http\Controllers\PflichtstundeController::class, 'store'])->name('pflichtstunden.verwaltung.store');
            Route::put('verwaltung/pflichtstunden/familienregel', [\App\Http\Controllers\PflichtstundeController::class, 'updateFamilyRule'])->name('pflichtstunden.family-rule.update');
            Route::put('verwaltung/pflichtstunden/familienregel-bulk', [\App\Http\Controllers\PflichtstundeController::class, 'bulkUpdateFamilyRule'])->name('pflichtstunden.family-rule.bulk');

            Route::get('verwaltung/pflichtstunden', [\App\Http\Controllers\PflichtstundeController::class, 'verwaltungIndex'])->name('pflichtstunden.indexVerwaltung');
            Route::put('pflichtstunden/approve-multiple', [\App\Http\Controllers\PflichtstundeController::class, 'approveMultiple'])->name('pflichtstunden.approveMultiple');
            Route::put('pflichtstunden/{pflichtstunde}/approve', [\App\Http\Controllers\PflichtstundeController::class, 'approve'])->name('pflichtstunden.approve');
            Route::put('pflichtstunden/{pflichtstunde}/reject', [\App\Http\Controllers\PflichtstundeController::class, 'reject'])->name('pflichtstunden.reject');
        });
        Route::get('pflichtstunden', [\App\Http\Controllers\PflichtstundeController::class, 'index'])->middleware('can:view Pflichtstunden')->name('pflichtstunden.index');
        Route::post('pflichtstunden', [\App\Http\Controllers\PflichtstundeController::class, 'store'])->middleware('can:view Pflichtstunden')->name('pflichtstunden.store');

        Route::put('pflichtstunden/{pflichtstunde}', [\App\Http\Controllers\PflichtstundeController::class, 'update'])->middleware('can:view Pflichtstunden')->name('pflichtstunden.update');
        Route::delete('pflichtstunden/{pflichtstunde}', [\App\Http\Controllers\PflichtstundeController::class, 'destroy'])->middleware('can:view Pflichtstunden')->name('pflichtstunden.destroy');

        // Datenschutz
        Route::get('datenschutz', [DatenschutzController::class, 'show']);
        Route::get('datenschutz/export/json', [DatenschutzController::class, 'exportJson'])->name('datenschutz.export.json');
        Route::get('datenschutz/export/pdf', [DatenschutzController::class, 'exportPdf'])->name('datenschutz.export.pdf');

        // Kinderverwaltung
        Route::get('care/children', [\App\Http\Controllers\ChildController::class, 'index'])->name('child.index');
        Route::post('child', [\App\Http\Controllers\ChildController::class, 'store'])->name('child.store');
        Route::get('child/{child}/edit', [\App\Http\Controllers\ChildController::class, 'edit'])->name('child.edit');
        Route::put('child/{child}', [\App\Http\Controllers\ChildController::class, 'update'])->name('child.update');
        Route::put('child/{child}/guardian/{guardian}/phone', [\App\Http\Controllers\ChildController::class, 'updateGuardianPhone'])->name('child.guardian.phone');
        Route::get('child/create', [\App\Http\Controllers\ChildController::class, 'create'])->name('child.create');
        Route::get('child/create/fromSchickzeit/{schickzeiten}', [\App\Http\Controllers\ChildController::class, 'createFromSchickzeit'])->name('child.createFromSchickzeit');
        Route::delete('child/{child}/delete', [\App\Http\Controllers\ChildController::class, 'destroy'])->name('child.destroy');
        Route::post('child/{child}/notification', [ChildController::class, 'setNotification'])->name('child.notification');

        /*
         * Abholberechtigte
         */
        Route::post('child/{child}/mandate', [ChildController::class, 'storeMandate'])->name('child.mandate.store');
        Route::delete('child/{child}/mandate/{mandate}/delete', [ChildController::class, 'destroyMandate'])->name('child.mandate.destroy');

        // make a push notification.
        Route::post('/notification/read', [NotificationController::class, 'read'])->name('notification.read');
        Route::get('/notification/read/all', [NotificationController::class, 'readAll'])->name('notification.readAll')->middleware('same_origin');
        Route::post('markNotificationAsRead', [NotificationController::class, 'readByType']);
        Route::post('/push', [PushController::class, 'store']);
        Route::delete('/push/{subscription}', [PushController::class, 'destroy'])->name('push.destroy');

        Route::get('/push/test', [PushController::class, 'testPush'])->name('push.test');

        // Schickzeiten
        Route::get('schickzeiten', [SchickzeitenController::class, 'index']);
        Route::delete('schickzeiten/{child}', [SchickzeitenController::class, 'deleteChild']);

        Route::delete('schickzeiten/{schickzeit}/delete', [SchickzeitenController::class, 'destroySchickzeit'])->name('schickzeiten.destroy');
        Route::post('schickzeiten/check-daily-times', [SchickzeitenController::class, 'checkDailyTimesForWeekday'])->name('schickzeiten.checkDailyTimes');

        Route::get('schickzeiten/download', [SchickzeitenController::class, 'download'])->middleware('can:download schickzeiten');
        Route::post('schickzeiten/child/create', [SchickzeitenController::class, 'createChild']);
        Route::get('schickzeiten/edit/{day}/{child}', [SchickzeitenController::class, 'edit'])->name('schickzeiten.edit');
        Route::post('schickzeiten/{child?}/{weekday?}', [SchickzeitenController::class, 'store'])->name('schickzeiten.store');
        Route::delete('schickzeiten/{day}/{child}', [SchickzeitenController::class, 'destroy']);
        Route::put('anwesenheit/{childCheckIn}/anmelden', [SchickzeitenController::class, 'anwesenheitTrue'])->name('checkIn.anmelden');
        Route::put('anwesenheit/{childCheckIn}/abmelden', [SchickzeitenController::class, 'anwesenheitFalse'])->name('checkIn.abmelden');
        Route::post('anwesenheit/bulk-update', [SchickzeitenController::class, 'bulkUpdateAttendance'])->name('attendance.bulk-update');

        // Schickzeiten Verwaltung
        Route::get('verwaltung/schickzeiten', [SchickzeitenController::class, 'indexVerwaltung'])->middleware('can:edit schickzeiten');

        // Verspätete Abholungen
        Route::post('verwaltung/late-pickups/{latePickup}/confirm', [\App\Http\Controllers\LatePickupController::class, 'confirm'])->name('latePickups.confirm');
        Route::post('verwaltung/late-pickups/{latePickup}/reject', [\App\Http\Controllers\LatePickupController::class, 'reject'])->name('latePickups.reject');

        Route::delete('verwaltung/schickzeiten/{parent}/trash/{child}', [SchickzeitenController::class, 'deleteChildVerwaltung'])->middleware('can:edit schickzeiten');
        Route::delete('verwaltung/schickzeiten/{day}/{child}/{parent}', [SchickzeitenController::class, 'destroyVerwaltung'])->middleware('can:edit schickzeiten');
        Route::post('verwaltung/schickzeiten/{parent}', [SchickzeitenController::class, 'storeVerwaltung'])->middleware('can:edit schickzeiten');
        Route::get('verwaltung/schickzeiten/edit/{day}/{child}/{parent}', [SchickzeitenController::class, 'editVerwaltung'])->middleware('can:edit schickzeiten');

        // Krankmeldung
        Route::get('krankmeldung', [KrankmeldungenController::class, 'index']);
        Route::get('krankmeldung/download', [KrankmeldungenController::class, 'download']);
        Route::post('krankmeldung', [KrankmeldungenController::class, 'store']);
        Route::post('krankmeldung/disaese/activate/{disease}', [ActiveDiseaseController::class, 'activate'])->middleware('permission:manage diseases');

        // Krankmeldung Express (Sekretariat Schnellerfassung)
        Route::middleware('permission:create krankmeldung express')->prefix('krankmeldung/express')->group(function () {
            Route::get('/', [KrankmeldungExpressController::class, 'index'])->name('krankmeldung.express');
            Route::get('/search', [KrankmeldungExpressController::class, 'search'])->name('krankmeldung.express.search');
            Route::get('/current', [KrankmeldungExpressController::class, 'currentList'])->name('krankmeldung.express.current');
            Route::post('/', [KrankmeldungExpressController::class, 'store'])->name('krankmeldung.express.store');
        });

        // Redirect old disease create route to new manage page
        Route::get('diseases/create', function () {
            return redirect()->route('diseases.index');
        })->middleware('permission:manage diseases');

        // Disease master data management (inline forms, no separate create/edit views)
        Route::get('diseases', [DiseaseController::class, 'index'])->middleware('permission:manage diseases')->name('diseases.index');
        Route::post('diseases', [DiseaseController::class, 'store'])->middleware('permission:manage diseases')->name('diseases.store');
        Route::put('diseases/{disease}', [DiseaseController::class, 'update'])->middleware('permission:manage diseases')->name('diseases.update');
        Route::delete('diseases/{disease}', [DiseaseController::class, 'destroy'])->middleware('permission:manage diseases')->name('diseases.destroy');

        // Redirect old disease edit route to new manage page
        Route::get('diseases/{disease}/edit', function () {
            return redirect()->route('diseases.index');
        })->middleware('permission:manage diseases');

        // Active Disease management
        Route::get('active-diseases/create', [ActiveDiseaseController::class, 'create'])->middleware('permission:manage diseases')->name('active-diseases.create');
        Route::post('active-diseases/create', [ActiveDiseaseController::class, 'store'])->middleware('permission:manage diseases')->name('active-diseases.store');
        Route::put('active-diseases/{disease}/active', [ActiveDiseaseController::class, 'activate'])->middleware('permission:manage diseases')->name('active-diseases.toggle');
        Route::delete('active-diseases/{disease}/delete', [ActiveDiseaseController::class, 'destroy'])->middleware('permission:manage diseases')->name('active-diseases.delete');
        Route::get('active-diseases/{disease}/extend', [ActiveDiseaseController::class, 'extend'])->middleware('permission:manage diseases')->name('active-diseases.extend')->middleware('same_origin');
        // Termine
        Route::post('termine/{termin}/ausblenden', [TerminController::class, 'hide'])->whereNumber('termin')->name('termine.hide');
        Route::delete('termine/{termin}/ausblenden', [TerminController::class, 'unhide'])->whereNumber('termin')->name('termine.unhide');
        Route::resource('termine', TerminController::class);
        Route::get('termine/create/{post}', [TerminController::class, 'createFromPost']);

        // Rückmeldungen

        Route::get('rueckmeldung/create/{post}/{type}', [RueckmeldungenController::class, 'create']);
        Route::put('rueckmeldung/{rueckmeldung}/update/date', [RueckmeldungenController::class, 'updateDate']);
        Route::put('rueckmeldung/{rueckmeldung}/update/settings', [RueckmeldungenController::class, 'updateSettings']);
        Route::put('rueckmeldung/{rueckmeldung}/beenden', [RueckmeldungenController::class, 'beenden']);
        Route::put('rueckmeldung/{rueckmeldung}/reaktivieren', [RueckmeldungenController::class, 'reaktivieren']);

        Route::get('userrueckmeldung/{rueckmeldung}/edit/{userrueckmeldung}', [RueckmeldungenController::class, 'editUserAbfrage']);
        Route::get('userrueckmeldung/{rueckmeldung}/new', [RueckmeldungenController::class, 'createUserAbfrage']);
        Route::post('userrueckmeldung/{rueckmeldung}/save', [RueckmeldungenController::class, 'storeNewUserAbfrage']);
        Route::put('userrueckmeldung/{rueckmeldung}/update/{userrueckmeldung}', [RueckmeldungenController::class, 'updateUserAbfrage']);
        Route::delete('userrueckmeldung/{rueckmeldung}/delete/{userrueckmeldung}', [RueckmeldungenController::class, 'deleteUserAbfrage']);

        // Text userRueckmeldungen
        Route::post('/rueckmeldung/{posts_id}', [UserRueckmeldungenController::class, 'sendRueckmeldung']);
        Route::get('/userrueckmeldung/edit/{userRueckmeldungen}', [UserRueckmeldungenController::class, 'edit']);
        Route::put('/userrueckmeldung/{userRueckmeldungen}', [UserRueckmeldungenController::class, 'update']);

        // AbfrageRueckmeldung
        Route::post('/userrueckmeldung/{rueckmeldung}', [UserRueckmeldungenController::class, 'store']);
        Route::get('/rueckmeldung/{rueckmeldung}/editAbfrage', [RueckmeldungenController::class, 'editAbfrage']);
        Route::put('/rueckmeldung/{rueckmeldung}/updateAbfrage', [RueckmeldungenController::class, 'updateAbfrage']);
        Route::delete('rueckmeldungen/{post}/', [RueckmeldungenController::class, 'destroyAbfrage']);

        // TerminlisteRueckmeldung
        Route::post('/rueckmeldung/{posts_id}/create/terminliste', [RueckmeldungenController::class, 'storeTerminliste']);
        Route::put('/rueckmeldung/{post_id}/update/terminliste', [RueckmeldungenController::class, 'updateTerminliste']);

        Route::post('/rueckmeldung/{posts_id}/create', [RueckmeldungenController::class, 'store']);
        Route::post('/rueckmeldung/{posts_id}/create/abfrage', [RueckmeldungenController::class, 'storeAbfrage']);
        Route::put('/rueckmeldung/{posts_id}/create', [RueckmeldungenController::class, 'update']);
        Route::get('rueckmeldungen/{posts_id}/createImageUpload', [RueckmeldungenController::class, 'createImageRueckmeldung'])->middleware('same_origin');
        Route::get('rueckmeldungen/{posts_id}/createDiskussion', [RueckmeldungenController::class, 'createDiskussionRueckmeldung'])->middleware('same_origin');

        // Dashboard
        Route::get('/', [\App\Http\Controllers\DashboardController::class, 'index']);
        Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard');

        // show posts
        Route::get('/home', [NachrichtenController::class, 'index']);
        Route::get('/nachrichten', [NachrichtenController::class, 'index'])->name('nachrichten.index');
        Route::get('/archiv', [NachrichtenController::class, 'postsArchiv']);
        Route::get('/archiv/{month}', [NachrichtenController::class, 'postsArchiv'])->where('month', '^\d{4}-\d{2}$');
        Route::get('/external', [NachrichtenController::class, 'postsExternal']);
        Route::get('post/{post}', [NachrichtenController::class, 'findPost'])->name('post.find');
        Route::get('post/{post}/pdf', [NachrichtenController::class, 'downloadPdf'])->name('post.pdf');
        Route::post('post/readReceipt', [ReadReceiptsController::class, 'store'])->name('nachrichten.read_receipt');
        Route::post('post/{post}/readReceipt/{user}', [ReadReceiptsController::class, 'confirmForUser'])
            ->middleware('permission:manage rueckmeldungen')
            ->name('nachrichten.read_receipt.confirm_for_user');
        // Route::get('pdf/{archiv?}', [NachrichtenController::class, 'pdf']);

        Route::get('posts/{post}/react/{reaction}', [ReactionController::class, 'react'])->middleware('same_origin');

        // Beitrag melden (alle authentifizierten Nutzer)
        Route::post('post/{post}/report', [PostReportController::class, 'store'])->name('post.report');

        // Moderation: gemeldete Beiträge und Messenger-Nachrichten an einer Stelle
        Route::get('verwaltung/moderation', [ModerationController::class, 'index'])
            ->middleware('permission:edit settings|moderate messages')
            ->name('moderation.index');

        // Admin: Gemeldete Beiträge verwalten
        Route::middleware('permission:edit settings')->prefix('verwaltung/beitragsmeldungen')->group(function () {
            Route::get('/', fn () => redirect()->route('moderation.index', ['tab' => ModerationController::TAB_POSTS]))->name('post-reports.index');
            Route::post('/{report}/resolve', [PostReportController::class, 'resolve'])->name('post-reports.resolve');
            Route::delete('/{report}/destroy-post', [PostReportController::class, 'destroyPost'])->name('post-reports.destroy-post');
        });

        // Admin: Gemeldete Kommentare verwalten (gemeldet wird über die App-API)
        Route::middleware('permission:edit settings')->prefix('verwaltung/kommentarmeldungen')->group(function () {
            Route::post('/{report}/resolve', [\App\Http\Controllers\CommentReportController::class, 'resolve'])->name('comment-reports.resolve');
            Route::delete('/{report}/destroy-comment', [\App\Http\Controllers\CommentReportController::class, 'destroyComment'])->name('comment-reports.destroy-comment');
        });

        // Umfragen
        Route::middleware('permission:create polls')->group(function () {
            Route::post('poll/{post}/create', [PollController::class, 'store']);
            Route::put('poll/{poll}/update', [PollController::class, 'update']);
        });
        Route::post('poll/{post}/vote', [PollController::class, 'vote']);

        // KioskAnsicht
        // Route::get('kiosk/{bereich?}', [NachrichtenController::class, 'kioskView']);
        // Route::get('kiosk/{bereich?}', [KioskController::class, 'kioskView']);

        // Listen
        Route::get('listen', [ListenController::class, 'index']);
        Route::post('listen', [ListenController::class, 'store']);
        Route::get('listen/create', [ListenController::class, 'create']);
        Route::match(['get', 'post'], 'listen/search', [ListenController::class, 'search'])->name('listen.search');
        Route::get('listen/{terminListe}', [ListenController::class, 'show']);
        Route::get('listen/{terminListe}/edit', [ListenController::class, 'edit']);
        Route::put('listen/{terminListe}', [ListenController::class, 'update']);
        Route::post('listen/{liste}/activate', [ListenController::class, 'activate']);
        Route::post('listen/{liste}/copy', [ListenController::class, 'copyEintragListe'])->name('listen.copy');
        Route::get('listen/{liste}/refresh', [ListenController::class, 'refresh'])->middleware('same_origin');
        Route::get('listen/{liste}/archiv', [ListenController::class, 'archiv'])->middleware('same_origin');
        Route::post('listen/{liste}/deactivate', [ListenController::class, 'deactivate']);
        Route::get('listen/{liste}/export/', [ListenController::class, 'pdf']);
        Route::get('listen/{liste}/ical/export/', [ListenController::class, 'icalExport'])->name('listen.ical.export');
        Route::get('listen/{terminListe}/vorschau', [ListenController::class, 'preview'])->name('listen.preview');
        Route::get('listen/{terminListe}/auswahl', [ListenController::class, 'auswahl']);

        // TerminListe
        Route::post('listen/termine/{liste}/store', [ListenTerminController::class, 'store']);
        Route::put('listen/termine/{listen_termine}', [ListenTerminController::class, 'update']);
        Route::get('listen/termine/{listen_termine}/copy', [ListenTerminController::class, 'copy'])->middleware('same_origin');
        Route::delete('listen/termine/{listen_termine}', [ListenTerminController::class, 'destroy']);
        Route::delete('listen/termine/absagen/{listen_termine}', [ListenTerminController::class, 'absagen']);

        // Export
        Route::get('/listen/{id}/export-excel/termine', [ListenController::class, 'exportExcelTermine'])->name('listen.export-excel.termine');

        // EintragListe
        Route::post('listen/{liste}/eintragungen', [ListenEintragungenController::class, 'store']);
        Route::put('listen/eintragungen/{listen_eintragung}', [ListenEintragungenController::class, 'update']);
        Route::post('listen/eintragungen/{listen_eintragung}/copy', [ListenEintragungenController::class, 'copy'])->name('listen.eintragungen.copy');
        Route::delete('listen/eintragungen/{listen_eintragung}', [ListenEintragungenController::class, 'destroy']);
        Route::delete('eintragungen/absagen/{listen_eintragung}', [ListenEintragungenController::class, 'destroy']);

        // Reinigungsplan (nur bei aktivem Modul)
        Route::middleware('module:Reinigung')->group(function () {
            Route::get('reinigung', [ReinigungController::class, 'index']);

            Route::middleware('permission:edit reinigung')->group(function () {
                Route::get('reinigung/{bereich}/export', [ReinigungController::class, 'export']);
                Route::delete('reinigung/task/trash', [ReinigungsTaskController::class, 'destroy'])->name('reinigung.trash.task');
                Route::post('reinigung/task/', [ReinigungsTaskController::class, 'store']);
                Route::post('reinigung/{Bereich}', [ReinigungController::class, 'store']);
                Route::get('reinigung/create/{Bereich}/{Datum}', [ReinigungController::class, 'create']);
                Route::delete('reinigung/{Bereich}/{reinigung}/trash', [ReinigungController::class, 'destroy']);
                Route::get('reinigung/{Bereich}/auto', [ReinigungController::class, 'autoCreateStart']);
                Route::post('reinigung/{Bereich}/auto', [ReinigungController::class, 'autoCreate']);
            });
        });

        // Edit and create posts
        Route::get('/posts/create', [NachrichtenController::class, 'create']);
        Route::get('/posts/edit/{posts}', [NachrichtenController::class, 'edit']);
        Route::get('/posts/edit/{posts}/{kiosk?}', [NachrichtenController::class, 'edit']);
        Route::get('/posts/touch/{posts}', [NachrichtenController::class, 'touch'])->middleware('same_origin');
        Route::get('/posts/release/{posts}', [NachrichtenController::class, 'release'])->middleware('same_origin');
        Route::get('/posts/stick/{post}', [NachrichtenController::class, 'stickPost'])->middleware(['permission:make sticky'])->middleware('same_origin');
        Route::post('/posts/archiv/{posts}', [NachrichtenController::class, 'archiv']);
        Route::put('/posts/{posts}/{kiosk?}', [NachrichtenController::class, 'update']);
        Route::post('/posts/', [NachrichtenController::class, 'store']);
        Route::get('posts/{media}/changeCollection/{collection_name}', [ImageController::class, 'changeCollection'])->middleware(['permission:edit posts'])->middleware('same_origin');

        Route::delete('posts/{posts}', [NachrichtenController::class, 'destroy']);
        Route::delete('rueckmeldung/{rueckmeldung}', [RueckmeldungenController::class, 'destroy']);

        Route::post('rueckmeldung/{posts}/saveFile', [FileController::class, 'saveFileRueckmeldung']);

        // Comment posts
        Route::post('nachricht/{posts}/comment/create', [NachrichtenController::class, 'storeComment']);
        Route::get('rueckmeldungen/{rueckmeldungen}/commentable', [RueckmeldungenController::class, 'updateCommentable'])->middleware('same_origin');

        // user-Verwaltung
        Route::get('/einstellungen', [BenutzerController::class, 'show'])->name('einstellungen');
        Route::put('/einstellungen', [BenutzerController::class, 'update']);
        Route::post('/einstellungen/token', [BenutzerController::class, 'createToken']);
        Route::post('/einstellungen/kinder/{child}/meldung', [BenutzerController::class, 'reportGuardianLink'])->name('einstellungen.guardian.report');
        // Eltern-App per QR-Code verbinden und anmelden
        Route::post('/einstellungen/app-verbinden', [\App\Http\Controllers\User\AppConnectController::class, 'qr'])
            ->middleware('throttle:10,1')
            ->name('app.connect.qr');
        Route::delete('/einstellungen/token/{token}', [BenutzerController::class, 'deleteToken']);

        // Nutzer-Theme (Design)
        Route::put('/einstellungen/theme', [\App\Http\Controllers\User\UserThemeController::class, 'update'])
            ->name('user.theme.update');

        // Nutzer-Menüdarstellung (klassisch/kompakt)
        Route::put('/einstellungen/navigation', [\App\Http\Controllers\User\UserNavigationController::class, 'update'])
            ->name('user.navigation.update');

        // Ansicht „Neue Mitteilung“ (neu/klassisch)
        Route::put('/einstellungen/beitragsansicht', [\App\Http\Controllers\User\UserPostEditorController::class, 'update'])
            ->name('user.post-editor.update');

        // Downloads
        Route::get('/files', [FileController::class, 'index']);
        Route::post('/files', [FileController::class, 'store'])->middleware(['permission:upload files']);
        Route::get('/files/create', [FileController::class, 'create'])->middleware(['permission:upload files']);
        Route::delete('file/{file}', [FileController::class, 'delete']);

        // changelog
        Route::resource('changelog', ChangelogController::class);

        // Suche
        Route::post('search', [SearchController::class, 'search']);

        // Routen für Benutzerverwaltung

        Route::middleware('permission:edit user|import user')->group(function () {
            Route::get('email/{daily}/{id?}', [NachrichtenController::class, 'email'])->middleware('same_origin');
            /*             Route::get('email/daily', [NachrichtenController::class, 'emailDaily']);
            */

            Route::get('users/import', [ImportController::class, 'importForm'])->middleware(['permission:import user']);
            Route::post('users/import', [ImportController::class, 'import'])->middleware(['permission:import user']);
            Route::post('users/import/headers', [ImportController::class, 'previewHeaders'])->middleware(['permission:import user'])->name('users.import.headers');
            Route::post('users/import/groups', [ImportController::class, 'previewGroups'])->middleware(['permission:import user'])->name('users.import.groups');
            Route::post('users/import/schueler/bestaetigen', [ImportController::class, 'confirmSchuelerImport'])->middleware(['permission:import user'])->name('users.import.schueler.confirm');
            Route::get('users/vorlage/schueler', [ImportController::class, 'downloadSchuelerVorlage'])->middleware(['permission:import user'])->name('users.vorlage.schueler');
            Route::get('users/importVerein', [ImportController::class, 'importVereinForm'])->middleware(['permission:import user']);
            Route::post('users/importVerein', [ImportController::class, 'importVerein'])->middleware(['permission:import user']);
            Route::post('users/importVerein/bestaetigen', [ImportController::class, 'confirmVereinImport'])->middleware(['permission:import user'])->name('users.import.verein.confirm');
            Route::get('users/importVerein/auswertung/{id}', [ImportController::class, 'downloadVereinAuswertung'])->middleware(['permission:import user'])->whereUuid('id')->name('users.import.verein.auswertung');
            Route::get('users/importVerein/zugangsdaten/{id}', [ImportController::class, 'downloadVereinZugangsdaten'])->middleware(['permission:import user'])->whereUuid('id')->name('users.import.verein.zugangsdaten');

            Route::get('users/vorlage/eltern', [ImportController::class, 'downloadElternVorlage'])->middleware(['permission:import user'])->name('users.vorlage.eltern');
            Route::get('users/vorlage/aufnahme', [ImportController::class, 'downloadAufnahmeVorlage'])->middleware(['permission:import user'])->name('users.vorlage.aufnahme');
            Route::get('users/vorlage/mitarbeiter', [ImportController::class, 'downloadMitarbeiterVorlage'])->middleware(['permission:import user'])->name('users.vorlage.mitarbeiter');
            Route::get('users/vorlage/verein', [ImportController::class, 'downloadVereinVorlage'])->middleware(['permission:import user'])->name('users.vorlage.verein');

            Route::delete('users/{id}', [UserController::class, 'destroy']);
            Route::get('users/mass/delete', [UserController::class, 'showMassDelete']);
            Route::delete('users/mass/delete', [UserController::class, 'massDelete'])->name('users.massDelete');

            Route::get('users/trashed', [UserController::class, 'trashed'])->name('users.trashed');
            Route::post('users/trashed/{id}/restore', [UserController::class, 'restoreTrashed'])->name('users.trashed.restore');
            Route::delete('users/trashed/{id}', [UserController::class, 'forceDeleteTrashed'])->name('users.trashed.forceDelete');

            Route::get('users/vereinsmitglieder/non-members', [UserController::class, 'showNonVereinsmitglieder']);
            Route::post('users/vereinsmitglieder/add', [UserController::class, 'addToVereinsmitglied']);
            Route::post('users/vereinsmitglieder/sync-role', [UserController::class, 'syncVereinsmitgliederRole']);

            Route::resource('users', UserController::class);
            Route::get('users/{user}/remove/sorg2/{sorg2}', [UserController::class, 'removeVerknuepfung'])->middleware('same_origin');
            Route::post('users/{user}/resend-welcome', [UserController::class, 'resendWelcomeMail'])->name('users.resendWelcome');
            // Route::get('users/{user}/delete', [UserController::class, 'destroy']);
            // Route::get('sendErinnerung', [RueckmeldungenController::class, 'sendErinnerung']);
            // Route::get('/daily', [NachrichtenController::class, 'emailDaily']);
        });

        // Familien & Bezugspersonen (kind-zentriertes Familienmodell, nur Verwaltung – E6)
        Route::middleware('permission:manage families')->prefix('verwaltung')->group(function () {
            Route::get('familien', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'index'])->name('families.index');
            Route::post('familien', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'store'])->name('families.store');
            Route::get('familien/pruefen', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'review'])->name('families.review');
            Route::post('familien/automatik', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'rebuild'])->name('families.rebuild');
            Route::post('familien/meldungen/{report}/erledigt', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'resolveReport'])->name('families.reports.resolve');
            Route::get('familien/{family}', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'show'])->name('families.show');
            Route::put('familien/{family}', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'update'])->name('families.update');
            Route::post('familien/{family}/mitglieder', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'addMember'])->name('families.members.add');
            Route::delete('familien/{family}/mitglieder/{user}', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'removeMember'])->name('families.members.remove');
            Route::post('familien/{family}/zusammenfuehren', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'merge'])->name('families.merge');
            Route::post('familien/{family}/trennen', [\App\Http\Controllers\Verwaltung\FamilyController::class, 'split'])->name('families.split');

            Route::post('kinder/{child}/bezugspersonen', [\App\Http\Controllers\Verwaltung\GuardianController::class, 'store'])->name('guardians.store');
            Route::put('kinder/{child}/bezugspersonen/{user}', [\App\Http\Controllers\Verwaltung\GuardianController::class, 'update'])->name('guardians.update');
            Route::post('kinder/{child}/bezugspersonen/{user}/standardrechte', [\App\Http\Controllers\Verwaltung\GuardianController::class, 'applyDefaults'])->name('guardians.defaults');
            Route::post('kinder/{child}/bezugspersonen/{user}/geprueft', [\App\Http\Controllers\Verwaltung\GuardianController::class, 'review'])->name('guardians.review');
            Route::delete('kinder/{child}/bezugspersonen/{user}', [\App\Http\Controllers\Verwaltung\GuardianController::class, 'destroy'])->name('guardians.destroy');
        });

        // Gruppenverwaltung
        Route::get('/groups', [GroupsController::class, 'index']);
        Route::post('/groups', [GroupsController::class, 'store'])->middleware(['permission:view groups']);
        Route::post('groups/own', [GroupsController::class, 'storeOwnGroup'])->middleware(['permission:create own group']);
        Route::post('groups/{group}/removeUser', [GroupsController::class, 'removeUserFromOwnGroup'])->middleware(['permission:create own group']);
        Route::get('groups/{group}/add', [GroupsController::class, 'addUserToOwnGroup'])->middleware(['permission:create own group']);
        Route::post('groups/{group}/addUser', [GroupsController::class, 'storeUserToOwnGroup'])->middleware(['permission:create own group']);
        Route::delete('/groups/{group}/delete', [GroupsController::class, 'delete'])->middleware(['permission:delete groups']);
        Route::post('/groups/{group}/toggle-chat', [GroupsController::class, 'toggleChat'])->name('groups.toggle-chat')->middleware(['permission:edit groups']);
        Route::post('/groups/{group}/toggle-active', [GroupsController::class, 'toggleActive'])->name('groups.toggle-active')->middleware(['permission:edit groups']);

        // Routen zur Rechteverwaltung
        Route::middleware('permission:edit permission')->group(function () {
            Route::get('roles', [RolesController::class, 'edit']);
            Route::put('roles', [RolesController::class, 'update']);
            Route::post('roles', [RolesController::class, 'store']);
            Route::post('roles/permission', [RolesController::class, 'storePermission']);
            Route::delete('roles/{role}', [RolesController::class, 'destroy'])->whereNumber('role');
        });

        // Routen zur Rechteverwaltung
        Route::middleware('permission:edit settings')->group(function () {
            Route::get('modules', [SettingsController::class, 'module']);
            Route::post('modules/reorder', [SettingsController::class, 'reorder'])->name('modules.reorder');
            Route::get('modules/modul/bottomnav/{modul}', [SettingsController::class, 'change_nav'])->middleware('same_origin');
            Route::get('modules/modul/{modul}', [SettingsController::class, 'change_status'])->middleware('same_origin');
            Route::get('settings/losungen/import', [LosungController::class, 'importView']);
            Route::post('settings/losungen/import', [LosungController::class, 'import']);
            Route::get('settings', [SettingsController::class, 'index']);
            Route::put('settings/design', [\App\Http\Controllers\Settings\DesignSettingsController::class, 'update'])
                ->name('settings.design.update');
            Route::put('settings/custom-theme', [\App\Http\Controllers\Settings\CustomThemeController::class, 'update'])
                ->name('settings.custom-theme.update');
            Route::post('settings/custom-theme/reset', [\App\Http\Controllers\Settings\CustomThemeController::class, 'reset'])
                ->name('settings.custom-theme.reset');
            Route::controller(\App\Http\Controllers\Settings\CustomScriptController::class)
                ->prefix('settings/custom-scripts')->name('settings.custom-scripts.')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::put('app', 'updateApp')->name('app');
                    Route::get('create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('{customScript}/edit', 'edit')->name('edit');
                    Route::put('{customScript}', 'update')->name('update');
                    Route::patch('{customScript}/toggle', 'toggle')->name('toggle');
                    Route::delete('{customScript}', 'destroy')->name('destroy');
                });
            Route::post('settings/pflichtstunden/preview', [SettingsController::class, 'pflichtstundenPreview'])->name('settings.pflichtstunden.preview');
            Route::put('settings/{group}', [SettingsController::class, 'update']);
            Route::post('settings/stundenplan/regenerate-key', [SettingsController::class, 'regenerateStundenplanApiKey']);
            Route::post('settings/ucs/test', [SettingsController::class, 'ucsTestConnection'])->name('settings.ucs.test');
            Route::post('settings/holidays/refresh', [SettingsController::class, 'refreshHolidays'])->name('settings.holidays.refresh');
            Route::post('settings/ucs/sync', [SettingsController::class, 'ucsRunSync'])
                ->name('settings.ucs.sync')
                ->middleware('permission:manage ucs sync');

            // UCS Link-Kandidaten
            Route::post('settings/ucs/link-candidates/{candidate}/confirm',
                [UcsLinkCandidateController::class, 'confirm'])
                ->name('settings.ucs.link.confirm');
            Route::post('settings/ucs/link-candidates/{candidate}/reject',
                [UcsLinkCandidateController::class, 'reject'])
                ->name('settings.ucs.link.reject');

        });

        // loginAsUser: POST statt GET (CSRF-Schutz), korrekte middleware-Syntax
        Route::middleware('permission:loginAsUser')->group(function () {
            Route::post('showUser/{id}', [UserController::class, 'loginAsUser']);
        });

        // Seitenverwaltung und -anzeige
        Route::middleware(['can:view sites'])->group(function () {
            Route::resource('sites', SiteController::class);
            Route::get('sites/{site}/active', [SiteController::class, 'activate'])->name('sites.activate')->middleware('same_origin');
            Route::post('blocks', [SiteBlockController::class, 'store'])->name('blocks.store');
            Route::put('blocks/{block}', [SiteBlockController::class, 'update'])->name('blocks.text.update');
            Route::delete('blocks/{block}/delete', [SiteBlockController::class, 'destroy'])->name('blocks.delete');
            Route::delete('blocks/{block}/{media}/delete', [SiteBlockController::class, 'removeMedia'])->name('blocks.media.delete');
            Route::post('blocks/{block}/image', [SiteBlockController::class, 'storeImage'])->name('blocks.image.store');
            Route::post('blocks/{block}/files', [SiteBlockController::class, 'storeFile'])->name('blocks.files.store');
            Route::get('blocks/{block}/move/up', [SiteBlockController::class, 'blockPostionUp'])->name('blocks.move.up')->middleware('same_origin');
            Route::get('blocks/{block}/move/down', [SiteBlockController::class, 'blockPostionDown'])->name('blocks.move.down')->middleware('same_origin');
        });

        Route::get('logoutAsUser', function () {
            if (session()->has('ownID')) {
                $impersonatedId = auth()->id();
                \App\Services\Security\AuthEventSubscriber::expect('impersonation');
                Auth::loginUsingId(Crypt::decryptString(session()->get('ownID')));
                // actor = Admin (noch aus ownID), user_id = bisher übernommenes Konto
                \App\Services\Security\SecurityLog::record('impersonation.stop', $impersonatedId);
                session()->remove('ownID');
            }

            return redirect(url('/'));
        })->middleware('same_origin');
        // Elternratsbereich
        Route::middleware('permission:view elternrat')->group(function () {
            // Events/Termine (VOR resource, um Konflikte zu vermeiden)
            Route::get('elternrat/events', [\App\Http\Controllers\ElternratEventController::class, 'index'])->name('elternrat.events.index');
            Route::get('elternrat/events/create', [\App\Http\Controllers\ElternratEventController::class, 'create'])->name('elternrat.events.create');
            Route::post('elternrat/events', [\App\Http\Controllers\ElternratEventController::class, 'store'])->name('elternrat.events.store');
            Route::post('elternrat/events/{event}/attendance', [\App\Http\Controllers\ElternratEventController::class, 'updateAttendance'])->name('elternrat.events.attendance');
            Route::delete('elternrat/events/{event}', [\App\Http\Controllers\ElternratEventController::class, 'destroy'])->name('elternrat.events.destroy');
            Route::get('elternrat/events/{event}/edit', [\App\Http\Controllers\ElternratEventController::class, 'edit'])->name('elternrat.events.edit');
            Route::put('elternrat/events/{event}', [\App\Http\Controllers\ElternratEventController::class, 'update'])->name('elternrat.events.update');

            // Tasks/Aufgaben (VOR resource, um Konflikte zu vermeiden)
            Route::get('elternrat/tasks', [\App\Http\Controllers\ElternratTaskController::class, 'index'])->name('elternrat.tasks.index');
            Route::post('elternrat/tasks', [\App\Http\Controllers\ElternratTaskController::class, 'store'])->name('elternrat.tasks.store');
            Route::patch('elternrat/tasks/{task}/status', [\App\Http\Controllers\ElternratTaskController::class, 'updateStatus'])->name('elternrat.tasks.status');
            Route::delete('elternrat/tasks/{task}', [\App\Http\Controllers\ElternratTaskController::class, 'destroy'])->name('elternrat.tasks.destroy');

            // Discussion spezifische Routen (VOR resource)
            Route::get('elternrat/add/file', [ElternratController::class, 'addFile']);
            Route::post('elternrat/file', [ElternratController::class, 'storeFile']);
            Route::delete('elternrat/file/{file}', [ElternratController::class, 'deleteFile']);
            Route::get('elternrat/discussion/create', [ElternratController::class, 'create']);
            Route::post('elternrat/discussion', [ElternratController::class, 'store']);
            Route::get('elternrat/discussion/edit/{discussion}', [ElternratController::class, 'edit']);
            Route::put('elternrat/discussion/{discussion}', [ElternratController::class, 'update']);
            Route::delete('elternrat/discussion/{discussion}/delete', [ElternratController::class, 'destroy']);
            Route::delete('elternrat/comment/{comment}', [ElternratController::class, 'deleteComment']);
            Route::post('beitrag/{discussion}/comment/create', [ElternratController::class, 'storeComment']);

            // Notifications/Benachrichtigungen
            Route::post('elternrat/discussion/{discussion}/subscribe', [ElternratController::class, 'subscribe'])->name('elternrat.subscribe');
            Route::delete('elternrat/discussion/{discussion}/unsubscribe', [ElternratController::class, 'unsubscribe'])->name('elternrat.unsubscribe');

            // Test-Route für Event-Erinnerungen (nur Development - später entfernen!)
            if (config('app.debug')) {
                Route::get('elternrat/test/reminders', [\App\Http\Controllers\ElternratEventController::class, 'sendReminders']);
            }

            // Resource Route (nur für index) - NACH allen spezifischen Routen
            Route::get('elternrat', [ElternratController::class, 'index'])->name('elternrat.index');
        });
    });

    // Feedback
    Route::get('feedback/{user?}', [FeedbackController::class, 'show']);
    Route::post('feedback', [FeedbackController::class, 'send']);
    Route::delete('feedback/{mail}', [FeedbackController::class, 'deleteMail'])->middleware('can:see mails');
    Route::get('feedback/show/{mail}', [FeedbackController::class, 'showMail']);

    Route::middleware(['can:see logs'])->group(function () {
        Route::get('logs', [LogController::class, 'index']);
        Route::delete('logs/search/cleanup', [LogController::class, 'cleanupSearchLogs'])->middleware('can:delete logs');
        // cleanup vor {id}, sonst fängt logs/{id} den Aufruf ab
        Route::delete('logs/cleanup', [LogController::class, 'cleanup'])->middleware('can:delete logs');
        Route::delete('logs/{id}', [LogController::class, 'destroy'])->middleware('can:delete logs');
    });

    // Sicherheitsprotokoll: ausschließlich lesend, bewusst ohne Lösch-/Export-Routen
    Route::middleware(['can:see security log'])->group(function () {
        Route::get('security-log', [\App\Http\Controllers\SecurityLogController::class, 'index'])->name('security-log.index');
    });

    Route::middleware(['can:edit schickzeiten'])->prefix('care')->group(function () {
        Route::get('/anwesenheit/dailyCheckIn', [\App\Http\Controllers\Anwesenheit\CareController::class, 'dailyCheckIn']);
        Route::get('/anwesenheit/checkins/{child}/liste', [\App\Http\Controllers\Anwesenheit\CareController::class, 'getCheckIns'])->name('checkins.api');
        Route::post('/anwesenheit/should_be/{checkin}/toogle', [\App\Http\Controllers\Anwesenheit\CareController::class, 'toogleShouldBe'])->name('checkIn.shouldBe');

        // An-/Abmeldeverlauf und Betreuungsumfang
        Route::get('/anwesenheit/{child}/verlauf', [\App\Http\Controllers\Anwesenheit\AttendanceHistoryController::class, 'day'])->name('anwesenheit.verlauf');
        Route::post('/anwesenheit/{child}/verlauf', [\App\Http\Controllers\Anwesenheit\AttendanceHistoryController::class, 'store'])->name('anwesenheit.verlauf.store');
        Route::post('/anwesenheit/verlauf/{attendanceEvent}/korrektur', [\App\Http\Controllers\Anwesenheit\AttendanceHistoryController::class, 'correct'])->name('anwesenheit.verlauf.correct');
        Route::post('/anwesenheit/verlauf/{attendanceEvent}/storno', [\App\Http\Controllers\Anwesenheit\AttendanceHistoryController::class, 'cancel'])->name('anwesenheit.verlauf.cancel');
        Route::get('/auswertung', [\App\Http\Controllers\Anwesenheit\AttendanceHistoryController::class, 'report'])->name('anwesenheit.auswertung');
        Route::get('/auswertung/export', [\App\Http\Controllers\Anwesenheit\AttendanceHistoryController::class, 'export'])->name('anwesenheit.auswertung.export');

        Route::post('/anwesenheit/{child}/abmelden', [\App\Http\Controllers\Anwesenheit\CareController::class, 'abmelden']);
        Route::post('/anwesenheit/{child}/anmelden', [\App\Http\Controllers\Anwesenheit\CareController::class, 'anmelden']);
        Route::post('/anwesenheit/{child}/schickzeit/', [SchickzeitenController::class, 'storeDailyVerwaltung']);
        Route::get('/anwesenheit/ansicht/{view}', [\App\Http\Controllers\Anwesenheit\CareController::class, 'setDeviceView'])
            ->whereIn('view', ['simple', 'detailed', 'board', 'standard'])
            ->name('anwesenheit.view');
        Route::get('/anwesenheit/{showAll?}',[\App\Http\Controllers\Anwesenheit\CareController::class, 'index'])->name('anwesenheit.index');
        Route::post('child/{child}/notice', [ChildNoticeController::class, 'noticeVerwaltung'])->name('child.notice.verwaltung');

        Route::middleware(['can:manage attendance queries'])->group(function () {
            Route::delete('abfrage/{date}/destroy', [\App\Http\Controllers\Anwesenheit\CareController::class, 'destroyAbfrage'])->name('care.abfrage.destroy');
            Route::post('abfrage/store', [\App\Http\Controllers\Anwesenheit\CareController::class, 'storeAbfrage'])->name('care.abfrage.store');
            Route::post('care/abfrage/anwesenheit/store', [SchickzeitenController::class, 'storeAbfrageAnwesenheit'])->name('care.abfrage.anwesenheit.store');
        });
        Route::post('care/abfrage/anwesenheit/download', [\App\Http\Controllers\Anwesenheit\CareController::class, 'downloadAbfrageAnwesenheit'])->name('care.abfrage.anwesenheit.download');
        Route::post('care/abfrage/comment/update', [SchickzeitenController::class, 'updateAnwesenheitComment'])->name('anwesenheit.comment.update');
        Route::post('care/abfrage/comment/remove', [SchickzeitenController::class, 'removeAnwesenheitComment'])->name('anwesenheit.comment.remove');

        // Feature 6E: Statistiken & Ferienplan-PDF
        Route::get('care/abfrage/stats', [\App\Http\Controllers\Anwesenheit\CareController::class, 'attendanceStats'])->name('care.abfrage.stats');
        Route::post('care/abfrage/ferienplan/pdf', [\App\Http\Controllers\Anwesenheit\CareController::class, 'exportFerienplan'])->name('care.abfrage.ferienplan.pdf');

        Route::get('/child/{child}/mandates/edit', [\App\Http\Controllers\Anwesenheit\CareController::class, 'editMandates'])->name('child.mandates.edit');
        Route::put('/child/{child}/mandates', [\App\Http\Controllers\Anwesenheit\CareController::class, 'updateMandates'])->name('child.mandates.store');
        Route::delete('child/{child}/mandates/{mandate}/delete', [\App\Http\Controllers\Anwesenheit\CareController::class, 'destroyMandate'])->name('child.mandates.destroy');

    });

    // Notizen für Kinder
    Route::post('child/{child}/notice', [ChildNoticeController::class, 'store'])->name('child.notice.store');
    Route::delete('child/notice/{childNotice}', [ChildNoticeController::class, 'destroy'])->name('child.notice.destroy');
    Route::get('child/{child}/notice', [ChildNoticeController::class, 'show'])->name('child.notice.show');

    Route::middleware(['can:edit GTA'])->group(function () {
        Route::get('verwaltung/arbeitsgemeinschaften', [GTAController::class, 'index'])
            ->name('verwaltung.arbeitsgemeinschaften.index');
        Route::get('verwaltung/arbeitsgemeinschaften/create', [GTAController::class, 'create'])
            ->name('verwaltung.arbeitsgemeinschaften.create');
        Route::post('verwaltung/arbeitsgemeinschaften', [GTAController::class, 'store'])
            ->name('verwaltung.arbeitsgemeinschaften.store');
        Route::get('verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}/edit', [GTAController::class, 'edit'])
            ->name('verwaltung.arbeitsgemeinschaften.edit');
        Route::put('verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}', [GTAController::class, 'update'])
            ->name('verwaltung.arbeitsgemeinschaften.update');
        Route::delete('verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}', [GTAController::class, 'destroy'])
            ->name('verwaltung.arbeitsgemeinschaften.destroy');

        // Teilnehmerverwaltung
        Route::get('verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}/teilnehmer', [GTAController::class, 'showParticipants'])
            ->name('verwaltung.arbeitsgemeinschaften.teilnehmer');
        Route::post('verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}/teilnehmer', [GTAController::class, 'addParticipant'])
            ->name('verwaltung.arbeitsgemeinschaften.teilnehmer.add');
        Route::delete('verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}/teilnehmer/{child}', [GTAController::class, 'removeParticipant'])
            ->name('verwaltung.arbeitsgemeinschaften.teilnehmer.remove');
        Route::get('/verwaltung/arbeitsgemeinschaften/{arbeitsgemeinschaft}/export',
            [GTAController::class, 'exportParticipants'])
            ->name('verwaltung.arbeitsgemeinschaften.export');

    });

    Route::middleware(['can:view GTA'])->group(function () {
        Route::get('/arbeitsgemeinschaften', [ArbeitsgemeinschaftController::class, 'index'])
            ->name('arbeitsgemeinschaften.index');
        Route::get('/arbeitsgemeinschaften/show/{arbeitsgemeinschaft}', [ArbeitsgemeinschaftController::class, 'index'])
            ->name('arbeitsgemeinschaften.show');
        Route::post('/arbeitsgemeinschaften/{arbeitsgemeinschaft}/anmelden', [ArbeitsgemeinschaftController::class, 'anmelden'])
            ->name('arbeitsgemeinschaften.anmelden');
    });

    // Schuljahreswechsel im Settings-Bereich (erfordert Auth + Berechtigung)
    Route::middleware(['password_expired', 'permission:schoolyear.change'])->group(function () {
        Route::get('settings/schoolyear', [\App\Http\Controllers\SchoolYearController::class, 'index'])->name('schoolyear.index');
        Route::post('settings/schoolyear/process', [\App\Http\Controllers\SchoolYearController::class, 'process'])->name('schoolyear.process');
        Route::delete('settings/schoolyear/massDelete', [\App\Http\Controllers\SchoolYearController::class, 'massDelete'])->name('schoolyear.massDelete');
    });

    // ── Feature 4: Persönlicher Wochenplan / Familien-Dashboard ──────────────
    Route::middleware(['password_expired'])->group(function () {
        Route::get('wochenplan', [FamilyWeeklyController::class, 'index'])->name('family.weekly');
        Route::get('wochenplan/pdf', [FamilyWeeklyController::class, 'exportPdf'])->name('family.weekly.pdf');
    });

    // ── Feature 2: Eltern-Nachrichten (Messenger) ──────────────────────────────
    Route::middleware(['password_expired', 'permission:use messenger'])->prefix('messenger')->group(function () {
        Route::get('/',                                     [MessengerController::class, 'index'])->name('messenger.index');
        Route::get('/users/search',                         [MessengerController::class, 'searchUsers'])->name('messenger.users.search');
        Route::get('/conversation/{conversation}',          [MessengerController::class, 'show'])->name('messenger.show');
        Route::post('/conversation/{conversation}/messages',[MessengerController::class, 'sendMessage'])->name('messenger.send');
        Route::post('/direct/{targetUser}',                       [MessengerController::class, 'startDirect'])->name('messenger.direct');
        Route::put('/message/{message}',                    [MessengerController::class, 'editMessage'])->name('messenger.edit');
        Route::delete('/message/{message}',                 [MessengerController::class, 'deleteMessage'])->name('messenger.delete');
        Route::post('/message/{message}/report',            [MessengerController::class, 'reportMessage'])->name('messenger.report');
        Route::post('/message/{message}/reaction',          [MessengerController::class, 'toggleReaction'])->middleware('throttle:60,1')->name('messenger.react');
        Route::post('/conversation/{conversation}/mute',    [MessengerController::class, 'toggleMute'])->name('messenger.mute');
        Route::post('/user/{blockUser}/block',              [MessengerController::class, 'blockUser'])->name('messenger.block');
        Route::delete('/user/{blockUser}/block',            [MessengerController::class, 'unblockUser'])->name('messenger.unblock');
        Route::get('/attachment/{message}',                 [MessengerController::class, 'serveAttachment'])->name('messenger.attachment');
    });
    Route::middleware(['password_expired', 'permission:moderate messages'])->prefix('messenger/admin')->group(function () {
        Route::get('/reports',                   fn () => redirect()->route('moderation.index', ['tab' => ModerationController::TAB_MESSAGES]))->name('messenger.admin.reports');
        Route::post('/reports/{report}/resolve', [MessengerAdminController::class, 'resolveReport'])->name('messenger.admin.resolve');
        Route::post('/user/{user}/mute',         [MessengerAdminController::class, 'muteUser'])->name('messenger.admin.mute');
    });

});

/*
|--------------------------------------------------------------------------
| Elternabfragen (docs/elternabfragen-konzept.md)
|--------------------------------------------------------------------------
| Eltern: /elternabfragen · Verwaltung: /verwaltung/elternabfragen
| Berechtigungen am Kind prüft InquiryAccess bei jedem Zugriff.
*/
Route::middleware(['auth', 'password_expired', 'module:Elternabfragen'])->group(function () {
    $parent = \App\Http\Controllers\Elternabfragen\ParentInquiryController::class;
    Route::prefix('elternabfragen')->name('elternabfragen.')->group(function () use ($parent) {
        Route::get('/', [$parent, 'index'])->name('index');
        Route::get('abfrage/{inquiry}', [$parent, 'open'])->whereNumber('inquiry')->name('open');
        Route::get('{assignment}', [$parent, 'show'])->whereNumber('assignment')->name('show');
        Route::post('{assignment}/entwurf', [$parent, 'saveDraft'])->whereNumber('assignment')->name('draft');
        Route::delete('{assignment}/entwurf', [$parent, 'discardDraft'])->whereNumber('assignment')->name('draft.discard');
        Route::post('{assignment}/absenden', [$parent, 'submit'])->whereNumber('assignment')->middleware('throttle:20,1')->name('submit');
        Route::post('{assignment}/aenderung', [$parent, 'requestChange'])->whereNumber('assignment')->middleware('throttle:20,1')->name('change');
        Route::delete('{assignment}/aenderung', [$parent, 'withdrawChange'])->whereNumber('assignment')->name('change.withdraw');
        Route::post('{assignment}/bestaetigen', [$parent, 'confirm'])->whereNumber('assignment')->middleware('throttle:20,1')->name('confirm');
        Route::get('{assignment}/bestaetigung.pdf', [$parent, 'pdf'])->whereNumber('assignment')->name('pdf');
        Route::get('{assignment}/datei/{field}', [$parent, 'file'])->whereNumber('assignment')->name('file');
        Route::get('{assignment}/quittungen/{uuid}.pdf', [$parent, 'receipt'])->whereNumber('assignment')->whereUuid('uuid')->name('receipts.pdf');
        Route::post('{assignment}/widerruf', [$parent, 'withdraw'])->whereNumber('assignment')->middleware('throttle:20,1')->name('withdraw');
    });

    Route::prefix('verwaltung/elternabfragen')->name('elternabfragen.admin.')->group(function () {
        $admin = \App\Http\Controllers\Elternabfragen\AdminController::class;
        $templates = \App\Http\Controllers\Elternabfragen\TemplateController::class;
        $inquiries = \App\Http\Controllers\Elternabfragen\InquiryController::class;
        $cases = \App\Http\Controllers\Elternabfragen\AssignmentController::class;
        $exports = \App\Http\Controllers\Elternabfragen\ExportController::class;
        $records = \App\Http\Controllers\Elternabfragen\RecordController::class;

        Route::get('/', [$admin, 'index'])->name('index');
        Route::get('freigaben', [$admin, 'approvals'])->middleware('permission:approve elternabfragen')->name('approvals');
        Route::get('antworten', [$admin, 'staff'])->middleware('permission:read elternabfragen|view elternabfragen answers')->name('staff');
        Route::get('einstellungen', [$admin, 'settings'])->middleware('permission:approve elternabfragen|edit settings')->name('settings');
        Route::put('einstellungen', [$admin, 'updateSettings'])->middleware('permission:approve elternabfragen|edit settings')->name('settings.update');

        // Vorlagen (Prozess A)
        Route::get('vorlagen', [$templates, 'index'])->middleware('permission:manage elternabfragen|approve elternabfragen')->name('templates.index');
        Route::middleware('permission:manage elternabfragen')->group(function () use ($templates) {
            Route::get('vorlagen/neu', [$templates, 'create'])->name('templates.create');
            Route::post('vorlagen', [$templates, 'store'])->name('templates.store');
            Route::post('vorlagen/import', [$templates, 'import'])->name('templates.import');
            Route::get('vorlagen/versionen/{version}/bearbeiten', [$templates, 'edit'])->name('templates.edit');
            Route::put('vorlagen/versionen/{version}', [$templates, 'update'])->name('templates.update');
            Route::post('vorlagen/versionen/{version}/einreichen', [$templates, 'submit'])->name('templates.submit');
            Route::post('vorlagen/{template}/neue-version', [$templates, 'newVersion'])->name('templates.new-version');
            Route::post('vorlagen/{template}/archivieren', [$templates, 'archive'])->name('templates.archive');
        });
        Route::get('vorlagen/versionen/{version}', [$templates, 'show'])->middleware('permission:manage elternabfragen|approve elternabfragen')->name('templates.show');
        Route::get('vorlagen/versionen/{version}/vorschau', [$templates, 'preview'])->middleware('permission:manage elternabfragen|approve elternabfragen')->name('templates.preview');
        Route::match(['post', 'put'], 'vorlagen/vorschau', [$templates, 'previewDraft'])->middleware('permission:manage elternabfragen|approve elternabfragen')->name('templates.preview-draft');
        Route::middleware('permission:approve elternabfragen')->group(function () use ($templates) {
            Route::post('vorlagen/versionen/{version}/freigeben', [$templates, 'approve'])->name('templates.approve');
            Route::post('vorlagen/versionen/{version}/zurueckgeben', [$templates, 'reject'])->name('templates.reject');
        });

        // Abfragen (Prozess B) und Rücklauf (Prozess D)
        Route::middleware('permission:manage elternabfragen')->group(function () use ($inquiries) {
            Route::get('abfragen/neu', [$inquiries, 'create'])->name('inquiries.create');
            Route::post('abfragen', [$inquiries, 'store'])->name('inquiries.store');
            Route::get('abfragen/{inquiry}/bearbeiten', [$inquiries, 'edit'])->name('inquiries.edit');
            Route::put('abfragen/{inquiry}', [$inquiries, 'update'])->name('inquiries.update');
            Route::post('abfragen/{inquiry}/einreichen', [$inquiries, 'submit'])->name('inquiries.submit');
            Route::post('abfragen/{inquiry}/abgleichen', [$inquiries, 'sync'])->name('inquiries.sync');
            Route::post('abfragen/{inquiry}/frist', [$inquiries, 'deadline'])->name('inquiries.deadline');
            Route::put('abfragen/{inquiry}/einstellungen', [$inquiries, 'settings'])->name('inquiries.settings');
            Route::put('abfragen/{inquiry}/vorabfrage', [$inquiries, 'previous'])->name('inquiries.previous');
            Route::post('abfragen/{inquiry}/abschliessen', [$inquiries, 'close'])->name('inquiries.close');
            Route::post('abfragen/{inquiry}/antworten-loeschen', [$inquiries, 'purge'])->name('inquiries.purge');
            Route::post('abfragen/{inquiry}/duplizieren', [$inquiries, 'duplicate'])->name('inquiries.duplicate');
            Route::delete('abfragen/{inquiry}', [$inquiries, 'destroy'])->name('inquiries.destroy');
        });
        Route::middleware('permission:approve elternabfragen')->group(function () use ($inquiries) {
            Route::post('abfragen/{inquiry}/freigeben', [$inquiries, 'approve'])->name('inquiries.approve');
            Route::post('abfragen/{inquiry}/zurueckgeben', [$inquiries, 'reject'])->name('inquiries.reject');
        });
        Route::get('abfragen/{inquiry}', [$inquiries, 'show'])->name('inquiries.show');
        Route::get('abfragen/{inquiry}/aenderungen', [$inquiries, 'changes'])->middleware('permission:view elternabfragen answers')->name('inquiries.changes');
        Route::get('abfragen/{inquiry}/vorschau', [$inquiries, 'preview'])->middleware('permission:manage elternabfragen|approve elternabfragen')->name('inquiries.preview');

        // Einzelfälle
        Route::middleware('permission:manage elternabfragen')->group(function () use ($cases) {
            Route::post('abfragen/{inquiry}/erinnern', [$cases, 'remind'])->name('assignments.remind');
            Route::post('faelle/{assignment}/nachfrist', [$cases, 'extend'])->name('assignments.extend');
            Route::post('faelle/{assignment}/problem', [$cases, 'problem'])->name('assignments.problem');
            Route::post('faelle/{assignment}/problem-geloest', [$cases, 'resolve'])->name('assignments.resolve');
            Route::post('faelle/{assignment}/notiz', [$cases, 'note'])->name('assignments.note');
            Route::post('faelle/{assignment}/korrektur', [$cases, 'unlockCorrection'])->name('assignments.correction');
            Route::post('faelle/{assignment}/neustart', [$cases, 'restart'])->name('assignments.restart');
        });
        Route::get('faelle/{assignment}', [$cases, 'show'])->name('assignments.show');
        Route::middleware('permission:view elternabfragen answers')->group(function () use ($cases, $records) {
            Route::post('antworten/{response}/pruefung', [$cases, 'review'])->name('responses.review');
            // Ablage in der Schülerakte
            Route::get('faelle/{assignment}/akte.pdf', [$records, 'assignment'])->name('records.assignment');
            Route::get('abfragen/{inquiry}/akte.pdf', [$records, 'inquiry'])->name('records.inquiry');
        });
        Route::get('antworten/{response}/datei/{field}', [$cases, 'file'])->middleware('permission:view elternabfragen answers|read elternabfragen')->name('responses.file');
        Route::get('antworten/{response}', [$cases, 'response'])->middleware('permission:view elternabfragen answers|read elternabfragen')->name('responses.show');

        // Änderungsmeldungen der Eltern
        Route::middleware('permission:view elternabfragen answers')->group(function () {
            $changes = \App\Http\Controllers\Elternabfragen\ChangeRequestController::class;
            Route::get('aenderungen', [$changes, 'index'])->name('change-requests.index');
            Route::get('aenderungen/{changeRequest}', [$changes, 'show'])->name('change-requests.show');
            Route::post('aenderungen/{changeRequest}/uebernehmen', [$changes, 'accept'])->name('change-requests.accept');
            Route::post('aenderungen/{changeRequest}/ablehnen', [$changes, 'reject'])->name('change-requests.reject');
            Route::get('aenderungen/{changeRequest}/datei/{field}', [$changes, 'file'])->name('change-requests.file');
        });

        // Erklärungsquittungen: vorgelegtes PDF prüfen, Zweitschrift (enthalten Antwortinhalte)
        Route::middleware('permission:view elternabfragen answers')->group(function () {
            $receipts = \App\Http\Controllers\Elternabfragen\ReceiptController::class;
            Route::get('quittung-pruefen', [$receipts, 'check'])->name('receipts.check');
            Route::post('quittung-pruefen', [$receipts, 'verify'])->middleware('throttle:30,1')->name('receipts.verify');
            Route::get('quittungen/{receipt}', [$receipts, 'download'])->whereNumber('receipt')->name('receipts.download');
        });

        // Export (Prozess E)
        Route::middleware('permission:export elternabfragen')->group(function () use ($exports) {
            Route::get('abfragen/{inquiry}/export', [$exports, 'create'])->name('exports.create');
            Route::post('abfragen/{inquiry}/export/vorschau', [$exports, 'preview'])->name('exports.preview');
            Route::post('abfragen/{inquiry}/export', [$exports, 'store'])->name('exports.store');
            Route::get('exporte/{export}', [$exports, 'download'])->name('exports.download');
        });
    });
});

/*
|--------------------------------------------------------------------------
| Links (Modul „Links“)
|--------------------------------------------------------------------------
| Nutzer: /links · Verwaltung (Recht „edit links“): /links/verwaltung
*/
Route::middleware(['auth', 'password_expired', 'module:Links'])->prefix('links')->name('links.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Links\LinkController::class, 'index'])->name('index');

    Route::middleware('permission:edit links')->prefix('verwaltung')->name('admin.')->group(function () {
        $admin = \App\Http\Controllers\Links\LinkAdminController::class;
        Route::get('/', [$admin, 'index'])->name('index');
        Route::get('neu', [$admin, 'create'])->name('create');
        Route::post('/', [$admin, 'store'])->name('store');
        Route::get('{link}/bearbeiten', [$admin, 'edit'])->whereNumber('link')->name('edit');
        Route::put('{link}', [$admin, 'update'])->whereNumber('link')->name('update');
        Route::delete('{link}', [$admin, 'destroy'])->whereNumber('link')->name('destroy');
        Route::post('{link}/aktiv', [$admin, 'toggle'])->whereNumber('link')->name('toggle');
        Route::post('{link}/verschieben', [$admin, 'move'])->whereNumber('link')->name('move');
    });
});

/*
|--------------------------------------------------------------------------
| Support-Widget (FreeScout-Anbindung)
|--------------------------------------------------------------------------
| Nur für eingeloggte, aktive Nutzer – mit Rate-Limit gegen Spam.
*/
Route::middleware(['auth', 'password_expired'])->group(function () {
    Route::post('/support/ticket', [SupportController::class, 'store'])
         ->middleware(['throttle:10,1', 'permission:use support widget|create support ticket'])
         ->name('support.ticket');
});

/*
|--------------------------------------------------------------------------
| Schülerkonten (nur bei aktivem Modul, siehe routes/student.php)
|--------------------------------------------------------------------------
*/
require __DIR__.'/student.php';
