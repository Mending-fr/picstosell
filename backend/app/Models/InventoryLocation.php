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

    protected function casts(): array
    {
        return ['vehicle_types' => 'array'];
    }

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

    /**
     * Types acceptés à un endroit : ceux de la zone s'ils sont définis, sinon ceux du lieu.
     * Tableau vide : tous les types.
     *
     * @return list<string>
     */
    public static function typesAt(?self $location, ?InventoryZone $zone = null): array
    {
        if ($zone && $zone->vehicle_types) {
            return array_values($zone->vehicle_types);
        }
        $location ??= $zone?->location;

        return array_values($location?->vehicle_types ?? []);
    }

    /** Un véhicule de ce type est-il à sa place ? Type inconnu ou aucun type imposé : oui. */
    public static function allows(array $types, ?string $type): bool
    {
        return ! $types || ! $type || in_array($type, $types, true);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'scope' => $this->group_id ? 'group' : 'garage',
            'garage_id' => $this->garage_id,
            'group_id' => $this->group_id,
            'vehicle_types' => $this->vehicle_types ?? [],
            'zones' => $this->relationLoaded('zones') ? $this->zones->map->toApi()->values() : [],
        ];
    }
}
