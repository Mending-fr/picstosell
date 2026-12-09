<?php

namespace App\Http\Middleware;

use App\Services\Access\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Vérifie un droit dans le garage de la requête (après le middleware « garage »). Plusieurs droits : l'un d'eux suffit. */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$perms): Response
    {
        $garage = app('garage');
        foreach ($perms as $perm) {
            if (Permissions::has($request->user(), $garage, $perm)) {
                return $next($request);
            }
        }

        return response()->json(['message' => "Votre compte ne permet pas de faire cette action, ou elle n'est pas activée pour ce garage."], 403);
    }
}
