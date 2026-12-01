<?php

namespace Tests\Feature;

use App\Mail\dringendeNachrichtStatus;
use App\Mail\TerminAbsage;
use App\Mail\TerminAbsageEltern;
use App\Model\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Absender (From) ist immer die Board-Adresse: Eine fremde Domain im From (z. B. @gmail.com über
 * den Schul-Mailserver) besteht SPF/DMARC nicht und landet im Spam oder wird abgewiesen.
 * Die Adresse der Person steht stattdessen im Reply-To.
 */
class MailSenderAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'board@schule.example', 'mail.from.name' => 'ElternInfoBoard']);
    }

    private function person(): User
    {
        return User::factory()->create(['name' => 'Frau Lehrerin', 'email' => 'lehrerin@gmail.com', 'changePassword' => false]);
    }

    /** @test */
    public function termin_absage_uses_board_address_and_reply_to_person(): void
    {
        $user = $this->person();
        $liste = (object) ['listenname' => 'Elterngespräche'];

        foreach ([
            new TerminAbsage('Familie Muster', $liste, Carbon::now(), $user),
            new TerminAbsageEltern($user, $liste, Carbon::now(), 'Krank'),
        ] as $mail) {
            $mail->build();

            $this->assertTrue($mail->hasFrom('board@schule.example', 'Frau Lehrerin'), get_class($mail));
            $this->assertFalse($mail->hasFrom('lehrerin@gmail.com'), get_class($mail));
            $this->assertTrue($mail->hasReplyTo('lehrerin@gmail.com', 'Frau Lehrerin'), get_class($mail));
        }
    }

    /** @test */
    public function urgent_status_mail_uses_board_address(): void
    {
        $mail = new dringendeNachrichtStatus([], 'lehrerin@gmail.com', 'Frau Lehrerin');
        $mail->build();

        $this->assertTrue($mail->hasFrom('board@schule.example', 'ElternInfoBoard'));
        $this->assertFalse($mail->hasFrom('lehrerin@gmail.com'));
    }
}
