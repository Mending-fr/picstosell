<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ce qu'une équipe doit compter : une zone, ou un lieu entier, dans un garage. */
class InventoryTeamZone extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function zone(): BelongsTo
    {
        return $this->belongsTo(InventoryZone::class, 'zone_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    public function toApi(): array
    {
        $loc = $this->location ?? $this->zone?->location;

        return [
            'id' => $this->id,
            'garage_id' => $this->garage_id,
            'garage' => $this->garage?->name,
            'location_id' => $loc?->id,
            'location' => $loc?->name,
            'zone_id' => $this->zone_id,
            'zone' => $this->zone?->name,
            'vehicle_types' => InventoryLocation::typesAt($loc, $this->zone),
        ];
    }
}
