<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Poll_Answers extends Model
{
    use HasFactory;

    protected $table = 'poll_answers';

    /** Einzelne Antworten gibt es nur bei namentlichen Umfragen (mit user_id). */
    protected $fillable = ['poll_id', 'question_id', 'option_id', 'user_id'];

    public function option(): BelongsTo
    {
        return $this->belongsTo(Poll_Option::class, 'option_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
