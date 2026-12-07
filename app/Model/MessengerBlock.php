<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Blockierung im Messenger: user_id hat blocked_user_id blockiert.
 */
class MessengerBlock extends Model
{
    protected $fillable = [
        'user_id',
        'blocked_user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function blockedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_user_id');
    }

    /**
     * IDs der Personen, die $userId blockiert hat.
     *
     * @return array<int,int>
     */
    public static function blockedIds(int $userId): array
    {
        return static::where('user_id', $userId)->pluck('blocked_user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * IDs der Personen, die $userId blockiert haben (bekommen von $userId keine Mitteilungen).
     *
     * @return array<int,int>
     */
    public static function blockerIds(int $userId): array
    {
        return static::where('blocked_user_id', $userId)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * IDs der Personen, zu denen in irgendeiner Richtung eine Blockierung besteht
     * (von $userId blockiert oder haben $userId blockiert).
     *
     * @return array<int,int>
     */
    public static function relatedIds(int $userId): array
    {
        return static::where('user_id', $userId)->pluck('blocked_user_id')
            ->merge(static::where('blocked_user_id', $userId)->pluck('user_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Hat $userId die Person $otherId blockiert? */
    public static function isBlocked(int $userId, int $otherId): bool
    {
        return static::where('user_id', $userId)->where('blocked_user_id', $otherId)->exists();
    }

    /** Besteht zwischen beiden Personen eine Blockierung (in beliebiger Richtung)? */
    public static function between(int $a, int $b): bool
    {
        return static::where(fn ($q) => $q->where('user_id', $a)->where('blocked_user_id', $b))
            ->orWhere(fn ($q) => $q->where('user_id', $b)->where('blocked_user_id', $a))
            ->exists();
    }
}
