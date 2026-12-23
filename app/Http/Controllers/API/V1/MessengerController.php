<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\API\MessengerController as LegacyMessengerController;
use App\Model\Conversation;
use App\Model\Message;
use App\Model\MessageReport;
use App\Model\MessengerBlock;
use App\Model\User;
use App\Policies\ConversationPolicy;
use App\Services\App\MessageExtras;
use App\Services\App\MessengerUnread;
use DevDojo\LaravelReactions\Models\Reaction;
use App\Support\UploadGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Messenger der App: neue Direktchats, Anhänge, Bearbeiten, Löschen, Melden, Stummschalten.
 * Benachrichtigungslogik stammt aus dem bestehenden API-Controller.
 *
 * @group Messenger
 */
class MessengerController extends LegacyMessengerController
{
    /** Unterhaltungen mit ungelesenen Nachrichten (eine Zählabfrage für alle). */
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $unread = MessengerUnread::perConversation($user->id);
        $blocked = MessengerBlock::blockedIds($user->id);

        $conversations = Conversation::forUser($user->id)
            ->where('is_active', true)
            ->with(['users:id,name', 'latestMessage.sender:id,name', 'group:id,name'])
            ->get()
            ->sortByDesc(fn ($c) => $c->latestMessage?->created_at ?? $c->created_at)
            ->values()
            ->map(function (Conversation $c) use ($user, $unread, $blocked) {
                $pivot = $c->users->firstWhere('id', $user->id)?->pivot;
                $partner = $c->directPartnerFor($user->id);
                $latestBlocked = $c->latestMessage && in_array((int) $c->latestMessage->sender_id, $blocked, true);

                return [
                    'id' => $c->id,
                    'type' => $c->type,
                    'display_name' => $c->displayNameFor($user->id),
                    'partner' => $partner ? ['id' => $partner->id, 'name' => $partner->name] : null,
                    'blocked' => $partner !== null && in_array($partner->id, $blocked, true),
                    'unread_count' => $unread[$c->id] ?? 0,
                    'muted' => (bool) ($pivot?->muted_until && now()->lessThan($pivot->muted_until)),
                    'latest_message' => $c->latestMessage ? [
                        'body' => ($c->latestMessage->trashed() || $latestBlocked) ? null : mb_strimwidth((string) $c->latestMessage->body, 0, 120, '…'),
                        'sender' => $c->latestMessage->sender?->name,
                        'created_at' => $c->latestMessage->created_at?->toIso8601String(),
                    ] : null,
                ];
            });

        return response()->json(['data' => $conversations, 'meta' => ['unread' => array_sum($unread)]]);
    }

    /** Gesamtzahl ungelesener Nachrichten. */
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread' => MessengerUnread::total($request->user()->id)]]);
    }

    /**
     * Nachrichten einer Unterhaltung (neueste zuerst, Cursor).
     *
     * Markiert die Unterhaltung als gelesen.
     */
    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);
        $user = $request->user();

        $page = $conversation->messagesVisibleTo($user->id)
            ->with(['sender:id,name', 'replyTo.sender:id,name', 'media'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(40);

        if (! $request->attributes->get('read_only')) {
            $conversation->users()->updateExistingPivot($user->id, ['last_read_at' => now()]);
        }

        // Lesestatus und Reaktionen (B-110)
        $extras = new MessageExtras($conversation, $user);
        $perMessage = $extras->forMessages($page->items());

        return response()->json([
            'data' => collect($page->items())->map(fn (Message $m) => $this->formatMessage($m, $user->id, $perMessage[$m->id]))->all(),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode(), ...$extras->meta()],
        ]);
    }

    /**
     * Nachricht senden, optional mit Anhang (multipart `attachment`).
     */
    public function send(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('sendMessage', $conversation);
        if ($conversation->isStudentChat() && $request->hasFile('attachment')) {
            abort(422, 'In Schülerchats sind keine Anhänge möglich.');
        }

        $key = 'messenger_api_send_'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['message' => 'Zu viele Nachrichten. Bitte warten Sie einen Moment.'], 429);
        }
        RateLimiter::hit($key, 60);

        $request->validate([
            'body' => ['required_without:attachment', 'nullable', 'string', 'max:'.$this->settings->max_message_length],
            'reply_to_id' => ['nullable', 'integer', 'exists:messages,id'],
            'attachment' => ['nullable', ...\App\Support\Uploads::fileRules($this->settings->max_file_size_mb * 1024)],
        ]);
        if ($request->hasFile('attachment') && ! $this->settings->allow_file_uploads) {
            return response()->json(['message' => 'Dateianhänge sind nicht erlaubt.'], 422);
        }

        $type = 'text';
        if ($request->hasFile('attachment')) {
            $type = str_starts_with((string) $request->file('attachment')->getMimeType(), 'image/') ? 'image' : 'file';
        }

        $message = $conversation->messages()->create([
            'sender_id' => $request->user()->id,
            'body' => (string) $request->input('body', ''),
            'type' => $type,
            'reply_to_id' => $request->reply_to_id,
        ]);
        if ($request->hasFile('attachment')) {
            $message->addMediaFromRequest('attachment')->toMediaCollection('message-attachments');
        }

        $this->notifyParticipants($conversation->load('users'), $message);
        $message->load(['sender:id,name', 'replyTo.sender:id,name', 'media']);
        $extras = (new MessageExtras($conversation, $request->user()))->forMessage($message);

        return response()->json(['data' => $this->formatMessage($message, $request->user()->id, $extras)], 201);
    }

    /** Eigene Nachricht bearbeiten (bis 15 Minuten nach dem Senden). */
    public function update(Request $request, Message $message): JsonResponse
    {
        abort_unless($message->isEditableBy($request->user()), 403, 'Nachrichten können nur 15 Minuten lang bearbeitet werden.');
        $request->validate(['body' => ['required', 'string', 'max:'.$this->settings->max_message_length]]);
        $message->update(['body' => $request->body, 'edited_at' => now()]);
        $message = $message->fresh(['sender', 'replyTo.sender', 'media', 'conversation']);
        $extras = (new MessageExtras($message->conversation, $request->user()))->forMessage($message);

        return response()->json(['data' => $this->formatMessage($message, $request->user()->id, $extras)]);
    }

    /** Eigene Nachricht löschen. */
    public function destroy(Request $request, Message $message): JsonResponse
    {
        abort_unless($message->isDeletableBy($request->user()), 403);
        $message->delete();

        return response()->json(['message' => 'Nachricht gelöscht.']);
    }

    /**
     * Nachricht melden.
     *
     * @bodyParam reason string required
     */
    public function report(Request $request, Message $message): JsonResponse
    {
        $request->validate(['reason' => 'required|string|max:500']);
        abort_unless($message->isVisibleTo($request->user()), 403);
        if ($message->sender_id === $request->user()->id) {
            return response()->json(['message' => 'Eigene Nachrichten können nicht gemeldet werden.'], 422);
        }
        if (MessageReport::where('message_id', $message->id)->where('reporter_id', $request->user()->id)->whereNull('resolved_at')->exists()) {
            return response()->json(['message' => 'Sie haben diese Nachricht bereits gemeldet.'], 409);
        }
        MessageReport::create(['message_id' => $message->id, 'reporter_id' => $request->user()->id, 'reason' => $request->reason]);

        return response()->json(['message' => 'Nachricht gemeldet.'], 201);
    }

    /**
     * Stummschalten (24 h) bzw. aufheben.
     *
     * @bodyParam muted boolean required
     */
    public function mute(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);
        $request->validate(['muted' => 'required|boolean']);
        $conversation->users()->updateExistingPivot($request->user()->id, [
            'muted_until' => $request->boolean('muted') ? now()->addHours(24) : null,
        ]);

        return response()->json(['message' => $request->boolean('muted') ? 'Für 24 Stunden stummgeschaltet.' : 'Stummschaltung aufgehoben.']);
    }

    /**
     * Auf eine Nachricht reagieren (B-110). Eine Reaktion je Person; eine andere ersetzt sie.
     *
     * @bodyParam reaction string required Name aus `meta.reactions.available`. Example: like
     */
    public function react(Request $request, Message $message): JsonResponse
    {
        $conversation = $this->reactableConversation($request, $message);
        $request->validate(['reaction' => 'required|string|exists:reactions,name']);
        $reaction = Reaction::where('name', $request->reaction)->firstOrFail();
        $user = $request->user();

        DB::transaction(function () use ($message, $reaction, $user) {
            $this->myReactions($message, $user)->delete();
            DB::table('reactables')->insert([
                'reaction_id' => $reaction->id,
                'reactable_type' => Message::class,
                'reactable_id' => $message->id,
                'responder_type' => User::class,
                'responder_id' => $user->id,
            ]);
        });

        return response()->json(['data' => (new MessageExtras($conversation, $user))->forMessage($message)['reactions']]);
    }

    /** Eigene Reaktion auf eine Nachricht entfernen (B-110). */
    public function unreact(Request $request, Message $message): JsonResponse
    {
        $conversation = $this->reactableConversation($request, $message);
        $this->myReactions($message, $request->user())->delete();

        return response()->json(['data' => (new MessageExtras($conversation, $request->user()))->forMessage($message)['reactions']]);
    }

    /**
     * Wer hat gelesen bzw. reagiert (B-110).
     *
     * In Gruppenchats nur für Nutzer mit `moderate messages`, sonst für alle Mitglieder.
     */
    public function details(Request $request, Message $message): JsonResponse
    {
        abort_unless($message->isVisibleTo($request->user()), 403);
        $extras = new MessageExtras($message->conversation, $request->user());
        abort_unless($extras->canSeeNames(), 403, 'Diese Angaben sehen in Gruppen nur Mitarbeitende.');

        return response()->json(['data' => $extras->details($message)]);
    }

    private function reactableConversation(Request $request, Message $message): Conversation
    {
        abort_unless($message->isVisibleTo($request->user()), 403);
        $conversation = $message->conversation;
        abort_unless($conversation && MessageExtras::canReactIn($conversation), 403, 'Reaktionen sind in diesem Chat nicht möglich.');
        abort_unless($conversation->is_active, 403, 'Dieser Chat ist beendet.');

        return $conversation;
    }

    private function myReactions(Message $message, User $user): \Illuminate\Database\Query\Builder
    {
        return DB::table('reactables')
            ->where('reactable_type', Message::class)->where('reactable_id', $message->id)
            ->where('responder_type', User::class)->where('responder_id', $user->id);
    }

    /**
     * Personen aus gemeinsamen Gruppen suchen (für neue Direktnachricht).
     *
     * @queryParam q string required Mindestens 2 Zeichen.
     */
    public function searchUsers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }
        $user = $request->user();
        $myGroups = DB::table('group_user')->where('user_id', $user->id)->pluck('group_id');
        $userIds = DB::table('group_user')->whereIn('group_id', $myGroups)->where('user_id', '!=', $user->id)->pluck('user_id')->unique();

        $users = User::whereIn('id', $userIds)
            ->whereNotIn('id', MessengerBlock::relatedIds($user->id))
            ->where('is_active', true)
            ->where('messenger_discoverable', true)
            ->permission('use messenger')
            ->where('name', 'like', '%'.$q.'%')
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name']);

        return response()->json(['data' => $users]);
    }

    /** Direktchat mit einer Person öffnen oder anlegen. */
    public function startDirect(Request $request, User $target): JsonResponse
    {
        abort_unless($this->settings->allow_direct_messages, 403, 'Direktnachrichten sind deaktiviert.');
        $user = $request->user();
        abort_if($target->id === $user->id, 422, 'Sie können sich nicht selbst schreiben.');
        abort_if(User::blocksBetween($user, $target), 403, ConversationPolicy::BLOCKED_MESSAGE);

        $shared = DB::table('group_user as a')
            ->join('group_user as b', 'a.group_id', '=', 'b.group_id')
            ->where('a.user_id', $user->id)->where('b.user_id', $target->id)->exists();
        abort_unless($shared && $target->messenger_discoverable && $target->can('use messenger'), 403, 'Sie können nur Mitglieder Ihrer Gruppen anschreiben.');

        $conversation = Conversation::where('type', 'direct')->forUser($user->id)
            ->whereHas('users', fn ($q) => $q->where('users.id', $target->id))->first();

        if (! $conversation) {
            $conversation = Conversation::create(['type' => 'direct', 'created_by' => $user->id]);
            $conversation->users()->syncWithoutDetaching([$user->id, $target->id]);
        }

        return response()->json(['data' => ['id' => $conversation->id, 'display_name' => $target->name]], 201);
    }

    /** Von mir blockierte Personen. */
    public function blocks(Request $request): JsonResponse
    {
        $users = $request->user()->blockedUsers()->orderBy('name')->get(['users.id', 'users.name']);

        return response()->json(['data' => $users->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()]);
    }

    /**
     * Person blockieren (B-2): Ihre Nachrichten werden mir nicht mehr angezeigt,
     * im Direktchat können wir uns nicht mehr schreiben. Mehrfaches Blockieren ist unschädlich.
     */
    public function block(Request $request, User $user): JsonResponse
    {
        $me = $request->user();
        abort_if($user->id === $me->id, 422, 'Sie können sich nicht selbst blockieren.');
        MessengerBlock::firstOrCreate(['user_id' => $me->id, 'blocked_user_id' => $user->id]);

        return response()->json(['message' => 'Person blockiert.'], 201);
    }

    /** Blockierung aufheben. */
    public function unblock(Request $request, User $user): JsonResponse
    {
        MessengerBlock::where('user_id', $request->user()->id)->where('blocked_user_id', $user->id)->delete();

        return response()->json(['message' => 'Blockierung aufgehoben.']);
    }

    /** Anhang herunterladen (Token-geschützt, statt Web-Route mit Session). */
    public function attachment(Request $request, Message $message): BinaryFileResponse
    {
        abort_unless($message->isVisibleTo($request->user()), 403);
        $media = $message->getFirstMedia('message-attachments');
        abort_unless($media && file_exists($media->getPath()), 404);
        \App\Services\App\MediaAccess::logDownload($media);

        return UploadGuard::harden(response()->file($media->getPath(), [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, max-age=86400',
        ]), $media);
    }

    /**
     * @param  array{read: ?array, reactions: ?array}|null  $extras  Lesestatus/Reaktionen aus {@see MessageExtras} (B-110)
     */
    protected function formatMessage(Message $message, int $currentUserId, ?array $extras = null): array
    {
        $media = $message->getFirstMedia('message-attachments');

        return [
            'id' => $message->id,
            'body' => $message->body,
            'type' => $message->type,
            'is_own' => $message->sender_id === $currentUserId,
            'editable' => $message->sender_id === $currentUserId && $message->created_at?->diffInMinutes(now()) <= 15,
            'edited_at' => $message->edited_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
            // can_message: Name antippen öffnet den Direktchat (nur in Gruppenchats, wenn erlaubt)
            'sender' => ['id' => $message->sender?->id, 'name' => $message->sender?->name, 'can_message' => (bool) ($extras['can_message'] ?? false)],
            'reply_to' => $message->replyTo ? [
                'id' => $message->replyTo->id,
                'body' => $message->replyTo->trashed() ? '[gelöscht]' : mb_substr((string) $message->replyTo->body, 0, 100),
                'sender' => $message->replyTo->sender?->name,
            ] : null,
            'attachment' => $media ? [
                'url' => route('api.v1.messenger.attachment', $message),
                'filename' => $media->file_name,
                'mime' => $media->mime_type,
                'size' => $media->size,
            ] : null,
            // Nur eigene Nachrichten: { count, total } – Empfänger, die den Chat nach dem Senden geöffnet haben
            'read' => $extras['read'] ?? null,
            // { counts: { like: 2 }, mine: "like" } oder null, wenn Reaktionen aus sind
            'reactions' => $extras['reactions'] ?? null,
        ];
    }
}
