<?php

namespace App\Models;

use App\Services\Vehicle\Sightings;
use App\Support\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/** Inventaire du parc : les plaques lues pendant un tour, comparées aux voitures du garage. */
class Inventory extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(InventoryCampaign::class, 'campaign_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(InventoryZone::class, 'zone_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(InventoryTeam::class, 'team_id');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(InventoryRead::class);
    }

    public function frames(): HasMany
    {
        return $this->hasMany(InventoryFrame::class);
    }

    public function plates(): HasMany
    {
        return $this->hasMany(InventoryPlate::class);
    }

    /**
     * Voitures à retrouver pendant ce tour.
     * Inventaire simple : celles du garage, ni vendues ni archivées, des types activés.
     * Inventaire complet : le stock théorique de la campagne pour ce garage, limité aux types acceptés par la zone (ou le lieu).
     */
    public function expectedVehicles()
    {
        if ($this->campaign_id) {
            $types = InventoryLocation::typesAt($this->location, $this->zone);
            $ids = InventoryExpected::where('campaign_id', $this->campaign_id)->where('garage_id', $this->garage_id)
                ->when($types, fn ($q) => $q->whereIn('type', $types))
                ->pluck('vehicle_id');

            return Vehicle::whereIn('id', $ids)->get();
        }

        return $this->garage->vehicles()->whereNotIn('status', ['sold', 'archived'])->whereIn('type', $this->garage->vehicleTypes())->get();
    }

    /**
     * Voitures que les lectures peuvent reconnaître. Inventaire complet : tout le stock de la campagne
     * et les voitures de tous ses garages (une voiture d'un autre site doit être reconnue).
     */
    public function candidateVehicles()
    {
        if ($this->campaign_id) {
            $campaign = $this->campaign;
            $ids = InventoryExpected::where('campaign_id', $this->campaign_id)->pluck('vehicle_id');

            return Vehicle::where(fn ($q) => $q->whereIn('id', $ids)->orWhere(fn ($w) => $w->whereIn('garage_id', $campaign->garageIds())->whereNotIn('status', ['sold', 'archived'])))->get();
        }

        return $this->expectedVehicles();
    }

    /**
     * Voitures déjà absentes du tour terminé précédent (et qui existaient à ce moment-là) :
     * deux inventaires de suite sans les voir, ça mérite une vérification.
     *
     * @return list<int>
     */
    public function missedBeforeIds(): array
    {
        if ($this->campaign_id) {
            return [];
        }
        // On compare au tour précédent du même lieu : l'atelier ne dit rien du parc.
        $prev = self::where('garage_id', $this->garage_id)->where('status', 'done')->where('id', '<', $this->id)
            ->where(fn ($q) => $this->location_id ? $q->where('location_id', $this->location_id) : $q->whereNull('location_id'))
            ->latest('id')->first();
        if (! $prev) {
            return [];
        }
        $seen = $prev->plates()->where('dismissed', false)->whereNotNull('vehicle_id')->pluck('vehicle_id')->all();

        return $this->garage->vehicles()->where('created_at', '<=', $prev->created_at)->whereNotIn('id', $seen)->pluck('id')->all();
    }

    /**
     * Pour chaque voiture, sa dernière lecture si elle a eu lieu dans un autre lieu que celui de ce tour.
     *
     * @return Collection<int, object> indexée par identifiant de voiture
     */
    private function elsewhere(?Collection $latest = null): Collection
    {
        $latest ??= Sightings::latest($this->garage_id);

        return $latest->filter(fn ($s) => $s->inventory_id !== $this->id && $s->location_id !== null && $s->location_id !== $this->location_id);
    }

    /** @param  Collection<int, object>|null  $latest  dernières lectures du garage, quand l'appelant les a déjà */
    public function summary(?Collection $latest = null): array
    {
        $plates = $this->plates()->where('dismissed', false)->get();
        $expected = $this->expectedVehicles();
        $seenIds = $plates->pluck('vehicle_id')->filter()->unique();
        $notSeen = $expected->whereNotIn('id', $seenIds);
        $elsewhere = $notSeen->whereIn('id', $this->elsewhere($latest)->keys())->count();

        return [
            'id' => $this->id,
            'status' => $this->status,
            'user' => $this->user?->name,
            'location' => $this->location?->toApi(),
            'campaign_id' => $this->campaign_id,
            'zone' => $this->zone?->toApi(),
            'team_id' => $this->team_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'frames' => $this->frames()->count(),
            'pending_frames' => $this->frames()->where('status', 'pending')->count(),
            'found' => $expected->whereIn('id', $seenIds)->count(),
            'unknown' => $plates->whereNull('vehicle_id')->count(),
            'missing' => $notSeen->count() - $elsewhere,
            'elsewhere' => $elsewhere,
        ];
    }

    /** Détail : les listes. */
    public function toApi(): array
    {
        $plates = $this->plates()->with(['vehicle', 'frame'])->orderBy('plate')->get();
        $expected = $this->expectedVehicles()->sortBy('plate');
        $kept = $plates->where('dismissed', false);
        $seenIds = $kept->pluck('vehicle_id')->filter()->unique()->all();
        $missedBefore = $this->missedBeforeIds();
        $latest = Sightings::latest($this->garage_id);
        $elsewhere = $this->elsewhere($latest);
        $placeTypes = InventoryLocation::typesAt($this->location, $this->zone);
        $remarks = VehicleRemark::where('inventory_id', $this->id)->with('vehicle', 'user', 'garage', 'location', 'zone')->orderByDesc('noted_at')->get();
        $where = fn (object $s) => ['location' => $s->location, 'at' => $s->at->toIso8601String(), 'inventory_id' => $s->inventory_id];
        $car = fn (Vehicle $v) => ['id' => $v->id, 'plate' => $v->plate, 'vin' => $v->vin, 'type' => $v->type, 'label' => trim($v->label().' '.($v->version ?? '')), 'status' => $v->status, 'cover_url' => Media::url($v->coverPath()), 'missed_before' => in_array($v->id, $missedBefore, true)];
        $plate = function (InventoryPlate $p) use ($car, $elsewhere, $where, $placeTypes) {
            $at = $p->seen_at ?? $p->updated_at;
            $later = $p->vehicle_id ? $elsewhere->get($p->vehicle_id) : null;

            return [
                'id' => $p->id,
                'plate' => $p->plate,
                'kind' => $p->kind,
                'seen' => $p->seen,
                'seen_at' => $at?->toIso8601String(),
                'sure' => $p->sure,
                'dismissed' => $p->dismissed,
                'image_url' => $p->frame ? Media::url($p->frame->path) : null,
                'vehicle' => $p->vehicle ? $car($p->vehicle) : null,
                // Lu un peu différemment de la plaque enregistrée (0 pour O, un caractère d'écart…).
                'corrected' => $p->vehicle && $p->kind === 'plate' && $p->vehicle->plate !== $p->plate,
                'wrong_zone' => $p->vehicle && ! InventoryLocation::allows($placeTypes, $p->vehicle->type),
                'lat' => $p->lat,
                'lng' => $p->lng,
                // Revue plus tard dans un autre lieu : la voiture a été déplacée depuis ce tour.
                'moved_to' => $later && $at && $later->at->gt($at) ? $where($later) : null,
            ];
        };
        $notSeen = $expected->filter(fn ($v) => ! in_array($v->id, $seenIds, true));

        return $this->summary($latest) + [
            'found_list' => $kept->whereNotNull('vehicle_id')->map($plate)->values(),
            'unknown_list' => $kept->whereNull('vehicle_id')->map($plate)->values(),
            'missing_list' => $notSeen->reject(fn ($v) => $elsewhere->has($v->id))->map($car)->values(),
            // Pas vues pendant ce tour, mais leur dernière lecture vient d'un autre lieu.
            'elsewhere_list' => $notSeen->filter(fn ($v) => $elsewhere->has($v->id))->map(fn ($v) => $car($v) + ['last_seen' => $where($elsewhere->get($v->id))])->values(),
            'dismissed_list' => $plates->where('dismissed', true)->map($plate)->values(),
            'remarks' => $remarks->map->toApi()->values(),
        ];
    }
}
