<?php

namespace App\Http\Controllers\Api;

use App\Models\Garage;
use App\Models\Group;
use App\Models\User;
use App\Services\Access\Permissions;
use App\Services\Access\Settings;
use App\Support\Activity;
use Illuminate\Http\Request;

/**
 * Paramètres d'un groupe, réglés par son administrateur (ou Mending) :
 * activités par défaut, réglages garage par garage, accès des personnes aux garages du groupe.
 */
class GroupController extends Controller
{
    public function show()
    {
        $group = $this->group();

        return [
            'group' => ['id' => $group->id, 'name' => $group->name],
            'defaults' => Settings::groupDefaults($group),
            'garages' => $group->garages()->orderBy('name')->get()->map(fn (Garage $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'settings' => Settings::detail($g),
            ])->values(),
            'types' => collect(Settings::TYPES)->map(fn ($t) => ['key' => $t, 'label' => Settings::TYPE_LABELS[$t]])->values(),
        ];
    }

    /** Activités par défaut du groupe. */
    public function update(Request $request)
    {
        $group = $this->group();
        $data = $request->validate(Settings::rules());
        $before = Settings::groupDefaults($group);
        $group->settings = array_merge($group->settings ?? [], array_intersect_key($data, array_flip(Settings::KEYS)));
        $group->save();
        Activity::log('settings.group_updated', $group, Activity::diff($before, Settings::groupDefaults($group)));

        return $this->show();
    }

    /** Réglages d'un garage du groupe ; une valeur null revient à celle du groupe. */
    public function garageSettings(Request $request, int $garageId)
    {
        $group = $this->group();
        $garage = $group->garages()->findOrFail($garageId);
        $data = $request->validate(Settings::rules());
        $before = Settings::for($garage);
        $own = $garage->module_settings ?? [];
        foreach (array_intersect_key($data, array_flip(Settings::KEYS)) as $k => $v) {
            if ($v === null) {
                unset($own[$k]);
            } else {
                $own[$k] = $v;
            }
        }
        $garage->module_settings = $own ?: null;
        $garage->save();
        Activity::log('settings.garage_updated', $garage, Activity::diff($before, Settings::for($garage->fresh())), $garage);

        return $this->show();
    }

    /** Personnes des garages du groupe, avec leurs accès. */
    public function users()
    {
        $group = $this->group();
        $ids = $group->garages()->pluck('id');
        $users = User::where(fn ($q) => $q->whereIn('garage_id', $ids)->orWhere('group_id', $group->id))->with('garage', 'extraGarages')->orderBy('name')->get();

        return ['data' => $users->map(fn (User $u) => $u->toApi() + [
            'garage_name' => $u->garage?->name,
            'extra_garage_ids' => $u->extraGarages->pluck('id')->values(),
        ])->values(), 'labels' => Permissions::LABELS, 'role_labels' => User::ROLE_LABELS];
    }

    /** Garages supplémentaires auxquels une personne a accès (dans le groupe). */
    public function access(Request $request, int $userId)
    {
        $group = $this->group();
        $ids = $group->garages()->pluck('id')->all();
        $user = User::whereIn('garage_id', $ids)->findOrFail($userId);
        $data = $request->validate(['garage_ids' => 'present|array', 'garage_ids.*' => 'integer']);
        $wanted = array_values(array_intersect($data['garage_ids'], $ids));
        $before = $user->extraGarages()->pluck('garages.id')->all();
        $user->extraGarages()->sync(array_diff($wanted, [$user->garage_id]));
        Activity::log('user.access_updated', $user, ['from' => $before, 'to' => $user->extraGarages()->pluck('garages.id')->all()]);

        return $user->toApi() + ['extra_garage_ids' => $user->extraGarages()->pluck('garages.id')];
    }

    private function group(): Group
    {
        $user = request()->user();
        $garage = $this->garage();
        abort_unless($garage->group_id, 404, "Ce garage ne fait partie d'aucun groupe.");
        abort_unless(Permissions::has($user, $garage, 'settings.group') && ($user->isSuperAdmin() || $user->group_id === $garage->group_id), 403, 'Réservé à l\'administrateur du groupe.');

        return $garage->group;
    }
}
