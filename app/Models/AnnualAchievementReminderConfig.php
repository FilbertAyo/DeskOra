<?php

namespace App\Models;

use App\Concerns\HasShortId;
use Illuminate\Database\Eloquent\Model;

class AnnualAchievementReminderConfig extends Model
{
    use HasShortId;

    public const PERMISSION_GENERATE_STAFF = 'generate staff annual achievement reports';

    protected $fillable = [
        'year',
        'starts_on',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'starts_on' => 'date',
            'is_active' => 'boolean',
        ];
    }
}
