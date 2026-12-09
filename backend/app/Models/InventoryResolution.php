<?php

namespace App\Models;

use App\Support\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Signalement d'une anomalie : motif, référence (n° d'OR…), commentaire, pièces jointes. */
class InventoryResolution extends Model
{
    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(InventoryAttachment::class, 'resolution_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'outcome' => $this->outcome,
            'outcome_label' => InventoryAnomaly::OUTCOME_LABELS[$this->outcome] ?? $this->outcome,
            'reference' => $this->reference,
            'comment' => $this->comment,
            'vehicle_type' => $this->vehicle_type,
            'user' => $this->user?->name,
            'updated_at' => $this->updated_at?->toIso8601String(),
            'attachments' => $this->attachments->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'name' => $a->name, 'url' => Media::url($a->path)])->values(),
        ];
    }
}
