<?php

namespace App\Http\Controllers;

use App\Http\Requests\CommentPostRequest;
use App\Http\Requests\createNachrichtRequest;
use App\Http\Requests\editPostRequest;
use App\Jobs\PushPostToWordpress;
use App\Mail\AktuelleInformationen;
use App\Mail\newUnveroeffentlichterBeitrag;
use App\Model\Arbeitsgemeinschaft;
use App\Model\Discussion;
use App\Model\Group;
use App\Model\Module;
use App\Model\Notification;
use App\Services\Notifications\NotificationAccess;
use App\Services\Notifications\NotificationPreferences;
use App\Services\Notifications\NotificationCategory;
use App\Services\Notifications\PushDispatcher;
use App\Model\Post;
use App\Support\ListFilter;
use App\Model\Pflichtstunde;
use App\Model\Rueckmeldungen;
use App\Model\User;
use App\Repositories\GroupsRepository;
use App\Repositories\WordpressRepository;
use App\Services\IndividualRecipients;
use App\Services\PflichtstundenFamilyService;
use App\Services\UrgentPostMailer;
use App\Support\PostEditorPreference;
use App\Settings\GeneralSetting;
use App\Settings\PflichtstundenSetting;
use App\Support\PostDateDetector;
use Carbon\Carbon;
use Exception;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use PDF;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Class NachrichtenController
 */
class NachrichtenController extends Controller implements HasMiddleware
{
    private GroupsRepository $groupsRepository;

    private $settings;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    private UrgentPostMailer $urgentMailer;

    public function __construct(GroupsRepository $groupsRepository, UrgentPostMailer $urgentMailer)
    {
        $this->groupsRepository = $groupsRepository;
        $this->urgentMailer = $urgentMailer;

        $this->settings = new GeneralSetting;
    }

    public static function middleware(): array
    {
        return [
            'auth',
        ];
    }

    /**
     * Show the application dashboard.
     *
     * @return Renderable
     */
    public function index($archiv = null)
    {

        try {
            $module = Cache::remember('module_contact', 3600, function () {

                return Module::query()->where(['setting' => 'Kontakt'])->first();
            });

            if (config('app.debug')) {
                Log::debug('Kontakt-Modul aktiv-Status abgefragt', [
                    'active' => $module->options['active'] ?? null,
                    'module_id' => $module->id ?? null,
                ]);
            }
            $show_link = (($module->options['active'] ?? 0) == 1);

        } catch (Exception $exception) {
            Log::error($exception->getMessage());
            $show_link = false;
        }

        if (auth()->user()->can('view all')) {
            $nachrichten = Post::query()
                ->withoutForeignConfidential(auth()->user())
                ->where(function ($query) {
                    $query->whereNull('archiv_ab')
                        ->orWhere('archiv_ab', '>', Carbon::now());
                })
                ->with(['autor', 'groups', 'media'])
                ->orderBy('sticky', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();
        } else {
            $nachrichten = Post::query()
                ->where('released', 1)
                ->where(function ($query) {
                    $query->whereNull('archiv_ab')
                        ->orWhere('archiv_ab', '>', Carbon::now());
                })
                ->forRecipient(auth()->user())
                ->with(['autor', 'groups', 'media'])
                ->orderBy('created_at', 'desc')
                ->get();
        }

        // Beiträge „nur für Schüler“: nur für Autor und Berechtigte (docs/konzept-schuelerkonten.md §3)
        if (\App\Support\StudentAccounts::enabled()) {
            $nachrichten = $nachrichten->concat(Post::query()
                ->studentOnlyManagedBy(auth()->user())
                ->where(fn ($query) => $query->whereNull('archiv_ab')->orWhere('archiv_ab', '>', Carbon::now()))
                ->with(['autor', 'groups', 'media'])
                ->get())->unique('id')->values();
        }

        // Hole alle Nachrichten für die Übersichtsseite

        $openReportsCount = 0;
        if (auth()->user()->can('release posts')) {
            $openReportsCount = \App\Model\PostReport::whereNull('resolved_at')->count();
        }

        return view('nachrichten.index', [
            'datum' => Carbon::now(),
            'archiv' => $archiv,
            'nachrichten' => $nachrichten,
            'openReportsCount' => $openReportsCount,
            'filterOptions' => ListFilter::options(auth()->user(), $nachrichten),
        ]);
    }

    /**
     * Show the old News.
     *
     * @return Renderable
     */
    public function postsArchiv($month = null)
    {
        $first_post = (auth()->user()->can('view all')) ? Post::first() : auth()->user()->visiblePosts()->orderBy('updated_at')->first();

        if ($month == null) {
            $month = Carbon::now();
        } else {
            if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
                return redirect(url('/archiv'));
            }
            $month = Carbon::parse($month);
        }

        if (! auth()->user()->can('view all')) {
            $Nachrichten = auth()->user()->visiblePosts()
                ->where('archiv_ab', '<', ($month->copy()->endOfMonth()->greaterThan(Carbon::now())) ? Carbon::now() : $month->copy()->endOfMonth())
                ->where('archiv_ab', '>', $month->copy()->startOfMonth())
                ->where('archiv_ab', '>', auth()->user()->created_at)
                ->orderByDesc('updated_at')->paginate(15);
        } else {
            $Nachrichten = Post::query()
                ->withoutForeignConfidential(auth()->user())
                ->where('archiv_ab', '<=', ($month->copy()->endOfMonth()->greaterThan(Carbon::now())) ? Carbon::now() : $month->copy()->endOfMonth())
                ->where('archiv_ab', '>', $month->copy()->startOfMonth())
                ->orderByDesc('updated_at')
                ->paginate(15);
        }

        return view('archiv.archiv', [
            'nachrichten' => $Nachrichten,
            'user' => auth()->user(),
            'first_post' => $first_post,
        ]);
    }

    public function postsExternal()
    {
        if (! auth()->user()->can('view external offer') or Module::firstWhere(['setting' => 'externe Angebote'])->options['active'] != 1) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Medldung' => 'Aufruf nicht möglich',
            ]);
        }

        $cacheKey = 'posts_external_'.auth()->id().'_v'.Post::cacheVersion();

        $nachrichten = Cache::remember($cacheKey, 1, function () {
            $user = auth()->user();

            if (! $user->can('view all')) {
                $Nachrichten = $user->visiblePosts()
                    ->where('archiv_ab', '>', now())
                    ->where('external', 1)
                    ->orderByDesc('updated_at')
                    ->get();

                if ($user->can('create posts')) {
                    $eigenePosts = Post::query()
                        ->where('author', $user->id)
                        ->whereDate('archiv_ab', '>', Carbon::now()->startOfDay())
                        ->where('external', 1)
                        ->get();
                    $Nachrichten = $Nachrichten->concat($eigenePosts);
                }
            } else {
                $Nachrichten = Post::whereDate('archiv_ab', '>', Carbon::now()->startOfDay())
                    ->where('external', 1)
                    ->orderByDesc('updated_at')
                    ->get();
            }

            $Nachrichten = $Nachrichten->unique('id');

            return $Nachrichten->paginate(30);
        });

        return view('externalPost.index', [
            'nachrichten' => $nachrichten,
            'user' => auth()->user(),
        ]);
    }

    /**
     * @return View|RedirectResponse
     */
    public function create()
    {
        if (! auth()->user()->can('create posts')) {
            return redirect()->to('/home')->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $gruppen = Group::active()->get();
        $external = Cache::remember('external_offers', 120, function () {
            return Module::firstWhere(['setting' => 'externe Angebote'])->options['active'];
        });

        $wp_push = Cache::remember('wp_push_'.auth()->id(), 120, function () {
            if (Module::firstWhere(['setting' => 'Push to WordPress'])->options['active'] == 1 and auth()->user()->can('push to wordpress')) {
                return true;
            }

            return false;
        });

        $data = [
            'gruppen' => $gruppen,
            'external' => $external,
            'wp_push' => $wp_push,
        ];

        // Nutzer können zur bisherigen Ansicht zurückkehren (Einstellung „post_editor“)
        if (PostEditorPreference::current(auth()->user()) === PostEditorPreference::CLASSIC) {
            return view('nachrichten.create_classic', $data);
        }

        // Für die Empfängerzahl bei dringenden Nachrichten: Mitglieder je Gruppe
        $data['groupMembers'] = auth()->user()->can('send urgent message')
            ? $gruppen->load('users:id')->mapWithKeys(fn ($group) => [(string) $group->id => $group->users->pluck('id')->all()])
            : collect();
        $data['remindReadReceipts'] = (bool) (app(\App\Settings\ReminderSetting::class)->include_read_receipts ?? false);

        return view('nachrichten.create', $data);
    }

    public function edit(Post $posts): View|RedirectResponse
    {
        if ($response = $this->denyIfConfidential($posts)) {
            return $response;
        }

        if (! auth()->user()->can('edit posts') and auth()->user()->id != $posts->author) {
            return redirect()->to('/home')->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $gruppen = Group::active()->get();

        if (is_null($posts->rueckmeldung)) {
            $rueckmeldung = new Rueckmeldungen;
        } else {
            $rueckmeldung = $posts->rueckmeldung;
        }

        $external = Cache::remember('external_offers', 120, function () {
            return Module::firstWhere(['setting' => 'externe Angebote'])->options['active'];
        });
        $wp_push = Cache::remember('wp_push_'.auth()->id(), 120, function () {
            if (Module::firstWhere(['setting' => 'Push to WordPress'])->options['active'] == 1 and auth()->user()->can('push to wordpress')) {
                return true;
            }

            return false;
        });

        return view('nachrichten.edit', [
            'gruppen' => $gruppen,
            'post' => $posts,
            'rueckmeldung' => $rueckmeldung,
            'kiosk' => null,
            'external' => $external,
            'wp_push' => $wp_push,
        ]);
    }

    /**
     * @return Factory|RedirectResponse|Redirector|View
     *
     * @throws FileDoesNotExist
     * @throws FileIsTooBig
     */
    public function store(createNachrichtRequest $request)
    {
        $user = $request->user();
        $urgent = $request->input('urgent') == 1;

        if (! $user->can('create posts')) {
            return redirect()->to('/home')->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $post = new Post($request->safe()->except(['files']));
        \App\Support\AudienceField::apply($post, $request);

        // Dringende Nachricht vor dem Speichern prüfen, damit bei Fehlern nichts angelegt wird
        if ($urgent && ($response = $this->rejectUrgent($request, $post, $request->input('header')))) {
            return $response;
        }

        // Dringend heißt: sofort veröffentlichen und senden – ohne Freigabe durch die Leitung
        if ($urgent) {
            $post->released = 1;
        }

        $post->author = $user->id;
        ($post->news == '') ? $post->news = $post->header : null;

        $post->save();

        $gruppen = $request->input('gruppen');
        $gruppen = $this->groupsRepository->getGroups($gruppen);

        $post->groups()->attach($gruppen);
        IndividualRecipients::sync($post, $request);

        if ($urgent) {
            $this->push($post);
        } elseif (! auth()->user()->can('release posts')) {
            $permission = Permission::query()->where('name', 'release posts')->first();

            foreach ($permission?->users ?? [] as $releaseUser) {
                Mail::to($releaseUser->email)->queue(new newUnveroeffentlichterBeitrag($user->name, $post->header));
            }
        } else {
            if ($post->released) {
                $this->push($post);
            }
        }

        // Dateien verarbeiten
        if ($request->hasFile('files')) {

            if ($request->input('collection') == 'files') {
                $post->addAllMediaFromRequest()
                    ->each(fn ($fileAdder) => $fileAdder->toMediaCollection('files'));
            } elseif ($request->input('collection') == 'header') {
                $post->addAllMediaFromRequest()
                    ->each(fn ($fileAdder) => $fileAdder->toMediaCollection('header'));
            } else {
                $post->addAllMediaFromRequest()
                    ->each(fn ($fileAdder) => $fileAdder
                        ->withResponsiveImages()
                        ->toMediaCollection('images'));
            }
        }

        // Weder vertrauliche noch „nur für Schüler“ bestimmte Beiträge auf die öffentliche Homepage
        if ($request->wp_push and ! $post->confidential and ! $post->isStudentOnly() and WordpressRepository::pushAllowedFor($user)) {
            PushPostToWordpress::dispatch($post);
        }

        $Meldung = 'Nachricht wurde erstellt.';

        // Dringende Nachricht (Berechtigung und Passwort wurden oben geprüft): sofort per E-Mail;
        // eine Rückmeldung wird danach in Schritt 2 eingerichtet
        if ($urgent) {
            $sendTo = $this->urgentMailer->send($post, $user);
            $Meldung = 'Dringende Mitteilung veröffentlicht und an '.count($sendTo).' Benutzer per E-Mail gesendet.';
        }

        // Umleitung bei Rückmeldungsbedarf (nicht bei „nur für Schüler“: Rückmeldungen kämen von Eltern)
        switch ($post->isStudentOnly() ? null : $request->input('rueckmeldung')) {
            case 'abfrage':
                return redirect(url('rueckmeldung/create/'.$post->id.'/abfrage'))->with([
                    'type' => 'success',
                    'Meldung' => $Meldung,
                ]);
                break;
            case 'email':
                return view('nachrichten.createRueckmeldung', [
                    'nachricht' => $post,
                    'terminlisten' => collect(),
                ])->with([
                    'type' => 'success',
                    'Meldung' => $Meldung,
                ]);
                break;
            case 'terminliste':
                return redirect(url('rueckmeldung/create/'.$post->id.'/terminliste'))->with([
                    'type' => 'success',
                    'Meldung' => $Meldung,
                ]);
                break;
            case 'poll':
                return view('nachrichten.createPoll', [
                    'nachricht' => $post,
                ])->with([
                    'type' => 'success',
                    'Meldung' => $Meldung,
                ]);
                break;
            case 'bild':
                $rueckmeldung = new Rueckmeldungen([
                    'post_id' => $post->id,
                    'type' => 'bild',
                    'empfaenger' => auth()->user()->email,
                    'ende' => $post->archiv_ab,
                    'text' => ' ',
                ]);
                $rueckmeldung->save();

                return PostDateDetector::suggestionRedirect($post, $urgent ? 'Nachricht und Rückmeldung angelegt. '.$Meldung : 'Nachricht und Rückmeldung angelegt.')
                    ?? redirect(url('post/'.$post->id))->with([
                        'type' => 'success',
                        'Meldung' => $urgent ? 'Nachricht und Rückmeldung angelegt. '.$Meldung : 'Nachricht und Rückmeldung angelegt.',
                    ]);
                break;
            case 'bild_commentable':
                $rueckmeldung = new Rueckmeldungen([
                    'post_id' => $post->id,
                    'type' => 'bild',
                    'commentable' => 1,
                    'empfaenger' => auth()->user()->email,
                    'ende' => $post->archiv_ab,
                    'text' => ' ',
                ]);
                $rueckmeldung->save();

                return PostDateDetector::suggestionRedirect($post, $urgent ? 'Nachricht und Rückmeldung angelegt. '.$Meldung : 'Nachricht und Rückmeldung angelegt.')
                    ?? redirect(url('post/'.$post->id))->with([
                        'type' => 'success',
                        'Meldung' => $urgent ? 'Nachricht und Rückmeldung angelegt. '.$Meldung : 'Nachricht und Rückmeldung angelegt.',
                    ]);
                break;
            case 'commentable':
                $rueckmeldung = new Rueckmeldungen([
                    'post_id' => $post->id,
                    'type' => 'commentable',
                    'commentable' => 1,
                    'empfaenger' => auth()->user()->email,
                    'ende' => $post->archiv_ab,
                    'text' => ' ',
                ]);
                $rueckmeldung->save();

                return PostDateDetector::suggestionRedirect($post, $urgent ? 'Nachricht und Rückmeldung angelegt. '.$Meldung : 'Nachricht und Rückmeldung angelegt.')
                    ?? redirect(url('post/'.$post->id))->with([
                        'type' => 'success',
                        'Meldung' => $urgent ? 'Nachricht und Rückmeldung angelegt. '.$Meldung : 'Nachricht und Rückmeldung angelegt.',
                    ]);
                break;
            default:

                $meldung = $urgent ? 'Nachricht angelegt. '.$Meldung : 'Nachricht angelegt.';

                return PostDateDetector::suggestionRedirect($post, $meldung)
                    ?? redirect(url('post/'.$post->id))->with([
                        'type' => 'success',
                        'Meldung' => $meldung,
                    ]);
                break;

        }
    }

    /**
     * @param  null  $kiosk
     * @return RedirectResponse|Redirector
     *
     * @throws FileDoesNotExist
     * @throws FileIsTooBig
     */
    public function update(Post $posts, editPostRequest $request, $kiosk = null)
    {
        if (! $posts->released) {
            $push = 1;
        } else {
            $push = 0;
        }

        $user = $request->user();

        if ($response = $this->denyIfConfidential($posts)) {
            return $response;
        }

        if (! auth()->user()->can('edit posts') and auth()->user()->id != $posts->author) {
            return redirect()->to('/home')->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $posts->fill($request->safe()->except(['files']));
        \App\Support\AudienceField::apply($posts, $request);

        // Dringende Nachricht vor dem Speichern prüfen, damit bei Fehlern nichts verloren geht
        $urgent = $request->input('urgent') == 1;
        if ($urgent && ($response = $this->rejectUrgent($request, $posts, $posts->header))) {
            return $response;
        }

        // Dringend heißt: sofort veröffentlichen und senden
        if ($urgent) {
            $posts->released = 1;
        }

        $posts->updated_at = $request->input('updated_at');

        if (! is_null($posts->rueckmeldung) and $posts->rueckmeldung->ende->gt($posts->archiv_ab)) {
            $posts->archiv_ab = $posts->rueckmeldung->ende;
        }

        ($posts->news == '') ? $posts->news = $posts->header : null;

        // Bisherige Empfänger merken, damit bei einer bereits veröffentlichten Nachricht
        // nur neu hinzugekommene Personen benachrichtigt werden
        $previousRecipientIds = $push == 0
            ? $posts->load(['users', 'recipientUsers'])->recipients()->pluck('id')->all()
            : [];

        $posts->save();

        // Gruppen

        $gruppen = $request->input('gruppen');
        $gruppen = $this->groupsRepository->getGroups($gruppen);

        $posts->groups()->detach();
        $posts->groups()->attach($gruppen);
        IndividualRecipients::sync($posts, $request);

        if ($request->hasFile('files')) {

            if ($request->input('collection') == 'files') {
                $posts->addAllMediaFromRequest()
                    ->each(fn ($fileAdder) => $fileAdder->toMediaCollection('files'));
            } elseif ($request->input('collection') == 'header') {
                $posts->addAllMediaFromRequest()
                    ->each(fn ($fileAdder) => $fileAdder->toMediaCollection('header'));
            } else {
                $posts->addAllMediaFromRequest()
                    ->each(fn ($fileAdder) => $fileAdder
                        ->withResponsiveImages()
                        ->toMediaCollection('images'));
            }
        }

        // Erst nach dem Speichern der Dateien übertragen, damit neue Bilder mitkommen
        // Weder vertrauliche noch „nur für Schüler“ bestimmte Beiträge auf die öffentliche Homepage
        if ($request->wp_push and ! $posts->confidential and ! $posts->isStudentOnly() and WordpressRepository::pushAllowedFor($user)) {
            PushPostToWordpress::dispatch($posts);
        }

        if ($posts->released and $push == 1) {
            $this->push($posts);
        } elseif ($posts->released) {
            $this->pushToNewRecipients($posts, $previousRecipientIds);
        }

        $Meldung = 'Nachricht bearbeitet';

        // Dringender Versand beim Bearbeiten: Berechtigung und Passwort wurden vor dem Speichern
        // geprüft; der Beitrag ist damit veröffentlicht, die E-Mail geht sofort raus
        if ($urgent) {
            $sendTo = $this->urgentMailer->send($posts, $user);
            $Meldung = 'Nachricht bearbeitet, veröffentlicht und an '.count($sendTo).' Benutzer per E-Mail gesendet.';
        }

        if ($kiosk == 'true') {
            return redirect()->to(url('/kiosk'));
        }

        return redirect(url('post/'.$posts->id))->with([
            'type' => 'success',
            'Meldung' => $Meldung,
        ]);
    }

    /**
     * @param  null  $daily
     * @param  null  $userSend
     * @return RedirectResponse|void
     */
    public function email($daily = null, $userSend = null)
    {
        if ($daily == null) {
            $daily = 'weekly';
        }

        if (is_null($userSend)) {
            // Ohne Nutzer, die die E-Mail-Zusammenfassung abbestellt haben (Einstellungen → Benachrichtigungen);
            // die Abwahl gilt nur mit dem Recht „disable news mail“.
            $users = User::where('benachrichtigung', $daily)->whereDate('lastEmail', '<', Carbon::now())->get();
            $users = $users->whereIn('id', NotificationPreferences::filter(
                $users->pluck('id')->all(), NotificationCategory::NACHRICHTEN, 'mail'
            ));
        } else {
            $users = User::where('id', $userSend)->get();
        }

        $users->load('roles');

        // Abschnitte zu Modulen nur bei aktivem Modul und vorhandenem Modulrecht
        $canElternrat = NotificationAccess::checker('elternrat');
        $canListen = NotificationAccess::checker('listen');
        $canTermine = NotificationAccess::checker('termine');
        $canAgs = NotificationAccess::checker('ags');
        $canPflichtstunden = NotificationAccess::checker('pflichtstunden');

        foreach ($users as $user) {
            if (! $user->can('view all')) {
                $Nachrichten = $user->visiblePosts()->where('archiv_ab', '>', now())->get();
            } else {
                $Nachrichten = Post::query()
                    ->withoutForeignConfidential($user)
                    ->where('updated_at', '>', (! is_null($user->lastEmail) ? $user->lastEmail : $user->created_at))
                    ->where('archiv_ab', '>', Carbon::now())
                    ->get();
            }

            $Nachrichten = $Nachrichten->filter(function ($post) use ($user) {
                if (! is_null($post->archiv_ab) and $post->released == 1 and $post->updated_at->greaterThanOrEqualTo($user->lastEmail) and $post->archiv_ab->greaterThan(Carbon::now())) {
                    return $post;
                }
            })->unique()->sortByDesc('updated_at')->all();

            if (! count($Nachrichten) > 0) {
                $Nachrichten = [];
            }

            // Elternrats-Diskussionen
            if ($user->hasRole('Elternrat') && $canElternrat($user)) {
                $diskussionen = Discussion::whereDate('updated_at', '>=', $user->lastEmail)->get();
            } else {
                $diskussionen = [];
            }

            // Neue Listen
            $listen = $canListen($user)
                ? $user->visibleListen()->where('listen.updated_at', '>=', $user->lastEmail)->where('listen.active', 1)->get()->unique()
                : new \Illuminate\Database\Eloquent\Collection;
            // neue Termine
            $termine = $canTermine($user)
                ? $user->visibleTermine()->where('termine.created_at', '>', $user->lastEmail)->get()->unique()
                : new \Illuminate\Database\Eloquent\Collection;

            // Neue Arbeitsgemeinschaften
            if ($user->can('view GTA') && $canAgs($user)) {
                $arbeitsgemeinschaften = Arbeitsgemeinschaft::query()
                    ->where('created_at', '>', $user->lastEmail)
                    ->whereHas('groups', function ($query) use ($user) {
                        $query->whereIn('groups.id', $user->groups->pluck('id'));
                    })
                    ->get();
                $gta = $arbeitsgemeinschaften->unique();
            } else {
                $gta = [];
            }

            $pflichtstunden = $canPflichtstunden($user) ? $this->pflichtstundenMailData($user) : null;

            // @ToDo neue Dateien

            if (count($Nachrichten) > 0 or count($termine) > 0 or count($listen) > 0 or count($diskussionen) > 0 or count($gta) > 0 or ($pflichtstunden['has_changes'] ?? false)) {
                try {

                    Mail::to($user->email)->queue(new AktuelleInformationen($Nachrichten, $user->name, $diskussionen, $listen, $termine, $gta, $pflichtstunden, $user->id));
                    $user->lastEmail = Carbon::now();
                    $user->save();

                    if (! is_null($userSend)) {
                        return redirect()->back()->with([
                            'type' => 'success',
                            'Meldung' => 'Mail versandt',
                        ]);
                    }
                } catch (Exception $exception) {

                    Log::error('Fehler beim Mailversand', [
                        'user' => $user->id,
                        'email' => $user->email,
                        'Nachrichten' => $Nachrichten,
                        'exception' => $exception,
                    ]);

                    $admin = Role::findByName('Administrator');
                    $admin = $admin->users()->first();

                    $admin->notify(new Push('Fehler beim Mailversand', $exception->getMessage()));

                }
            }
        }
    }

    private function pflichtstundenMailData(User $user): ?array
    {
        if (! $user->can('view Pflichtstunden')) {
            return null;
        }

        $settings = new PflichtstundenSetting;
        $familyService = app(PflichtstundenFamilyService::class);
        [$periodStart, $periodEnd] = $familyService->resolvePeriod(null);
        $summary = $familyService->buildFamilySummaries($periodStart, $periodEnd)
            ->first(fn (array $summary) => in_array($user->id, $summary['user_ids'], true));

        if (! $summary) {
            return null;
        }

        $since = $user->lastEmail ?? $user->created_at;
        $changedEntries = Pflichtstunde::withoutGlobalScope('aktuellerZeitraum')
            ->whereIn('user_id', $summary['user_ids'])
            ->whereBetween('start', [$periodStart, $periodEnd])
            ->where(function ($query) use ($since) {
                $query->where('approved_at', '>', $since)
                    ->orWhere('rejected_at', '>', $since);
            })
            ->orderBy('updated_at')
            ->get()
            ->map(function (Pflichtstunde $entry): array {
                $approved = $entry->approved && $entry->approved_at;

                return [
                    'status' => $approved ? 'bestätigt' : 'abgelehnt',
                    'date' => ($approved ? $entry->approved_at : $entry->rejected_at)?->format('d.m.Y H:i'),
                    'description' => $entry->description,
                    'hours' => round($entry->duration / 60, 2),
                ];
            })
            ->values()
            ->all();

        return [
            'required_hours' => $summary['required_hours'],
            'credited_hours' => round(($summary['opening_balance_minutes'] + $summary['totalMinutes']) / 60, 2),
            'open_hours' => round($summary['openMinutes'] / 60, 2),
            'percent' => $summary['percent'],
            'has_changes' => $changedEntries !== [],
            'changes' => $changedEntries,
        ];
    }

    /**
     * @return void
     */
    public function emailDaily()
    {
        $this->email('daily');
    }

    /**
     * @return RedirectResponse
     */
    public function touch(Post $posts)
    {
        if ($response = $this->denyIfConfidential($posts)) {
            return $response;
        }
        // Vorher ohne Prüfung: jedes Konto konnte fremde (auch nicht sichtbare) Beiträge als eigene Kopie anlegen
        abort_unless(auth()->user()->can('edit posts') || (int) $posts->author === auth()->id(), 403, 'Berechtigung fehlt');

        if ($posts->archiv_ab->lessThan(Carbon::now()->subWeeks(3))) {
            $newPost = $posts->replicate([
                'id',
                'created_at',
                'updated_at',
                'archiv_ab',
                'released',
                'send_at',
                'published_wp_id',
            ]);
            $newPost->archiv_ab = Carbon::now()->addWeeks(2);
            $newPost->updated_at = Carbon::now();
            $newPost->released = 0;
            $newPost->send_at = null;
            $newPost->author = auth()->id();
            $newPost->published_wp_id = null;
            $newPost->save();

            if ($posts->rueckmeldung != null) {
                $rueckmeldung = $posts->rueckmeldung->replicate([
                    'id',
                    'created_at',
                    'updated_at',
                    'post_id',
                ]);
                $rueckmeldung->post_id = $newPost->id;
                $rueckmeldung->ende = $newPost->archiv_ab;
                $rueckmeldung->save();

                if ($posts->rueckmeldung->type == 'abfrage') {
                    foreach ($posts->rueckmeldung->options as $option) {

                        $newOption = $option->replicate();
                        $newOption->rueckmeldung_id = $rueckmeldung->id;
                        $newOption->save();
                    }
                }
            }

        } else {
            $posts->updated_at = Carbon::now();
            $posts->archiv_ab = Carbon::now()->addWeek();
            $posts->save();
        }

        return redirect()->to(url('/'));
    }

    /**
     * @return RedirectResponse|Redirector
     */
    public function release(Post $posts)
    {
        if ($response = $this->denyIfConfidential($posts)) {
            return $response;
        }

        if (! auth()->user()->can('release posts')) {
            return redirect()->to('/home')->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $posts->released = 1;
        $posts->save(['timestamps' => false]);

        if ($posts->released) {
            $this->push($posts);
        }

        return redirect(url('post/'.$posts->id))->with([
            'type' => 'success',
            'Meldung' => 'Nachricht veröffentlicht',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function archiv(Post $posts)
    {
        if ($response = $this->denyIfConfidential($posts)) {
            return $response;
        }

        if (! auth()->user()->can('edit posts')) {
            return redirect()->to('/home')->with([
                'type' => 'danger',
                'Meldung' => 'Berechtigung fehlt',
            ]);
        }

        $posts->update([
            'archiv_ab' => Carbon::now()->subDay(),
        ]);

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Nachricht archiviert',
        ]);
    }

    /**
     * @param  null  $archiv
     * @return mixed
     */
    public function pdf($archiv = null)
    {
        $user = auth()->user();
        $user->load('userRueckmeldung');
        $archivDate = Carbon::now()->endOfDay()->subWeeks();

        if (! $user->can('create posts')) {
            $Nachrichten = $user->visiblePosts()->with('media', 'autor', 'groups', 'rueckmeldung')->get();

            if ($archiv) {
                $Nachrichten = $Nachrichten->filter(function ($nachricht) use ($archivDate) {
                    return $nachricht->updated_at->lessThan($archivDate);
                });
            } else {
                $Nachrichten = $Nachrichten->filter(function ($nachricht) use ($archivDate) {
                    return $nachricht->updated_at->greaterThanOrEqualTo($archivDate);
                });
            }

            $Nachrichten = $Nachrichten->unique()->sortByDesc('updated_at')->paginate(30);
        } else {
            $Nachrichten = Post::withoutForeignConfidential($user)->with('media', 'autor', 'groups', 'rueckmeldung')->get();
            if ($archiv) {
                $Nachrichten = $Nachrichten->filter(fn ($nachricht) => $nachricht->updated_at->lessThan($archivDate))->sortByDesc('updated_at')->unique()->paginate(30);
            } else {
                $Nachrichten = $Nachrichten->filter(fn ($nachricht) => $nachricht->updated_at->greaterThanOrEqualTo($archivDate))->sortByDesc('updated_at')->unique()->paginate(30);
            }
        }

        $pdf = PDF::loadView('pdf.pdf', [
            'nachrichten' => $Nachrichten,
        ]);

        return $pdf->download(Carbon::now()->format('Y-m-d').'_Nachrichten.pdf');
    }

    /**
     * @param  Post  $posts
     * @return RedirectResponse
     */
    public function destroy($post)
    {

        $post = Post::findOrFail($post);

        if ($post->author == auth()->id() or auth()->user()->can('delete posts')) {

            Log::debug('Deleting post', [
                'post_id' => $post->id,
                'author_id' => $post->author,
                'current_user_id' => auth()->id(),
            ]);

            $post->groups()->detach();
            $post->recipientUsers()->detach();
            if (! is_null($post->rueckmeldung())) {
                $post->rueckmeldung()->delete();

            }

            foreach ($post->media as $media) {
                $media->delete();
            }

            $post->delete();



            return redirect()->to('/home')->with([
                'type' => 'success',
                'Meldung' => 'Nachricht gelöscht',
            ]);

        }

        return redirect()->to('/home')->with([
            'type' => 'danger',
            'Meldung' => 'Berechtigung fehlt',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function deleteTrashed($post)
    {
        $post = Post::onlyTrashed()->find($post);

        if (! is_null($post->rueckmeldung()->withTrashed()->first())) {
            $post->rueckmeldung()->forceDelete();
        }

        foreach ($post->media as $media) {
            $media->delete();
        }

        $post->forceDelete();

        return redirect()->back();
    }

    /**
     * @return Application|RedirectResponse|Redirector
     */
    public function storeComment(Post $posts, CommentPostRequest $request)
    {
        if ($response = $this->denyIfConfidential($posts)) {
            return $response;
        }
        // Nur Empfänger eines Beitrags mit freigegebenen Kommentaren (wie die App-API)
        abort_unless($request->user()->can('comment', $posts), 403, 'Kommentare sind für diesen Beitrag nicht möglich.');

        $posts->comment([
            'body' => $request->comment, ],
            auth()->user()
        );

        return redirect(url('post/'.$posts->id));
    }

    // Sendet Push-Nachricht an User

    /**
     * @return RedirectResponse
     */
    /**
     * Benachrichtigt nur Empfänger, die beim Bearbeiten einer bereits veröffentlichten
     * Nachricht (über neue Gruppen oder direkte Freigabe) hinzugekommen sind.
     */
    private function pushToNewRecipients(Post $post, array $previousRecipientIds): void
    {
        $newRecipients = $post->load(['users', 'recipientUsers'])->recipients()
            ->whereNotIn('id', $previousRecipientIds)
            ->values();

        if ($newRecipients->isNotEmpty()) {
            $this->push($post, $newRecipients);
        }
    }

    public function push(Post $post, ?EloquentCollection $recipients = null)
    {
        // Schüler erhalten eine eigene Benachrichtigung (nur Titel), Eltern nie bei „nur für Schüler“.
        if ($recipients === null) {
            \App\Services\Students\StudentNotifier::postReleased($post);
        }

        if ($post->isStudentOnly()) {
            return redirect()->back();
        }

        $User = $recipients ?? $post->load(['users', 'recipientUsers'])->recipients();

        if ($post->external) {
            $header = 'Neues externes Angebot';
        } else {
            $header = 'Neue Nachricht';
        }

        $media = $post->getMedia('header')->first();

        if (! is_null($media)) {

            $icon = url('/image/'.$post->getMedia('header')->first()->id);
        } else {
            if ($this->settings->favicon == 'app_logo.png') {
                $icon = asset('img/'.$this->settings->favicon);
            } else {
                $icon = url('storage/img/'.$this->settings->favicon);
            }
        }

        $notifications = [];

        foreach ($User as $user) {
            $notifications[] = [
                'user_id' => $user->id,
                'title' => $header,
                'message' => $post->header,
                'url' => url('post/'.$post->id),
                'icon' => $icon,
                'type' => ($post->external) ? 'Ex. Angebot' : 'Nachrichten',
                'created_at' => Carbon::now(),
            ];
        }

        Notification::insert($notifications);
        // insert() löst keine Model-Events aus → App- und Browser-Push hier anstoßen.
        PushDispatcher::dispatch(
            $User->pluck('id')->all(),
            $header,
            $post->header,
            url('post/'.$post->id),
            $post->external ? 'Ex. Angebot' : 'Nachrichten'
        );

        return redirect()->back();
    }

    /**
     * @return RedirectResponse
     */
    public function stickPost(Post $post)
    {
        $post->timestamps = false;
        if ($post->sticky) {
            $post->sticky = 0;
        } else {
            $post->sticky = 1;
        }
        $post->save();

        return redirect()->back();
    }

    /**
     * Versendet eine dringende Nachricht per Mail an alle Empfänger des Beitrags
     * (Gruppenmitglieder und direkt freigegebene Personen).
     */
    /**
     * Versendet eine dringende Nachricht sofort an alle Empfänger.
     */
    public function sendMailToRecipients(Post $post): array
    {
        return $this->urgentMailer->send($post, auth()->user());
    }

    /**
     * Prüft vor dem Speichern, ob eine dringende Nachricht versendet werden darf.
     * Gibt bei Fehler die Weiterleitung zurück (Eingaben bleiben erhalten), sonst null.
     */
    private function rejectUrgent(\Illuminate\Http\Request $request, Post $post, ?string $header): ?RedirectResponse
    {
        $user = $request->user();

        $urgentError = match (true) {
            ! $user->can('send urgent message') => 'Berechtigung fehlt für dringende Nachrichten.',
            $post->isStudentOnly() => 'Dringende Nachrichten gehen per E-Mail an Eltern und sind bei „nur Schüler“ nicht möglich.',
            ! Hash::check((string) $request->input('password'), $user->password) => 'Passwort falsch.',
            default => null,
        };

        if ($urgentError === null) {
            return null;
        }

        Log::warning('Fehler beim Versenden dringender Nachricht', [
            'post' => $header,
            'versender' => $user->name,
            'Fehler' => $urgentError,
        ]);

        return redirect()->back()->withInput($request->except('password'))->with([
            'type' => 'danger',
            'Meldung' => $urgentError,
        ]);
    }

    /**
     * Vertrauliche Beiträge sind nur für Autor und Empfänger zugänglich – auch mit
     * „edit posts“, „release posts“ oder „view all“ nicht (Bearbeiten zeigt den Inhalt).
     */
    private function denyIfConfidential(Post $post): ?RedirectResponse
    {
        if (! $post->isHiddenFrom(auth()->user())) {
            return null;
        }

        return redirect()->to('/home')->with([
            'type' => 'danger',
            'Meldung' => 'Dieser Beitrag ist vertraulich.',
        ]);
    }

    public function findPost(Post $post)
    {
        if ($post->external) {
            return redirect(url('/external#'.$post->id));
        }

        if (! is_null($post->archiv_ab) && $post->archiv_ab->lte(Carbon::now())) {
            $month = $post->archiv_ab->format('Y-m');

            return redirect(url('/archiv/'.$month.'#'.$post->id));
        }

        return redirect(url('/nachrichten#'.$post->id));
    }

    /**
     * Lädt einen einzelnen Post als PDF herunter.
     *
     * Zugriffslogik: Nutzer mit „view all"-Berechtigung dürfen alle Posts laden.
     * Alle anderen Nutzer dürfen nur freigegebene Posts abrufen, die sie über eine Gruppe
     * oder als direkt freigegebene Person erhalten.
     */
    public function downloadPdf(Post $post): \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
    {
        $user = auth()->user();

        // Zugriffscheck
        $canAccess = ($user->can('view all') && ! $post->isHiddenFrom($user))
            || ($post->released == 1 && $post->hasRecipient($user))
            || $user->id === $post->author;

        if (! $canAccess) {
            return redirect()->back()->with([
                'type'    => 'danger',
                'Meldung' => 'Keine Berechtigung für diesen Beitrag.',
            ]);
        }

        $post->load(['autor', 'groups', 'rueckmeldung', 'media']);

        $post->news = $this->sanitizeHtmlForPdf($post->news);
        $post->news = $this->embedImagesAsBase64($post->news);

        // Angehängte Bilder (Media Library) als Base64 für das PDF-Template vorbereiten.
        $pdfImages = $post->getMedia('images')
            ->map(function ($media) {
                $path = $media->getPath();
                if (! file_exists($path)) {
                    return null;
                }

                return [
                    'name'      => $media->name,
                    'file_name' => $media->file_name,
                    'mime_type' => $media->mime_type,
                    'src'       => 'data:'.$media->mime_type.';base64,'.base64_encode(file_get_contents($path)),
                ];
            })
            ->filter()
            ->values();

        $pdf = PDF::loadView('pdf.post', [
            'post'      => $post,
            'exportAt'  => Carbon::now(),
            'pdfImages' => $pdfImages,
        ]);

        $pdf->setPaper('A4', 'portrait');

        // Seitenränder: oben genug für den fixen Header, unten für Footer
        $pdf->getDomPDF()->set_option('defaultFont', 'DejaVu Sans');
        $pdf->getDomPDF()->set_option('isHtml5ParserEnabled', true);
        $pdf->getDomPDF()->set_option('isRemoteEnabled', false);

        $filename = Carbon::now()->format('Y-m-d')
            .'_'.str($post->header)->slug()->limit(20)
            .'.pdf';

        return $pdf->download($filename);
    }

    /**
     * Bereinigt HTML-Inhalt für die DomPDF-Ausgabe:
     *  - Entfernt absolute Pixel-Breiten (style="width: Npx") aus Tabellen und Zellen,
     *    damit Tabellen nicht über den Seitenrand hinausragen und abgeschnitten werden.
     *  - Entfernt die CSS-Klasse "overflow-x-auto", die DomPDF dazu verleitet,
     *    Tabelleninhalte beim Seitenumbruch zu clippen.
     */
    private function sanitizeHtmlForPdf(string $html): string
    {
        if (empty($html)) {
            return $html;
        }

        // Pixel-Breiten in style-Attributen entfernen (z. B. style="width: 1644px;")
        // Betrifft table, td, th, div, section – also alle Block-Elemente.
        $html = preg_replace(
            '/(<(?:table|td|th|div|section|col|colgroup)[^>]*)\bwidth\s*:\s*\d+(?:\.\d+)?px\s*;?\s*/i',
            '$1',
            $html
        );

        // Leere style-Attribute aufräumen
        $html = preg_replace('/\s+style\s*=\s*["\']["\']/', '', $html);

        // overflow-x-auto Klasse entfernen
        $html = preg_replace_callback(
            '/\bclass\s*=\s*(["\'])([^"\']*)\1/i',
            function (array $m) {
                $classes = preg_replace('/\boverflow-x-auto\b/', '', $m[2]);
                $classes = trim(preg_replace('/\s+/', ' ', $classes));

                return $classes !== '' ? 'class=' . $m[1] . $classes . $m[1] : '';
            },
            $html
        );

        return $html;
    }

    /**
     * Ersetzt <img src="URL"> im HTML durch Base64-Data-URIs, damit DomPDF
     * (isRemoteEnabled=false) die Bilder trotzdem rendern kann.
     */
    private function embedImagesAsBase64(string $html): string
    {
        if (empty($html)) {
            return $html;
        }

        return preg_replace_callback(
            '/<img([^>]*?)\ssrc\s*=\s*(["\'])([^"\']+)\2([^>]*)>/i',
            function (array $m) {
                $base64Src = $this->resolveImageSrcToBase64($m[3]);
                if ($base64Src !== null) {
                    return '<img'.$m[1].' src="'.$base64Src.'"'.$m[4].'>';
                }

                return $m[0]; // Unverändert lassen, wenn nicht auflösbar
            },
            $html
        );
    }

    /**
     * Versucht eine Bild-URL in eine Base64-Data-URI aufzulösen.
     * Unterstützt:
     *  - /image/{id}        → Spatie Media by ID
     *  - /api/file/{uuid}   → Spatie Media by UUID
     *  - /api/image/{id}    → Spatie Media by ID
     *  - Absolute App-URLs  → werden auf relative Pfade reduziert
     *  - Lokale public/-Pfade
     */
    private function resolveImageSrcToBase64(string $src): ?string
    {
        // Absoluten App-URL-Prefix entfernen
        $appUrl = rtrim(config('app.url'), '/');
        if (str_starts_with($src, $appUrl)) {
            $src = substr($src, strlen($appUrl));
        }

        // /image/{id}
        if (preg_match('#^/image/(\d+)(?:\?.*)?$#', $src, $m)) {
            return $this->mediaToBase64ById((int) $m[1]);
        }

        // /api/image/{id}
        if (preg_match('#^/api/image/(\d+)(?:\?.*)?$#', $src, $m)) {
            return $this->mediaToBase64ById((int) $m[1]);
        }

        // /api/file/{uuid}
        if (preg_match('#^/api/file/([0-9a-f\-]{36})(?:\?.*)?$#i', $src, $m)) {
            return $this->mediaToBase64(\Spatie\MediaLibrary\MediaCollections\Models\Media::where('uuid', $m[1])->first());
        }

        // Lokale public/-Pfade (z. B. /img/logo.png) – nur Rasterbilder, die wirklich unterhalb von public/ liegen
        // (vorher ließ sich mit „/../.env“ jede Datei des Servers ins PDF einbetten)
        if (str_starts_with($src, '/')) {
            $base = realpath(public_path());
            $path = realpath(public_path((string) strtok($src, '?')));

            if ($base && $path && str_starts_with($path, $base.DIRECTORY_SEPARATOR) && is_file($path)) {
                $mime = mime_content_type($path) ?: '';

                if ($this->isRasterImage($mime)) {
                    return 'data:'.$mime.';base64,'.base64_encode(file_get_contents($path));
                }
            }
        }

        return null;
    }

    private function mediaToBase64ById(int $id): ?string
    {
        return $this->mediaToBase64(\Spatie\MediaLibrary\MediaCollections\Models\Media::find($id));
    }

    /**
     * Bild nur einbetten, wenn der abrufende Nutzer es auch direkt sehen dürfte
     * (sonst ließen sich fremde Dateien über eine Bild-URL im Beitragstext ins PDF ziehen).
     */
    private function mediaToBase64(?\Spatie\MediaLibrary\MediaCollections\Models\Media $media): ?string
    {
        $user = auth()->user();

        if (! $media
            || ! $user
            || ! \App\Services\App\MediaAccess::canView($user, $media)
            || ! $this->isRasterImage((string) $media->mime_type)
            || ! file_exists($media->getPath())) {
            return null;
        }

        return 'data:'.$media->mime_type.';base64,'.base64_encode(file_get_contents($media->getPath()));
    }

    private function isRasterImage(string $mime): bool
    {
        $mime = strtolower($mime);

        return str_starts_with($mime, 'image/') && ! str_contains($mime, 'svg');
    }
}
