<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une lecture de plaque ou de VIN : qui, quand, où. La plus récente fait foi. */
class InventoryRead extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'late' => 'boolean', 'lat' => 'float', 'lng' => 'float'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(InventoryZone::class, 'zone_id');
    }

    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'identifier' => $this->identifier,
            'kind' => $this->kind,
            'vehicle_id' => $this->vehicle_id,
            'vehicle' => $this->relationLoaded('vehicle') && $this->vehicle ? ['id' => $this->vehicle->id, 'label' => $this->vehicle->label(), 'plate' => $this->vehicle->plate, 'vin' => $this->vehicle->vin, 'type' => $this->vehicle->type] : null,
            'paired' => $this->paired,
            'device' => $this->device,
            'user' => $this->user?->name,
            'garage_id' => $this->garage_id,
            'garage' => $this->garage?->name,
            'location' => $this->location?->name,
            'zone' => $this->zone?->name,
            'team_id' => $this->inventory?->team_id,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'read_at' => $this->read_at?->toIso8601String(),
            'late' => $this->late,
        ];
    }
}
