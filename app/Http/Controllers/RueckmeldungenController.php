<?php

namespace App\Http\Controllers;

use App\Exports\AbfrageExport;
use App\Services\Rueckmeldungen\RueckmeldungStatusService;
use App\Http\Requests\createAbfrageRequest;
use App\Http\Requests\createRueckmeldungRequest;
use App\Http\Requests\createTerminlisteRueckmeldungRequest;
use App\Http\Requests\updateRueckmeldeDateRequest;
use App\Mail\ErinnerungRuecklaufFehlt;
use App\Model\AbfrageAntworten;
use App\Model\AbfrageOptions;
use App\Model\Notification;
use App\Model\Post;
use App\Model\Rueckmeldungen;
use App\Model\UserRueckmeldungen;
use App\Services\Notifications\NotificationCategory;
use App\Services\Notifications\NotificationPreferences;
use App\Support\PostDateDetector;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use PDF;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class RueckmeldungenController extends Controller
{
    /**
     * Nach Schritt 2: ggf. einen Termin vorschlagen, sonst zum Ziel weiterleiten.
     */
    private function afterStep2(?Post $post, string $target, string $meldung = 'Rückmeldung erstellt.'): RedirectResponse
    {
        if ($post !== null) {
            if ($redirect = PostDateDetector::suggestionRedirect($post, $meldung)) {
                return $redirect;
            }
        }

        return redirect()->to($target)->with([
            'type' => 'success',
            'Meldung' => $meldung,
        ]);
    }

    /**
     * Rückmeldungen eines Beitrags anlegen, ändern oder löschen dürfen nur Autor, „edit posts“
     * und „manage rueckmeldungen“. Vorher waren mehrere dieser Routen für jedes Konto offen.
     */
    private function authorizePost(?Post $post): void
    {
        $user = auth()->user();

        abort_unless(
            $post !== null && ($user->can('edit posts') || $user->can('manage rueckmeldungen') || (int) $post->author === $user->id),
            403,
            'Berechtigung fehlt'
        );
    }
    /**
     * @return RedirectResponse
     */
    public function updateDate(updateRueckmeldeDateRequest $request, Rueckmeldungen $rueckmeldung)
    {
        $this->authorizePost($rueckmeldung->post);

        $rueckmeldung->update([
            'ende' => $request->date,
        ]);

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldefrist wurde verlängert',
        ]);
    }

    /**
     * Einstellungen, die auch nach ersten Rückmeldungen noch geändert werden dürfen
     * (Antwortmodus und Verpflichtung). Die Fragen selbst bleiben gesperrt.
     */
    public function updateSettings(Request $request, Rueckmeldungen $rueckmeldung): RedirectResponse
    {
        $this->authorizePost($rueckmeldung->post);

        $validated = $request->validate([
            'scope' => ['required', 'in:person,family,child'],
            'pflicht' => ['required', 'boolean'],
        ]);

        $oldScope = $rueckmeldung->scope ?? RueckmeldungStatusService::SCOPE_FAMILY;
        $newScope = $validated['scope'];

        $rueckmeldung->update([
            'scope' => $newScope,
            'pflicht' => (bool) $validated['pflicht'],
        ]);

        // Wird die Kindbindung aufgehoben, gelten bereits abgegebene Antworten
        // künftig für die Familie bzw. Person und nicht mehr für ein bestimmtes Kind.
        if ($oldScope === RueckmeldungStatusService::SCOPE_CHILD && $newScope !== RueckmeldungStatusService::SCOPE_CHILD) {
            UserRueckmeldungen::query()
                ->where('post_id', $rueckmeldung->post_id)
                ->whereNotNull('child_id')
                ->update(['child_id' => null]);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Einstellungen der Rückmeldung wurden gespeichert',
        ]);
    }

    /**
     * @return View|RedirectResponse
     */
    public function create(Post $post, $type)
    {
        $this->authorizePost($post);

        if ($type == 'abfrage') {
            return view('nachrichten.createAbfrage', [
                'nachricht' => $post,
            ])->with([
                'type' => 'success',
                'Meldung' => 'Nachricht wurde erstellt',
            ]);
        } elseif ($type == 'terminliste') {
            // Lade aktive Terminlisten mit freien Terminen
            $terminlisten = \App\Model\Liste::where('type', 'termin')
                ->where('active', 1)
                ->where('ende', '>=', \Carbon\Carbon::today())
                ->whereHas('termine', function ($query) {
                    $query->whereNull('reserviert_fuer')
                        ->where('termin', '>=', \Carbon\Carbon::now());
                })
                ->with(['termine' => function ($query) {
                    $query->where('termin', '>=', \Carbon\Carbon::now());
                }])
                ->get();

            return view('nachrichten.createTerminlisteRueckmeldung', [
                'nachricht' => $post,
                'terminlisten' => $terminlisten,
            ])->with([
                'type' => 'success',
                'Meldung' => 'Nachricht wurde erstellt',
            ]);
        } elseif ($type == 'poll') {
            if (! auth()->user()->can('create polls')) {
                return redirect()->back()->with([
                    'type' => 'danger',
                    'Meldung' => 'Berechtigung fehlt',
                ]);
            }

            return view('nachrichten.createPoll', [
                'nachricht' => $post,
            ]);
        }

        return redirect()->back()->with([
            'type' => 'danger',
            'Meldung' => 'Rückmeldung erstellen fehlgeschlagen. Rückmeldetyp nicht gefunden.',
        ]);
    }

    /**
     * @return View|RedirectResponse
     */
    public function editAbfrage(Rueckmeldungen $rueckmeldung)
    {
        $this->authorizePost($rueckmeldung->post);

        if ($rueckmeldung->userRueckmeldungen()->count() > 0) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Es wurden bereits Rückmeldungen gegeben',
            ]);
        }

        return view('nachrichten.editAbfrage', [
            'rueckmeldung' => $rueckmeldung,
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function updateAbfrage(createAbfrageRequest $request, Rueckmeldungen $rueckmeldung)
    {
        $this->authorizePost($rueckmeldung->post);

        if ($rueckmeldung->userRueckmeldungen->count() > 0) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Es wurden bereits Rückmeldungen gegeben',
            ]);
        }

        $rueckmeldung->update($request->validated());

        $rueckmeldung->update([
            'text' => $request->description,
            'max_answers' => $request->max_number,
            'min_answers' => (int) $request->input('min_number', 0),
        ]);

        AbfrageOptions::where('rueckmeldung_id', $rueckmeldung->id)->delete();

        $options = [];
        foreach ($request->options as $key => $value) {
            if ($value != '') {
                $options[] = [
                    'rueckmeldung_id' => $rueckmeldung->id,
                    'type' => $request->types[$key],
                    'option' => $value,
                    // „Pflicht“ gilt nur für Texteingaben; für Auswahl-Antworten gibt es min_answers
                    'required' => ($request->types[$key] ?? 'check') === 'check' ? 0 : (int) ($request->required[$key] ?? 0),
                ];
            }

        }

        AbfrageOptions::insert($options);

        return redirect(url('/post/'.$rueckmeldung->post->id))->with([
            'type' => 'success',
            'Meldung' => 'Abfrage wurde geändert.',
        ]);
    }

    /**
     * Darf der Nutzer die Antworten zu dieser Rückmeldung einsehen und herunterladen?
     * „manage rueckmeldungen" und der Autor immer, „view rueckmeldungen" nur für Beiträge, die der Nutzer sehen darf.
     */
    private function canViewAnswers(Rueckmeldungen $rueckmeldung): bool
    {
        $user = auth()->user();
        $post = $rueckmeldung->post;

        if ($user->can('manage rueckmeldungen')) {
            return true;
        }

        if (is_null($post)) {
            return false;
        }

        if ((int) $post->author === $user->id) {
            return true;
        }

        return $user->can('view rueckmeldungen') && $user->can('view', $post);
    }

    /**
     * Show all Rueckmeldungen
     */
    public function index()
    {
        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        return view('rueckmeldungen.index', [
            // Rückmeldungen auf vertrauliche Beiträge nur für Autor und Empfänger
            'rueckmeldungen' => Rueckmeldungen::whereHas('post', fn ($q) => $q->withoutForeignConfidential(auth()->user()))
                ->with(['post', 'liste'])
                ->withCount('userRueckmeldungen as rueckmeldungen')
                ->orderByDesc('ende')
                ->get(),
        ]);
    }

    // zeigt alle Rückmeldungen zu einem Post

    /**
     * @return View|RedirectResponse
     */
    public function show(Rueckmeldungen $rueckmeldung)
    {
        if ($rueckmeldung->post?->isHiddenFrom(auth()->user())) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Dieser Beitrag ist vertraulich.',
            ]);
        }

        if (! $this->canViewAnswers($rueckmeldung)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        if ($rueckmeldung->type == 'email') {
            return view('rueckmeldungen.show', [
                'rueckmeldungen' => $rueckmeldung->userRueckmeldungen()->orderByDesc('created_at')->get(),
                'rueckmeldung' => $rueckmeldung,
            ]);
        } elseif ($rueckmeldung->type == 'abfrage') {
            return view('rueckmeldungen.showAbfrage', [
                'rueckmeldung' => $rueckmeldung->load('userRueckmeldungen'),
            ]);
        } elseif ($rueckmeldung->type == 'terminliste') {
            // Leite direkt zur Terminlistenverwaltung weiter
            return redirect()->to(url('listen/'.$rueckmeldung->liste_id))->with([
                'type' => 'info',
                'Meldung' => 'Die Terminverwaltung erfolgt direkt in der Terminliste.',
            ]);
        } else {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Keine Darstellung für diesen Rückmeldetyp möglich',
            ]);
        }

    }

    /**
     * @return RedirectResponse
     */
    public function download(Rueckmeldungen $rueckmeldung, $user_id)
    {
        if ($rueckmeldung->post?->isHiddenFrom(auth()->user())) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Dieser Beitrag ist vertraulich.',
            ]);
        }

        if (! $this->canViewAnswers($rueckmeldung)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $pdf = PDF::loadView('pdf.userRueckmeldungen', [
            'nachricht' => $rueckmeldung->post,
            'rueckmeldungen' => $rueckmeldung->userRueckmeldungen()->where('users_id', $user_id)->get(),
        ]);

        \App\Services\Security\SecurityLog::record('export.download', null, ['export' => 'rueckmeldung_einzeln', 'format' => 'pdf', 'rueckmeldung_id' => $rueckmeldung->id]);

        return $pdf->download(Carbon::now()->format('Y-m-d').'_Rückmeldung.pdf');
    }

    /**
     * @return RedirectResponse|BinaryFileResponse
     */
    public function downloadAll(Rueckmeldungen $rueckmeldung)
    {
        if ($rueckmeldung->post?->isHiddenFrom(auth()->user())) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Dieser Beitrag ist vertraulich.',
            ]);
        }

        if (! $this->canViewAnswers($rueckmeldung)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt für den Download der Rückmeldungen ',
            ]);
        }

        switch ($rueckmeldung->type) {
            case 'email':
                // PDF für Text-Rückmeldungen
                $pdf = PDF::loadView('pdf.userRueckmeldungen', [
                    'nachricht' => $rueckmeldung->post,
                    'rueckmeldungen' => $rueckmeldung->userRueckmeldungen,
                ]);

                \App\Services\Security\SecurityLog::record('export.download', null, ['export' => 'rueckmeldungen', 'format' => 'pdf', 'rueckmeldung_id' => $rueckmeldung->id]);

                return $pdf->download(Carbon::now()->format('Y-m-d').'_Nachrichten.pdf');
                break;
            case 'abfrage':
                // Excel für Abfrage-Rückmeldungen
                \App\Services\Security\SecurityLog::record('export.download', null, ['export' => 'rueckmeldungen', 'format' => 'xlsx', 'rueckmeldung_id' => $rueckmeldung->id]);

                return Excel::download(new AbfrageExport($rueckmeldung->options, $rueckmeldung->userRueckmeldungen), 'Rueckmeldung_'.Carbon::now()->format('Ymd_Hi').'.xlsx');
                break;
        }

        return redirect()->back()->with([
            'type' => 'warning',
            'Meldung' => 'Fehlerhafter Rückmeldetyp',
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return RedirectResponse
     */
    public function store(createRueckmeldungRequest $request, $posts_id)
    {
        $this->authorizePost(Post::find($posts_id));

        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }
        $rueckmeldung = new Rueckmeldungen($request->validated());
        $rueckmeldung->post_id = $posts_id;
        $rueckmeldung->save();

        return $this->afterStep2(Post::find($posts_id), url('/home'));
    }

    public function editUserAbfrage(Rueckmeldungen $rueckmeldung, UserRueckmeldungen $userrueckmeldung)
    {
        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        return view('rueckmeldungen.updateAbfrage', [
            'rueckmeldung' => $rueckmeldung,
            'userRueckmeldung' => $userrueckmeldung,
        ]);
    }

    public function updateUserAbfrage(Request $request, Rueckmeldungen $rueckmeldung, UserRueckmeldungen $userrueckmeldung)
    {
        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }
        // Vorher `new UserRueckmeldungenController` ohne den nötigen Konstruktor-Parameter (Absturz)
        $userrueckmeldungenController = app(UserRueckmeldungenController::class);
        if ($invalid = $userrueckmeldungenController->invalidAbfrageAnswers($request, $rueckmeldung)) {
            return $invalid;
        }

        AbfrageAntworten::where('rueckmeldung_id', $userrueckmeldung->id)->delete();
        $userrueckmeldungenController->generateAnswerModels($request, $userrueckmeldung);

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Daten geändert',
        ]);
    }

    public function createUserAbfrage(Rueckmeldungen $rueckmeldung)
    {
        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $users = $rueckmeldung->post->recipients();

        return view('rueckmeldungen.createUserRueckmeldungAbfrage', [
            'rueckmeldung' => $rueckmeldung,
            'users' => $users->unique('id')->sortBy('familie_name'),
        ]);
    }

    public function storeNewUserAbfrage(Request $request, Rueckmeldungen $rueckmeldung)
    {
        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $userRueckmeldung = UserRueckmeldungen::where('post_id', $rueckmeldung->post_id)->where('users_id', $request->user)->get();

        if ($rueckmeldung->multiple != 1 and $userRueckmeldung->count() > 0) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Rückmeldung bereits abgegeben',
            ]);
        }

        $userrueckmeldungenController = app(UserRueckmeldungenController::class);
        if ($invalid = $userrueckmeldungenController->invalidAbfrageAnswers($request, $rueckmeldung)) {
            return $invalid;
        }

        $newUserRueckmeldung = new UserRueckmeldungen([
            'post_id' => $rueckmeldung->post_id,
            'users_id' => $request->user,
            'text' => ' ',
            'rueckmeldung_number' => ($userRueckmeldung->first() != null) ? $userRueckmeldung->first()->rueckmeldung_number : 1,
        ]);
        $newUserRueckmeldung->save();

        $userrueckmeldungenController->generateAnswerModels($request, $newUserRueckmeldung);

        return redirect(url('rueckmeldungen/'.$rueckmeldung->id.'/show'))->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung gespeichert',
        ]);

    }

    public function deleteUserAbfrage(Rueckmeldungen $rueckmeldung, UserRueckmeldungen $userrueckmeldung)
    {
        if (! auth()->user()->can('manage rueckmeldungen')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }
        AbfrageAntworten::where('rueckmeldung_id', $userrueckmeldung->id)->delete();
        $userrueckmeldung->delete();

        return redirect(url('rueckmeldungen/'.$rueckmeldung->id.'/show'))->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung gelöscht',
        ]);
    }

    /**
     * Store a newly created Abfrage in storage.
     *
     * @return RedirectResponse
     */
    public function storeAbfrage(createAbfrageRequest $request, $posts_id)
    {
        $this->authorizePost(Post::find($posts_id));


        if ($request->options == null or count($request->options) < 1) {
            return redirect()->back()->with([
                'type' => 'danger',
                'Meldung' => 'Keine Optionen angegeben',
            ]);
        }

        $rueckmeldung = new Rueckmeldungen($request->validated());
        $rueckmeldung->type = 'abfrage';
        $rueckmeldung->text = $request->description;
        $rueckmeldung->post_id = $posts_id;
        $rueckmeldung->max_answers = ($request->max_number > 0) ? $request->max_number : '0';
        $rueckmeldung->min_answers = (int) $request->input('min_number', 0);
        $rueckmeldung->save();

        $options = [];

        foreach ($request->options as $key => $value) {
            if ($value != '') {
                $options[] = [
                    'rueckmeldung_id' => $rueckmeldung->id,
                    'type' => $request->types[$key],
                    // „Pflicht“ gilt nur für Texteingaben; für Auswahl-Antworten gibt es min_answers
                    'required' => ($request->types[$key] ?? 'check') === 'check' ? 0 : (int) ($request->required[$key] ?? 0),
                    'option' => $value,
                ];
            }

        }

        AbfrageOptions::insert($options);

        return $this->afterStep2(Post::find($posts_id), url('/home'));
    }

    /**
     * Store a newly created Terminliste Rueckmeldung in storage.
     *
     * @return RedirectResponse
     */
    public function storeTerminliste(createTerminlisteRueckmeldungRequest $request, $posts_id)
    {
        $this->authorizePost(Post::find($posts_id));

        if (! auth()->user()->can('create posts')) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $rueckmeldung = new Rueckmeldungen($request->validated());
        $rueckmeldung->type = 'terminliste';
        $rueckmeldung->post_id = $posts_id;
        $rueckmeldung->text = 'Terminbuchung';
        $rueckmeldung->empfaenger = auth()->user()->email;
        $rueckmeldung->save();

        return $this->afterStep2(Post::find($posts_id), url('post/'.$posts_id), 'Terminlisten-Rückmeldung erstellt.');
    }

    /**
     * Update Terminliste Rueckmeldung
     *
     * @param  createTerminlisteRueckmeldungRequest  $request
     * @return RedirectResponse
     */
    public function updateTerminliste(Request $request, $post_id)
    {
        $request->validate([
            'terminliste_start_date' => ['required', 'date'],
            'terminliste_end_date' => ['required', 'date', 'after_or_equal:terminliste_start_date'],
            'ende' => ['required', 'date'],
            'pflicht' => ['nullable'],
        ]);

        $rueckmeldung = Rueckmeldungen::where('post_id', $post_id)
            ->where('type', 'terminliste')
            ->firstOrFail();

        if (! auth()->user()->can('create posts') && $rueckmeldung->post->author != auth()->id()) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $rueckmeldung->terminliste_start_date = $request->terminliste_start_date;
        $rueckmeldung->terminliste_end_date = $request->terminliste_end_date;
        $rueckmeldung->ende = $request->ende;
        $rueckmeldung->pflicht = $request->pflicht ?? 0;
        $rueckmeldung->save();

        $post = Post::find($post_id);
        if ($rueckmeldung->ende->greaterThan($post->archiv_ab)) {
            $post->update([
                'archiv_ab' => $rueckmeldung->ende,
            ]);
        }

        return redirect()->to(url('/posts/edit/'.$post_id))->with([
            'type' => 'success',
            'Meldung' => 'Terminlisten-Rückmeldung aktualisiert.',
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  Request  $request
     * @param  Rueckmeldungen  $rueckmeldungen
     * @return RedirectResponse
     */
    public function update(createRueckmeldungRequest $request, $post_id)
    {
        $this->authorizePost(Post::find($post_id));

        $rueckmeldung = Rueckmeldungen::firstOrNew([
            'post_id' => $post_id,
        ]);

        $rueckmeldung->fill($request->validated());
        $rueckmeldung->save();

        $post = Post::find($post_id);

        if ($rueckmeldung->ende->greaterThan($post->archiv_ab)) {
            $post->update([
                'archiv_ab' => $rueckmeldung->ende,
            ]);
        }

        return redirect()->to(url('home'))->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung gespeichert',
        ]);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  Rueckmeldungen  $rueckmeldungen
     * @return JsonResponse
     */
    /**
     * Rückmeldung beenden: wird nicht mehr benötigt. Antworten und Frist bleiben erhalten,
     * Eltern können nicht mehr antworten und werden nicht mehr erinnert.
     */
    public function beenden(Rueckmeldungen $rueckmeldung): RedirectResponse
    {
        $this->authorizePost($rueckmeldung->post);

        if ($rueckmeldung->type === 'commentable') {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Diskussionen werden über „Kommentare abschalten“ beendet.',
            ]);
        }

        if (! $rueckmeldung->isBeendet()) {
            $rueckmeldung->forceFill([
                'beendet_am' => now(),
                'beendet_von' => auth()->id(),
            ])->save();

            Log::info('Rückmeldung beendet', [
                'id' => $rueckmeldung->id,
                'post_id' => $rueckmeldung->post_id,
                'type' => $rueckmeldung->type,
                'beendet_von' => auth()->id(),
            ]);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung wurde beendet',
        ]);
    }

    /**
     * Beendete Rückmeldung wieder aktivieren. Es gilt wieder die ursprüngliche Frist.
     */
    public function reaktivieren(Rueckmeldungen $rueckmeldung): RedirectResponse
    {
        $this->authorizePost($rueckmeldung->post);

        if ($rueckmeldung->isBeendet()) {
            $rueckmeldung->forceFill([
                'beendet_am' => null,
                'beendet_von' => null,
            ])->save();

            Log::info('Rückmeldung wieder aktiviert', [
                'id' => $rueckmeldung->id,
                'post_id' => $rueckmeldung->post_id,
                'type' => $rueckmeldung->type,
                'reaktiviert_von' => auth()->id(),
            ]);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung wurde wieder aktiviert',
        ]);
    }

    /**
     * Wurden zu dieser Rückmeldung bereits Antworten abgegeben? Dann darf sie nur noch beendet werden.
     */
    private function hatAntworten(Rueckmeldungen $rueckmeldung): bool
    {
        return UserRueckmeldungen::query()->where('post_id', $rueckmeldung->post_id)->exists();
    }

    public function destroy(Rueckmeldungen $rueckmeldung)
    {
        $this->authorizePost($rueckmeldung->post);

        if ($this->hatAntworten($rueckmeldung)) {
            return response()->json([
                'message' => 'Es wurden bereits Rückmeldungen abgegeben. Die Rückmeldung kann nur noch beendet werden.',
            ], 422);
        }

        Log::info('Rückmeldung gelöscht', [
            'id' => $rueckmeldung->id,
            'post_id' => $rueckmeldung->post_id,
            'type' => $rueckmeldung->type,
            'deleted_by' => auth()->id(),
        ]);
        $rueckmeldung->delete();

        return response()->json([
            'message' => 'Gelöscht',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function destroyAbfrage(Post $post)
    {
        $this->authorizePost($post);

        $rueckmeldung = $post->rueckmeldung;

        if (! $rueckmeldung || $rueckmeldung->type !== 'abfrage') {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Kann nicht gelöscht werden',
            ]);
        }

        if ($this->hatAntworten($rueckmeldung)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Es wurden bereits Rückmeldungen abgegeben. Die Abfrage kann nur noch beendet werden.',
            ]);
        }

        Log::info('Abfrage gelöscht', [
            'id' => $rueckmeldung->id,
            'post_id' => $rueckmeldung->post_id,
            'deleted_by' => auth()->id(),
        ]);

        $rueckmeldung->options()->delete();
        $rueckmeldung->delete();

        return redirect()->back()->with([
            'type' => 'warning',
            'Meldung' => 'Abfrage wurde gelöscht',
        ]);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @return RedirectResponse
     */
    public function destroyRueckmeldung(Rueckmeldungen $rueckmeldungen)
    {
        $this->authorizePost($rueckmeldungen->post);

        if ($this->hatAntworten($rueckmeldungen)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Es wurden bereits Rückmeldungen abgegeben. Die Rückmeldung kann nur noch beendet werden.',
            ]);
        }

        Log::info('Rückmeldung gelöscht (destroyRueckmeldung)', [
            'id' => $rueckmeldungen->id,
            'post_id' => $rueckmeldungen->post_id,
            'deleted_by' => auth()->id(),
        ]);
        $rueckmeldungen->delete();

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Rückmeldung gelöscht',
        ]);
    }

    /**
     * @return void
     */
    public function sendErinnerung()
    {
        $rueckmeldungen = Rueckmeldungen::whereBetween('ende', [Carbon::now(), Carbon::now()->addDays(3)])->where('pflicht', 1)->nichtBeendet()->with(['post', 'post.users'])->get();
        foreach ($rueckmeldungen as $Rueckmeldung) {
            if ($Rueckmeldung->post->released == 1) {
                // Offene Empfänger je Scope (Person, Familie, Kind – E2/E7)
                $openRecipients = app(RueckmeldungStatusService::class)->openRecipients($Rueckmeldung->post);

                foreach ($openRecipients as $open) {
                    $User = $open['user'];
                    try {
                        // Glocke + App-/Browser-Push; Kindernamen nicht im Text (erscheint auf dem Sperrbildschirm)
                        Notification::create([
                            'user_id' => $User->id,
                            'type' => 'Erinnerung',
                            'title' => 'Rückmeldung fehlt',
                            'message' => 'Rückmeldung für '.$Rueckmeldung->post->header.' fehlt.',
                            'url' => url('post/'.$Rueckmeldung->post->id),
                        ]);
                    } catch (\Exception $e) {
                        Log::warning('Erinnerung (Rückmeldung) konnte nicht angelegt werden: '.$e->getMessage());
                    }

                    if (! $User->email || ! NotificationPreferences::allows($User, NotificationCategory::ERINNERUNGEN, 'mail')) {
                        continue;
                    }

                    try {
                        $email = $User->email;
                        Mail::to($email)->send(new ErinnerungRuecklaufFehlt($User->email, $User->name, $Rueckmeldung->post->header, $Rueckmeldung->ende->endOfDay(), $Rueckmeldung->post->id));

                    } catch (\Exception $e) {
                        Log::info('Mail konnte nicht gesendet werden: '.$e->getMessage());
                    }
                }
            }
        }
    }

    /**
     * @return RedirectResponse
     */
    public function updateCommentable(Rueckmeldungen $rueckmeldungen)
    {
        $this->authorizePost($rueckmeldungen->post);

        if ($rueckmeldungen->commentable) {
            $rueckmeldungen->update([
                'commentable' => false,
            ]);
        } else {
            $rueckmeldungen->update([
                'commentable' => true,
            ]);
        }

        return redirect()->back();
    }

    /**
     * @return RedirectResponse
     */
    public function createImageRueckmeldung(Request $request, $posts_id)
    {
        $this->authorizePost(Post::find($posts_id));

        $posts = Post::find($posts_id);
        $rueckmeldung = new Rueckmeldungen([
            'post_id' => $posts_id,
            'type' => 'bild',
            'commentable' => 1,
            'empfaenger' => $request->user()->email,
            'ende' => $posts->archiv_ab,
            'text' => ' ',
        ]);
        $rueckmeldung->save();

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Bild-Upload mit Kommentaren erstellt.',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function createDiskussionRueckmeldung(Request $request, $posts_id)
    {
        $this->authorizePost(Post::find($posts_id));

        $posts = Post::find($posts_id);
        $rueckmeldung = new Rueckmeldungen([
            'post_id' => $posts_id,
            'type' => 'commentable',
            'commentable' => 1,
            'empfaenger' => $request->user()->email,
            'ende' => $posts->archiv_ab,
            'text' => ' ',
        ]);
        $rueckmeldung->save();

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Diskussion erstellt.',
        ]);
    }
}
