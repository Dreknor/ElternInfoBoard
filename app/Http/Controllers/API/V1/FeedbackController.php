<?php

namespace App\Http\Controllers\API\V1;

use App\Services\PollService;
use Symfony\Component\HttpKernel\Exception\HttpException;

use App\Http\Controllers\CommentReportController;
use App\Mail\newFilesAddToPost;
use App\Model\Comment;
use App\Model\CommentReport;
use App\Model\Discussion;
use App\Model\Poll;
use App\Model\Post;
use App\Model\UserRueckmeldungen;
use App\Services\App\FeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Rückmeldungen, Abfragen, Bild-Rückmeldungen, Umfragen und Kommentare zu Beiträgen.
 *
 * @group Nachrichten
 *
 * @subgroup Rückmeldungen & Abfragen
 */
class FeedbackController extends ApiController
{
    public function __construct(
        private readonly FeedbackService $service,
        private readonly PollService $polls,
    ) {}

    /**
     * Text-Rückmeldung geben.
     *
     * @bodyParam text string required
     * @bodyParam child_id integer Antwortziel bei Rückmeldungen pro Kind (siehe `feedback.targets`). Pflicht, wenn mehrere Kinder betroffen sind.
     */
    public function storeText(Request $request, Post $post): JsonResponse
    {
        $request->validate(['text' => 'required|string|max:5000', 'child_id' => 'nullable|integer']);
        $response = $this->service->storeText($request->user(), $post, $request->text, $request->integer('child_id') ?: null);

        return response()->json(['data' => ['id' => $response->id], 'message' => 'Rückmeldung gesendet.'], 201);
    }

    /**
     * Text-Rückmeldung ändern (bis zur Frist, auch durch den Partner).
     */
    public function updateText(Request $request, UserRueckmeldungen $response): JsonResponse
    {
        $request->validate(['text' => 'required|string|max:5000']);
        $this->service->updateText($request->user(), $response, $request->text);

        return response()->json(['message' => 'Rückmeldung geändert.']);
    }

    /**
     * Abfrage beantworten.
     *
     * Nicht mehrfach erlaubte Abfragen: erneutes Senden ersetzt die Antwort der Familie.
     *
     * @bodyParam answers object required option_id => Wert ("1" für angehakte Optionen). Example: {"12": "1", "13": "Allergie: Nüsse"}
     * @bodyParam child_id integer Antwortziel bei Abfragen pro Kind (siehe `feedback.targets`). Pflicht, wenn mehrere Kinder betroffen sind.
     */
    public function storeAbfrage(Request $request, Post $post): JsonResponse
    {
        $request->validate(['answers' => 'required|array', 'child_id' => 'nullable|integer']);
        $response = $this->service->storeAbfrage($request->user(), $post, $request->input('answers'), null, $request->integer('child_id') ?: null);

        return response()->json(['data' => ['id' => $response->id], 'message' => 'Antworten gespeichert.'], 201);
    }

    /**
     * Bestimmte Antwort einer mehrfach erlaubten Abfrage ändern.
     */
    public function updateAbfrage(Request $request, Post $post, int $response): JsonResponse
    {
        $request->validate(['answers' => 'required|array']);
        $this->service->storeAbfrage($request->user(), $post, $request->input('answers'), $response);

        return response()->json(['message' => 'Antworten geändert.']);
    }

    /**
     * Bilder zu einer Bild-Rückmeldung hochladen.
     *
     * @bodyParam files file[] required Bilder (je max. 10 MB).
     */
    public function storeImages(Request $request, Post $post): JsonResponse
    {
        $this->service->requireFeedback($request->user(), $post, 'bild');
        $request->validate([
            'files' => 'required|array|max:10',
            'files.*' => 'image|max:10240',
        ]);
        $user = $request->user();

        foreach ($request->file('files') as $file) {
            $post->addMedia($file)
                ->usingName($user->name)
                ->withCustomProperties(['uploaded_by' => $user->id])
                ->toMediaCollection('images');
        }

        if ($post->autor?->email) {
            Mail::to($post->autor->email)->queue(new newFilesAddToPost($user->name, $post->header, $post->id));
        }

        return response()->json(['message' => 'Bilder hochgeladen.'], 201);
    }

    /**
     * Eigenes hochgeladenes Bild löschen.
     */
    public function destroyImage(Request $request, Post $post, Media $media): JsonResponse
    {
        abort_unless(
            $media->model_type === Post::class && (int) $media->model_id === $post->id
                && (int) $media->getCustomProperty('uploaded_by') === $request->user()->id,
            403,
            'Sie können nur eigene Bilder löschen.'
        );
        $media->delete();

        return response()->json(['message' => 'Bild gelöscht.']);
    }

    /**
     * Umfrage mit Ergebnissen.
     *
     * @subgroup Umfragen
     */
    public function poll(Request $request, Post $post): JsonResponse
    {
        $this->authorize('view', $post);
        $poll = $post->poll()->firstOrFail();

        return response()->json(['data' => $this->presentPoll($poll, $request->user()->id)]);
    }

    /**
     * Abstimmen (Enddatum, je Frage mindestens eine und höchstens max_number Antworten, nur eigene Optionen).
     * Bei anonymen Umfragen wird nur gezählt, nicht gespeichert, wer was gewählt hat.
     *
     * @subgroup Umfragen
     *
     * @bodyParam answers object Antworten je Frage: {"question_id": [option_id, …]}. Example: {"3": [10], "4": [12, 13]}
     * @bodyParam option_ids int[] Ältere App-Versionen: flache Liste; die Fragen werden über die Antworten zugeordnet.
     */
    public function vote(Request $request, Post $post): JsonResponse
    {
        $this->authorize('view', $post);
        $poll = $post->poll()->firstOrFail();
        $request->validate([
            'answers' => 'nullable|array',
            'answers.*' => 'array',
            'answers.*.*' => 'integer',
            'option_ids' => 'nullable|array',
            'option_ids.*' => 'integer|distinct',
        ]);

        // Neu: answers {question_id: [option_id]}; ältere App-Versionen: option_ids (Fragen werden zugeordnet)
        $answers = PollService::normalizeAnswers($poll, $request->input('answers'), $request->input('option_ids'));

        try {
            $this->polls->vote($poll, $request->user(), $answers);
        } catch (HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json(['data' => $this->polls->present($poll->fresh(), $request->user()->id)], 201);
    }

    /**
     * Kommentare (paginiert, älteste zuerst).
     *
     * @subgroup Kommentare
     */
    public function comments(Request $request, Post $post): JsonResponse
    {
        $this->authorize('view', $post);
        $page = $post->comments()->with('creator:id,name')->orderBy('created_at')->orderBy('id')->cursorPaginate(30);
        $userId = $request->user()->id;

        return response()->json([
            'data' => collect($page->items())->map(fn (Comment $c) => [
                'id' => $c->id,
                'body' => $c->body,
                'author' => $c->creator?->name ?? 'Unbekannt',
                'own' => (int) $c->creator_id === $userId,
                'created_at' => $c->created_at?->toIso8601String(),
            ])->all(),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /**
     * Kommentar schreiben (nur wenn der Beitrag Kommentare erlaubt).
     *
     * @subgroup Kommentare
     *
     * @bodyParam body string required
     */
    public function storeComment(Request $request, Post $post): JsonResponse
    {
        $this->authorize('comment', $post);
        $request->validate(['body' => 'required|string|max:5000']);
        $comment = $post->comment(['body' => $request->body], $request->user());

        return response()->json(['data' => [
            'id' => $comment->id,
            'body' => $comment->body,
            'author' => $request->user()->name,
            'own' => true,
            'created_at' => $comment->created_at?->toIso8601String(),
        ]], 201);
    }

    /**
     * Eigenen Kommentar löschen.
     *
     * @subgroup Kommentare
     */
    public function destroyComment(Request $request, Comment $comment): JsonResponse
    {
        abort_unless((int) $comment->creator_id === $request->user()->id || $request->user()->can('delete posts'), 403);
        $comment->delete();

        return response()->json(['message' => 'Kommentar gelöscht.']);
    }

    /**
     * Kommentar melden (B-113) – zu Beiträgen und Elternrat-Themen. Die Schule prüft die Meldung
     * in der Moderation (Reiter „Kommentare“).
     *
     * @subgroup Kommentare
     *
     * @bodyParam reason string required Grund der Meldung (max. 500 Zeichen).
     */
    public function reportComment(Request $request, Comment $comment): JsonResponse
    {
        $user = $request->user();
        $target = $comment->commentable;
        if ($target instanceof Post) {
            $this->authorize('view', $target);
        } elseif ($target instanceof Discussion) {
            abort_unless($user->can('view elternrat'), 403);
        } else {
            abort(404);
        }
        $request->validate(['reason' => 'required|string|max:500']);

        if ((int) $comment->creator_id === $user->id) {
            return response()->json(['message' => 'Eigene Kommentare können nicht gemeldet werden.'], 422);
        }
        if (CommentReport::where('comment_id', $comment->id)->where('reporter_id', $user->id)->whereNull('resolved_at')->exists()) {
            return response()->json(['message' => 'Sie haben diesen Kommentar bereits gemeldet.'], 409);
        }

        $report = CommentReport::create(['comment_id' => $comment->id, 'reporter_id' => $user->id, 'reason' => $request->reason]);
        app(CommentReportController::class)->notifyAdmins($report, $comment, $user);

        return response()->json(['message' => 'Kommentar wurde gemeldet.'], 201);
    }

    private function presentPoll(Poll $poll, int $userId): array
    {
        return $this->polls->present($poll, $userId);
    }
}
