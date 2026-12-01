<?php

namespace App\Support;

use App\Model\User;
use App\Model\UserAppSettings;

/**
 * Welche Ansicht beim Verfassen einer neuen Mitteilung genutzt wird.
 * Standard ist die neue Ansicht; wer möchte, kehrt dauerhaft zur klassischen zurück.
 * Gespeichert in user_app_settings.settings['post_editor'].
 */
class PostEditorPreference
{
    public const NEW = 'neu';

    public const CLASSIC = 'classic';

    public const KEY = 'post_editor';

    public static function current(?User $user): string
    {
        if ($user === null) {
            return self::NEW;
        }

        $value = data_get(UserAppSettings::where('user_id', $user->id)->first()?->settings, self::KEY);

        return $value === self::CLASSIC ? self::CLASSIC : self::NEW;
    }

    public static function set(User $user, string $value): void
    {
        $userSettings = UserAppSettings::firstOrNew(['user_id' => $user->id]);
        $settings = $userSettings->settings ?? [];

        if ($value === self::CLASSIC) {
            $settings[self::KEY] = self::CLASSIC;
        } else {
            unset($settings[self::KEY]);
        }

        $userSettings->settings = $settings;
        $userSettings->save();
    }
}
