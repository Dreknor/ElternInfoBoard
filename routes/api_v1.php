<?php

/*
|--------------------------------------------------------------------------
| App-API v1 (Eltern-App)
|--------------------------------------------------------------------------
| Präfix /api/v1, Routennamen api.v1.*. Einheitliches Format { data, meta? } bzw. { message }.
| Schreibende Aufrufe sind über den Header `Idempotency-Key` wiederholbar, GET-Antworten tragen ein ETag.
*/

use App\Http\Controllers\API\V1\AuthController;
use App\Http\Controllers\API\V1\CommunityController;
use App\Http\Controllers\API\V1\DashboardController;
use App\Http\Controllers\API\V1\ElternratController;
use App\Http\Controllers\API\V1\FeedbackController;
use App\Http\Controllers\API\V1\InquiryController;
use App\Http\Controllers\API\V1\InstanceController;
use App\Http\Controllers\API\V1\LinkController;
use App\Http\Controllers\API\V1\ListenController;
use App\Http\Controllers\API\V1\MeController;
use App\Http\Controllers\API\V1\MessengerController;
use App\Http\Controllers\API\V1\NotificationController;
use App\Http\Controllers\API\V1\ParentController;
use App\Http\Controllers\API\V1\PostController;
use App\Http\Controllers\API\V1\TerminController;
use Illuminate\Support\Facades\Route;

// ── Ohne Anmeldung ───────────────────────────────────────────────────────────
Route::get('instance', [InstanceController::class, 'show'])->name('instance');

Route::middleware('throttle:login')->group(function () {
    Route::post('token', [AuthController::class, 'login'])->name('token');
    Route::post('auth/magic-link', [AuthController::class, 'magicLink'])->name('auth.magic');
    Route::post('auth/exchange', [AuthController::class, 'exchange'])->name('auth.exchange');
    Route::get('auth/sso/start', [AuthController::class, 'ssoStart'])->name('auth.sso.start');
    Route::get('auth/sso/callback', [AuthController::class, 'ssoCallback'])->name('auth.sso.callback');
});

// ── Angemeldet ───────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'api.active', 'api.password', 'idempotency', 'etag'])->group(function () {

    // Sitzung & Profil
    Route::get('bootstrap', [MeController::class, 'bootstrap'])->name('bootstrap');
    Route::post('token/refresh', [AuthController::class, 'refresh'])->name('token.refresh');
    Route::post('token/logout', [AuthController::class, 'logout'])->name('token.logout');
    Route::post('auth/web-link', [AuthController::class, 'webLink'])->name('auth.web-link');
    Route::get('me', [MeController::class, 'show'])->name('me');
    Route::patch('me', [MeController::class, 'update'])->name('me.update');
    Route::put('me/password', [MeController::class, 'password'])->name('me.password');
    Route::get('me/tokens', [MeController::class, 'tokens'])->name('me.tokens');
    Route::delete('me/tokens/{id}', [MeController::class, 'destroyToken'])->whereNumber('id')->name('me.tokens.destroy');
    Route::get('me/datenschutz', [MeController::class, 'datenschutz'])->name('me.datenschutz');
    Route::get('me/notification-settings', [MeController::class, 'notificationSettings'])->name('me.notification-settings');
    Route::put('me/notification-settings', [MeController::class, 'updateNotificationSettings'])->name('me.notification-settings.update');
    Route::post('devices', [MeController::class, 'storeDevice'])->name('devices.store');
    Route::delete('devices/{token}', [MeController::class, 'destroyDevice'])->where('token', '.+')->name('devices.destroy');

    // Start & Aufgaben
    Route::get('parent/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('parent/todo', [DashboardController::class, 'todo'])->name('todo');

    // Benachrichtigungen
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id')->name('notifications.read');

    // Nachrichten
    Route::get('posts', [PostController::class, 'index'])->name('posts');
    Route::get('posts/{post}', [PostController::class, 'show'])->whereNumber('post')->name('posts.show');
    Route::get('posts/{post}/pdf', [PostController::class, 'pdf'])->name('posts.pdf');
    Route::post('posts/{post}/read', [PostController::class, 'read'])->name('posts.read');
    Route::post('posts/{post}/reactions', [PostController::class, 'react'])->name('posts.react');
    Route::delete('posts/{post}/reactions', [PostController::class, 'unreact'])->name('posts.unreact');
    Route::post('posts/{post}/report', [PostController::class, 'report'])->name('posts.report');
    Route::post('posts/{post}/feedback', [FeedbackController::class, 'storeText'])->name('feedback.store');
    Route::put('feedback/{response}', [FeedbackController::class, 'updateText'])->name('feedback.update');
    Route::post('posts/{post}/abfrage', [FeedbackController::class, 'storeAbfrage'])->name('abfrage.store');
    Route::put('posts/{post}/abfrage/{response}', [FeedbackController::class, 'updateAbfrage'])->whereNumber('response')->name('abfrage.update');
    Route::post('posts/{post}/images', [FeedbackController::class, 'storeImages'])->name('images.store');
    Route::delete('posts/{post}/images/{media}', [FeedbackController::class, 'destroyImage'])->name('images.destroy');
    Route::get('posts/{post}/poll', [FeedbackController::class, 'poll'])->name('poll');
    Route::post('posts/{post}/poll/vote', [FeedbackController::class, 'vote'])->name('poll.vote');
    Route::get('posts/{post}/comments', [FeedbackController::class, 'comments'])->name('comments');
    Route::post('posts/{post}/comments', [FeedbackController::class, 'storeComment'])->name('comments.store');
    Route::delete('comments/{comment}', [FeedbackController::class, 'destroyComment'])->name('comments.destroy');
    Route::post('comments/{comment}/report', [FeedbackController::class, 'reportComment'])->name('comments.report');

    // Termine & Listen
    Route::get('termine', [TerminController::class, 'index'])->name('termine');
    Route::get('termine/hidden', [TerminController::class, 'hidden'])->name('termine.hidden');
    Route::post('termine/{termin}/hide', [TerminController::class, 'hide'])->whereNumber('termin')->name('termine.hide');
    Route::delete('termine/{termin}/hide', [TerminController::class, 'unhide'])->whereNumber('termin')->name('termine.unhide');
    Route::get('listen', [ListenController::class, 'index'])->name('listen');
    Route::get('listen/{liste}', [ListenController::class, 'show'])->whereNumber('liste')->name('listen.show');
    Route::post('listen/termine/{termin}/reservation', [ListenController::class, 'reserveTermin'])->name('listen.termin.reserve');
    Route::delete('listen/termine/{termin}/reservation', [ListenController::class, 'cancelTermin'])->name('listen.termin.cancel');
    Route::post('listen/{liste}/eintraege', [ListenController::class, 'addEintrag'])->name('listen.eintrag.add');
    Route::post('listen/eintraege/{eintrag}/reservation', [ListenController::class, 'reserveEintrag'])->name('listen.eintrag.reserve');
    Route::delete('listen/eintraege/{eintrag}/reservation', [ListenController::class, 'cancelEintrag'])->name('listen.eintrag.cancel');

    // Familie (ergänzt die bestehenden /api/parent/*-Endpunkte)
    Route::post('parent/krankmeldungen', [ParentController::class, 'storeKrankmeldung'])->name('krankmeldungen.store');
    Route::patch('parent/children/{child}', [ParentController::class, 'updateChild'])->name('children.update');
    Route::get('parent/children/{child}/stundenplan', [ParentController::class, 'stundenplan'])->name('children.stundenplan');
    Route::put('parent/children/{child}/stundenplan-klasse', [ParentController::class, 'updateStundenplanKlasse'])->name('children.stundenplan-klasse');
    Route::get('parent/stundenplan/klassen', [ParentController::class, 'stundenplanKlassen'])->name('stundenplan.klassen');
    Route::get('parent/ags', [ParentController::class, 'ags'])->name('ags');
    Route::post('parent/ags/{ag}/enrollments', [ParentController::class, 'enroll'])->name('ags.enroll');
    Route::get('parent/reinigung', [ParentController::class, 'reinigung'])->middleware('module:Reinigung')->name('reinigung');
    Route::get('vertretungsplan', [ParentController::class, 'vertretungsplan'])->name('vertretungsplan');

    // Elternabfragen (je Kind; abgeben nur Sorgeberechtigte)
    Route::middleware('module:Elternabfragen')->prefix('elternabfragen')->name('elternabfragen.')->group(function () {
        Route::get('/', [InquiryController::class, 'index'])->name('index');
        Route::get('{assignment}', [InquiryController::class, 'show'])->whereNumber('assignment')->name('show');
        Route::put('{assignment}/draft', [InquiryController::class, 'saveDraft'])->whereNumber('assignment')->name('draft');
        Route::delete('{assignment}/draft', [InquiryController::class, 'discardDraft'])->whereNumber('assignment')->name('draft.discard');
        Route::post('{assignment}/submit', [InquiryController::class, 'submit'])->whereNumber('assignment')->middleware('throttle:20,1')->name('submit');
        Route::post('{assignment}/change', [InquiryController::class, 'requestChange'])->whereNumber('assignment')->middleware('throttle:20,1')->name('change');
        Route::delete('{assignment}/change', [InquiryController::class, 'withdrawChange'])->whereNumber('assignment')->name('change.withdraw');
        Route::post('{assignment}/confirm', [InquiryController::class, 'confirm'])->whereNumber('assignment')->middleware('throttle:20,1')->name('confirm');
        Route::get('{assignment}/pdf', [InquiryController::class, 'pdf'])->whereNumber('assignment')->name('pdf');
        Route::get('{assignment}/files/{field}', [InquiryController::class, 'file'])->whereNumber('assignment')->name('file');
        Route::get('{assignment}/quittungen/{uuid}/pdf', [InquiryController::class, 'receipt'])->whereNumber('assignment')->whereUuid('uuid')->name('receipts.pdf');
        Route::post('{assignment}/widerruf', [InquiryController::class, 'withdraw'])->whereNumber('assignment')->middleware('throttle:20,1')->name('withdraw');
    });

    // Links (Modul „Links“)
    Route::get('links', [LinkController::class, 'index'])->middleware('module:Links')->name('links');

    // Infoseiten & Elternrat
    Route::get('sites', [CommunityController::class, 'sites'])->name('sites');
    Route::get('sites/{site}', [CommunityController::class, 'site'])->whereNumber('site')->name('sites.show');
    // Elternrat (B-73)
    Route::get('elternrat', [ElternratController::class, 'index'])->name('elternrat');
    Route::post('elternrat/discussions', [ElternratController::class, 'store'])->name('elternrat.discussion.store');
    Route::get('elternrat/discussions/{discussion}', [ElternratController::class, 'show'])->name('elternrat.discussion');
    Route::put('elternrat/discussions/{discussion}', [ElternratController::class, 'update'])->name('elternrat.discussion.update');
    Route::delete('elternrat/discussions/{discussion}', [ElternratController::class, 'destroy'])->name('elternrat.discussion.destroy');
    Route::post('elternrat/discussions/{discussion}/comments', [ElternratController::class, 'comment'])->name('elternrat.comment');
    Route::delete('elternrat/comments/{comment}', [ElternratController::class, 'destroyComment'])->name('elternrat.comment.destroy');
    Route::post('elternrat/events', [ElternratController::class, 'storeEvent'])->name('elternrat.event.store');
    Route::put('elternrat/events/{event}', [ElternratController::class, 'updateEvent'])->name('elternrat.event.update');
    Route::delete('elternrat/events/{event}', [ElternratController::class, 'destroyEvent'])->name('elternrat.event.destroy');
    Route::post('elternrat/events/{event}/attendance', [ElternratController::class, 'attendance'])->name('elternrat.attendance');
    Route::post('elternrat/tasks', [ElternratController::class, 'storeTask'])->name('elternrat.task.store');
    Route::patch('elternrat/tasks/{task}', [ElternratController::class, 'updateTask'])->name('elternrat.task.update');
    Route::delete('elternrat/tasks/{task}', [ElternratController::class, 'destroyTask'])->name('elternrat.task.destroy');
    Route::post('elternrat/files', [ElternratController::class, 'storeFile'])->name('elternrat.file.store');
    Route::delete('elternrat/files/{media}', [ElternratController::class, 'destroyFile'])->whereNumber('media')->name('elternrat.file.destroy');

    // Messenger
    Route::middleware('permission:use messenger')->prefix('messenger')->name('messenger.')->group(function () {
        Route::get('conversations', [MessengerController::class, 'conversations'])->name('conversations');
        Route::get('unread-count', [MessengerController::class, 'unreadCount'])->name('unread');
        Route::get('users', [MessengerController::class, 'searchUsers'])->name('users');
        Route::post('direct/{target}', [MessengerController::class, 'startDirect'])->name('direct');
        Route::get('conversations/{conversation}/messages', [MessengerController::class, 'messages'])->name('messages');
        Route::post('conversations/{conversation}/messages', [MessengerController::class, 'send'])->name('send');
        Route::post('conversations/{conversation}/mute', [MessengerController::class, 'mute'])->name('mute');
        Route::put('messages/{message}', [MessengerController::class, 'update'])->name('update');
        Route::delete('messages/{message}', [MessengerController::class, 'destroy'])->name('destroy');
        Route::post('messages/{message}/report', [MessengerController::class, 'report'])->name('report');
        Route::post('messages/{message}/reactions', [MessengerController::class, 'react'])->middleware('throttle:60,1')->name('react');
        Route::delete('messages/{message}/reactions', [MessengerController::class, 'unreact'])->middleware('throttle:60,1')->name('unreact');
        Route::get('messages/{message}/details', [MessengerController::class, 'details'])->name('details');
        Route::get('blocks', [MessengerController::class, 'blocks'])->name('blocks');
        Route::post('users/{user}/block', [MessengerController::class, 'block'])->name('block');
        Route::delete('users/{user}/block', [MessengerController::class, 'unblock'])->name('unblock');
        Route::get('messages/{message}/attachment', [MessengerController::class, 'attachment'])->name('attachment');
        Route::post('conversations/{conversation}/close-student-chat', [\App\Http\Controllers\Students\TeacherStudentChatController::class, 'apiClose'])->middleware('student.messenger')->name('close-student-chat');
    });
});

// ── Schülerkonten (docs/konzept-schuelerkonten.md §8, S-12) ─────────────────
// Nur bei aktivem Modul; Tokens mit der Fähigkeit `student`. Alle anderen v1-Routen
// lehnen Schülerkonten ab (RestrictStudentAccounts).
Route::prefix('student')->name('student.')->middleware('student.enabled')->group(function () {
    Route::post('token', [\App\Http\Controllers\API\V1\StudentApiController::class, 'login'])->middleware('throttle:login-student')->name('token');
    Route::post('code', [\App\Http\Controllers\API\V1\StudentApiController::class, 'redeemCode'])->middleware('throttle:login-student')->name('code');

    Route::middleware(['auth:sanctum', 'student', 'abilities:'.\App\Support\StudentAccounts::TOKEN_ABILITY])->group(function () {
        Route::get('bootstrap', [\App\Http\Controllers\API\V1\StudentApiController::class, 'bootstrap'])->name('bootstrap');
        Route::post('token/logout', [\App\Http\Controllers\API\V1\StudentApiController::class, 'logout'])->name('token.logout');
        Route::post('token/refresh', [\App\Http\Controllers\API\V1\StudentApiController::class, 'refresh'])->name('token.refresh');
        Route::get('posts', [\App\Http\Controllers\API\V1\StudentApiController::class, 'posts'])->name('posts');
        Route::get('posts/{post}', [\App\Http\Controllers\API\V1\StudentApiController::class, 'showPost'])->whereNumber('post')->name('posts.show');
        Route::get('posts/{post}/dateien/{media}', [\App\Http\Controllers\Students\StudentPortalController::class, 'media'])->whereNumber(['post', 'media'])->name('media');
        Route::get('termine', [\App\Http\Controllers\API\V1\StudentApiController::class, 'termine'])->name('termine');
        Route::get('vertretungsplan', [\App\Http\Controllers\API\V1\StudentApiController::class, 'vertretungsplan'])->name('vertretungsplan');
        Route::get('stundenplan', [\App\Http\Controllers\API\V1\StudentApiController::class, 'stundenplan'])->name('stundenplan');
        Route::get('ags', [\App\Http\Controllers\API\V1\StudentApiController::class, 'ags'])->name('ags');
        Route::get('links', [\App\Http\Controllers\API\V1\StudentApiController::class, 'links'])->name('links');
        Route::post('devices', [\App\Http\Controllers\API\V1\StudentApiController::class, 'storeDevice'])->name('devices.store');
        Route::put('me/password', [\App\Http\Controllers\API\V1\StudentApiController::class, 'password'])->middleware('throttle:10,1')->name('me.password');

        // Chat mit Lehrkräften (S-14)
        Route::middleware('student.messenger')->prefix('messenger')->name('messenger.')->group(function () {
            Route::get('conversations', [\App\Http\Controllers\Students\StudentMessengerController::class, 'apiIndex'])->name('conversations');
            Route::post('conversations', [\App\Http\Controllers\Students\StudentMessengerController::class, 'apiStart'])->name('start');
            Route::get('conversations/{conversation}/messages', [\App\Http\Controllers\Students\StudentMessengerController::class, 'apiShow'])->whereNumber('conversation')->name('messages');
            Route::post('conversations/{conversation}/messages', [\App\Http\Controllers\Students\StudentMessengerController::class, 'apiSend'])->whereNumber('conversation')->name('send');
        });
        Route::delete('devices/{token}', [\App\Http\Controllers\API\V1\StudentApiController::class, 'destroyDevice'])->where('token', '.+')->name('devices.destroy');
    });
});
