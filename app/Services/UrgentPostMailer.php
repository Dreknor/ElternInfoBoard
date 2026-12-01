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
 * Dringend heißt: Der Beitrag wird sofort veröffentlicht und die E-Mail geht sofort an alle
 * Empfänger. Eine Rückmeldung wird danach in Schritt 2 eingerichtet.
 */
class UrgentPostMailer
{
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
}
