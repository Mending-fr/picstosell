<?php

namespace App\Services\Inventory;

use App\Models\DmsLocationMapping;
use App\Models\Garage;
use App\Models\InventoryAnomaly;
use App\Models\InventoryCampaign;
use App\Models\InventoryExpected;
use App\Models\InventoryImport;
use App\Models\InventoryLocation;
use App\Models\InventoryRead;
use App\Models\InventoryZone;
use App\Models\Vehicle;
use App\Services\Vehicle\InventoryMatcher;
use App\Support\Activity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Inventaire complet : import du stock, dernière lecture de chaque véhicule, relevé des anomalies, validation. */
class CampaignService
{
    /** Correspondances « Lieu » DMS → garage connues pour la campagne (groupe, sinon garage propriétaire). */
    public function mappings(InventoryCampaign $c): Collection
    {
        return DmsLocationMapping::query()
            ->when($c->group_id, fn ($q) => $q->where('group_id', $c->group_id), fn ($q) => $q->where('garage_id', $c->garage_id))
            ->get()->keyBy(fn ($m) => mb_strtolower($m->label));
    }

    /** Aperçu d'un import : nouveaux, mis à jour, lieux inconnus. */
    public function preview(InventoryCampaign $c, InventoryImport $imp): array
    {
        $mappings = $this->mappings($c);
        $garageIds = $c->garageIds();
        $single = count($garageIds) === 1 ? $garageIds[0] : null;
        $unknown = [];
        $new = 0;
        $updated = 0;
        foreach ($imp->rows as $r) {
            $label = $r['location'] ? mb_strtolower($r['location']) : null;
            $target = $label && isset($mappings[$label]) ? $mappings[$label]->target_garage_id : $single;
            if (! $target) {
                $unknown[$r['location'] ?? ''] = ($unknown[$r['location'] ?? ''] ?? 0) + 1;

                continue;
            }
            $this->findVehicle($target, $r['vin'], $r['plate']) ? $updated++ : $new++;
        }
        $types = collect($imp->rows)->countBy(fn ($r) => $r['type'] ?? '?');

        return [
            'id' => $imp->id,
            'filename' => $imp->filename,
            'status' => $imp->status,
            'type' => $imp->type,
            'stock_date' => $imp->stock_date?->toDateString(),
            'rows_count' => count($imp->rows),
            'by_type' => $types,
            'new' => $new,
            'updated' => $updated,
            'locations' => collect($imp->rows)->pluck('location')->filter()->unique()->values()->map(fn ($l) => [
                'label' => $l,
                'garage_id' => $mappings[mb_strtolower($l)]->target_garage_id ?? null,
                'location_id' => $mappings[mb_strtolower($l)]->location_id ?? null,
                'count' => collect($imp->rows)->where('location', $l)->count(),
            ]),
            'unmapped' => collect($unknown)->map(fn ($n, $l) => ['label' => $l ?: '(vide)', 'count' => $n])->values(),
            'errors' => $imp->report['errors'] ?? [],
            'ignored_columns' => $imp->report['ignored_columns'] ?? [],
            'sample' => array_slice($imp->rows, 0, 20),
        ];
    }

    /**
     * Applique un import : met à jour ou crée les véhicules (hors showroom) et fige le stock attendu de la campagne.
     *
     * @param  list<array{label:string, garage_id:int, location_id?:int|null}>  $mappings
     */
    public function apply(InventoryCampaign $c, InventoryImport $imp, array $mappings, ?int $defaultGarageId, array $allowedTypesByGarage): array
    {
        $garageIds = $c->garageIds();
        foreach ($mappings as $m) {
            abort_unless(in_array((int) $m['garage_id'], $garageIds, true), 422, "Le garage choisi pour « {$m['label']} » ne fait pas partie de cet inventaire.");
            DmsLocationMapping::updateOrCreate(
                ['label' => $m['label']] + ($c->group_id ? ['group_id' => $c->group_id] : ['garage_id' => $c->garage_id]),
                ['target_garage_id' => $m['garage_id'], 'location_id' => $m['location_id'] ?? null],
            );
            Activity::log('dms_mapping.saved', $c, $m);
        }
        $known = $this->mappings($c);
        $default = $defaultGarageId ?? (count($garageIds) === 1 ? $garageIds[0] : null);
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'type_changed' => 0];
        $skipped = [];

        DB::transaction(function () use ($c, $imp, $known, $default, $allowedTypesByGarage, &$stats, &$skipped) {
            foreach ($imp->rows as $r) {
                $map = $r['location'] ? ($known[mb_strtolower($r['location'])] ?? null) : null;
                $garageId = $map?->target_garage_id ?? $default;
                $type = $r['type'] ?? $imp->type;
                if (! $garageId) {
                    $stats['skipped']++;
                    $skipped[] = ['line' => $r['line'], 'message' => "Lieu « {$r['location']} » sans garage."];

                    continue;
                }
                if (! $type || ! in_array($type, $allowedTypesByGarage[$garageId] ?? [], true)) {
                    $stats['skipped']++;
                    $skipped[] = ['line' => $r['line'], 'message' => "Type {$type} non activé pour ce garage."];

                    continue;
                }
                $vehicle = $this->findVehicle($garageId, $r['vin'], $r['plate']);
                $dms = array_filter(['power' => $r['power'] ?? null, 'received_on' => $r['received_on'] ?? null, 'stock_on' => $r['stock_on'] ?? null, 'vn_vo' => $r['vn_vo'] ?? null, 'vehicle_group' => $r['vehicle_group'] ?? null, 'vin_raw' => $r['vin_raw'] ?? null]);
                if ($vehicle) {
                    $fill = [
                        'dms_dossier' => $r['dossier'], 'dms_location' => $r['location'], 'dms_data' => $dms, 'dms_seen_at' => now(),
                        // Les données du showroom ne sont pas écrasées : on complète seulement ce qui manque.
                        'vin' => $vehicle->vin ?: $r['vin'], 'plate' => $vehicle->plate ?: $r['plate'],
                        'make' => $vehicle->make ?: $r['make'], 'model' => $vehicle->model ?: $r['model'], 'color' => $vehicle->color ?: $r['color'],
                        'mileage' => $vehicle->mileage ?? $r['mileage'], 'first_registration' => $vehicle->first_registration ?? $r['first_registration'],
                    ];
                    if ($vehicle->type !== $type) {
                        Activity::log('vehicle.type_changed', $vehicle, ['from' => $vehicle->type, 'to' => $type, 'source' => 'import', 'import_id' => $imp->id], $vehicle->garage);
                        $fill['type'] = $type;
                        $stats['type_changed']++;
                    }
                    $vehicle->update($fill);
                    $stats['updated']++;
                } else {
                    $vehicle = Vehicle::create([
                        'garage_id' => $garageId, 'type' => $type, 'in_showroom' => false, 'status' => 'stock', 'source' => 'dms_import',
                        'vin' => $r['vin'], 'plate' => $r['plate'], 'make' => $r['make'], 'model' => $r['model'], 'color' => $r['color'],
                        'mileage' => $r['mileage'], 'first_registration' => $r['first_registration'],
                        'dms_dossier' => $r['dossier'], 'dms_location' => $r['location'], 'dms_data' => $dms, 'dms_seen_at' => now(),
                    ]);
                    $stats['created']++;
                }
                InventoryExpected::updateOrCreate(
                    ['campaign_id' => $c->id, 'vehicle_id' => $vehicle->id],
                    ['garage_id' => $garageId, 'location_id' => $map?->location_id, 'import_id' => $imp->id, 'type' => $type, 'dms_dossier' => $r['dossier'], 'dms_location' => $r['location']],
                );
            }
            $imp->update(['status' => 'applied', 'report' => array_merge($imp->report ?? [], ['applied' => $stats, 'skipped' => $skipped])]);
        });
        Activity::log('campaign.import_applied', $c, ['import_id' => $imp->id, 'filename' => $imp->filename] + $stats);

        return $stats + ['skipped_lines' => $skipped];
    }

    /** Véhicule d'un garage par VIN, sinon par plaque (hors archivés). */
    public function findVehicle(int $garageId, ?string $vin, ?string $plate): ?Vehicle
    {
        $q = Vehicle::where('garage_id', $garageId)->where('status', '!=', 'archived');
        if ($vin && ($v = (clone $q)->whereRaw('upper(vin) = ?', [$vin])->first())) {
            return $v;
        }

        return $plate ? (clone $q)->where('plate', $plate)->first() : null;
    }

    /**
     * Dernière lecture de chaque véhicule dans la campagne (lectures écartées exclues).
     *
     * @return Collection<int, InventoryRead> indexée par véhicule
     */
    public function lastReads(InventoryCampaign $c): Collection
    {
        return InventoryRead::where('inventory_reads.campaign_id', $c->id)->whereNotNull('inventory_reads.vehicle_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('inventory_plates')->whereColumn('inventory_plates.id', 'inventory_reads.inventory_plate_id')->where('inventory_plates.dismissed', true))
            ->with('user', 'garage', 'location', 'zone', 'inventory.team')
            ->orderBy('read_at')->orderBy('id')->get()
            ->keyBy('vehicle_id');
    }

    /** Relève les anomalies à partir de la dernière lecture de chaque véhicule ; garde les signalements déjà faits. */
    public function reconcile(InventoryCampaign $c): Collection
    {
        $expected = $c->expected()->with('vehicle')->get()->keyBy('vehicle_id');
        $last = $this->lastReads($c);
        $zones = InventoryZone::with('location')->whereIn('id', $last->pluck('zone_id')->filter()->unique())->get()->keyBy('id');
        $locations = InventoryLocation::whereIn('id', $last->pluck('location_id')->filter()->unique())->get()->keyBy('id');
        $typesOf = fn (InventoryRead $r) => InventoryLocation::typesAt($r->location_id ? $locations->get($r->location_id) : null, $r->zone_id ? $zones->get($r->zone_id) : null);
        $found = [];
        $readInfo = fn (InventoryRead $r) => [
            'at' => $r->read_at?->toIso8601String(), 'user' => $r->user?->name, 'team' => $r->inventory?->team?->name,
            'garage_id' => $r->garage_id, 'garage' => $r->garage?->name, 'location' => $r->location?->name, 'zone' => $r->zone?->name, 'identifier' => $r->identifier,
        ];

        foreach ($expected as $vid => $e) {
            $r = $last->get($vid);
            if (! $r) {
                $found["v:{$vid}:missing"] = ['kind' => 'missing', 'vehicle_id' => $vid, 'garage_id' => $e->garage_id, 'details' => ['dms_location' => $e->dms_location, 'dms_dossier' => $e->dms_dossier, 'type' => $e->type]];
            } elseif ($r->garage_id !== $e->garage_id) {
                $found["v:{$vid}:other_site"] = ['kind' => 'other_site', 'vehicle_id' => $vid, 'garage_id' => $e->garage_id, 'details' => ['expected_garage_id' => $e->garage_id, 'last_read' => $readInfo($r)]];
            } elseif (! InventoryLocation::allows($types = $typesOf($r), $e->type)) {
                $found["v:{$vid}:wrong_zone"] = ['kind' => 'wrong_zone', 'vehicle_id' => $vid, 'garage_id' => $e->garage_id, 'details' => ['type' => $e->type, 'zone_types' => $types, 'last_read' => $readInfo($r)]];
            }
        }
        // Véhicules connus, lus, mais absents du stock théorique.
        foreach ($last as $vid => $r) {
            if (! $expected->has($vid)) {
                $v = Vehicle::withTrashed()->find($vid);
                $found["v:{$vid}:not_in_stock"] = ['kind' => 'not_in_stock', 'vehicle_id' => $vid, 'garage_id' => $r->garage_id, 'details' => ['known_in_garage_id' => $v?->garage_id, 'last_read' => $readInfo($r)]];
            }
        }
        // Lectures qui ne correspondent à aucun véhicule connu.
        $unmatched = DB::table('inventory_plates as p')->join('inventories as i', 'i.id', '=', 'p.inventory_id')
            ->where('i.campaign_id', $c->id)->where('p.dismissed', false)->whereNull('p.vehicle_id')
            ->get(['p.id', 'p.plate', 'p.kind', 'p.sure', 'p.seen', 'p.frame_id', 'i.garage_id', 'p.seen_at']);
        foreach ($unmatched->groupBy('plate') as $id => $group) {
            $sure = $group->contains(fn ($p) => (bool) $p->sure);
            $kind = $sure ? 'not_in_stock' : 'uncertain';
            $latest = $group->sortByDesc('seen_at')->first();
            $found["p:{$id}"] = ['kind' => $kind, 'identifier' => $id, 'garage_id' => (int) $latest->garage_id, 'details' => ['identifier_kind' => $latest->kind, 'seen' => (int) $group->sum('seen'), 'seen_at' => $latest->seen_at]];
        }
        // VIN et plaque lus ensemble qui désignent deux véhicules différents.
        $candidates = Vehicle::whereIn('garage_id', $c->garageIds())->get();
        $paired = InventoryRead::where('campaign_id', $c->id)->where('kind', 'vin')->whereNotNull('paired')->get();
        foreach ($paired as $r) {
            $byPlate = InventoryMatcher::match($candidates, 'plate', $r->paired);
            if ($byPlate && ($byPlate->id !== $r->vehicle_id) && ($r->vehicle_id || ($byPlate->vin && strtoupper($byPlate->vin) !== $r->identifier))) {
                $found["m:{$r->identifier}"] = ['kind' => 'id_mismatch', 'identifier' => $r->identifier, 'vehicle_id' => $r->vehicle_id ?? $byPlate->id, 'garage_id' => $r->garage_id, 'details' => [
                    'vin' => $r->identifier, 'plate' => $r->paired, 'vehicle_by_vin' => $r->vehicle_id, 'vehicle_by_plate' => $byPlate->id, 'vehicle_by_plate_vin' => $byPlate->vin,
                ]];
            }
        }

        DB::transaction(function () use ($c, $found) {
            InventoryAnomaly::where('campaign_id', $c->id)->whereNotIn('key', array_keys($found) ?: ['-'])->delete();
            foreach ($found as $key => $a) {
                InventoryAnomaly::updateOrCreate(['campaign_id' => $c->id, 'key' => $key], [
                    'kind' => $a['kind'], 'vehicle_id' => $a['vehicle_id'] ?? null, 'identifier' => $a['identifier'] ?? null,
                    'garage_id' => $a['garage_id'] ?? null, 'details' => $a['details'] ?? null,
                ]);
            }
        });

        return $c->anomalies()->get();
    }

    /** Validation : applique les ajouts au stock demandés, verrouille l'inventaire. */
    public function validate(InventoryCampaign $c, int $userId, bool $withReserves, ?string $reserves): void
    {
        DB::transaction(function () use ($c, $userId, $withReserves, $reserves) {
            foreach ($c->anomalies()->with('resolution')->get() as $a) {
                if ($a->resolution?->outcome === 'add_to_stock' && $a->identifier && $a->garage_id) {
                    $isVin = strlen($a->identifier) === 17;
                    $garage = Garage::find($a->garage_id);
                    if ($garage && ! $this->findVehicle($garage->id, $isVin ? $a->identifier : null, $isVin ? null : $a->identifier)) {
                        $v = Vehicle::create([
                            'garage_id' => $garage->id, 'type' => $a->resolution->vehicle_type ?: 'VO', 'in_showroom' => false, 'status' => 'stock',
                            'source' => 'manual', 'vin' => $isVin ? $a->identifier : null, 'plate' => $isVin ? null : $a->identifier,
                        ]);
                        Activity::log('vehicle.created', $v, ['from_campaign' => $c->id, 'identifier' => $a->identifier], $garage);
                    }
                }
            }
            $c->update(['status' => 'validated', 'validated_at' => now(), 'validated_by' => $userId, 'with_reserves' => $withReserves, 'reserves' => $withReserves ? $reserves : null]);
        });
        Activity::log('campaign.validated', $c, ['with_reserves' => $withReserves, 'reserves' => $reserves, 'unresolved' => $c->anomalies()->whereDoesntHave('resolution')->count()]);
    }

    /** Chiffres de la campagne pour le récapitulatif et le PV. */
    public function totals(InventoryCampaign $c): array
    {
        $expected = $c->expected()->count();
        $anomalies = $c->anomalies()->with('resolution')->get();
        $missingOrElsewhere = $anomalies->whereIn('kind', ['missing', 'other_site', 'wrong_zone'])->count();

        return [
            'expected' => $expected,
            'conform' => max(0, $expected - $anomalies->whereIn('kind', ['missing', 'other_site', 'wrong_zone'])->pluck('vehicle_id')->unique()->count()),
            'seen' => $this->lastReads($c)->count(),
            'reads' => $c->reads()->count(),
            'anomalies' => $anomalies->count(),
            'unresolved' => $anomalies->whereNull('resolution')->count(),
            'by_kind' => $anomalies->countBy('kind'),
            'by_outcome' => $anomalies->filter(fn ($a) => $a->resolution)->countBy(fn ($a) => $a->resolution->outcome),
            'missing_or_elsewhere' => $missingOrElsewhere,
        ];
    }
}
