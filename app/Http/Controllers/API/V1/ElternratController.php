<?php

namespace App\Http\Controllers\API\V1;

use App\Model\Comment;
use App\Model\Discussion;
use App\Model\ElternratEvent;
use App\Model\ElternratTask;
use App\Model\EventAttendee;
use App\Model\Group;
use App\Model\User;
use App\Services\App\HtmlSanitizer;
use App\Services\App\MediaAccess;
use App\Support\Uploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Models\Role;

/**
 * Elternratsbereich für die App (B-73): Themen, Termine, Aufgaben und Dateien.
 *
 * Rechte wie im Web (`App\Http\Controllers\ElternratController` & Co.): alle mit `view elternrat`
 * lesen, schreiben Themen und Kommentare, legen Aufgaben und Termine an und laden Dateien hoch.
 * Löschen fremder Inhalte nur mit `delete elternrat file`.
 *
 * @group Seiten & Elternrat
 */
class ElternratController extends ApiController
{
    /**
     * Übersicht: Themen, kommende Termine, offene Aufgaben (alle, nicht nur eigene), Dateien je Ordner.
     *
     * `aufgaben` (nur eigene offene) bleibt für ältere App-Versionen erhalten.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->viewer($request);
        $manage = $this->canManage($user);

        $themen = Discussion::query()->with('author:id,name')->withCount('comments')
            ->orderByDesc('sticky')->orderByDesc('updated_at')->limit(50)->get();

        $events = ElternratEvent::query()->where('end_time', '>=', now()->startOfDay())
            ->with(['attendees' => fn ($q) => $q->where('user_id', $user->id)])
            ->orderBy('start_time')->limit(20)->get();

        // Offene Aufgaben zuerst, erledigte der letzten 30 Tage danach
        $tasks = ElternratTask::query()->with(['assignedUser:id,name', 'creator:id,name'])
            ->where(fn ($q) => $q->where('status', '!=', 'completed')
                ->orWhere('completed_at', '>=', now()->subDays(30)))
            ->orderByRaw("CASE WHEN status = 'completed' THEN 1 ELSE 0 END")
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')
            ->limit(100)->get();

        return response()->json(['data' => [
            'permissions' => ['manage' => $manage],
            'themen' => $themen->map(fn (Discussion $d) => [
                'id' => $d->id,
                'header' => $d->header,
                'excerpt' => mb_strimwidth(trim(html_entity_decode(strip_tags((string) $d->text))), 0, 200, '…'),
                'author' => $d->author?->name,
                'own' => (int) $d->owner === $user->id,
                'sticky' => (bool) $d->sticky,
                'comments_count' => $d->comments_count,
                'updated_at' => $d->updated_at?->toIso8601String(),
            ]),
            'termine' => $events->map(fn (ElternratEvent $e) => $this->presentEvent($e, $user)),
            'aufgaben' => $tasks->where('assigned_to', $user->id)->where('status', '!=', 'completed')->values()
                ->map(fn (ElternratTask $t) => $this->presentTask($t, $user, $manage)),
            'tasks' => $tasks->map(fn (ElternratTask $t) => $this->presentTask($t, $user, $manage)),
            'members' => $this->members()->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'dateien' => $this->directories($manage),
        ]]);
    }

    /**
     * Thema mit Kommentaren.
     *
     * `text` ist der Text ohne Formatierung; `text_editable` = false, wenn das Thema Formatierungen
     * aus der Website enthält, die beim Bearbeiten in der App verloren gingen.
     */
    public function show(Request $request, Discussion $discussion): JsonResponse
    {
        $user = $this->viewer($request);
        $manage = $this->canManage($user);
        $discussion->load(['author:id,name', 'comments.creator']);

        return response()->json(['data' => [
            'id' => $discussion->id,
            'header' => $discussion->header,
            'html' => HtmlSanitizer::clean((string) $discussion->text),
            'text' => self::toPlain((string) $discussion->text),
            'text_editable' => self::isSimple((string) $discussion->text),
            'author' => $discussion->author?->name,
            'sticky' => (bool) $discussion->sticky,
            'updated_at' => $discussion->updated_at?->toIso8601String(),
            'can_edit' => $this->canEdit($user, $discussion),
            'can_delete' => $manage,
            'comments' => $discussion->comments->sortBy('created_at')->values()->map(fn ($c) => [
                'id' => $c->id,
                'body' => $c->body,
                'author' => $c->creator?->name ?? 'Unbekannt',
                'own' => (int) $c->creator_id === $user->id,
                'can_delete' => (int) $c->creator_id === $user->id || $manage,
                'created_at' => $c->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    /**
     * Neues Thema. Der Text ist einfacher Text (Absätze durch Leerzeilen).
     *
     * @bodyParam header string required
     * @bodyParam text string required
     * @bodyParam sticky boolean Oben anheften.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $this->viewer($request);
        $data = $this->validateDiscussion($request);

        $discussion = Discussion::create([
            'header' => $data['header'],
            'text' => self::toHtml($data['text']),
            'owner' => $user->id,
            'sticky' => (bool) ($data['sticky'] ?? false),
        ]);

        return response()->json(['message' => 'Thema erstellt.', 'data' => ['id' => $discussion->id]], 201);
    }

    /** Thema bearbeiten (Verfasser oder `delete elternrat file`), nur ohne Website-Formatierungen. */
    public function update(Request $request, Discussion $discussion): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless($this->canEdit($user, $discussion), 403, 'Nur die Verfasserin bzw. der Verfasser kann das Thema bearbeiten.');
        abort_unless(self::isSimple((string) $discussion->text), 409, 'Das Thema enthält Formatierungen. Bitte bearbeiten Sie es auf der Website.');
        $data = $this->validateDiscussion($request);

        $discussion->update([
            'header' => $data['header'],
            'text' => self::toHtml($data['text']),
            'sticky' => (bool) ($data['sticky'] ?? $discussion->sticky),
        ]);

        return response()->json(['message' => 'Änderungen gespeichert.']);
    }

    /** Thema samt Kommentaren löschen (wie im Web nur mit `delete elternrat file`). */
    public function destroy(Request $request, Discussion $discussion): JsonResponse
    {
        abort_unless($this->canManage($this->viewer($request)), 403, 'Berechtigung fehlt.');
        $discussion->comments()->delete();
        $discussion->delete();

        return response()->json(['message' => 'Thema gelöscht.']);
    }

    /** Thema kommentieren. */
    public function comment(Request $request, Discussion $discussion): JsonResponse
    {
        $user = $this->viewer($request);
        $request->validate(['body' => 'required|string|max:5000']);
        $discussion->comment(['body' => $request->body], $user);

        return response()->json(['message' => 'Kommentar gespeichert.'], 201);
    }

    /** Kommentar zu einem Thema löschen: eigene oder mit `delete elternrat file`. */
    public function destroyComment(Request $request, Comment $comment): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless($comment->commentable_type === Discussion::class, 404);
        abort_unless((int) $comment->creator_id === $user->id || $this->canManage($user), 403);
        $comment->delete();

        return response()->json(['message' => 'Kommentar gelöscht.']);
    }

    /**
     * Zu- oder Absage zu einem Termin.
     *
     * @bodyParam status string required accepted|declined|maybe
     */
    public function attendance(Request $request, ElternratEvent $event): JsonResponse
    {
        $user = $this->viewer($request);
        $data = $request->validate(['status' => 'required|in:accepted,declined,maybe', 'comment' => 'nullable|string|max:500']);
        EventAttendee::updateOrCreate(['event_id' => $event->id, 'user_id' => $user->id], $data);

        return response()->json(['message' => 'Teilnahme gespeichert.']);
    }

    /** Termin anlegen. */
    public function storeEvent(Request $request): JsonResponse
    {
        $user = $this->viewer($request);
        $event = ElternratEvent::create($this->validateEvent($request) + ['created_by' => $user->id]);

        return response()->json(['message' => 'Termin erstellt.', 'data' => $this->presentEvent($event->load('attendees'), $user)], 201);
    }

    /** Termin ändern (Ersteller, Rolle Elternrat oder `delete elternrat file`). */
    public function updateEvent(Request $request, ElternratEvent $event): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless($event->canBeManagedBy($user), 403, 'Keine Berechtigung.');
        $event->update($this->validateEvent($request));

        return response()->json(['message' => 'Termin aktualisiert.']);
    }

    public function destroyEvent(Request $request, ElternratEvent $event): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless($event->canBeManagedBy($user), 403, 'Keine Berechtigung.');
        $event->delete();

        return response()->json(['message' => 'Termin gelöscht.']);
    }

    /**
     * Aufgabe anlegen.
     *
     * @bodyParam priority string required low|medium|high
     */
    public function storeTask(Request $request): JsonResponse
    {
        $user = $this->viewer($request);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'assigned_to' => 'nullable|integer|exists:users,id',
            'priority' => 'required|in:low,medium,high',
            'due_date' => 'nullable|date',
        ]);

        $task = ElternratTask::create($data + ['created_by' => $user->id, 'status' => 'open']);

        return response()->json([
            'message' => 'Aufgabe erstellt.',
            'data' => $this->presentTask($task->load(['assignedUser:id,name', 'creator:id,name']), $user, $this->canManage($user)),
        ], 201);
    }

    /**
     * Status einer Aufgabe ändern (wie im Web für alle im Elternrat).
     *
     * @bodyParam status string required open|in_progress|completed
     */
    public function updateTask(Request $request, ElternratTask $task): JsonResponse
    {
        $this->viewer($request);
        $data = $request->validate(['status' => 'required|in:open,in_progress,completed']);

        if ($data['status'] === 'completed') {
            $task->markAsCompleted();
        } else {
            $task->update(['status' => $data['status'], 'completed_at' => null]);
        }

        return response()->json(['message' => 'Status aktualisiert.']);
    }

    public function destroyTask(Request $request, ElternratTask $task): JsonResponse
    {
        $user = $this->viewer($request);
        abort_unless((int) $task->created_by === $user->id || $this->canManage($user), 403, 'Keine Berechtigung.');
        $task->delete();

        return response()->json(['message' => 'Aufgabe gelöscht.']);
    }

    /**
     * Datei in einen Ordner des Elternrats hochladen (Ordner aus `ELTERNRAT_DIRS`).
     *
     * @bodyParam file file required
     * @bodyParam directory string required
     */
    public function storeFile(Request $request): JsonResponse
    {
        $this->viewer($request);
        $request->validate([
            'file' => ['required', ...Uploads::fileRules()],
            'directory' => ['required', 'string', Rule::in($this->directoryNames())],
        ]);

        $group = $this->group();
        abort_unless($group, 409, 'Für den Elternrat ist keine Gruppe „Elternrat“ eingerichtet.');
        $media = $group->addMediaFromRequest('file')->toMediaCollection($request->input('directory'));

        return response()->json(['message' => 'Datei gespeichert.', 'data' => $this->presentFile($media, $this->canManage($request->user()))], 201);
    }

    /** Datei des Elternrats löschen (`delete elternrat file`). */
    public function destroyFile(Request $request, int $media): JsonResponse
    {
        abort_unless($this->canManage($this->viewer($request)), 403, 'Berechtigung fehlt.');
        $group = $this->group();
        $file = Media::query()->whereKey($media)
            ->where('model_type', (new Group)->getMorphClass())
            ->where('model_id', $group?->id)
            ->firstOrFail();
        $file->delete();

        return response()->json(['message' => 'Datei gelöscht.']);
    }

    // ── Hilfen ────────────────────────────────────────────────────────────────

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->can('view elternrat'), 403);

        return $user;
    }

    private function canManage(User $user): bool
    {
        return $user->can('delete elternrat file');
    }

    private function canEdit(User $user, Discussion $discussion): bool
    {
        return (int) $discussion->owner === $user->id || $this->canManage($user);
    }

    /** @return array{header: string, text: string, sticky?: bool} */
    private function validateDiscussion(Request $request): array
    {
        return $request->validate([
            'header' => 'required|string|max:255',
            'text' => 'required|string|max:20000',
            'sticky' => 'sometimes|boolean',
        ]);
    }

    private function validateEvent(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'start_time' => 'required|date',
            'end_time' => 'required|date|after:start_time',
            'location' => 'nullable|string|max:255',
            'send_reminder' => 'sometimes|boolean',
            'reminder_hours' => 'sometimes|integer|min:1|max:168',
        ]);
        $data['send_reminder'] = $request->boolean('send_reminder');

        return $data;
    }

    private function presentEvent(ElternratEvent $e, User $user): array
    {
        return [
            'id' => $e->id,
            'title' => $e->title,
            'description' => $e->description,
            'location' => $e->location,
            'start' => $e->start_time?->toIso8601String(),
            'end' => $e->end_time?->toIso8601String(),
            'my_status' => $e->attendees->firstWhere('user_id', $user->id)?->status,
            'accepted' => $e->acceptedCount(),
            'can_manage' => $e->canBeManagedBy($user),
        ];
    }

    private function presentTask(ElternratTask $t, User $user, bool $manage): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'description' => $t->description,
            'status' => $t->status,
            'priority' => $t->priority,
            'due_date' => $t->due_date?->toDateString(),
            'assigned_to' => $t->assignedUser ? ['id' => $t->assignedUser->id, 'name' => $t->assignedUser->name] : null,
            'created_by' => $t->creator?->name,
            'own' => (int) $t->assigned_to === $user->id,
            'can_delete' => (int) $t->created_by === $user->id || $manage,
        ];
    }

    private function presentFile(Media $m, bool $manage): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name ?: $m->file_name,
            'file_name' => $m->file_name,
            'mime_type' => $m->mime_type,
            'size' => $m->size,
            'created_at' => $m->created_at?->toIso8601String(),
            'url' => MediaAccess::downloadUrl($m),
            'can_delete' => $manage,
        ];
    }

    /** @return list<array{name: string, files: list<array<string, mixed>>}> */
    private function directories(bool $manage): array
    {
        $group = $this->group();

        return collect($this->directoryNames())->map(fn (string $dir) => [
            'name' => $dir,
            'files' => $group
                ? $group->getMedia($dir)->sortByDesc('created_at')->values()->map(fn (Media $m) => $this->presentFile($m, $manage))->all()
                : [],
        ])->values()->all();
    }

    /** @return list<string> */
    private function directoryNames(): array
    {
        return collect(config('app.directories_elternrat', []))->map(fn ($d) => trim((string) $d))->filter()->values()->all();
    }

    private function group(): ?Group
    {
        return Group::withoutGlobalScopes()->where('name', 'Elternrat')->first();
    }

    /** Mögliche Verantwortliche für Aufgaben: Rolle „Elternrat“ und Personen mit `view elternrat`. */
    private function members()
    {
        $byRole = rescue(fn () => Role::findByName('Elternrat')->users()->get(['users.id', 'users.name']), collect(), false);
        $byPermission = User::permission('view elternrat')->get(['users.id', 'users.name']);

        return $byRole->concat($byPermission)->unique('id')->sortBy('name')->values();
    }

    /** Nur Absätze/Zeilenumbrüche – lässt sich ohne Verlust als einfacher Text bearbeiten. */
    public static function isSimple(string $html): bool
    {
        $rest = preg_replace('#</?p\s*>|<br\s*/?>#i', '', $html);

        return ! preg_match('#<[a-z!/]#i', (string) $rest);
    }

    public static function toPlain(string $html): string
    {
        $text = preg_replace(['#</p>\s*#i', '#<br\s*/?>\n?#i'], ["\n\n", "\n"], $html);

        return trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Einfacher Text → Absätze (`<p>`), einfache Umbrüche → `<br>`; alles maskiert. */
    public static function toHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));

        return collect(preg_split("/\n{2,}/", $text))
            ->map(fn (string $p) => trim($p))->filter(fn (string $p) => $p !== '')
            ->map(fn (string $p) => '<p>'.nl2br(e($p), false).'</p>')
            ->implode('');
    }
}
