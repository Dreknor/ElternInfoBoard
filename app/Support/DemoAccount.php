<?php

namespace App\Support;

use App\Model\User;

/**
 * Demo-Server (H-5): Solange das nächtliche Zurücksetzen aktiv ist, sind die gemeinsam genutzten
 * Demo-Konten gegen Passwortänderung und Löschen geschützt – sonst scheitert die Store-Prüfung.
 * Auf Schulservern (DEMO_NIGHTLY_RESET nicht gesetzt) greift das nie.
 */
class DemoAccount
{
    public const MESSAGE = 'Im Demo-Zugang nicht möglich.';

    public static function isLocked(?User $user): bool
    {
        if (! $user || ! config('demo.nightly_reset')) {
            return false;
        }

        $domain = strtolower((string) config('demo.account_domain'));

        return $domain !== '' && str_ends_with(strtolower((string) $user->email), '@'.$domain);
    }

    /** Bricht mit 403 ab, wenn das Konto ein geschütztes Demo-Konto ist. */
    public static function abortIfLocked(?User $user): void
    {
        abort_if(self::isLocked($user), 403, self::MESSAGE);
    }
}
