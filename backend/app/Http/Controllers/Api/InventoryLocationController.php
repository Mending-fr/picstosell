<?php

namespace App\Http\Controllers\Api;

use App\Models\InventoryLocation;
use App\Models\InventoryZone;
use App\Services\Access\Permissions;
use App\Services\Access\Settings;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lieux d'inventaire (parc, atelier, local de stockage…) et leurs zones.
 * Un lieu appartient au garage (droit settings.locations) ou à tout le groupe (droit settings.group).
 * Une zone peut n'accepter que certains types de véhicules.
 */
class InventoryLocationController extends Controller
{
    private const MAX = 40;

    public function index()
    {
        return ['data' => InventoryLocation::visibleFrom($this->garage())->with('zones')
            ->orderByRaw('case when group_id is null then 0 else 1 end')->orderBy('position')->orderBy('id')
            ->get()->map->toApi()->values()];
    }

    public function store(Request $request)
    {
        $g = $this->garage();
        $scope = $request->validate(['scope' => ['sometimes', Rule::in(['garage', 'group'])]])['scope'] ?? 'garage';
        $owner = $this->owner($scope);
        abort_if(InventoryLocation::where($owner)->count() >= self::MAX, 422, 'Vous avez atteint le nombre maximum de lieux.');
        $data = $this->validated($request, $owner);
        $loc = InventoryLocation::create($data + $owner + ['position' => (int) InventoryLocation::where($owner)->max('position') + 1]);
        Activity::log('location.created', $loc, ['name' => $loc->name, 'scope' => $scope]);

        return response()->json($loc->load('zones')->toApi(), 201);
    }

    public function update(Request $request, int $id)
    {
        $loc = $this->editable($id);
        $owner = $loc->group_id ? ['group_id' => $loc->group_id] : ['garage_id' => $loc->garage_id];
        $data = $this->validated($request, $owner, $id);
        $before = $loc->name;
        $loc->update($data);
        Activity::log('location.updated', $loc, ['from' => $before, 'to' => $loc->name]);

        return $loc->load('zones')->toApi();
    }

    /** Les inventaires déjà faits dans ce lieu sont conservés, sans lieu. */
    public function destroy(int $id)
    {
        $loc = $this->editable($id);
        Activity::log('location.deleted', $loc, ['name' => $loc->name]);
        $loc->delete();

        return response()->noContent();
    }

    public function storeZone(Request $request, int $id)
    {
        $loc = $this->editable($id);
        $data = $this->zoneData($request, $loc->id);
        $zone = $loc->zones()->create($data + ['position' => (int) $loc->zones()->max('position') + 1]);
        Activity::log('zone.created', $zone, ['location' => $loc->name] + $data);

        return response()->json($zone->toApi(), 201);
    }

    public function updateZone(Request $request, int $id, int $zoneId)
    {
        $loc = $this->editable($id);
        $zone = $loc->zones()->findOrFail($zoneId);
        $data = $this->zoneData($request, $loc->id, $zone->id);
        $before = $zone->only(array_keys($data));
        $zone->update($data);
        Activity::log('zone.updated', $zone, Activity::diff($before, $data));

        return $zone->toApi();
    }

    public function destroyZone(int $id, int $zoneId)
    {
        $loc = $this->editable($id);
        $zone = $loc->zones()->findOrFail($zoneId);
        Activity::log('zone.deleted', $zone, ['name' => $zone->name, 'location' => $loc->name]);
        $zone->delete();

        return response()->noContent();
    }

    /** Propriétaire d'un nouveau lieu, selon la portée demandée et les droits. */
    private function owner(string $scope): array
    {
        $g = $this->garage();
        if ($scope === 'group') {
            abort_unless($g->group_id, 422, "Ce garage ne fait partie d'aucun groupe.");
            abort_unless(Permissions::has(request()->user(), $g, 'settings.group'), 403, 'Seul le groupe gère ses lieux partagés.');

            return ['group_id' => $g->group_id];
        }
        abort_unless(Permissions::has(request()->user(), $g, 'settings.locations'), 403, 'Votre compte ne permet pas de gérer les lieux.');

        return ['garage_id' => $g->id];
    }

    private function editable(int $id): InventoryLocation
    {
        $loc = InventoryLocation::visibleFrom($this->garage())->findOrFail($id);
        $perm = $loc->group_id ? 'settings.group' : 'settings.locations';
        abort_unless(Permissions::has(request()->user(), $this->garage(), $perm), 403, $loc->group_id ? 'Seul le groupe gère ses lieux partagés.' : 'Votre compte ne permet pas de gérer les lieux.');

        return $loc;
    }

    private function validated(Request $request, array $owner, ?int $ignore = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        [$col, $val] = [array_key_first($owner), reset($owner)];

        return $request->validate(
            ['name' => ['required', 'string', 'max:60', Rule::unique('inventory_locations', 'name')->where($col, $val)->ignore($ignore)]],
            ['name.required' => 'Donnez un nom au lieu.', 'name.unique' => 'Un lieu porte déjà ce nom.'],
        );
    }

    private function zoneData(Request $request, int $locationId, ?int $ignore = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name', ''))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('inventory_zones', 'name')->where('location_id', $locationId)->ignore($ignore)],
            'vehicle_types' => 'sometimes|nullable|array',
            'vehicle_types.*' => [Rule::in(Settings::TYPES)],
        ], ['name.required' => 'Donnez un nom à la zone.', 'name.unique' => 'Une zone porte déjà ce nom dans ce lieu.']);
        if (array_key_exists('vehicle_types', $data)) {
            $data['vehicle_types'] = $data['vehicle_types'] ? array_values(array_intersect(Settings::TYPES, $data['vehicle_types'])) : null;
        }

        return $data;
    }
}
