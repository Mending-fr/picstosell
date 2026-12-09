<?php

namespace App\Http\Controllers\Api\Admin;

use App\Models\Garage;
use App\Models\Group;
use App\Services\Access\Settings;
use App\Support\Activity;
use Illuminate\Http\Request;

/** Groupes de garages : créés et composés par Mending. */
class GroupAdminController
{
    public function index()
    {
        return ['data' => Group::orderBy('name')->get()->map->toApi()->values()];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'garage_ids' => 'sometimes|array', 'garage_ids.*' => 'integer|exists:garages,id'] + Settings::rules());
        $group = Group::create(['name' => $data['name'], 'settings' => $this->settings($data)]);
        if (! empty($data['garage_ids'])) {
            Garage::whereIn('id', $data['garage_ids'])->update(['group_id' => $group->id]);
        }
        Activity::log('group.created', $group, ['name' => $group->name, 'garage_ids' => $data['garage_ids'] ?? []]);

        return response()->json($group->toApi(), 201);
    }

    public function update(Request $request, Group $group)
    {
        $data = $request->validate(['name' => 'sometimes|string|max:120', 'garage_ids' => 'sometimes|array', 'garage_ids.*' => 'integer|exists:garages,id'] + Settings::rules());
        $before = ['name' => $group->name, 'settings' => Settings::groupDefaults($group), 'garage_ids' => $group->garages()->pluck('id')->all()];
        if (isset($data['name'])) {
            $group->name = $data['name'];
        }
        $group->settings = array_merge($group->settings ?? [], $this->settings($data));
        $group->save();
        if (array_key_exists('garage_ids', $data)) {
            Garage::where('group_id', $group->id)->whereNotIn('id', $data['garage_ids'])->update(['group_id' => null]);
            Garage::whereIn('id', $data['garage_ids'])->update(['group_id' => $group->id]);
        }
        $after = ['name' => $group->name, 'settings' => Settings::groupDefaults($group->fresh()), 'garage_ids' => $group->garages()->pluck('id')->all()];
        Activity::log('group.updated', $group, Activity::diff($before, $after));

        return $group->fresh()->toApi();
    }

    public function destroy(Group $group)
    {
        Garage::where('group_id', $group->id)->update(['group_id' => null]);
        $group->delete();

        return response()->noContent();
    }

    private function settings(array $data): array
    {
        return array_intersect_key($data, array_flip(Settings::KEYS));
    }
}
