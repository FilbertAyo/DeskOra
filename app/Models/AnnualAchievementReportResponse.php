<?php

namespace App\Models;

use App\Concerns\HasShortId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnualAchievementReportResponse extends Model
{
    use HasShortId;

    public const STATUS_GENERATED = 'generated';

    public const STATUS_ALREADY_GENERATED = 'already_generated';

    protected $fillable = [
        'user_id',
        'year',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
