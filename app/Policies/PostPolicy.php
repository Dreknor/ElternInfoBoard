<?php

namespace App\Policies;

use App\Model\Post;
use App\Model\User;

/**
 * Zugriff auf Beiträge (B-13) – eine EXISTS-Abfrage statt `$post->users` (lädt alle Gruppenmitglieder).
 */
class PostPolicy
{
    public function view(User $user, Post $post): bool
    {
        // Vertraulich: nur Autor und Empfänger, keine Berechtigung hebt das auf
        if ($post->isHiddenFrom($user)) {
            return false;
        }
        if ((int) $post->author === $user->id) {
            return true;
        }
        // Nur für Schüler bestimmt: Eltern sehen den Beitrag nie, nur wer Schülerbeiträge verwaltet
        if ($post->isStudentOnly()) {
            return Post::managesStudentAudience($user);
        }
        // Nicht freigegeben: nur wer Beiträge bearbeitet oder freigibt (H-4) –
        // „view all“ allein öffnet keine Entwürfe.
        if (! $post->released) {
            return Post::canSeeUnreleased($user);
        }
        if ($user->can('view all')) {
            return true;
        }
        // Externe Angebote sind für alle angemeldeten Nutzer sichtbar (Web: /external).
        if ($post->external) {
            return true;
        }

        // Über eine Gruppe oder als direkt freigegebene Person
        return $post->hasRecipient($user);
    }

    public function react(User $user, Post $post): bool
    {
        return $post->reactable && $this->view($user, $post);
    }

    public function comment(User $user, Post $post): bool
    {
        return $this->view($user, $post)
            && ($post->rueckmeldung?->type === 'commentable' || (bool) $post->rueckmeldung?->commentable);
    }
}
