<?php

namespace App\Services\Vehicle;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Lectures de plaques de tous les inventaires d'un garage, pour savoir où chaque voiture a été vue en dernier. */
class Sightings
{
    /**
     * Toutes les lectures rattachées à une voiture, de la plus ancienne à la plus récente.
     *
     * @return Collection<int, object{vehicle_id:int, inventory_id:int, location_id:?int, location:?string, at:Carbon, lat:?float, lng:?float}>
     */
    public static function all(int $garageId, ?int $vehicleId = null): Collection
    {
        return DB::table('inventory_plates as p')
            ->join('inventories as i', 'i.id', '=', 'p.inventory_id')
            ->leftJoin('inventory_locations as l', 'l.id', '=', 'i.location_id')
            ->where('i.garage_id', $garageId)->where('p.dismissed', false)->whereNotNull('p.vehicle_id')
            ->when($vehicleId, fn ($q) => $q->where('p.vehicle_id', $vehicleId))
            ->get(['p.vehicle_id', 'p.inventory_id', 'i.location_id', 'l.name as location', 'p.seen_at', 'p.updated_at', 'p.lat', 'p.lng'])
            ->map(fn ($r) => (object) [
                'vehicle_id' => (int) $r->vehicle_id,
                'inventory_id' => (int) $r->inventory_id,
                'location_id' => $r->location_id === null ? null : (int) $r->location_id,
                'location' => $r->location,
                'at' => Carbon::parse($r->seen_at ?? $r->updated_at),
                'lat' => $r->lat === null ? null : (float) $r->lat,
                'lng' => $r->lng === null ? null : (float) $r->lng,
            ])
            ->sortBy(fn ($r) => $r->at->getTimestamp() * 1000000 + $r->inventory_id)->values();
    }

    /**
     * Dernière lecture de chaque voiture.
     *
     * @return Collection<int, object> indexée par identifiant de voiture
     */
    public static function latest(int $garageId): Collection
    {
        return self::all($garageId)->keyBy('vehicle_id');
    }
}
