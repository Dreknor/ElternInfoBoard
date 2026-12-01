<?php

namespace App\Services;

use App\Mail\NewUserPasswordMail;
use App\Model\Conversation;
use App\Model\Discussion;
use App\Model\Group;
use App\Model\Liste;
use App\Model\Listen_Eintragungen;
use App\Model\listen_termine;
use App\Model\Poll;
use App\Model\Poll_Votes;
use App\Model\Post;
use App\Model\User;
use App\Repositories\GroupsRepository;
use App\Services\Family\FamilyService;
use App\Scopes\GetGroupsScope;
use App\Services\Security\AccountSecurity as SecurityAccount;
use App\Services\Security\SecurityLog;
use App\Settings\EmailSetting;
use App\Settings\GeneralSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class UserService
{
    public function __construct(
        private GroupsRepository $groupsRepository,
        private \App\Services\PflichtstundenFamilyService $pflichtstundenFamilyService,
    ) {}

    /**
     * Benutzer anlegen, sicheres Passwort generieren und Willkommens-E-Mail versenden.
     *
     * @param  array  $data  Validierte Felder: name, email
     * @return array{user: User, password: string, emailSent: bool, emailStatus: string}
     */
    public function createUser(array $data): array
    {
        $password = Str::password(12, true, true, true, false);

        $user = new User($data);
        $user->password = Hash::make($password);
        $user->changePassword = true;
        $user->lastEmail = Carbon::now();
        $user->save();

        [$emailSent, $emailStatus] = $this->sendNewPasswordMail($user, $password);

        return compact('user', 'password', 'emailSent', 'emailStatus');
    }

    /**
     * Sucht einen soft-gelöschten Benutzer anhand der E-Mail-Adresse.
     * Wird beim Anlegen genutzt, um statt eines Unique-Fehlers eine
     * Wiederherstellung anzubieten.
     */
    public function findTrashedUserByEmail(string $email): ?User
    {
        return User::onlyTrashed()->where('email', $email)->first();
    }

    /**
     * Stellt einen soft-gelöschten Benutzer wieder her, aktualisiert die
     * Stammdaten, vergibt ein neues Startkennwort und versendet die
     * Willkommens-E-Mail erneut.
     *
     * @param  array  $data  Validierte Felder: name, email
     * @return array{user: User, password: string, emailSent: bool, emailStatus: string}
     */
    public function restoreUser(User $user, array $data): array
    {
        $user->restore();
        $user->fill($data);

        $password = Str::password(12, true, true, true, false);
        $user->password = Hash::make($password);
        $user->changePassword = true;
        $user->lastEmail = Carbon::now();
        $user->is_active = true;
        $user->deactivated_at = null;
        $user->save();

        [$emailSent, $emailStatus] = $this->sendNewPasswordMail($user, $password);

        return compact('user', 'password', 'emailSent', 'emailStatus');
    }

    /**
     * Versendet die Willkommens-E-Mail mit dem neuen Startkennwort.
     *
     * @return array{0: bool, 1: string} [$emailSent, $emailStatus]
     */
    private function sendNewPasswordMail(User $user, string $password): array
    {
        $emailSent = false;
        $emailStatus = '';

        try {
            $emailSettings = app(EmailSetting::class);
            Mail::to($user->email)->send(new NewUserPasswordMail($user, $password, $emailSettings->new_user_welcome_text));
            $emailSent = true;
            $emailStatus = 'E-Mail mit Startkennwort wurde erfolgreich versendet.';
            Log::debug('Willkommens-E-Mail versendet', ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            Log::error('Willkommens-E-Mail fehlgeschlagen: '.$e->getMessage(), ['user_id' => $user->id]);
            $emailStatus = 'Warnung: E-Mail konnte nicht versendet werden. Bitte kontaktieren Sie den Administrator.';
        }

        return [$emailSent, $emailStatus];
    }

    /**
     * Liefert alle soft-gelöschten Benutzer (Papierkorb).
     */
    public function getTrashedUsers()
    {
        return User::onlyTrashed()->orderByDesc('deleted_at')->paginate(50);
    }

    /**
     * Stellt einen soft-gelöschten Benutzer ohne weitere Änderungen wieder her.
     */
    public function restoreTrashedUser(User $user): void
    {
        $user->restore();
    }

    /**
     * Löscht einen soft-gelöschten Benutzer endgültig.
     *
     * @return string Leerstring bei Erfolg, Fehlermeldung bei Fehler
     */
    public function forceDeleteTrashedUser(User $user): string
    {
        try {
            DB::transaction(function () use ($user) {
                // Vor dem endgültigen Löschen die Pflichtstunden-Familienkonten für
                // alle betroffenen (auch rückwirkenden) Zeiträume final berechnen
                // und persistieren. So bleibt der abgerechnete Betrag/Saldo
                // erhalten, obwohl die Rohdaten (pflichtstunden.user_id, cascade)
                // mit dem Nutzer endgültig gelöscht werden.
                $this->pflichtstundenFamilyService->sealHistoryForUser($user);

                $this->releaseRestrictingReferences($user);

                $user->forceDelete();
            });

            return '';
        } catch (\Exception $e) {
            Log::error('Fehler beim endgültigen Löschen von User '.$user->id.': '.$e->getMessage());

            return $e->getMessage();
        }
    }

    /**
     * Löst alle Fremdschlüssel auf users (ON DELETE RESTRICT), die das endgültige
     * Löschen blockieren würden. deleteUser() räumt diese Daten beim Soft-Delete
     * zwar auf, arbeitet aber über Eloquent – soft-gelöschte Posts/Umfragen und
     * nur soft-gelöschte Schickzeiten/Rückmeldungen/Krankmeldungen/Krankheiten
     * referenzieren den User danach weiterhin. Daher hier direkt über den
     * Query Builder, ohne SoftDeletes und Global Scopes.
     */
    private function releaseRestrictingReferences(User $user): void
    {
        $id = $user->id;

        // Inhalte anderer bleiben erhalten, nur der Bezug wird entfernt
        DB::table('posts')->where('author', $id)->update(['author' => null]);
        DB::table('polls')->where('author_id', $id)->update(['author_id' => null]);
        DB::table('listen_eintragungen')->where('user_id', $id)->update(['user_id' => null, 'bemerkung' => null]);
        // Termin freigeben statt löschen – listen_termine kaskadiert auf pflichtstunden
        DB::table('listen_termine')->where('reserviert_fuer', $id)->update(['reserviert_fuer' => null]);

        // Personenbezogene Daten des Users
        DB::table('votes')->where('author_id', $id)->delete();
        // Namentliche Umfragen: Antworten der Person entfernen und die Zähler anpassen
        foreach (DB::table('poll_answers')->where('user_id', $id)->pluck('option_id') as $optionId) {
            DB::table('poll_options')->where('id', $optionId)->where('votes_count', '>', 0)->decrement('votes_count');
        }
        DB::table('poll_answers')->where('user_id', $id)->delete();
        DB::table('listen_eintragungen')->where('created_by', $id)->delete();
        DB::table('reinigung')->where('users_id', $id)->delete();
        DB::table('schickzeiten')->where('users_id', $id)->delete();
        DB::table('users_rueckmeldungen')->where('users_id', $id)->delete();
        DB::table('krankmeldungen')->where('users_id', $id)->delete();
        DB::table('active_diseases')->where('user_id', $id)->delete();
        DB::table('group_user')->where('user_id', $id)->delete();
    }

    /**
     * Sucht Benutzer mit identischem Namen (case-insensitive), da der Name
     * kein Alleinstellungsmerkmal ist – nur die E-Mail muss eindeutig sein.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public function findUsersWithSameName(string $name, ?int $excludeUserId = null): \Illuminate\Support\Collection
    {
        return User::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($excludeUserId, fn ($query) => $query->where('id', '!=', $excludeUserId))
            ->get();
    }

    /**
     * Benutzer-Stammdaten aktualisieren.
     * Setzt deactivated_at automatisch bei Deaktivierung/Reaktivierung.
     */
    public function updateUser(User $user, array $data): bool
    {
        // is_active: deactivated_at automatisch pflegen
        if (array_key_exists('is_active', $data)) {
            $isActive = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
            if (! $isActive && $user->is_active !== false) {
                // Wird gerade deaktiviert
                $data['deactivated_at'] = now();
            } elseif ($isActive) {
                // Wird reaktiviert
                $data['deactivated_at'] = null;
            }
            $data['is_active'] = $isActive;
        }

        return $user->fill($data)->save();
    }

    /**
     * Gruppenzuordnungen synchronisieren.
     * Behandelt Sonderwerte 'all', 'Grundschule', 'Oberschule'.
     * Nutzt KEIN GetGroupsScope – Admin sieht alle Gruppen.
     */
    public function syncGroups(User $user, ?array $groupInput): void
    {
        if (is_null($groupInput) || $user->isStudent()) {
            return;
        }

        $gruppen = $this->groupsRepository->getGroups($groupInput);

        // Abgeleitete Mitgliedschaften (aus Kindern, is_auto_provisioned) bleiben
        // erhalten – die Verwaltung pflegt hier nur manuelle Gruppen.
        $autoGroupIds = DB::table('group_user')
            ->where('user_id', $user->id)
            ->where('is_auto_provisioned', true)
            ->pluck('group_id')
            ->all();
        $user->groups()->sync(array_values(array_unique(array_merge($gruppen->pluck('id')->all(), $autoGroupIds))));
        $gruppen = Group::withoutGlobalScopes()->whereIn('id', array_merge($gruppen->pluck('id')->all(), $autoGroupIds))->get();

        // Gruppen-Konversationen synchronisieren:
        // Der User wird in alle aktiven Gruppen-Chats seiner neuen Gruppen aufgenommen.
        // Aus Gruppen, aus denen er entfernt wurde, wird er aus den Konversationen ausgetragen.
        $newGroupIds = $gruppen->pluck('id')->all();

        // Hinzufügen zu aktiven Gruppen-Konversationen (falls noch nicht Mitglied)
        $conversations = Conversation::withoutGlobalScopes()
            ->whereIn('group_id', $newGroupIds)
            ->where('type', 'group')
            ->where('is_active', true)
            ->get();

        foreach ($conversations as $conv) {
            $alreadyMember = $conv->users()->where('users.id', $user->id)->exists();
            if (! $alreadyMember) {
                $conv->users()->syncWithoutDetaching([
                    $user->id => ['joined_at' => now()],
                ]);
            }
        }

        // Entfernen aus Konversationen von Gruppen, denen der User nicht mehr angehört
        $removedGroupIds = Conversation::withoutGlobalScopes()
            ->whereHas('users', fn ($q) => $q->where('users.id', $user->id))
            ->where('type', 'group')
            ->whereNotIn('group_id', $newGroupIds)
            ->pluck('id');

        if ($removedGroupIds->isNotEmpty()) {
            DB::table('conversation_user')
                ->whereIn('conversation_id', $removedGroupIds)
                ->where('user_id', $user->id)
                ->delete();
        }
    }

    /**
     * Rollen zuweisen mit Berechtigungsprüfung.
     * Admin mit 'edit permission' kann alle Rollen zuweisen.
     * Admin mit 'assign roles to users' nur Rollen mit 'role is assignable'.
     */
    public function syncRoles(User $user, ?array $roleNames, User $admin): void
    {
        if (is_null($roleNames)) {
            return;
        }

        $before = $user->roles()->pluck('name')->sort()->values()->all();

        try {
            $this->applyRoles($user, $roleNames, $admin);
        } finally {
            $after = $user->roles()->pluck('name')->sort()->values()->all();
            $user->unsetRelation('roles');
            if ($before !== $after) {
                SecurityLog::record('rbac.user_roles_changed', $user->id, [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }
    }

    private function applyRoles(User $user, array $roleNames, User $admin): void
    {
        if ($admin->can('edit permission')) {
            $roles = Role::whereIn('name', $roleNames)->get()->unique();
            $user->roles()->sync($roles);
        } elseif ($admin->can('assign roles to users')) {
            $assignableRoles = Role::whereIn('name', $roleNames)
                ->whereHas('permissions', fn ($q) => $q->where('name', 'role is assignable'))
                ->get()
                ->unique();

            // Nicht-zuweisbare Rollen des Users erhalten (nicht überschreiben)
            $protectedRoles = $user->roles()
                ->whereDoesntHave('permissions', fn ($q) => $q->where('name', 'role is assignable'))
                ->get();

            $user->roles()->sync($assignableRoles);
            $user->roles()->attach($protectedRoles);
        }
    }

    /**
     * Direktberechtigungen synchronisieren.
     */
    public function syncPermissions(User $user, ?array $permissions): void
    {
        // Rechte gesperrter Module stehen nicht im Formular und bleiben unverändert.
        $keep = $user->getDirectPermissions()->pluck('name')
            ->intersect(\App\Model\Module::lockedPermissionNames())
            ->all();

        $before = $user->getDirectPermissions()->pluck('name')->sort()->values()->all();

        $user->syncPermissions(array_merge($permissions ?? [], $keep));

        $after = $user->load('permissions')->getDirectPermissions()->pluck('name')->sort()->values()->all();
        if ($before !== $after) {
            SecurityLog::record('rbac.user_permissions_changed', $user->id, [
                'added' => array_values(array_diff($after, $before)),
                'removed' => array_values(array_diff($before, $after)),
                'count_after' => count($after),
            ]);
        }
    }

    /**
     * Passwort setzen (Admin-initiiert). Bestehende Tokens und „Angemeldet bleiben“ des Kontos
     * werden widerrufen, damit eine Übernahme nicht fortbesteht.
     */
    public function setPassword(User $user, string $newPassword): void
    {
        $user->password = Hash::make($newPassword);
        $user->save();

        SecurityAccount::passwordChanged($user, 'account.password_set_by_admin');
    }

    /**
     * Zwei Konten als Familie verknüpfen (früher: sorg2). Die Familie wird über
     * den FamilyService gepflegt; sorg2 wird per Dual-Write mitgeführt.
     */
    public function linkSorgeberechtigte(User $user, int $sorg2Id): void
    {
        $partner = User::findOrFail($sorg2Id);
        app(FamilyService::class)->linkPair($user, $partner);
        $user->refresh();
    }

    /**
     * Konto aus seiner Familie lösen (früher: sorg2 auflösen).
     */
    public function unlinkSorgeberechtigte(User $user): void
    {
        app(FamilyService::class)->removeMember($user);
        $user->refresh();
    }

    /**
     * Willkommens-E-Mail erneut versenden: neues Passwort generieren und per Mail schicken.
     *
     * @return array{emailSent: bool, emailStatus: string}
     */
    public function resendWelcomeMail(User $user): array
    {
        $password = Str::password(12, true, true, true, false);

        $user->password = Hash::make($password);
        $user->changePassword = true;
        $user->lastEmail = Carbon::now();
        $user->save();

        $emailSent = false;
        $emailStatus = '';

        try {
            $emailSettings = app(EmailSetting::class);
            Mail::to($user->email)->send(new NewUserPasswordMail($user, $password, $emailSettings->new_user_welcome_text));
            $emailSent = true;
            $emailStatus = 'Willkommens-E-Mail wurde erfolgreich erneut versendet.';
            Log::info('Willkommens-E-Mail erneut versendet', ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            Log::error('Erneutes Versenden der Willkommens-E-Mail fehlgeschlagen: '.$e->getMessage(), [
                'user_id' => $user->id,
            ]);
            $emailStatus = 'Fehler: E-Mail konnte nicht versendet werden. Bitte kontaktieren Sie den Administrator.';
        }

        return compact('emailSent', 'emailStatus');
    }

    /**
     * Benutzer und abhängige Daten atomar löschen (in DB-Transaktion).
     *
     * @return string Leerstring bei Erfolg, Fehlermeldung bei Fehler
     */
    public function deleteUser(User $user): string
    {
        try {
            DB::transaction(function () use ($user) {
                $user->groups()->detach();

                // Aus der Familie lösen (räumt auch sorg2 auf)
                app(FamilyService::class)->removeMember($user);

                $user->schickzeiten()->where('users_id', $user->id)->forceDelete();

                Listen_Eintragungen::where('created_by', $user->id)->delete();
                Listen_Eintragungen::where('user_id', $user->id)->update(['user_id' => null, 'bemerkung' => null]);
                Discussion::where('owner', $user->id)->update(['owner' => null]);
                listen_termine::where('reserviert_fuer', $user->id)->delete();
                Poll::where('author_id', $user->id)->update(['author_id' => null]);
                Poll_Votes::where('author_id', $user->id)->delete();

                Liste::query()->where('besitzer', $user->id)->update(['besitzer' => null]);

                $user->listen_termine()->delete();
                $user->userRueckmeldung()->delete();
                $user->reinigung()->delete();
                $user->schickzeiten_own()->delete();
                $user->krankmeldungen()->withTrashed()->forceDelete();
                $user->comments()->delete();

                Post::query()->where('author', $user->id)->update(['author' => null]);

                $user->delete();
            });

            return '';
        } catch (\Exception $e) {
            Log::error('Fehler beim Löschen von User '.$user->id.': '.$e->getMessage());

            return $e->getMessage();
        }
    }

    /**
     * Massenlöschung mit Schutz vor geschützten Rollen.
     *
     * @param  array  $userIds
     * @return array{deleted: int, errors: string}
     */
    public function massDeleteUsers(array $userIds): array
    {
        $protectedRoles = app(GeneralSetting::class)->protected_roles
            ?: ['Administrator', 'Mitarbeiter', 'Schulbegleiter', 'Vereinsmitglied'];
        $deleted = 0;
        $errors = '';

        foreach ($userIds as $userId) {
            $user = User::find($userId);
            if (! $user) {
                continue;
            }

            if ($user->roles()->whereIn('name', $protectedRoles)->exists()) {
                $errors .= ($errors ? ', ' : 'Nicht gelöscht: ').$user->name;
                continue;
            }

            $error = $this->deleteUser($user);
            if ($error !== '') {
                $errors .= ($errors ? ', ' : 'Fehler bei: ').$user->name;
            } else {
                $deleted++;
            }
        }

        return compact('deleted', 'errors');
    }
}

