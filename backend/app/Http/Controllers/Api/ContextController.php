<?php

namespace App\Http\Controllers\Api;

use App\Services\Access\Permissions;
use App\Services\Access\Settings;
use Illuminate\Http\Request;

/** Ce que la personne peut faire dans le garage choisi : activités ouvertes et droits. */
class ContextController extends Controller
{
    public function __invoke(Request $request)
    {
        $g = $this->garage();
        $g->loadMissing('group');

        return [
            'garage' => ['id' => $g->id, 'name' => $g->name, 'group_id' => $g->group_id, 'group_name' => $g->group?->name],
            'settings' => Settings::for($g),
            'permissions' => Permissions::for($request->user(), $g),
            'types' => collect(Settings::for($g)['vehicle_types'])->map(fn ($t) => ['key' => $t, 'label' => Settings::TYPE_LABELS[$t]])->values(),
        ];
    }
}
