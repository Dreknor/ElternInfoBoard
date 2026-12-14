<?php

namespace App\Model;

use App\Enums\GuardianRight;
use App\Model\Scopes\ExcludeStudentAccounts;
use App\Services\Family\FamilyResolver;
use App\Services\Push\WebPushRouting;
use Carbon\Carbon;
use DevDojo\LaravelReactions\Traits\Reacts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Traits\HasRoles;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

/**
 * Class User
 */
class User extends Authenticatable implements Auditable
{
    use HasApiTokens;
    use HasFactory;
    use HasPushSubscriptions;
    use HasRelationships;
    use HasRoles {
        assignRole as protected traitAssignRole;
        syncRoles as protected traitSyncRoles;
        givePermissionTo as protected traitGivePermissionTo;
        syncPermissions as protected traitSyncPermissions;
    }
    use Notifiable;
    use \OwenIt\Auditing\Auditable;
    use Reacts;
    use SoftDeletes;

    // fill uuid column
    protected static function booted(): void
    {
        parent::boot();
        static::creating(fn ($foo) => $foo->uuid = Str::uuid());

        // Schülerkonten fehlen in jeder Nutzerabfrage (docs/konzept-schuelerkonten.md §5).
        static::addGlobalScope(new ExcludeStudentAccounts);

        // Schülerkonten haben nie E-Mail, Benachrichtigungen, Kopie oder Messenger-Sichtbarkeit (§3, §5).
        static::saving(function (self $user) {
            if ($user->isStudent()) {
                $user->email = null;
                $user->benachrichtigung = 'off';
                $user->sendCopy = 0;
                $user->messenger_discoverable = false;
                $user->track_login = false;
                $user->changeSettings = false;
                $user->publicMail = null;
                $user->publicPhone = null;
                $user->phone = null;
                $user->sorg2 = null;
                $user->family_id = null;
            }
        });

        // Beim Deaktivieren eines Kontos alle App-/API-Tokens widerrufen (protokolliert im Sicherheitsprotokoll).
        // Sanctum lehnt Tokens deaktivierter Konten ohnehin ab; so bleiben sie auch nach einer Reaktivierung ungültig.
        static::updated(function (self $user) {
            if ($user->wasChanged('is_active') && $user->is_active === false) {
                \App\Services\Security\AccountSecurity::revokeTokens($user, 'account_deactivated');
            }
        });
    }

    /**
     * Schülerkonten bekommen nie Rollen oder Rechte (docs/konzept-schuelerkonten.md §5.2).
     * Die Sperre greift für jeden Aufrufer, nicht nur für die Verwaltungsmasken.
     */
    public function assignRole(...$roles)
    {
        $this->guardStudentPermissions();

        return $this->traitAssignRole(...$roles);
    }

    public function syncRoles(...$roles)
    {
        $this->guardStudentPermissions(! empty(array_filter(\Illuminate\Support\Arr::flatten($roles))));

        return $this->traitSyncRoles(...$roles);
    }

    public function givePermissionTo(...$permissions)
    {
        $this->guardStudentPermissions();

        return $this->traitGivePermissionTo(...$permissions);
    }

    public function syncPermissions(...$permissions)
    {
        $this->guardStudentPermissions(! empty(array_filter(\Illuminate\Support\Arr::flatten($permissions))));

        return $this->traitSyncPermissions(...$permissions);
    }

    private function guardStudentPermissions(bool $granting = true): void
    {
        if ($granting && $this->isStudent()) {
            throw new \LogicException('Schülerkonten erhalten keine Rollen oder Rechte.');
        }
    }

    /** Schülerkonten bekommen nie Mails (docs/konzept-schuelerkonten.md §3). */
    public function routeNotificationForMail($notification = null): ?string
    {
        return $this->isStudent() ? null : $this->email;
    }

    /** Browser-Abos ohne die Geräte, auf denen die App bereits Push erhält (sonst doppelte Mitteilungen). */
    public function routeNotificationForWebPush(): EloquentCollection
    {
        return WebPushRouting::subscriptionsFor($this);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name', 'email', 'publicMail', 'publicPhone', 'phone', 'sorg2', 'password', 'changePassword', 'benachrichtigung', 'lastEmail', 'sendCopy', 'track_login', 'uuid', 'releaseCalendar', 'calendar_prefix', 'changeSettings',
        'is_active', 'deactivated_at', 'messenger_discoverable',
        'ucs_uuid', 'ucs_username', 'ucs_oidc_sub', 'ucs_school', 'ucs_synced_at', 'ucs_source',
        'family_id',
        'account_type', 'username',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password', 'remember_token', 'student_code_hash',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'lastEmail' => 'datetime',
            'changePassword' => 'boolean',
            'last_online_at' => 'datetime',
            'track_login' => 'boolean',
            'changeSettings' => 'boolean',
            'is_active' => 'boolean',
            'deactivated_at' => 'datetime',
            'messenger_discoverable' => 'boolean',
            'ucs_synced_at' => 'datetime',
            'student_code_expires_at' => 'datetime',
            'student_consent_at' => 'datetime',
        ];
    }

    /** Kontoart: normales Konto (Eltern, Mitarbeitende, Verwaltung). */
    public const ACCOUNT_STANDARD = 'standard';

    /** Kontoart: Schülerkonto (docs/konzept-schuelerkonten.md §3). */
    public const ACCOUNT_STUDENT = 'student';

    /**
     * Ist das ein Schülerkonto? Die einzige Abfrage der Kontoart im restlichen Code.
     */
    public function isStudent(): bool
    {
        return $this->account_type === self::ACCOUNT_STUDENT;
    }

    /**
     * Nur normale Konten. Entspricht dem globalen Scope ExcludeStudentAccounts; bleibt für
     * Abfragen, die globale Scopes aufheben (`withoutGlobalScopes()`).
     */
    public function scopeWithoutStudents(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('account_type'), '!=', self::ACCOUNT_STUDENT);
    }

    /** Normale Konten und Schülerkonten (nur Anmeldung, Schülerverwaltung, Schüleransicht). */
    public function scopeWithStudents(Builder $query): Builder
    {
        return $query->withoutGlobalScope(ExcludeStudentAccounts::class);
    }

    /** Nur Schülerkonten. */
    public function scopeStudents(Builder $query): Builder
    {
        return $query->withoutGlobalScope(ExcludeStudentAccounts::class)
            ->where($query->qualifyColumn('account_type'), self::ACCOUNT_STUDENT);
    }

    /** Das Kind, zu dem dieses Schülerkonto gehört (`children.user_id`). */
    public function studentChild(): HasOne
    {
        return $this->hasOne(Child::class, 'user_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'user_id');
    }

    protected function lastEmail(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => Carbon::createFromFormat('Y-m-d H:i:s', ($value != null) ? $value : $this->created_at),
        );
    }

    public function files(): Collection
    {
        return $this->groups()->with('media')->get()->pluck('media')->flatten()->unique('file_name')->sortBy('file_name')->values();
    }

    /**
     * Verknüpfte Kinder
     */
    public function children_rel(): BelongsToMany
    {
        return $this->belongsToMany(Child::class, 'child_user')
            ->using(ChildGuardian::class)
            ->withPivot(ChildGuardian::PIVOT_COLUMNS)
            ->withTimestamps();
    }

    /** @var list<int>|null */
    protected ?array $familyUserIdsCache = null;

    /**
     * IDs aller Familienmitglieder inkl. self (FamilyResolver, pro Instanz gemerkt).
     *
     * @return list<int>
     */
    public function familyUserIds(): array
    {
        return $this->familyUserIdsCache ??= app(FamilyResolver::class)->familyUserIds($this);
    }

    public function isFamilyMember(self|int|null $other): bool
    {
        if ($other === null) {
            return false;
        }

        return in_array($other instanceof self ? $other->id : (int) $other, $this->familyUserIds(), true);
    }

    public function forgetFamilyCache(): void
    {
        $this->familyUserIdsCache = null;
        $this->familyRueckmeldungenCache = null;
    }

    /**
     * Familie / Haushalt (Abrechnungseinheit), max. eine pro Person.
     */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * Alle Mitglieder der eigenen Familie (inkl. self); ohne Familie nur self.
     */
    public function familyMembers(): HasMany
    {
        if ($this->family_id === null) {
            return $this->hasMany(self::class, 'id', 'id');
        }

        return $this->hasMany(self::class, 'family_id', 'family_id');
    }

    /**
     * Kinder, auf die dieser User Zugriff hat (optional mit bestimmtem Recht).
     * Welche Beziehungen zählen, entscheidet der FamilyResolver.
     *
     * @return EloquentCollection<int, Child>
     */
    public function children(?GuardianRight $right = null): EloquentCollection
    {
        return app(FamilyResolver::class)->childrenFor($this, $right);
    }

    /**
     * Verknüpfte Gruppen
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->withPivot(['is_auto_provisioned', 'provisioned_via_child_id', 'synced_at'])
            ->withTimestamps();
    }

    public function ownGroups(): HasMany
    {
        return $this->hasMany(Group::class, 'owner_id');
    }

    /**
     * E-Mail-Adresse, die $viewer in Gruppenlisten von diesem User sehen darf:
     * die öffentliche E-Mail; fehlt sie, sehen Mitarbeiter (Recht „edit groups“)
     * die Konto-E-Mail, alle anderen nichts.
     */
    public function groupContactMailFor(?User $viewer): ?string
    {
        if (filled($this->publicMail)) {
            return $this->publicMail;
        }

        return $this->showsAccountMailTo($viewer) ? $this->email : null;
    }

    /**
     * Ob $viewer statt einer öffentlichen E-Mail die Konto-E-Mail angezeigt bekommt.
     */
    public function showsAccountMailTo(?User $viewer): bool
    {
        return blank($this->publicMail)
            && filled($this->email)
            && $viewer?->can('edit groups') === true;
    }

    /**
     * Posts verknüpft über die Gruppen
     */
    public function posts(): HasManyDeep
    {
        return $this->hasManyDeep(Post::class, ['group_user', Group::class, 'group_post']);
    }

    public function sites(): HasManyDeep
    {
        return $this->hasManyDeep(Site::class, ['group_user', Group::class, 'site_group']);
    }

    public function vertretungen(): HasManyDeep
    {
        return $this->hasManyDeep(Vertretung::class, ['group_user', Group::class], ['user_id', 'id', 'klasse']);
    }

    /**
     * Posts verknüpft über die Gruppen
     */
    public function postsNotArchived(): HasManyDeep
    {
        return $this->hasManyDeep(Post::class, ['group_user', Group::class, 'group_post'])
            ->where('archiv_ab', '>', now());
    }

    /**
     * Beiträge, die der Nutzer über Gruppen oder als direkt freigegebene Person erhält
     * (ohne Prüfung von Freigabe/Archiv, ohne Duplikate).
     */
    public function visiblePosts(): Builder
    {
        return Post::query()->forRecipient($this);
    }

    /**
     * Termine, die der Nutzer über Gruppen oder als direkt freigegebene Person erhält.
     */
    public function visibleTermine(): Builder
    {
        return Termin::query()->forRecipient($this);
    }

    /**
     * Termine, die der Nutzer für sich ausgeblendet hat (B-102).
     */
    public function hiddenTermine(): BelongsToMany
    {
        return $this->belongsToMany(Termin::class, 'termin_hidden')->withTimestamps();
    }

    /**
     * Listen, die der Nutzer über Gruppen oder als direkt freigegebene Person erhält.
     */
    public function visibleListen(): Builder
    {
        return Liste::query()->forRecipient($this);
    }

    /**
     * Eigene Posts
     */
    public function own_posts(): HasMany
    {
        return $this->hasMany(Post::class, 'author');
    }

    /**
     * Termine Verknüpft über Gruppen
     */
    public function termine(): HasManyDeep
    {
        return $this->hasManyDeep(Termin::class, ['group_user', Group::class, 'group_termine']);
    }

    public function listen(): HasManyDeep
    {
        return $this->hasManyDeep(Liste::class, ['group_user', Group::class, 'group_listen']);
    }

    public function listen_termine(): HasMany
    {
        return $this->hasMany(listen_termine::class, 'reserviert_fuer');
    }

    /**
     * Gebuchte Listentermine der ganzen Familie.
     */
    public function getListenTermine()
    {
        return listen_termine::query()->whereIn('reserviert_fuer', $this->familyUserIds())->get();
    }

    // Sorgeberechtigter 2

    public function sorgeberechtigter2(): HasOne
    {
        return $this->hasOne(self::class, 'sorg2');
    }

    /**
     * Check if user has an old password that needs to be reset
     */
    public function hasOldPassword(): bool
    {
        return $this->changePassword;
    }

    public function userRueckmeldung(): HasMany
    {
        return $this->hasMany(UserRueckmeldungen::class, 'users_id');
    }

    /**
     * Rückmeldungen der ganzen Familie (FamilyResolver).
     */
    public function getRueckmeldung(): mixed
    {
        return $this->familyRueckmeldungenCache ??= UserRueckmeldungen::query()
            ->whereIn('users_id', $this->familyUserIds())
            ->get();
    }

    protected ?Collection $familyRueckmeldungenCache = null;

    public function Reinigung(): HasMany
    {
        return $this->hasMany(Reinigung::class, 'users_id', 'id');
    }

    /**
     * @return mixed|string
     */
    public function getFamilieNameAttribute(): mixed
    {
        $Name = explode(' ', $this->name);

        if (count($Name) > 2) {
            $Familienname = '';
            for ($key = 1; $key < count($Name); $key++) {
                $Familienname .= ' '.$Name[$key];
            }

            return $Familienname;
        }

        if (array_key_exists(1, $Name)) {
            return $Name[1];
        }

        return Str::of($this->name)->trim();
    }

    public function getVornameAttribute()
    {

        $vorname = Str::before($this->name, ' ');

        return $vorname;
    }

    public function schickzeiten(): HasMany
    {
        // Eigene (erstellte) Schickzeiten. Sichtbarkeit für Familie/Kinder läuft
        // über Kind bzw. FamilyResolver, nicht mehr über orWhere(sorg2).
        return $this->hasMany(Schickzeiten::class, 'users_id');
    }

    public function schickzeiten_own(): HasMany
    {
        return $this->hasMany(Schickzeiten::class, 'users_id');
    }

    // Krankmeldungen

    /**
     * Selbst erstellte Krankmeldungen (Autor). Für die Anzeige aller sichtbaren
     * Meldungen siehe Krankmeldungen::scopeVisibleTo().
     */
    public function krankmeldungen(): HasMany
    {
        return $this->hasMany(Krankmeldungen::class, 'users_id')->orderByDesc('created_at');
    }

    public function comments(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(Comment::class, 'creator');
    }

    public function discussions(): HasMany
    {
        return $this->hasMany(Discussion::class, 'owner');
    }

    public function mails(): HasMany
    {
        return $this->hasMany(Mail::class, 'senders_id')->orderByDesc('created_at');
    }

    public function read_receipts(): HasMany
    {
        return $this->hasMany(ReadReceipts::class, 'user_id');
    }

    public function pollVotes(): HasMany
    {
        return $this->hasMany(Poll_Votes::class, 'author_id');
    }

    /**
     * Eigene Pflichtstunden. Familien-/Einheitssicht: PflichtstundenService.
     */
    public function pflichtstunden(): HasMany
    {
        return $this->hasMany(Pflichtstunde::class, 'user_id');
    }

    // ── Messenger-Beziehungen ─────────────────────────────────

    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(Conversation::class, 'conversation_user')
            ->withPivot(['joined_at', 'muted_until', 'last_read_at'])
            ->withTimestamps();
    }

    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function messageReports(): HasMany
    {
        return $this->hasMany(MessageReport::class, 'reporter_id');
    }

    /** Personen, die dieser Nutzer im Messenger blockiert hat. */
    public function blockedUsers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'messenger_blocks', 'user_id', 'blocked_user_id')
            ->withTimestamps();
    }

    /**
     * IDs der Personen, die dieser Nutzer im Messenger blockiert hat.
     *
     * @return array<int,int>
     */
    public function blockedIds(): array
    {
        return MessengerBlock::blockedIds($this->id);
    }

    /** Besteht zwischen beiden Personen eine Blockierung (in beliebiger Richtung)? */
    public static function blocksBetween(self|int $a, self|int $b): bool
    {
        return MessengerBlock::between($a instanceof self ? $a->id : $a, $b instanceof self ? $b->id : $b);
    }

    public function postReports(): HasMany
    {
        return $this->hasMany(PostReport::class, 'reporter_id');
    }

    // ── Erinnerungssystem ─────────────────────────────────────

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(ReminderLog::class, 'user_id');
    }

    /**
     * Im Kontaktformular auswählbare Personen: alle mit der Permission
     * „show in contact form“ – direkt vergeben oder über eine ihrer Rollen.
     */
    public function scopeContactRecipients(Builder $query): Builder
    {
        $permission = fn ($p) => $p->where('name', 'show in contact form');

        return $query->where(fn ($q) => $q
            ->whereHas('permissions', $permission)
            ->orWhereHas('roles.permissions', $permission));
    }
}
