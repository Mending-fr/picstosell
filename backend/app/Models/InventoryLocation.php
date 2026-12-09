<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lieu d'inventaire : d'un garage (parc, atelier…) ou partagé par tout un groupe (local de stockage). */
class InventoryLocation extends Model
{
    protected $guarded = ['id'];

    public function zones(): HasMany
    {
        return $this->hasMany(InventoryZone::class, 'location_id')->orderBy('position')->orderBy('id');
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    /** Lieux visibles depuis un garage : les siens et ceux de son groupe. */
    public function scopeVisibleFrom(Builder $q, Garage $g): void
    {
        $q->where(fn ($w) => $w->where('garage_id', $g->id)->when($g->group_id, fn ($x) => $x->orWhere('group_id', $g->group_id)));
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'scope' => $this->group_id ? 'group' : 'garage',
            'garage_id' => $this->garage_id,
            'group_id' => $this->group_id,
            'zones' => $this->relationLoaded('zones') ? $this->zones->map->toApi()->values() : [],
        ];
    }
}
