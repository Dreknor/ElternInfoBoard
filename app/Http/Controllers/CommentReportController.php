<?php

namespace App\Http\Controllers;

use App\Model\Comment;
use App\Model\CommentReport;
use App\Model\Discussion;
use App\Model\Notification;
use App\Model\Post;
use App\Model\User;
use Illuminate\Http\RedirectResponse;

/**
 * Moderation gemeldeter Kommentare (Berechtigung `edit settings`, wie bei Beitragsmeldungen).
 * Gemeldet wird über die App-API (`POST /api/v1/comments/{comment}/report`).
 */
class CommentReportController extends Controller
{
    /** Meldung als erledigt markieren. */
    public function resolve(CommentReport $report): RedirectResponse
    {
        $report->update(['resolved_at' => now(), 'resolved_by' => auth()->id()]);

        return back()
            ->with('Meldung', 'Meldung als erledigt markiert.')
            ->with('type', 'success');
    }

    /** Gemeldeten Kommentar löschen und alle offenen Meldungen dazu auflösen. */
    public function destroyComment(CommentReport $report): RedirectResponse
    {
        CommentReport::where('comment_id', $report->comment_id)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now(), 'resolved_by' => auth()->id()]);

        // Löscht über den Fremdschlüssel auch die (erledigten) Meldungen.
        $report->comment?->delete();

        return redirect()->route('moderation.index', ['tab' => ModerationController::TAB_COMMENTS])
            ->with('Meldung', 'Kommentar wurde gelöscht und alle zugehörigen Meldungen als erledigt markiert.')
            ->with('type', 'success');
    }

    /** Admins (`edit settings`) über eine neue Kommentarmeldung benachrichtigen. */
    public function notifyAdmins(CommentReport $report, Comment $comment, User $reporter): void
    {
        $admins = User::permission('edit settings')
            ->where('is_active', true)
            ->where('id', '!=', $reporter->id)
            ->get();

        if ($admins->isEmpty()) {
            return;
        }

        $where = self::context($comment);
        $title = 'Kommentar gemeldet' . ($where ? ': ' . mb_substr($where, 0, 50) : '');
        $message = "{$reporter->name} hat einen Kommentar" . ($where ? " zu \"{$where}\"" : '')
            . ' gemeldet. Grund: ' . mb_substr($report->reason, 0, 100);
        $url = route('moderation.index', ['tab' => ModerationController::TAB_COMMENTS]);

        $notifications = [];
        foreach ($admins as $admin) {
            $notifications[] = [
                'user_id'    => $admin->id,
                'title'      => $title,
                'message'    => $message,
                'url'        => $url,
                'type'       => 'Kommentarmeldung',
                'icon'       => 'fas fa-flag',
                'read'       => false,
                'important'  => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        Notification::insert($notifications);
    }

    /** Überschrift des Beitrags bzw. Elternrat-Themas, zu dem der Kommentar gehört. */
    public static function context(Comment $comment): ?string
    {
        $target = $comment->commentable;

        return match (true) {
            $target instanceof Post => $target->header,
            $target instanceof Discussion => 'Elternrat: ' . $target->header,
            default => null,
        };
    }
}
