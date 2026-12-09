<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une ligne du journal : qui a fait quoi, sur quoi, et quand. */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'label' => \App\Support\Activity::label($this->action),
            'user' => $this->user?->name,
            'garage_id' => $this->garage_id,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'data' => $this->data ?? (object) [],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
