<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateTokenRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Model\Changelog;
use App\Model\UserAppSettings;
use App\Model\UserDevice;
use App\Services\IntegrationTokens;
use App\Services\NavigationService;
use App\Services\Notifications\NotificationPreferences;
use App\Services\Push\WebPushRouting;
use App\Settings\GeneralSetting;
use App\Themes\ThemeRegistry;
use App\Model\Child;
use App\Model\GuardianLinkReport;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Hash;

class BenutzerController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            'auth',
        ];
    }

    /**
     * Eltern melden eine falsche Kind-Beziehung; die Verwaltung klärt (E3/E6).
     */
    public function reportGuardianLink(Request $request, Child $child): RedirectResponse
    {
        $isLinked = $child->parents()->where('users.id', $request->user()->id)->exists();

        if (! $isLinked) {
            return redirect()->back()->with(['type' => 'danger', 'Meldung' => 'Diese Verbindung besteht nicht.']);
        }

        GuardianLinkReport::firstOrCreate(
            ['child_id' => $child->id, 'user_id' => $request->user()->id, 'resolved_at' => null],
            ['reported_by' => $request->user()->id, 'note' => $request->input('note')],
        );

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Danke, die Schule wurde informiert und prüft die Verbindung.',
        ]);
    }

    /**
     * @return Application|View
     */
    public function show(Request $request)
    {
        if ($request->session()->get('changelog')) {
            $changelog = Changelog::where('changeSettings', 1)->orderByDesc('created_at')->first();
        } else {
            $changelog = null;
        }

        $navigation = app(NavigationService::class);

        return view('user.settings', [
            'user' => auth()->user(),
            'changelog' => $changelog,
            'themes' => app(ThemeRegistry::class)->all(),
            'userTheme' => data_get(
                UserAppSettings::where('user_id', auth()->id())->first()?->settings,
                'theme',
                ''
            ),
            'generalSettings' => app(GeneralSetting::class),
            'allowUserNavStyle' => $navigation->allowUserStyle(),
            'navStyles' => $navigation->styles(),
            'userNavStyle' => $navigation->userStyle(auth()->user()),
            'defaultNavStyle' => $navigation->defaultStyle(),
            'notificationPreferences' => NotificationPreferences::forUser(auth()->user()),
            'pushSubscriptions' => auth()->user()->pushSubscriptions()->orderByDesc('last_seen_at')->orderByDesc('updated_at')->get(),
            'appDevices' => UserDevice::where('user_id', auth()->id())->orderByDesc('last_seen_at')->get(),
            'appPushPlatforms' => WebPushRouting::appPlatforms(auth()->user()),
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function update(UpdateProfileRequest $request)
    {
        $user = auth()->user();

        // Demo-Server: gemeinsam genutzte Demo-Konten behalten Passwort und Anmelde-E-Mail (H-5)
        if (\App\Support\DemoAccount::isLocked($user)
            && ($request->filled('password') || ($request->has('email') && $request->input('email') !== $user->email))) {
            abort(403, \App\Support\DemoAccount::MESSAGE);
        }
        $user->update(
            $request->safe()->only([
                'name',
                'email',
                'benachrichtigung',
                'sendCopy',
                'track_login',
                'publicMail',
                'publicPhone',
                'phone',
                'calendar_prefix',
                'releaseCalendar',
                'messenger_discoverable',
            ])
        );

        if ($request->filled('password')) {
            $user->update([
                'password' => Hash::make($request->password),
                'changePassword' => false,
            ]);
            // Tokens und „Angemeldet bleiben“ anderer Geräte beenden; andere Web-Sitzungen beendet AuthenticateSession.
            \App\Services\Security\AccountSecurity::passwordChanged($user, 'account.password_changed', null, true, ['client' => 'web']);
        }

        // Benachrichtigungskanäle (Tab „Benachrichtigungen“): nicht angehakte Kästchen = aus
        if ($request->boolean('notifications_present')) {
            $checked = (array) $request->input('notifications', []);
            $categories = [];
            foreach (NotificationPreferences::forUser($user) as $category) {
                foreach ($category['channels'] as $channel => $value) {
                    if ($value !== null) {
                        $categories[$category['key']][$channel] = isset($checked[$category['key']][$channel]);
                    }
                }
            }
            NotificationPreferences::update($user, $categories);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Gespeichert.',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function createToken(CreateTokenRequest $request)
    {
        $token = IntegrationTokens::create(
            auth()->user(),
            $request->name,
            $request->input('scopes', []),
            $request->lifetime
        );

        return redirect(url('einstellungen'))->with([
            'token' => $token->plainTextToken,
            'type' => 'success',
            'Meldung' => 'Token erstellt.',
        ]);
    }

    /**
     * @return RedirectResponse
     */
    public function deleteToken($token)
    {
        $user = auth()->user();
        $existing = $user->tokens()->where('id', $token)->first();
        if ($existing) {
            \App\Services\Security\AccountSecurity::tokenRevoked($existing, 'user_revoked');
            $existing->delete();
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Token gelöscht.',
        ]);
    }
}
