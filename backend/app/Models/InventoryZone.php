<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Zone d'un lieu (rangée, hall…) ; peut n'accepter que certains types de véhicules. */
class InventoryZone extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['vehicle_types' => 'array'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    /** La zone accepte-t-elle ce type ? Sans type défini, elle accepte tout. */
    public function accepts(?string $type): bool
    {
        return ! $this->vehicle_types || ! $type || in_array($type, $this->vehicle_types, true);
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'location_id' => $this->location_id, 'name' => $this->name, 'vehicle_types' => $this->vehicle_types ?? []];
    }
}
