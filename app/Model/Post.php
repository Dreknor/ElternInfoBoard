<?php

namespace App\Model;

use App\Model\Concerns\HasAudience;
use App\Observers\PostObserver;
use App\Traits\HasCommentsWithOptionalParent;
use App\Traits\NotificationTrait;
use Artisanry\Commentable\Traits\HasComments;
use Bkwld\Cloner\Cloneable;
use Carbon\Carbon;
use DevDojo\LaravelReactions\Contracts\ReactableInterface;
use DevDojo\LaravelReactions\Traits\Reactable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

#[ObservedBy([PostObserver::class])]
class Post extends Model implements Auditable, HasMedia, ReactableInterface
{
    use Cloneable;
    use HasComments, HasCommentsWithOptionalParent {
        HasCommentsWithOptionalParent::comment insteadof HasComments;
    }
    use HasFactory;
    use HasRelationships;
    use InteractsWithMedia;
    use HasAudience;
    use NotificationTrait;
    use \OwenIt\Auditing\Auditable;
    use Reactable;
    use SoftDeletes;

    protected $fillable = ['header', 'news', 'released', 'author', 'archiv_ab', 'type', 'reactable', 'external', 'confidential', 'published_wp_id', 'send_at', 'read_receipt', 'read_receipt_deadline', 'read_receipt_scope', 'no_header', 'zielgruppe'];

    protected array $cloneable_relations = ['groups', 'recipientUsers', 'rueckmeldung'];

    protected $with = ['rueckmeldung'];

    protected function casts(): array
    {
        return [
            'archiv_ab' => 'datetime',
            'read_receipt_deadline' => 'datetime',
            'reactable' => 'boolean',
            'external' => 'boolean',
            'confidential' => 'boolean',
            'read_receipt' => 'boolean',
            'no_header' => 'boolean',
        ];
    }


    protected static function audienceManagePermission(): string
    {
        return 'edit posts';
    }

    protected static function audienceAuthorColumn(): ?string
    {
        return 'author';
    }

    public static function cacheVersion(): int
    {
        return (int) Cache::get('posts_cache_version', 1);
    }

    /**
     * Invalidiert die Nachrichten-Caches für alle Benutzer, indem die
     * Cache-Version erhöht wird.
     */
    public static function bumpCacheVersion(): void
    {
        Cache::forever('posts_cache_version', self::cacheVersion() + 1);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class);
    }

    public function autor(): HasOne
    {
        return $this->hasOne(User::class, 'id', 'author')->withDefault([
            'name' => config('app.name'),
        ]);
    }

    public function rueckmeldung(): HasOne
    {
        return $this->hasOne(Rueckmeldungen::class);
    }

    public function userRueckmeldung(): HasMany
    {
        return $this->hasMany(UserRueckmeldungen::class);
    }

    /**
     * Empfänger über die Gruppen. Für alle Empfänger (inkl. direkt
     * freigegebener Personen) recipients() bzw. hasRecipient() verwenden.
     */
    public function users(): HasManyDeep
    {
        return $this->hasManyDeep(User::class, ['group_post', Group::class, 'group_user']);
    }

    /**
     * Direkt (ohne Gruppe) freigegebene Personen.
     */
    public function recipientUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'post_user')->withTimestamps();
    }

    /**
     * Alle Empfänger: Mitglieder der Gruppen und direkt freigegebene Personen, ohne Duplikate.
     */
    public function recipients(): EloquentCollection
    {
        return $this->users->concat($this->recipientUsers)->unique('id')->values();
    }

    public function hasRecipient(User $user): bool
    {
        return self::query()->whereKey($this->id)->forRecipient($user)->exists();
    }

    /**
     * Schränkt eine Abfrage auf Beiträge ein, die der Nutzer über eine Gruppe
     * oder als direkt freigegebene Person erhält. Funktioniert auch auf
     * Query-Buildern, die nicht vom Post-Model stammen (Tabelle `posts`).
     */
    public static function constrainToRecipient($query, User|int $user): void
    {
        $userId = $user instanceof User ? $user->id : $user;

        $query->where(function ($q) use ($userId) {
            $q->whereExists(function ($sub) use ($userId) {
                $sub->selectRaw(1)
                    ->from('group_post')
                    ->join('group_user', 'group_post.group_id', '=', 'group_user.group_id')
                    ->whereColumn('group_post.post_id', 'posts.id')
                    ->where('group_user.user_id', $userId);
            })->orWhereExists(function ($sub) use ($userId) {
                $sub->selectRaw(1)
                    ->from('post_user')
                    ->whereColumn('post_user.post_id', 'posts.id')
                    ->where('post_user.user_id', $userId);
            });
        });
    }

    #[Scope]
    protected function forRecipient(Builder $query, User|int $user): Builder
    {
        self::constrainToRecipient($query, $user);

        return $query;
    }

    /**
     * Vertrauliche Beiträge anderer ausblenden, die der Nutzer nicht als Empfänger
     * (Gruppe oder direkt freigegeben) erhält. Für alle Abfragen, die sonst über
     * Berechtigungen wie „view all“, „create posts“ oder „edit posts“ alle Beiträge laden.
     */
    #[Scope]
    protected function withoutForeignConfidential(Builder $query, User $user): void
    {
        $query->where(function ($q) use ($user) {
            $q->where('posts.confidential', false)
                ->orWhere('posts.author', $user->id)
                // Empfänger: Gruppenmitglieder und direkt freigegebene Personen
                ->orWhere(fn ($r) => self::constrainToRecipient($r, $user));
        });
    }

    /**
     * Darf der Nutzer nicht freigegebene Beiträge anderer sehen (H-4)? Das Team:
     * „view all“ (alle Beiträge, auch unveröffentlichte), Bearbeiten oder Freigeben.
     */
    public static function canSeeUnreleased(User $user): bool
    {
        return $user->can('view all') || $user->can('edit posts') || $user->can('release posts');
    }

    /**
     * Nicht freigegebene Beiträge nur für den Autor und das Team („view all“,
     * Bearbeitungs- oder Freigaberecht) (H-4).
     */
    #[Scope]
    protected function releasedFor(Builder $query, User $user): void
    {
        if (self::canSeeUnreleased($user)) {
            return;
        }

        $query->where(fn ($q) => $q->where('posts.released', 1)->orWhere('posts.author', $user->id));
    }

    /** Ist der Nutzer Autor oder Empfänger (Gruppe oder direkt freigegeben)? */
    public function isAuthorOrRecipient(User $user): bool
    {
        return (int) $this->author === $user->id || $this->hasRecipient($user);
    }

    /**
     * Vertraulicher Beitrag, den der Nutzer weder verfasst noch erhalten hat –
     * dann gilt keine Berechtigung („view all“, „edit posts“, …).
     */
    public function isHiddenFrom(User $user): bool
    {
        return (bool) $this->confidential && ! $this->isAuthorOrRecipient($user);
    }

    public function poll(): HasOne
    {
        return $this->hasOne(Poll::class, 'post_id');
    }

    public function getIsArchivedAttribute(): bool
    {
        return ! ($this->archiv_ab > Carbon::now());
    }

    #[Scope]
    protected function notArchived(Builder $query): Builder
    {
        return $query->where('archiv_ab', '>', now());
    }

    #[Scope]
    protected function released(Builder $query): Builder
    {
        return $query->where('released', 1);
    }

    public function getSendAttribute(): ?Carbon
    {
        if (! is_null($this->send_at)) {
            return Carbon::createFromFormat('Y-m-d H:i:s', $this->send_at);
        }

        return null;
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(ReadReceipts::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(PostReport::class);
    }

    public function openReports(): HasMany
    {
        return $this->hasMany(PostReport::class)->whereNull('resolved_at');
    }

    public function userReaction(?User $user = null)
    {
        if (is_null($user)) {
            $user = auth()->user();
        }

        return $this->reactions()
            ->where('responder_id', $user->id)
            ->where('responder_type', get_class($user))->first()?->name;
    }

    /**
     * Verkleinerte Bildfassungen für die App (B-12): Listenvorschau und Detailansicht.
     * Originale bleiben unverändert; ältere Bilder ohne Vorschau werden im Original geliefert.
     */
    public function registerMediaConversions(?\Spatie\MediaLibrary\MediaCollections\Models\Media $media = null): void
    {
        if ($media && ! str_starts_with((string) $media->mime_type, 'image/')) {
            return;
        }

        $this->addMediaConversion('thumb')
            ->width(400)
            ->performOnCollections('images', 'header');

        $this->addMediaConversion('preview')
            ->width(1200)
            ->performOnCollections('images', 'header');
    }
}
