<?php

namespace App\Services\Vehicle;

use App\Models\Inventory;
use App\Models\InventoryFrame;
use App\Models\InventoryPlate;
use App\Models\InventoryRead;
use App\Models\Vehicle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Range les plaques et VIN lus pendant un tour, les rapproche des voitures connues,
 * et garde chaque lecture (qui, quand, où) : la plus récente fait foi.
 */
class InventoryMatcher
{
    /**
     * @param  list<array{plate?:string|null, vin?:string|null, confidence:string, seen?:int, lat?:float|null, lng?:float|null, at?:\DateTimeInterface|null, paired?:string|null}>  $found
     * @param  InventoryFrame|null  $frame  image où les plaques ont été lues ; null quand le téléphone les a lues lui-même
     */
    public function record(Inventory $inv, ?InventoryFrame $frame, array $found, ?int $userId = null, ?string $device = null): void
    {
        if (! $found) {
            return;
        }
        $vehicles = $inv->candidateVehicles();
        $campaign = $inv->campaign;
        $userId ??= auth()->id() ?? $inv->user_id;
        foreach ($found as $f) {
            $kind = ! empty($f['vin']) ? 'vin' : 'plate';
            $id = $kind === 'vin' ? $f['vin'] : ($f['plate'] ?? null);
            if (! $id) {
                continue;
            }
            DB::transaction(function () use ($inv, $frame, $f, $vehicles, $kind, $id, $campaign, $userId, $device) {
                $existing = InventoryPlate::where('inventory_id', $inv->id)->where('kind', $kind)->lockForUpdate()->get();
                // Même identifiant, ou (pour une plaque) lecture d'un caractère différente d'une plaque déjà vue sur ce tour : on regroupe.
                $same = $existing->first(fn ($p) => $p->plate === $id)
                    ?? ($kind === 'plate' ? $existing->first(fn ($p) => PlateReader::similar($p->plate, $id)) : null);
                $times = max(1, (int) ($f['seen'] ?? 1));
                $at = $f['at'] ?? now();
                if ($same) {
                    $same->seen += $times;
                    // Les lectures peuvent arriver dans le désordre (téléphone hors réseau) : la plus récente donne la position.
                    $newer = ! $same->seen_at || $same->seen_at->lte($at);
                    if ($newer) {
                        $same->seen_at = $at;
                    }
                    if ($newer && isset($f['lat'], $f['lng'])) {
                        $same->lat = $f['lat'];
                        $same->lng = $f['lng'];
                    }
                    if ($f['confidence'] === 'high' && ! $same->sure) {
                        $same->sure = true;
                        $same->frame_id = $frame?->id ?? $same->frame_id;
                    }
                    $same->save();
                    $plate = $same;
                } else {
                    $vehicle = self::match($vehicles, $kind, $id);
                    $plate = InventoryPlate::create([
                        'inventory_id' => $inv->id,
                        'plate' => $id,
                        'kind' => $kind,
                        'vehicle_id' => $vehicle?->id,
                        'frame_id' => $frame?->id,
                        'seen' => $times,
                        'sure' => $f['confidence'] === 'high',
                        'lat' => $f['lat'] ?? null,
                        'lng' => $f['lng'] ?? null,
                        'seen_at' => $at,
                    ]);
                }
                InventoryRead::create([
                    'inventory_id' => $inv->id,
                    'inventory_plate_id' => $plate->id,
                    'campaign_id' => $inv->campaign_id,
                    'garage_id' => $inv->garage_id,
                    'vehicle_id' => $plate->vehicle_id,
                    'user_id' => $userId,
                    'location_id' => $inv->location_id,
                    'zone_id' => $inv->zone_id,
                    'identifier' => $id,
                    'kind' => $kind,
                    'paired' => $kind === 'vin' ? ($f['paired'] ?? null) : null,
                    'device' => $device,
                    'lat' => $f['lat'] ?? null,
                    'lng' => $f['lng'] ?? null,
                    'read_at' => $at,
                    // Lue avant la clôture mais arrivée après (téléphone hors réseau).
                    'late' => (bool) ($campaign?->counting_closed_at && now()->gt($campaign->counting_closed_at)),
                ]);
            });
        }
    }

    /** Voiture correspondant à un identifiant : le VIN doit être exact, la plaque peut différer d'un caractère. */
    public static function match(Collection $vehicles, string $kind, string $id): ?Vehicle
    {
        if ($kind === 'vin') {
            return $vehicles->first(fn ($v) => $v->vin && strtoupper($v->vin) === $id);
        }

        return $vehicles->first(fn ($v) => $v->plate === $id)
            ?? $vehicles->first(fn ($v) => $v->plate && PlateReader::similar($v->plate, $id));
    }
}
