<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Eine Frage einer Umfrage mit eigenen Antwortmöglichkeiten und Höchstzahl.
 */
class PollQuestion extends Model
{
    protected $table = 'poll_questions';

    protected $fillable = ['poll_id', 'question', 'max_number', 'position'];

    protected function casts(): array
    {
        return [
            'max_number' => 'integer',
            'position' => 'integer',
        ];
    }

    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class, 'poll_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(Poll_Option::class, 'question_id')->orderBy('id');
    }
}
