<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Log;

/**
 * Class Rueckmeldungen
 */
class Rueckmeldungen extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * @var string
     */
    protected $table = 'rueckmeldungen';

    /**
     * @var array
     */
    protected $fillable = ['post_id', 'empfaenger', 'ende', 'text', 'pflicht', 'type', 'commentable', 'max_answers', 'min_answers', 'multiple', 'liste_id', 'terminliste_start_date', 'terminliste_end_date', 'scope'];

    /**
     * @var array
     */
    protected $visible = ['post_id', 'empfaenger', 'ende', 'text', 'pflicht', 'type', 'max_answers', 'min_answers', 'multiple', 'liste_id', 'terminliste_start_date', 'terminliste_end_date', 'commentable', 'scope'];

    /**
     * @var array
     */
    protected $appends = ['active'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ende' => 'datetime',
            'beendet_am' => 'datetime',
            'pflicht' => 'boolean',
            'commentable' => 'boolean',
            'multiple' => 'boolean',
            'terminliste_start_date' => 'date',
            'terminliste_end_date' => 'date',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }

    public function beendetVon(): BelongsTo
    {
        return $this->belongsTo(User::class, 'beendet_von');
    }

    /**
     * Wurde die Rückmeldung als nicht mehr benötigt beendet?
     */
    public function isBeendet(): bool
    {
        return $this->beendet_am !== null;
    }

    /**
     * Offen für Antworten: nicht beendet und Frist (einschließlich des Frist-Tages) nicht abgelaufen.
     */
    public function isOffen(): bool
    {
        return ! $this->isBeendet()
            && (! $this->ende || $this->ende->copy()->endOfDay()->isFuture());
    }

    /**
     * Nur nicht beendete Rückmeldungen.
     */
    public function scopeNichtBeendet($query)
    {
        return $query->whereNull('beendet_am');
    }

    public function userRueckmeldungen(): HasMany
    {
        /*
        if ($this->type == 'abfrage') {
            return $this->hasManyTh(AbfrageAntworten::class, 'rueckmeldung_id');
        }
*/
        return $this->hasMany(UserRueckmeldungen::class, 'post_id', 'post_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(AbfrageOptions::class, 'rueckmeldung_id');
    }


    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saved(function ($rueckmeldung) {
            // Beenden/Reaktivieren ändert die Nachricht für alle Empfänger: Nachrichten-Caches verwerfen
            if ($rueckmeldung->wasChanged('beendet_am')) {
                Post::bumpCacheVersion();
            }

            $post = $rueckmeldung->post;
            if ($post && $rueckmeldung->ende && ($post->archiv_ab === null || $rueckmeldung->ende->greaterThan($post->archiv_ab))) {
                $post->update([
                    'archiv_ab' => $rueckmeldung->ende,
                ]);
            }
        });

        static::updated(function ($rueckmeldung) {
            $post = $rueckmeldung->post;
            if ($post && $rueckmeldung->ende && ($post->archiv_ab === null || $rueckmeldung->ende->greaterThan($post->archiv_ab))) {
                $post->update([
                    'archiv_ab' => $rueckmeldung->ende,
                ]);
            }
        });
    }

    public function liste(): BelongsTo
    {
        return $this->belongsTo(Liste::class, 'liste_id');
    }

    public function isTerminliste(): bool
    {
        return $this->type === 'terminliste';
    }

    /**
     * Determine if the feedback is still active (deadline has not passed).
     *
     * @return bool
     */
    public function getActiveAttribute(): bool
    {
        return ! $this->isBeendet() && $this->ende && $this->ende->isFuture();
    }

    /**
     * Hinweis für Eltern zur Zahl der anzukreuzenden Auswahl-Antworten, z. B. „bitte 1 bis 2 Antworten ankreuzen“.
     */
    public function answerRangeHint(): ?string
    {
        $min = (int) $this->min_answers;
        $max = (int) $this->max_answers;

        return match (true) {
            $min > 0 && $max > 0 && $min === $max => $min === 1 ? 'bitte genau eine Antwort ankreuzen' : "bitte genau {$min} Antworten ankreuzen",
            $min > 0 && $max > 0 => "bitte {$min} bis {$max} Antworten ankreuzen",
            $min > 0 => $min === 1 ? 'bitte mindestens eine Antwort ankreuzen' : "bitte mindestens {$min} Antworten ankreuzen",
            $max > 1 => "höchstens {$max} Antworten",
            default => null,
        };
    }
}
