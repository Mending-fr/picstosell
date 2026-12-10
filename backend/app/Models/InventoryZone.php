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

    /** Types acceptés : les siens, sinon ceux de son lieu ; vide = tous. */
    public function effectiveTypes(): array
    {
        return InventoryLocation::typesAt(null, $this);
    }

    /** La zone accepte-t-elle ce type ? */
    public function accepts(?string $type): bool
    {
        return InventoryLocation::allows($this->effectiveTypes(), $type);
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'location_id' => $this->location_id, 'name' => $this->name, 'vehicle_types' => $this->vehicle_types ?? [], 'effective_types' => $this->effectiveTypes()];
    }
}
