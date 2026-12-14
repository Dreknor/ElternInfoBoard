<?php

namespace App\Http\Controllers;

use App\Model\ActiveDisease;
use App\Model\Child;
use App\Model\Conversation;
use App\Model\Link;
use App\Model\Losung;
use App\Model\Module;
use App\Model\Post;
use App\Model\ReadReceipts;
use App\Model\Reinigung;
use App\Model\Rueckmeldungen;
use App\Model\Termin;
use App\Model\UserRueckmeldungen;
use App\Services\App\Modules;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            'auth',
        ];
    }

    /**
     * Show the application dashboard.
     *
     * @return View
     */
    public function index()
    {
        // Cache-Schlüssel basierend auf User-ID
        $userId = auth()->id();

        // Hole nur die neuesten 5 Nachrichten mit optimiertem Eager Loading
        if (auth()->user()->can('view all')) {
            $nachrichten = Post::query()
                ->withoutForeignConfidential(auth()->user())
                ->releasedFor(auth()->user())
                ->select(['id', 'header', 'news', 'created_at'])
                ->where(function ($query) {
                    $query->whereNull('archiv_ab')
                        ->orWhere('archiv_ab', '>', Carbon::now());
                })
                ->without(['rueckmeldung']) // Deaktiviere automatisches Laden
                ->withExists('rueckmeldung') // Prüfe nur Existenz
                ->orderBy('created_at', 'desc')
                ->take(5)
                ->get();

            $termine = Termin::query()
                ->select(['id', 'terminname', 'start', 'ende', 'fullDay'])
                ->where('start', '>=', Carbon::today())
                ->notHiddenFor($userId)
                ->orderBy('start')
                ->take(5)
                ->get();

        } else {
            // Über Gruppen oder als direkt freigegebene Person (EXISTS, keine Duplikate)
            $nachrichten = Post::query()
                ->select(['posts.id', 'posts.header', 'posts.news', 'posts.created_at'])
                ->where('posts.released', 1)
                ->where(function ($query) {
                    $query->whereNull('posts.archiv_ab')
                        ->orWhere('posts.archiv_ab', '>', Carbon::now());
                })
                ->forRecipient($userId)
                ->without(['rueckmeldung']) // Deaktiviere automatisches Laden
                ->withExists('rueckmeldung') // Prüfe nur Existenz
                ->orderBy('posts.created_at', 'desc')
                ->take(5)
                ->get();

            $termine = Termin::query()
                ->select(['termine.id', 'termine.terminname', 'termine.start', 'termine.ende', 'termine.fullDay'])
                ->where('termine.start', '>=', Carbon::today())
                ->forRecipient($userId)
                ->notHiddenFor($userId)
                ->orderBy('termine.start')
                ->take(5)
                ->get();
        }

        // Eigene Reinigungsdienste: eigenes Widget + Eintrag bei den nächsten Terminen
        $reinigungen = Reinigung::upcomingForFamily(auth()->user(), Carbon::now()->addWeeks(4)->endOfWeek());
        $termine = $termine
            ->concat($reinigungen->map->toTermin())
            ->sortBy('start')
            ->take(5)
            ->values();

        // Hole die heutige Losung (nur notwendige Felder)
        $losung = Losung::select(['date', 'Losungstext', 'Losungsvers', 'Lehrtext', 'Lehrtextvers'])
            ->whereDate('date', Carbon::today())
            ->first();

        // Kinder, die der Benutzer verwalten darf (FamilyResolver: legacy = eigene + sorg2-Partner,
        // child_centric = direkte Beziehung mit Verwaltungsrecht)
        $currentUser = auth()->user();

        // CheckIn-Status nur anzeigen, wenn das Care-Modul (Anwesenheitsliste) aktiv ist
        $careModuleActive = (bool) (Module::where('setting', 'Anwesenheitsliste')->first()?->options['active'] ?? false);

        $careChildrenQuery = app(\App\Services\Family\FamilyResolver::class)
            ->childrenQuery($currentUser, \App\Enums\GuardianRight::Manage)
            ->select(['children.id', 'children.first_name', 'children.last_name', 'children.group_id', 'children.class_id'])
            ->with([
                'group:id,name',
                'checkIns' => function ($query) {
                    $query->select(['id', 'child_id', 'date', 'checked_in', 'checked_out', 'should_be', 'updated_at'])
                        ->whereDate('date', Carbon::today());
                },
                'krankmeldungen' => function ($query) {
                    $query->select(['id', 'child_id', 'start', 'ende'])
                        ->whereDate('start', '<=', Carbon::today())
                        ->whereDate('ende', '>=', Carbon::today());
                },
                // Notiz für heute (Schnellerfassung auf der Kinder-Karte)
                'notice' => function ($query) {
                    $query->select(['id', 'child_id', 'date', 'notice'])
                        ->whereDate('date', Carbon::today());
                },
                // Tagesaktuelle und regelmäßige (wochentagsbasierte) Schickzeiten für heute;
                // die Auswahl übernimmt Child::getSchickzeitenForToday().
                'schickzeiten' => function ($query) {
                    $query->select(['id', 'child_id', 'type', 'weekday', 'specific_date', 'time', 'time_ab', 'time_spaet'])
                        ->where(function ($q) {
                            $q->whereDate('specific_date', Carbon::today())
                                ->orWhere(function ($q) {
                                    $q->whereNull('specific_date')
                                        ->where('weekday', Carbon::today()->dayOfWeek);
                                });
                        })
                        ->orderBy('specific_date', 'desc');
                }
            ])
            ->orderBy('first_name');

        // clone: care() verändert den Builder, sonst würde der Fallback ebenfalls gefiltert
        $careChildren = $careModuleActive ? (clone $careChildrenQuery)->care()->get() : collect();

        // Fallback: Kinder ohne Betreuungszuordnung, die heute krankgemeldet sind
        if ($careModuleActive && $careChildren->isEmpty()) {
            $careChildren = $careChildrenQuery
                ->whereHas('krankmeldungen', function ($query) {
                    $query->whereDate('start', '<=', Carbon::today())
                        ->whereDate('ende', '>=', Carbon::today());
                })
                ->get();
        }

        // Aktive meldepflichtige Erkrankungen abrufen
        $activeDiseases = Cache::remember('active_diseases', 60 * 5, function () {
            return ActiveDisease::query()
                ->select(['id', 'disease_id', 'start', 'end', 'active'])
                ->where('active', true)
                ->whereDate('end', '>=', Carbon::now())
                ->with('disease:id,name')
                ->get();
        });

        // Erkrankungen-Widget: manage diseases sieht alle (auch unveröffentlichte), see disease nur veröffentlichte
        $dashboardDiseasesWidget = null;
        if (auth()->user()->can('manage diseases')) {
            $dashboardDiseasesWidget = Cache::remember("dashboard_diseases_all_{$userId}", 60 * 5, function () {
                return ActiveDisease::query()
                    ->select(['id', 'disease_id', 'start', 'end', 'active', 'comment'])
                    ->whereDate('end', '>=', Carbon::now())
                    ->with('disease:id,name')
                    ->orderByDesc('active')
                    ->orderByDesc('start')
                    ->get();
            });
        } elseif (auth()->user()->can('see diseases')) {
            $dashboardDiseasesWidget = $activeDiseases;
        }

        // Prüfe auf offene Anwesenheitsabfragen für die Kinder des Benutzers
        $openAttendanceSurveys = false;
        if ($careChildren->count() > 0) {
            $childIds = $careChildren->pluck('id')->toArray();

            // Cache den Check für offene Surveys
            $openAttendanceSurveys = Cache::remember("open_surveys_{$userId}", 60, function () use ($childIds) {
                $openSurveys = \App\Model\ChildCheckIn::query()
                    ->whereIn('child_id', $childIds)
                    // Offen = noch unbeantwortet (null); false heißt „abgemeldet“.
                    // Gleiche Bedingung wie die Aufgaben der App (TodoService).
                    ->whereNull('should_be')
                    ->whereDate('date', '>', Carbon::today())
                    ->where(function ($query) {
                        $query->whereNull('lock_at')
                            ->orWhereDate('lock_at', '>=', Carbon::today());
                    })
                    ->exists(); // exists() ist schneller als count() > 0

                return $openSurveys;
            });
        }

        // ── Offene Rückmeldungen für diesen Benutzer ──────────
        $pendingFeedback = $this->getPendingFeedbackForUser($userId);

        // ── Rückmeldestatus für Autoren/Lehrkräfte ──────────────
        $authorFeedbackStats = null;
        if (auth()->user()->can('manage rueckmeldungen') || auth()->user()->can('edit posts')) {
            $authorFeedbackStats = $this->getAuthorFeedbackStats($userId);
        }

        // ── Ungelesene Chat-Nachrichten ──────────────────────────
        $unreadConversations = collect();
        if (auth()->user()->can('use messenger')) {
            $unreadConversations = $this->getUnreadConversations($userId);
        }

        // ── Links (Modul „Links“): auf der Startseite angeheftete Links ──
        $dashboardLinks = Modules::isActiveFor(auth()->user(), 'Links')
            ? Link::query()->visibleTo(auth()->user())->where('pinned', true)->ordered()->limit(12)->get()
            : collect();

        return view('dashboard.index', [
            'dashboardLinks' => $dashboardLinks,
            'nachrichten' => $nachrichten,
            'termine' => $termine,
            'reinigungen' => $reinigungen,
            'losung' => $losung,
            'datum' => Carbon::now(),
            'careChildren' => $careChildren,
            'activeDiseases' => $activeDiseases,
            'openAttendanceSurveys' => $openAttendanceSurveys,
            'pendingFeedback' => $pendingFeedback,
            'authorFeedbackStats' => $authorFeedbackStats,
            'unreadConversations' => $unreadConversations,
            'dashboardDiseasesWidget' => $dashboardDiseasesWidget,
            // Freigabe der ElternInfo-App: Hinweis nur für Admins
            'appServerNotice' => auth()->user()->can('edit settings') ? app(\App\Services\App\AppServerList::class)->adminNotice() : null,
            'schickzeitenSetting' => $careChildren->isNotEmpty() ? new \App\Settings\SchickzeitenSetting : null,
        ]);
    }

    /**
     * Holt offene Pflicht-Rückmeldungen und Lesebestätigungen für den Benutzer.
     */
    private function getPendingFeedbackForUser(int $userId): \Illuminate\Support\Collection
    {
        return Cache::remember("pending_feedback_{$userId}", 120, function () use ($userId) {
            $pending = collect();

            // A) Pflicht-Rückmeldungen ohne Antwort (über Gruppen oder direkte Freigabe)
            $pflichtRueckmeldungen = Rueckmeldungen::where('pflicht', true)
                ->nichtBeendet()
                ->whereNotNull('ende')
                ->whereDate('ende', '>=', now()->startOfDay())
                ->whereHas('post', function ($q) use ($userId) {
                    $q->where('released', 1)
                        ->where(function ($q2) {
                            $q2->whereNull('archiv_ab')
                                ->orWhere('archiv_ab', '>', now()->subDays(7));
                        })
                        ->forRecipient($userId);
                })
                ->with('post:id,header,archiv_ab')
                ->get();

            foreach ($pflichtRueckmeldungen as $rm) {
                $hasResponded = UserRueckmeldungen::where('post_id', $rm->post_id)
                    ->where('users_id', $userId)
                    ->exists();

                if (!$hasResponded && $rm->post) {
                    $pending->push([
                        'post_id' => $rm->post_id,
                        'header' => $rm->post->header,
                        'deadline' => $rm->ende,
                        'is_overdue' => $rm->ende->isPast(),
                        'type' => 'rueckmeldung',
                    ]);
                }
            }

            // B) Unbestätigte Lesebestätigungen
            $readReceiptPosts = Post::where('read_receipt', true)
                ->where('released', 1)
                ->where(function ($q) {
                    $q->whereNull('archiv_ab')
                        ->orWhere('archiv_ab', '>', now()->subDays(7));
                })
                ->forRecipient($userId)
                ->whereDoesntHave('receipts', function ($q) use ($userId) {
                    $q->where('user_id', $userId)->whereNotNull('confirmed_at');
                })
                ->select(['id', 'header', 'read_receipt', 'read_receipt_deadline', 'read_receipt_scope', 'archiv_ab'])
                ->get();

            // Offen nur, wenn nicht schon durch Familie bzw. Bezugsperson des Kindes erledigt
            $openReceiptIds = app(\App\Services\ReadReceiptStatusService::class)->openPostIds(auth()->user(), $readReceiptPosts);
            $readReceiptPosts = $readReceiptPosts->whereIn('id', $openReceiptIds);

            foreach ($readReceiptPosts as $post) {
                $deadline = $post->read_receipt_deadline ?? $post->archiv_ab;
                if ($deadline) {
                    $pending->push([
                        'post_id' => $post->id,
                        'header' => $post->header,
                        'deadline' => $deadline,
                        'is_overdue' => $deadline->isPast(),
                        'type' => 'lesebestaetigung',
                    ]);
                }
            }

            // Sortieren: überfällige zuerst, dann nach Frist
            return $pending->sortBy([
                ['is_overdue', 'desc'],
                ['deadline', 'asc'],
            ])->values();
        });
    }

    /**
     * Holt Rückmeldestatus-Statistiken für Posts des Autors/Lehrkraft.
     */
    private function getAuthorFeedbackStats(int $userId): \Illuminate\Support\Collection
    {
        return Cache::remember("author_feedback_stats_{$userId}", 120, function () use ($userId) {
            $posts = Post::where('author', $userId)
                ->where('released', 1)
                ->where(function ($q) {
                    $q->whereNull('archiv_ab')
                        ->orWhere('archiv_ab', '>', now()->subDays(7));
                })
                ->whereHas('rueckmeldung', fn ($q) => $q->where('pflicht', true)->nichtBeendet())
                ->with(['rueckmeldung', 'userRueckmeldung', 'users', 'recipientUsers'])
                ->take(5)
                ->orderBy('created_at', 'desc')
                ->get();

            return $posts->map(function ($post) {
                $total = $post->recipients()->count();
                $responded = $post->userRueckmeldung->unique('users_id')->count();
                $deadline = $post->rueckmeldung?->ende;
                $overdue = 0;

                if ($deadline && $deadline->isPast()) {
                    $overdue = $total - $responded;
                }

                return [
                    'post_id' => $post->id,
                    'header' => $post->header,
                    'total' => $total,
                    'responded' => $responded,
                    'overdue' => max(0, $overdue),
                    'deadline' => $deadline,
                ];
            })->filter(fn ($s) => $s['total'] > 0);
        });
    }

    /**
     * Holt Konversationen mit ungelesenen Nachrichten für den Benutzer.
     */
    private function getUnreadConversations(int $userId): \Illuminate\Support\Collection
    {
        return Cache::remember("unread_conversations_{$userId}", 60, function () use ($userId) {
            $blocked = \App\Model\MessengerBlock::blockedIds($userId);
            $conversations = Conversation::forUser($userId)
                ->where('is_active', true)
                ->with([
                    'users' => fn ($q) => $q->select('users.id', 'users.name'),
                    'latestMessage' => fn ($q) => $q->select(
                        'messages.id',
                        'messages.conversation_id',
                        'messages.body',
                        'messages.created_at',
                        'messages.sender_id',
                    ),
                ])
                ->get();

            return $conversations
                ->map(function (Conversation $conv) use ($userId, $blocked) {
                    $unread = $conv->unreadCountFor($userId);
                    if ($unread === 0) {
                        return null;
                    }
                    return [
                        'id'           => $conv->id,
                        'name'         => $conv->displayNameFor($userId),
                        'unread'       => $unread,
                        // Vorschau ausblenden, wenn die letzte Nachricht von einer blockierten Person stammt (B-2)
                        'last_message' => in_array((int) $conv->latestMessage?->sender_id, $blocked, true) ? null : $conv->latestMessage?->body,
                        'last_at'      => $conv->latestMessage?->created_at,
                    ];
                })
                ->filter()
                ->sortByDesc('unread')
                ->values();
        });
    }
}
