<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Model;

class VertretungsplanAbsence extends Model
{
    protected $fillable = [
        'name',
        'start_date',
        'end_date',
        'reason',
        'absence_id',
    ];

    protected $table = 'vertretungsplan_absences';

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }
}
