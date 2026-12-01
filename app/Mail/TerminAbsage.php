<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class TerminAbsage extends Mailable
{
    use Queueable, SerializesModels;

    public $liste;

    public $termin;

    public $empfaenger;

    public $user;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(string $empfaenger, $liste, $termin, $user)
    {
        $this->liste = $liste;
        $this->termin = $termin;
        $this->empfaenger = $empfaenger;
        $this->user = $user;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        // Absender immer die Board-Adresse (SPF/DKIM/DMARC der Schuldomain); Antworten gehen an die Person
        return $this->from(config('mail.from.address'), $this->user->name)
            ->replyTo($this->user->email, $this->user->name)
            ->subject('Absage Termin: '.$this->termin->format('d.m.Y H:i'))
            ->view('emails.terminAbsage')->with([
           'empfaenger' => $this->empfaenger,
           'termin' => $this->termin,
           'liste' => $this->liste,
           'user' => $this->user->name,
            ]);
    }
}
