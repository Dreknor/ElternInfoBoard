<?php

namespace App\Http\Controllers;

use App\Mail\UserRueckmeldung as UserRueckmeldungMail;
use App\Model\AbfrageAntworten;
use App\Model\Post;
use App\Model\Rueckmeldungen;
use App\Model\UserRueckmeldungen;
use App\Services\App\FeedbackService;
use App\Services\Rueckmeldungen\RueckmeldungStatusService;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;

class UserRueckmeldungenController extends Controller implements HasMiddleware
{
    public function __construct(private readonly RueckmeldungStatusService $status) {}

    public static function middleware(): array
    {
        return [
            ['auth', 'password_expired'],
        ];
    }

    /**
     * @return RedirectResponse
     */
    public function store(Request $request, Rueckmeldungen $rueckmeldung)
    {
        // Beitrag sichtbar und Frist offen (wie die App-API) – vorher für jeden Beitrag möglich
        if ($denied = $this->denyFeedback($request, $rueckmeldung->post)) {
            return $denied;
        }

        // Antwortziel (Kind bzw. Familie/Person) prüfen – E2/E7
        $resolved = $this->status->resolveTarget($request->user(), $rueckmeldung->post, $request->integer('child_id') ?: null);
        if ($resolved['error'] !== null) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => $resolved['status'] === 409 ? 'Abfrage wurde bereits beantwortet' : $resolved['error'],
            ]);
        }
        $target = $resolved['target'];

        // Gleiche Regeln wie in der App: Optionen dieser Abfrage, Pflichtfelder, Mindest- und Höchstzahl
        if ($invalid = $this->invalidAbfrageAnswers($request, $rueckmeldung)) {
            return $invalid;
        }

        // Transaktion: UserRueckmeldung und Antworten werden gemeinsam gespeichert
        DB::transaction(function () use ($request, $rueckmeldung, $target) {
            $userRueckmeldung = new UserRueckmeldungen([
                'post_id' => $rueckmeldung->post->id,
                'users_id' => auth()->id(),
                'child_id' => $target->child?->id,
                'rueckmeldung_number' => $target->answers->count() + 1,
                'text' => '',
            ]);
            $userRueckmeldung->save();

            $this->generateAnswerModels($request, $userRueckmeldung);
        });

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Abfrage wurde gespeichert',
        ]);
    }

    /**
     * @return Application|RedirectResponse|Redirector
     */
    public function sendRueckmeldung(Request $request, $post_id)
    {
        $user = $request->user();
        $post_id = Post::find($post_id);
        if ($denied = $this->denyFeedback($request, $post_id)) {
            return $denied;
        }

        // Antwortziel (Kind bzw. Familie/Person) prüfen – E2/E7
        $resolved = $this->status->resolveTarget($user, $post_id, $request->integer('child_id') ?: null);
        if ($resolved['error'] !== null) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => $resolved['status'] === 409 ? 'Rückmeldung wurde bereits abgegeben' : $resolved['error'],
            ]);
        }
        $target = $resolved['target'];

        $rueckmeldungUser = UserRueckmeldungen::create([
            'post_id' => $post_id->id,
            'users_id' => $user->id,
            'child_id' => $target->child?->id,
            'rueckmeldung_number' => $target->answers->count() + 1,
            'text' => $request->input('text'),
        ]);

        $Empfaenger = $post_id->rueckmeldung->empfaenger;
        $fuer = $target->isChild() ? ' für '.$target->label() : '';

        $Rueckmeldung = [
            'text' => $request->input('text').'<br>'.$request->user()->name.($fuer ? '<br>Rückmeldung'.$fuer : ''),
            'subject' => "Rückmeldung $post_id->header".$fuer,
            'name' => $user->name,
            'email' => $user->email,
            'empfaenger' => $Empfaenger,
        ];

        if ($user->sendCopy == 1) {
            Mail::to($Empfaenger)
                ->cc($user->email)
                ->queue(new UserRueckmeldungMail($Rueckmeldung));
        } else {
            Mail::to($Empfaenger)
                ->queue(new UserRueckmeldungMail($Rueckmeldung));
        }

        return redirect(url('post/'.$post_id->id))->with([
            'id' => $post_id->id,
            'type' => 'success',
            'Meldung' => 'Die Rückmeldung wurde der Schule gesendet',
        ]);
    }

    /**
     * @return Application|Factory|View|RedirectResponse
     */
    public function edit(UserRueckmeldungen $userRueckmeldungen)
    {
        if (! $this->status->mayEdit(auth()->user(), $userRueckmeldungen)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        if ($denied = $this->denyBeendet($userRueckmeldungen)) {
            return $denied;
        }

        switch ($userRueckmeldungen->nachricht->rueckmeldung->type) {
            case 'email':
                return view('userrueckmeldung.edit', [
                    'Rueckmeldung' => $userRueckmeldungen,
                ]);
                break;
            case 'abfrage':
                $rueckmeldung = $userRueckmeldungen->nachricht->rueckmeldung;
                $userRueckmeldungen->load('answers');

                return view('userrueckmeldung.editAbfrage', [
                    'userRueckmeldung' => $userRueckmeldungen,
                    'rueckmeldung' => $rueckmeldung,
                ]);
                break;
            default:
                return redirect()->back()->with([
                    'type' => 'warning',
                    'Meldung' => 'Bearbeiten ist nicht möglich',
                ]);
                break;
        }
    }

    /**
     * @return Application|RedirectResponse|Redirector
     */
    public function update(Request $request, UserRueckmeldungen $userRueckmeldungen)
    {
        $user = $request->user();

        if (! $this->status->mayEdit($user, $userRueckmeldungen)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Fehlende Berechtigung',
            ]);
        }

        if ($denied = $this->denyBeendet($userRueckmeldungen)) {
            return $denied;
        }

        $rueckmeldung = $userRueckmeldungen->nachricht->rueckmeldung;

        switch ($rueckmeldung->type) {
            case 'email':
                $userRueckmeldungen->update([
                    'text' => $request->input('text'),
                    'users_id' => $user->id,
                ]);

                $Empfaenger = $userRueckmeldungen->nachricht->rueckmeldung->empfaenger;

                $Rueckmeldung = [
                    'text' => $request->input('text').'<br>'.$request->user()->name,
                    'subject' => 'geänderte Rückmeldung '.$userRueckmeldungen->nachricht->header
                        .($userRueckmeldungen->child ? ' für '.$userRueckmeldungen->child->first_name.' '.$userRueckmeldungen->child->last_name : ''),
                    'name' => $user->name,
                    'email' => $user->email,
                    'empfaenger' => $Empfaenger,
                ];

                if ($user->sendCopy == 1) {
                    Mail::to($Empfaenger)
                        ->cc($user->email)
                        ->queue(new UserRueckmeldungMail($Rueckmeldung));
                } else {
                    Mail::to($Empfaenger)
                        ->queue(new UserRueckmeldungMail($Rueckmeldung));
                }
                break;
            case 'abfrage':
                if ($invalid = $this->invalidAbfrageAnswers($request, $rueckmeldung)) {
                    return $invalid;
                }
                AbfrageAntworten::where('rueckmeldung_id', $userRueckmeldungen->id)->delete();

                $this->generateAnswerModels($request, $userRueckmeldungen);
                break;

            default:
                return redirect()->back()->with([
                    'type' => 'warning',
                    'Meldung' => 'Änderung nicht möglich',
                ]);
                break;
        }

        return redirect(url('post/'.$userRueckmeldungen->post_id))->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung versendet',
            'RueckmeldungCheck' => $userRueckmeldungen->post_id,
        ]);
    }

    public function generateAnswerModels(Request $request, UserRueckmeldungen $userRueckmeldung): void
    {
        $answers = [];

        // Sicheres Lesen der Antworten – verhindert TypeError wenn `answers` null ist
        $requestAnswers = $request->input('answers', []);

        if (array_key_exists('options', $requestAnswers)) {
            foreach ($requestAnswers['options'] as $option) {
                $answers[] = [
                    'rueckmeldung_id' => $userRueckmeldung->id,
                    'user_id' => auth()->id(),
                    'child_id' => $userRueckmeldung->child_id,
                    'option_id' => $option,
                    'answer' => '1',
                ];
            }
        }
        if (array_key_exists('text', $requestAnswers)) {
            foreach ($requestAnswers['text'] as $key => $answer) {
                // Leere Textantworten nicht speichern
                if (filled($answer)) {
                    $answers[] = [
                        'rueckmeldung_id' => $userRueckmeldung->id,
                        'user_id' => auth()->id(),
                        'child_id' => $userRueckmeldung->child_id,
                        'option_id' => $key,
                        'answer' => $answer,
                    ];
                }
            }
        }

        // Nur einfügen wenn tatsächlich Antworten vorhanden sind
        if (! empty($answers)) {
            AbfrageAntworten::insert($answers);
        }
    }

    /** Rückmeldung nur zu sichtbaren Beiträgen mit offener Frist (gemeinsame Regel mit der App-API). */
    /**
     * Prüft die Antworten einer Abfrage aus dem Web-Formular; gibt bei Fehlern die Weiterleitung zurück.
     */
    public function invalidAbfrageAnswers(Request $request, Rueckmeldungen $rueckmeldung): ?RedirectResponse
    {
        try {
            app(FeedbackService::class)->validateAbfrageAnswers(
                $rueckmeldung,
                FeedbackService::answersFromWebForm((array) $request->input('answers', []))
            );
        } catch (HttpException $e) {
            return redirect()->back()->withInput()->with([
                'type' => 'warning',
                'Meldung' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Antworten einer beendeten Rückmeldung bleiben lesbar, lassen sich aber nicht mehr ändern.
     */
    private function denyBeendet(UserRueckmeldungen $userRueckmeldung): ?RedirectResponse
    {
        if ($userRueckmeldung->nachricht?->rueckmeldung?->isBeendet()) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Diese Rückmeldung wird nicht mehr benötigt.',
            ]);
        }

        return null;
    }

    private function denyFeedback(Request $request, ?Post $post): ?RedirectResponse
    {
        try {
            abort_if($post === null, 404, 'Beitrag nicht gefunden.');
            app(FeedbackService::class)->requireFeedback($request->user(), $post);
        } catch (HttpException $e) {
            return redirect()->back()->with(['type' => 'warning', 'Meldung' => $e->getMessage()]);
        }

        return null;
    }
}
