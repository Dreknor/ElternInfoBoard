<?php

namespace App\Services\App;

use App\Enums\GuardianRight;
use App\Enums\InquiryAssignmentStatus;
use App\Services\Rueckmeldungen\RueckmeldungStatusService;
use App\Http\Resources\V1\ChildResource;
use App\Model\ChildCheckIn;
use App\Model\InquiryAssignment;
use App\Model\Post;
use App\Services\Elternabfragen\InquiryAccess;
use App\Model\User;
use Illuminate\Support\Facades\DB;

/**
 * Offene Aufgaben der Familie (B-25): Lesebestätigungen, Pflicht-Rückmeldungen, Anwesenheitsabfragen, Elternabfragen.
 * Grundlage für Start-Badge, „Zu erledigen“ und Erinnerungen.
 */
class TodoService
{
    public function forUser(User $user): array
    {
        $family = Family::userIds($user);
        $status = app(RueckmeldungStatusService::class);
        $todos = [];

        $posts = PostQuery::current($user)
            ->with('rueckmeldung')
            // Aufgaben nur für Beiträge, die an die Familie gerichtet sind – „view all“ macht fremde
            // Beiträge sichtbar, aber nicht zur eigenen Pflicht (Rückmeldung der 3b bei einer 1a-Familie).
            ->where(function ($q) use ($family) {
                foreach ($family as $memberId) {
                    $q->orWhere(fn ($q) => Post::constrainToRecipient($q, (int) $memberId));
                }
            })
            ->where(function ($q) {
                $q->where('read_receipt', true)->orWhereHas('rueckmeldung', fn ($r) => $r->where('pflicht', true));
            })
            ->get(['posts.id', 'posts.header', 'posts.read_receipt', 'posts.read_receipt_deadline', 'posts.read_receipt_scope']);

        $postIds = $posts->pluck('id');
        $confirmed = $postIds->diff(app(\App\Services\ReadReceiptStatusService::class)->openPostIds($user, $posts))->flip();
        $answered = DB::table('users_rueckmeldungen')->whereIn('post_id', $postIds)->whereIn('users_id', $family)
            ->whereNull('deleted_at')->pluck('post_id')->flip();

        foreach ($posts as $post) {
            if ($post->read_receipt && ! $confirmed->has($post->id)) {
                $todos[] = [
                    'type' => 'read_receipt',
                    'title' => $post->header,
                    'subtitle' => 'Lesebestätigung ausstehend',
                    'deadline' => $post->read_receipt_deadline?->toDateString(),
                    'target' => ['type' => 'post', 'id' => $post->id],
                ];
            }
            $r = $post->rueckmeldung;
            $isAnswered = $answered->has($post->id);
            if ($r && $status->effectiveScope($r) === RueckmeldungStatusService::SCOPE_CHILD) {
                // Rückmeldung pro Kind: offen, solange ein Kind mit Sorgerecht unbeantwortet ist
                $childTargets = $status->targetsFor($user, $post)->filter(fn ($t) => $t->isChild() && $t->canAnswer);
                if ($childTargets->isNotEmpty()) {
                    $isAnswered = $childTargets->every(fn ($t) => $t->isAnswered());
                }
            }
            if ($r && $r->pflicht && FeedbackService::isOpen($r) && ! $isAnswered
                && in_array($r->type, ['email', 'text', 'abfrage', 'bild'], true)) {
                $todos[] = [
                    'type' => 'feedback',
                    'title' => $post->header,
                    'subtitle' => $r->type === 'abfrage' ? 'Abfrage ausfüllen' : 'Rückmeldung geben',
                    'deadline' => $r->ende?->toDateString(),
                    'target' => ['type' => 'post', 'id' => $post->id],
                ];
            }
        }

        // Anwesenheitsabfragen beantworten darf, wer das Kind verwalten darf
        $careChildren = Family::children($user, GuardianRight::Manage)->filter(fn ($c) => ChildResource::inCare($c))->keyBy('id');
        if ($careChildren->isNotEmpty()) {
            $open = ChildCheckIn::query()
                ->whereIn('child_id', $careChildren->keys())
                ->whereDate('date', '>', today())
                ->whereNull('should_be')
                ->where(fn ($q) => $q->whereNull('lock_at')->orWhereDate('lock_at', '>=', today()))
                ->orderBy('date')
                ->get(['id', 'child_id', 'date', 'lock_at'])
                ->groupBy('child_id');

            foreach ($open as $childId => $checkIns) {
                $child = $careChildren->get($childId);
                $todos[] = [
                    'type' => 'attendance',
                    'title' => 'Anwesenheit '.$child->first_name,
                    'subtitle' => $checkIns->count().' '.($checkIns->count() === 1 ? 'Tag' : 'Tage').' offen ab '.$checkIns->first()->date->format('d.m.'),
                    'deadline' => $checkIns->first()->lock_at?->toDateString(),
                    'target' => ['type' => 'child', 'id' => (int) $childId],
                ];
            }
        }

        // Elternabfragen: offen je Kind, nur für Sorgeberechtigte (abgabeberechtigt)
        if (Modules::isActiveFor($user, 'Elternabfragen')) {
            $access = app(InquiryAccess::class);
            $access->assignmentsQuery($user)
                ->with(['inquiry', 'child'])
                ->where(fn ($q) => $q->whereNull('current_response_id')->orWhere('status', InquiryAssignmentStatus::AwaitingConfirmation->value))
                ->get()
                ->map(fn (InquiryAssignment $a) => [$a, $access->state($user, $a)])
                ->filter(fn (array $item) => $item[1]['can_submit'] || $item[1]['can_confirm'])
                ->each(function (array $item) use (&$todos) {
                    [$a, $state] = $item;
                    $todos[] = [
                        'type' => 'inquiry',
                        'title' => $a->inquiry->title,
                        'subtitle' => ($state['can_confirm'] ? 'Bitte bestätigen: Elternabfrage für ' : 'Elternabfrage für ').($a->child?->first_name ?? 'Ihr Kind'),
                        'deadline' => $a->effectiveDeadline()->toDateString(),
                        'target' => ['type' => 'inquiry', 'id' => $a->id],
                    ];
                });
        }

        usort($todos, fn ($a, $b) => strcmp($a['deadline'] ?? '9999', $b['deadline'] ?? '9999'));

        return $todos;
    }
}
