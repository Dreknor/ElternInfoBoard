<?php

namespace App\Services\App;

use App\Model\Conversation;
use App\Model\Message;
use App\Model\MessengerBlock;
use App\Model\Scopes\ExcludeStudentAccounts;
use App\Model\User;
use App\Settings\MessengerSetting;
use Carbon\Carbon;
use DevDojo\LaravelReactions\Models\Reaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lesestatus und Reaktionen für Messenger-Nachrichten (B-110).
 *
 * Gelesen = `conversation_user.last_read_at` des Empfängers liegt nach dem Sendezeitpunkt.
 * Empfänger einer Nachricht sind alle Mitglieder außer dem Absender, die zum Sendezeitpunkt
 * schon beigetreten waren. Alles für eine Seite mit festen Abfragen (keine pro Nachricht).
 *
 * Namen (wer gelesen/reagiert hat) gibt es in Gruppenchats nur für Nutzer mit
 * `moderate messages`, in Direkt- und Schülerchats für die Mitglieder.
 */
class MessageExtras
{
    /** Emoji je Reaktionsname (wie in der App). */
    public const EMOJI = [
        'like' => '👍', 'happy' => '😊', 'love' => '❤️', 'celebrate' => '🎉', 'haha' => '😄',
        'wow' => '😮', 'sad' => '😢', 'thanks' => '🙏', 'idea' => '💡', 'clap' => '👏',
    ];

    public const LABEL = [
        'like' => 'Daumen hoch', 'happy' => 'Lächeln', 'love' => 'Herz', 'celebrate' => 'Feiern', 'haha' => 'Lachen',
        'wow' => 'Staunen', 'sad' => 'Traurig', 'thanks' => 'Danke', 'idea' => 'Idee', 'clap' => 'Applaus',
    ];

    /** @var Collection<int, object{user_id: int, joined_at: ?string, last_read_at: ?string}> */
    private Collection $members;

    private readonly MessengerSetting $settings;

    public function __construct(private readonly Conversation $conversation, private readonly User $viewer)
    {
        $this->settings = app(MessengerSetting::class);
        $this->members = DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->get(['user_id', 'joined_at', 'last_read_at']);
    }

    public function readReceiptsEnabled(): bool
    {
        return (bool) $this->settings->read_receipts;
    }

    public function reactionsEnabled(): bool
    {
        return (bool) $this->settings->allow_reactions && ! $this->conversation->isStudentChat();
    }

    public static function canReactIn(Conversation $conversation): bool
    {
        return (bool) app(MessengerSetting::class)->allow_reactions && ! $conversation->isStudentChat();
    }

    /** Darf der Betrachter sehen, wer gelesen bzw. reagiert hat? */
    public function canSeeNames(): bool
    {
        return $this->conversation->type !== 'group' || $this->viewer->can('moderate messages');
    }

    /** Verfügbare Reaktionen (Namen wie bei Beiträgen, z. B. `like`). */
    public static function availableReactions(): array
    {
        return Reaction::query()->orderBy('id')->pluck('name')->all();
    }

    /** Zusatzdaten für die Antwort-Meta der Nachrichtenliste. */
    public function meta(): array
    {
        return [
            'read_receipts' => $this->readReceiptsEnabled(),
            'reactions' => [
                'enabled' => $this->reactionsEnabled(),
                'available' => $this->reactionsEnabled() ? self::availableReactions() : [],
            ],
            'can_see_names' => $this->canSeeNames(),
        ];
    }

    /**
     * Lesestatus und Reaktionen je Nachricht.
     *
     * @param  iterable<Message>  $messages
     * @return array<int, array{can_message: bool, read: ?array{count: int, total: int}, reactions: ?array{counts: array<string, int>, mine: ?string}}>
     */
    public function forMessages(iterable $messages): array
    {
        $messages = collect($messages);
        $reactionRows = $this->reactionsEnabled() ? $this->reactionRows($messages->pluck('id')) : collect();

        $reachable = array_flip($this->reachable($messages->pluck('sender_id')));

        $result = [];
        foreach ($messages as $m) {
            $result[$m->id] = [
                'can_message' => isset($reachable[$m->sender_id]),
                'read' => $this->readStatus($m),
                'reactions' => $this->reactionsEnabled() ? $this->summarize($reactionRows->get($m->id, collect())) : null,
            ];
        }

        return $result;
    }

    /** Für eine einzelne Nachricht (z. B. nach dem Senden). */
    public function forMessage(Message $message): array
    {
        return $this->forMessages([$message])[$message->id];
    }

    /**
     * Wer hat gelesen / reagiert (nur wenn `canSeeNames()`).
     *
     * @return array{read_by: list<array{id: int, name: string, read_at: string}>, unread_by: list<array{id: int, name: string}>, reactions: list<array{id: int, name: string, reaction: string}>}
     */
    public function details(Message $message): array
    {
        $recipients = $this->recipients($message);
        $reactions = $this->reactionsEnabled() ? $this->reactionRows(collect([$message->id]))->get($message->id, collect()) : collect();

        $ids = $recipients->pluck('user_id')->merge($reactions->pluck('responder_id'))->unique()->all();
        $names = User::withoutGlobalScope(ExcludeStudentAccounts::class)->whereIn('id', $ids)->pluck('name', 'id');
        $reachable = array_flip($this->reachable(collect($ids)));

        $readBy = [];
        $unreadBy = [];
        if ($this->readReceiptsEnabled()) {
            foreach ($recipients as $r) {
                $entry = [
                    'id' => (int) $r->user_id,
                    'name' => (string) ($names[$r->user_id] ?? 'Unbekannt'),
                    'can_message' => isset($reachable[$r->user_id]),
                ];
                if ($this->hasRead($r, $message)) {
                    $readBy[] = $entry + ['read_at' => Carbon::parse($r->last_read_at)->toIso8601String()];
                } else {
                    $unreadBy[] = $entry;
                }
            }
            usort($readBy, fn ($a, $b) => strcmp($a['name'], $b['name']));
            usort($unreadBy, fn ($a, $b) => strcmp($a['name'], $b['name']));
        }

        return [
            'read_by' => $readBy,
            'unread_by' => $unreadBy,
            'reactions' => $reactions
                ->map(fn ($row) => [
                    'id' => (int) $row->responder_id,
                    'name' => (string) ($names[$row->responder_id] ?? 'Unbekannt'),
                    'can_message' => isset($reachable[$row->responder_id]),
                    'reaction' => $row->name,
                ])
                ->sortBy('name')->values()->all(),
        ];
    }

    /**
     * Namen für die Web-Ansicht (Tooltip), eine Abfrage für die ganze Seite; leer ohne `canSeeNames()`.
     *
     * @param  iterable<Message>  $messages
     * @return array<int, array{read: list<string>, reactions: array<string, list<string>>}>
     */
    public function namesForMessages(iterable $messages): array
    {
        if (! $this->canSeeNames()) {
            return [];
        }
        $messages = collect($messages);
        $reactionRows = $this->reactionsEnabled() ? $this->reactionRows($messages->pluck('id')) : collect();
        $ids = $this->members->pluck('user_id')->merge($reactionRows->flatten(1)->pluck('responder_id'))->unique()->all();
        $names = User::withoutGlobalScope(ExcludeStudentAccounts::class)->whereIn('id', $ids)->pluck('name', 'id');

        $result = [];
        foreach ($messages as $m) {
            $read = [];
            if ($this->readReceiptsEnabled() && $m->sender_id === $this->viewer->id) {
                $read = $this->recipients($m)->filter(fn ($r) => $this->hasRead($r, $m))
                    ->map(fn ($r) => (string) ($names[$r->user_id] ?? 'Unbekannt'))->sort()->values()->all();
            }
            $result[$m->id] = [
                'read' => $read,
                'reactions' => $reactionRows->get($m->id, collect())->groupBy('name')
                    ->map(fn ($rows) => $rows->map(fn ($row) => (string) ($names[$row->responder_id] ?? 'Unbekannt'))->sort()->values()->all())
                    ->all(),
            ];
        }

        return $result;
    }

    /**
     * Wen darf der Betrachter aus diesem Chat heraus direkt anschreiben? Nur aus Gruppenchats
     * (im Direkt-/Schülerchat ist man schon im richtigen Chat), nach denselben Regeln wie
     * `startDirect`: Direktnachrichten erlaubt, gemeinsame Gruppe, auffindbar, Recht `use messenger`,
     * keine Blockierung.
     *
     * @return list<int>
     */
    public function reachable(Collection $userIds): array
    {
        if ($this->conversation->type !== 'group' || ! $this->settings->allow_direct_messages) {
            return [];
        }
        // Keine Direktchats mit Personen, zu denen eine Blockierung besteht (B-2, beide Richtungen)
        $blocked = MessengerBlock::relatedIds($this->viewer->id);
        $ids = $userIds->filter()->map(fn ($id) => (int) $id)
            ->reject(fn ($id) => $id === $this->viewer->id || in_array($id, $blocked, true))
            ->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $shared = DB::table('group_user as a')
            ->join('group_user as b', 'a.group_id', '=', 'b.group_id')
            ->where('a.user_id', $this->viewer->id)
            ->whereIn('b.user_id', $ids)
            ->distinct()->pluck('b.user_id');
        if ($shared->isEmpty()) {
            return [];
        }

        // Standard-Scope von User schließt Schülerkonten aus
        return User::whereIn('id', $shared)
            ->where('is_active', true)
            ->where('messenger_discoverable', true)
            ->permission('use messenger')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Lesestatus nur für eigene Nachrichten des Betrachters. */
    private function readStatus(Message $message): ?array
    {
        if (! $this->readReceiptsEnabled() || $message->sender_id !== $this->viewer->id) {
            return null;
        }
        $recipients = $this->recipients($message);
        if ($recipients->isEmpty()) {
            return null;
        }

        return [
            'count' => $recipients->filter(fn ($r) => $this->hasRead($r, $message))->count(),
            'total' => $recipients->count(),
        ];
    }

    private function recipients(Message $message): Collection
    {
        return $this->members->filter(fn ($r) => (int) $r->user_id !== (int) $message->sender_id
            && (! $r->joined_at || ! $message->created_at || Carbon::parse($r->joined_at)->lte($message->created_at)));
    }

    private function hasRead(object $member, Message $message): bool
    {
        return $member->last_read_at !== null && $message->created_at !== null
            && Carbon::parse($member->last_read_at)->gte($message->created_at);
    }

    /** @return Collection<int, Collection<int, object>> */
    private function reactionRows(Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return DB::table('reactables')
            ->join('reactions', 'reactions.id', '=', 'reactables.reaction_id')
            ->where('reactables.reactable_type', Message::class)
            ->whereIn('reactables.reactable_id', $ids)
            ->where('reactables.responder_type', User::class)
            ->select('reactables.reactable_id', 'reactions.name', 'reactables.responder_id')
            ->get()
            ->groupBy('reactable_id');
    }

    private function summarize(Collection $rows): array
    {
        return [
            'counts' => (object) $rows->countBy('name')->all(),
            'mine' => $rows->first(fn ($row) => (int) $row->responder_id === $this->viewer->id)?->name,
        ];
    }
}
