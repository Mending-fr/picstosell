<?php

namespace App\Http\Controllers\Api;

use App\Models\InventoryLocation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Lieux d'inventaire du garage (parc, atelier…) : l'appli demande dans lequel on se trouve avant un tour. */
class InventoryLocationController extends Controller
{
    private const MAX = 20;

    public function index()
    {
        return ['data' => $this->query()->orderBy('position')->orderBy('id')->get()->map->toApi()->values()];
    }

    public function store(Request $request)
    {
        abort_if($this->query()->count() >= self::MAX, 422, 'Vous avez atteint le nombre maximum de lieux.');
        $loc = InventoryLocation::create($this->validated($request) + ['garage_id' => $this->garage()->id, 'position' => (int) $this->query()->max('position') + 1]);

        return response()->json($loc->toApi(), 201);
    }

    public function update(Request $request, int $id)
    {
        $loc = $this->query()->findOrFail($id);
        $loc->update($this->validated($request, $id));

        return $loc->toApi();
    }

    /** Les inventaires déjà faits dans ce lieu sont conservés, sans lieu. */
    public function destroy(int $id)
    {
        $this->query()->findOrFail($id)->delete();

        return response()->noContent();
    }

    private function query()
    {
        return InventoryLocation::where('garage_id', $this->garage()->id);
    }

    private function validated(Request $request, ?int $ignore = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);

        return $request->validate(
            ['name' => ['required', 'string', 'max:60', Rule::unique('inventory_locations', 'name')->where('garage_id', $this->garage()->id)->ignore($ignore)]],
            ['name.required' => 'Donnez un nom au lieu.', 'name.unique' => 'Un lieu porte déjà ce nom.'],
        );
    }
}
