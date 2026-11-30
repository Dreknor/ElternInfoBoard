<?php

namespace App\Services;

use App\Mail\DringendeInformationen;
use App\Mail\dringendeNachrichtStatus;
use App\Model\Post;
use App\Model\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Versand dringender Nachrichten per E-Mail.
 *
 * Die E-Mail geht erst raus, wenn
 *  - der Beitrag freigegeben ist und
 *  - eine in Schritt 2 einzurichtende Rückmeldung (Abfrage, Text, Terminliste, Umfrage) angelegt ist.
 *
 * Bis dahin steht in `posts.urgent_pending`, worauf gewartet wird:
 *  - ein Rückmeldungstyp aus STEP2_TYPES (Schritt 2 noch offen) oder
 *  - PENDING_RELEASE (nur noch die Freigabe offen).
 *
 * Auslöser für den Nachversand: Freigabe, Speichern der Rückmeldung bzw. Umfrage.
 */
class UrgentPostMailer
{
    public const STEP2_TYPES = ['abfrage', 'email', 'terminliste', 'poll'];

    public const PENDING_RELEASE = 'release';

    /**
     * Merkt den Versand vor und versendet sofort, wenn nichts mehr offen ist.
     *
     * @return string Meldung für die Oberfläche
     */
    public function schedule(Post $post, User $sender, ?string $rueckmeldung = null): string
    {
        $pending = match (true) {
            in_array($rueckmeldung, self::STEP2_TYPES, true) => $rueckmeldung,
            // Beim Bearbeiten eine noch offene Rückmeldung aus Schritt 2 nicht übergehen
            in_array($post->urgent_pending, self::STEP2_TYPES, true) => $post->urgent_pending,
            default => self::PENDING_RELEASE,
        };

        $post->forceFill([
            'urgent_pending' => $pending,
            'urgent_sender_id' => $sender->id,
        ])->save(['timestamps' => false]);

        $sent = $this->sendIfDue($post);

        if ($sent !== null) {
            return 'Es wurden '.$sent.' Benutzer per Mail benachrichtigt.';
        }

        return $this->pendingMessage($post);
    }

    /**
     * Versendet eine vorgemerkte dringende Nachricht, sobald Freigabe und Schritt 2 erledigt sind.
     *
     * @return int|null Anzahl der Empfänger oder null, wenn (noch) nichts versendet wurde
     */
    public function sendIfDue(?Post $post): ?int
    {
        if ($post === null) {
            return null;
        }

        $post->refresh();

        if (blank($post->urgent_pending) || ! $post->released || ! $this->step2Done($post)) {
            return null;
        }

        $sender = User::find($post->urgent_sender_id) ?? User::find($post->author);

        // Vormerkung zuerst entfernen, damit parallele Auslöser nicht doppelt versenden
        $claimed = Post::query()
            ->whereKey($post->id)
            ->whereNotNull('urgent_pending')
            ->update(['urgent_pending' => null]);

        if ($claimed === 0) {
            return null;
        }

        $post->urgent_pending = null;
        $post->syncOriginalAttribute('urgent_pending');

        $sendTo = $this->send($post, $sender);

        return count($sendTo);
    }

    public function isPending(Post $post): bool
    {
        return filled($post->urgent_pending);
    }

    public function pendingMessage(Post $post): string
    {
        $waitsForStep2 = in_array($post->urgent_pending, self::STEP2_TYPES, true) && ! $this->step2Done($post);

        return match (true) {
            $waitsForStep2 && ! $post->released => 'Die dringende E-Mail wird versendet, sobald die Rückmeldung eingerichtet und der Beitrag freigegeben ist.',
            $waitsForStep2 => 'Die dringende E-Mail wird versendet, sobald die Rückmeldung eingerichtet ist.',
            default => 'Die dringende E-Mail wird versendet, sobald der Beitrag freigegeben ist.',
        };
    }

    /**
     * Versendet die dringende Nachricht sofort an alle Empfänger und die Versandliste an den Absender.
     *
     * @return array<int, array{name: string, email: string}>
     */
    public function send(Post $post, ?User $sender): array
    {
        // „nur für Schüler“: keine Mail an Eltern (Schülerkonten haben keine E-Mail)
        if ($post->isStudentOnly()) {
            return [];
        }

        $sendTo = [];
        foreach ($post->load(['users', 'recipientUsers'])->recipients() as $mailUser) {
            if (blank($mailUser->email)) {
                continue;
            }

            Mail::to($mailUser->email)->queue(new DringendeInformationen($post));
            $sendTo[] = [
                'name' => $mailUser->name,
                'email' => $mailUser->email,
            ];
        }

        Log::info('Dringende Nachricht versandt', [
            'post' => $post->header,
            'Empfänger' => count($sendTo),
            'versender' => $sender?->name,
        ]);

        if ($sender !== null && filled($sender->email)) {
            Mail::to($sender->email)->queue(new dringendeNachrichtStatus($sendTo, $sender->email, $sender->name));
        }

        $post->forceFill(['send_at' => Carbon::now()])->save(['timestamps' => false]);

        return $sendTo;
    }

    /**
     * Schritt 2 gilt als erledigt, sobald irgendeine Rückmeldung oder Umfrage am Beitrag hängt –
     * auch wenn später über „Bearbeiten“ eine andere Art angelegt wurde als vorgemerkt.
     */
    private function step2Done(Post $post): bool
    {
        if (! in_array($post->urgent_pending, self::STEP2_TYPES, true)) {
            return true;
        }

        return $post->rueckmeldung()->exists() || $post->poll()->exists();
    }
}
