<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Poll_Option extends Model
{
    use HasFactory;

    protected $table = 'poll_options';

    protected $fillable = ['poll_id', 'question_id', 'option', 'votes_count'];

    protected $visible = ['option'];

    protected function casts(): array
    {
        return ['votes_count' => 'integer'];
    }

    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class, 'poll_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(PollQuestion::class, 'question_id');
    }
}
