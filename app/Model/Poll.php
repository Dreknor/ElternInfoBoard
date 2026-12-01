<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Poll extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = ['poll_name', 'description', 'ends', 'post_id', 'author_id', 'max_number', 'anonymous'];

    protected function casts(): array
    {
        return [
            'ends' => 'date',
            'anonymous' => 'boolean',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(Poll_Option::class, 'poll_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(Poll_Votes::class, 'poll_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(Poll_Answers::class, 'poll_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(PollQuestion::class, 'poll_id')->orderBy('position')->orderBy('id');
    }

    public function hasEnded(): bool
    {
        return $this->ends !== null && $this->ends->copy()->endOfDay()->isPast();
    }

    public function hasVoted(int $userId): bool
    {
        return $this->votes()->where('author_id', $userId)->exists();
    }
}
