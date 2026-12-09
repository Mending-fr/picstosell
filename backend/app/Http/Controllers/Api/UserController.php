<?php

namespace App\Http\Controllers\Api;

use App\Models\Invitation;
use App\Models\User;
use App\Services\Access\Permissions;
use App\Support\Activity;
use App\Services\Team\InvitationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** L'équipe d'un garage : ses membres et ses invitations en attente. Réservé au gérant. */
class UserController extends Controller
{
    public function __construct(private InvitationService $invitations) {}

    public function index()
    {
        $g = $this->garage();

        return [
            'data' => $g->users()->orderBy('name')->get()->map->toApi()->values(),
            'roles' => collect(User::GARAGE_ROLES)->map(fn ($r) => ['key' => $r, 'label' => User::ROLE_LABELS[$r], 'permissions' => Permissions::ROLE_DEFAULTS[$r]])->values(),
            'manageable' => collect(Permissions::MANAGEABLE)->map(fn ($p) => ['key' => $p, 'label' => Permissions::LABELS[$p]])->values(),
            'invitations' => Invitation::pending()->where('garage_id', $g->id)->with('garage', 'inviter')->latest()->get()->map->toApi()->values(),
        ];
    }

    /** Rôle et droits d'une personne de l'équipe (droits accordés ou retirés en plus de ceux du rôle). */
    public function update(Request $request, int $id)
    {
        $user = $this->garage()->users()->findOrFail($id);
        $data = $request->validate([
            'role' => ['sometimes', Rule::in(User::GARAGE_ROLES)],
            'permissions' => 'sometimes|array',
            'permissions.grant' => 'sometimes|array',
            'permissions.grant.*' => [Rule::in(Permissions::MANAGEABLE)],
            'permissions.revoke' => 'sometimes|array',
            'permissions.revoke.*' => [Rule::in(Permissions::MANAGEABLE)],
        ]);
        abort_if(isset($data['role']) && $user->id === $request->user()->id, 422, 'Vous ne pouvez pas changer votre propre rôle.');
        abort_if(in_array($user->role, ['super_admin', 'group_admin'], true), 422, 'Les droits de ce compte se gèrent depuis Mending.');
        if (isset($data['role']) && $data['role'] !== $user->role) {
            Activity::log('user.role_updated', $user, ['from' => $user->role, 'to' => $data['role']]);
            $user->role = $data['role'];
        }
        if (isset($data['permissions'])) {
            $before = Permissions::granted($user);
            $grant = array_values(array_unique($data['permissions']['grant'] ?? []));
            $revoke = array_values(array_diff(array_unique($data['permissions']['revoke'] ?? []), $grant));
            $user->permissions = ($grant || $revoke) ? ['grant' => $grant, 'revoke' => $revoke] : null;
            Activity::log('user.permissions_updated', $user, ['from' => $before, 'to' => Permissions::granted($user)]);
        }
        $user->save();

        return $user->toApi();
    }

    public function destroy(Request $request, int $id)
    {
        $user = $this->garage()->users()->findOrFail($id);
        abort_if($user->id === $request->user()->id, 422, 'Vous ne pouvez pas supprimer votre propre compte.');
        $user->tokens()->delete();
        $user->delete();

        return response()->noContent();
    }

    public function invite(Request $request)
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:120',
            'email' => 'nullable|email|max:160',
            'role' => ['required', Rule::in(User::GARAGE_ROLES)],
        ]);
        $inv = $this->invitations->create($data + ['garage_id' => $this->garage()->id], $request->user());

        return response()->json($inv->toApi(), 201);
    }

    public function resend(int $id)
    {
        return $this->invitations->resend($this->pending($id))->toApi();
    }

    public function revoke(int $id)
    {
        $this->pending($id)->delete();

        return response()->noContent();
    }

    private function pending(int $id): Invitation
    {
        return Invitation::pending()->where('garage_id', $this->garage()->id)->findOrFail($id);
    }
}
