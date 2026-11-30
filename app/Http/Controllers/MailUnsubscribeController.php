<?php

namespace App\Http\Controllers;

use App\Model\User;
use App\Services\Notifications\NewsDigestUnsubscribe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abbestellen der E-Mail-Zusammenfassung über den Link in der Mail – ohne Anmeldung,
 * abgesichert über eine signierte URL je Nutzer.
 *
 *  GET  → Bestätigungsseite (ändert nichts, damit Link-Scanner der Mailanbieter nichts auslösen)
 *  POST → Abbestellen; auch „One-Click“ der Mailprogramme nach RFC 8058
 */
class MailUnsubscribeController extends Controller
{
    /** Signierte, nicht ablaufende URL für Header und Fußzeile der Zusammenfassung. */
    public static function urlFor(User|int $user): string
    {
        return URL::signedRoute('mail.unsubscribe', ['user' => $user instanceof User ? $user->id : $user]);
    }

    public function show(User $user)
    {
        return view('mail.unsubscribe', [
            'user' => $user,
            'outcome' => NewsDigestUnsubscribe::preview($user),
            'done' => false,
        ]);
    }

    public function unsubscribe(Request $request, User $user)
    {
        $outcome = NewsDigestUnsubscribe::apply($user);

        Log::info('E-Mail-Zusammenfassung abbestellt', [
            'user_id' => $user->id,
            'ergebnis' => $outcome,
            'one_click' => $request->input('List-Unsubscribe') === 'One-Click',
        ]);

        // Mailprogramme (One-Click) erwarten nur einen Erfolgsstatus
        if ($request->input('List-Unsubscribe') === 'One-Click') {
            return response('OK', Response::HTTP_OK)->header('Content-Type', 'text/plain');
        }

        return view('mail.unsubscribe', [
            'user' => $user,
            'outcome' => $outcome,
            'done' => true,
        ]);
    }
}
