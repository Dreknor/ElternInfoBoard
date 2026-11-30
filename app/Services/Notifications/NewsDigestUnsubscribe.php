<?php

namespace App\Services\Notifications;

use App\Model\User;

/**
 * Abbestellen der E-Mail-Zusammenfassung „Aktuelle Informationen“ über den Link in der Mail
 * (List-Unsubscribe). Stufenweise:
 *
 *  1. täglich → wöchentlich
 *  2. wöchentlich → keine Zusammenfassung per Mail, nur mit dem Recht „disable news mail“
 *     (gleiche Abwahl wie in Einstellungen → Benachrichtigungen)
 *
 * Ohne das Recht ist die wöchentliche Zusammenfassung die Untergrenze. Board, Push und
 * dringende Nachrichten sind davon nicht betroffen.
 */
class NewsDigestUnsubscribe
{
    public const SWITCHED_TO_WEEKLY = 'weekly';

    public const DISABLED = 'disabled';

    public const ALREADY_DISABLED = 'already_disabled';

    public const MINIMUM_REACHED = 'minimum';

    /** Was ein Abbestellen für den Nutzer jetzt bewirken würde (für die Bestätigungsseite). */
    public static function preview(User $user): string
    {
        if (! self::mailEnabled($user)) {
            return self::ALREADY_DISABLED;
        }

        if ($user->benachrichtigung === 'daily') {
            return self::SWITCHED_TO_WEEKLY;
        }

        return self::canDisable($user) ? self::DISABLED : self::MINIMUM_REACHED;
    }

    /** Führt die nächste Stufe aus und liefert das Ergebnis (Konstanten oben). */
    public static function apply(User $user): string
    {
        $outcome = self::preview($user);

        if ($outcome === self::SWITCHED_TO_WEEKLY) {
            $user->benachrichtigung = 'weekly';
            $user->save();
        } elseif ($outcome === self::DISABLED) {
            NotificationPreferences::set($user->id, NotificationCategory::NACHRICHTEN, 'mail', false);
        }

        return $outcome;
    }

    public static function canDisable(User $user): bool
    {
        return ! NotificationCategory::locked($user, NotificationCategory::NACHRICHTEN, 'mail');
    }

    private static function mailEnabled(User $user): bool
    {
        return NotificationPreferences::allows($user, NotificationCategory::NACHRICHTEN, 'mail');
    }
}
