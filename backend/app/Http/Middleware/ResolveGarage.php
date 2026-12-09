<?php

namespace App\Http\Middleware;

use App\Models\Garage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Détermine le dossier client (garage) de la requête : celui demandé par l'en-tête X-Garage-Id s'il est accessible,
 * sinon le garage de la personne (le premier de son groupe pour un administrateur de groupe).
 */
class ResolveGarage
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $id = $request->header('X-Garage-Id');
        if ($user->isSuperAdmin()) {
            $garage = $id ? Garage::find($id) : null;
            if (! $garage) {
                return response()->json(['message' => "Choisissez d'abord un garage."], 409);
            }
        } elseif ($id) {
            $garage = Garage::find($id);
            if (! $garage || ! $user->canAccessGarage($garage)) {
                return response()->json(['message' => "Vous n'avez pas accès à ce garage."], 403);
            }
        } else {
            $garage = $user->garage ?? ($user->isGroupAdmin() ? Garage::where('group_id', $user->group_id)->orderBy('name')->first() : null);
            if (! $garage) {
                return response()->json(['message' => "Ce compte n'est rattaché à aucun garage."], 403);
            }
        }
        app()->instance('garage', $garage);

        return $next($request);
    }
}
