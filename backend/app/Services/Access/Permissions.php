<?php

namespace App\Services\Access;

use App\Models\Garage;
use App\Models\User;

/**
 * Droits d'une personne dans un garage : ceux de son rôle, plus ceux qu'on lui a accordés, moins ceux qu'on lui a retirés,
 * et seulement pour les activités ouvertes sur le garage (paramètres du groupe ou du garage).
 */
class Permissions
{
    public const ALL = [
        'inventory.simple',
        'inventory.full.count',
        'inventory.full.declare',
        'inventory.full.manage',
        'vehicles.showroom',
        'vehicles.change_type',
        'settings.locations',
        'settings.users',
        'settings.group',
    ];

    public const LABELS = [
        'inventory.simple' => 'Faire un inventaire simple',
        'inventory.full.count' => 'Compter dans un inventaire complet',
        'inventory.full.declare' => 'Signaler les anomalies à la validation',
        'inventory.full.manage' => 'Gérer et valider un inventaire complet',
        'vehicles.showroom' => 'Ajouter ou retirer un véhicule du showroom',
        'vehicles.change_type' => 'Changer le type d\'un véhicule (VN, VO, VR, VD)',
        'settings.locations' => 'Gérer les lieux et les zones du garage',
        'settings.users' => 'Gérer l\'équipe et ses droits',
        'settings.group' => 'Gérer les paramètres du groupe',
    ];

    /** Droits donnés par chaque rôle. */
    public const ROLE_DEFAULTS = [
        'super_admin' => self::ALL,
        'group_admin' => self::ALL,
        'manager' => ['inventory.simple', 'inventory.full.count', 'inventory.full.declare', 'inventory.full.manage', 'vehicles.showroom', 'vehicles.change_type', 'settings.locations', 'settings.users'],
        'declarant' => ['inventory.full.count', 'inventory.full.declare'],
        'counter' => ['inventory.simple', 'inventory.full.count'],
        'photographer' => ['inventory.simple'],
    ];

    /** Droits qu'un gérant peut accorder ou retirer à son équipe (pas ceux du groupe). */
    public const MANAGEABLE = [
        'inventory.simple', 'inventory.full.count', 'inventory.full.declare', 'inventory.full.manage',
        'vehicles.showroom', 'vehicles.change_type', 'settings.locations', 'settings.users',
    ];

    /** Activité qui doit être ouverte sur le garage pour que le droit ait un effet. */
    private const MODULE = [
        'inventory.simple' => 'inventory_simple',
        'inventory.full.count' => 'inventory_full',
        'inventory.full.declare' => 'inventory_full',
        'inventory.full.manage' => 'inventory_full',
    ];

    /** Droits de la personne, sans tenir compte des activités du garage. */
    public static function granted(User $user): array
    {
        if ($user->isSuperAdmin()) {
            return self::ALL;
        }
        $p = $user->permissions ?? [];
        $set = array_unique(array_merge(self::ROLE_DEFAULTS[$user->role] ?? [], array_intersect($p['grant'] ?? [], self::ALL)));
        $set = array_diff($set, $p['revoke'] ?? []);

        return array_values(array_intersect(self::ALL, $set));
    }

    /** Droits réellement utilisables dans ce garage. */
    public static function for(User $user, Garage $garage): array
    {
        $settings = Settings::for($garage);

        return array_values(array_filter(self::granted($user), fn ($perm) => ! isset(self::MODULE[$perm]) || $settings[self::MODULE[$perm]]));
    }

    public static function has(User $user, Garage $garage, string $perm): bool
    {
        return in_array($perm, self::for($user, $garage), true);
    }
}
