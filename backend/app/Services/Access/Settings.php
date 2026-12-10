<?php

namespace App\Services\Access;

use App\Models\Garage;
use App\Models\Group;

/**
 * Activités d'un garage : son propre réglage s'il en a un, sinon celui de son groupe, sinon celui de la plateforme.
 * Seuls le groupe et Mending règlent ces valeurs.
 */
class Settings
{
    public const TYPES = ['VN', 'VO', 'VR', 'VD'];

    public const TYPE_LABELS = ['VN' => 'Véhicule neuf', 'VO' => 'Véhicule d\'occasion', 'VR' => 'Véhicule de remplacement', 'VD' => 'Véhicule de démonstration / collaborateur'];

    public const DEFAULTS = [
        'inventory_simple' => true,
        'inventory_full' => false,
        'vehicle_types' => ['VO'],
    ];

    public const KEYS = ['inventory_simple', 'inventory_full', 'vehicle_types'];

    /** Valeurs appliquées au garage. */
    public static function for(Garage $garage): array
    {
        $group = $garage->group_id ? ($garage->relationLoaded('group') ? $garage->group : $garage->group()->first()) : null;
        $own = $garage->module_settings ?? [];
        $out = [];
        foreach (self::KEYS as $k) {
            $out[$k] = array_key_exists($k, $own) && $own[$k] !== null ? $own[$k] : self::groupValue($group, $k);
        }
        $out['vehicle_types'] = self::cleanTypes($out['vehicle_types']);

        return $out;
    }

    /** Pour chaque clé : valeur appliquée et origine (garage, group, platform). */
    public static function detail(Garage $garage): array
    {
        $group = $garage->group;
        $own = $garage->module_settings ?? [];
        $out = [];
        foreach (self::KEYS as $k) {
            $mine = array_key_exists($k, $own) && $own[$k] !== null;
            $fromGroup = $group && array_key_exists($k, $group->settings ?? []) && ($group->settings[$k] ?? null) !== null;
            $out[$k] = [
                'value' => $k === 'vehicle_types' ? self::cleanTypes($mine ? $own[$k] : self::groupValue($group, $k)) : ($mine ? (bool) $own[$k] : (bool) self::groupValue($group, $k)),
                'source' => $mine ? 'garage' : ($fromGroup ? 'group' : 'platform'),
            ];
        }

        return $out;
    }

    public static function groupValue(?Group $group, string $key): mixed
    {
        $v = $group?->settings[$key] ?? null;

        return $v ?? self::DEFAULTS[$key];
    }

    public static function groupDefaults(?Group $group): array
    {
        $out = [];
        foreach (self::KEYS as $k) {
            $out[$k] = self::groupValue($group, $k);
        }
        $out['vehicle_types'] = self::cleanTypes($out['vehicle_types']);

        return $out;
    }

    public static function cleanTypes(mixed $types): array
    {
        $types = is_array($types) ? $types : [];

        return array_values(array_intersect(self::TYPES, $types));
    }

    /** Types d'un lieu ou d'une zone : dans l'ordre standard, null si aucun (tous acceptés). */
    public static function orderTypes(mixed $types): ?array
    {
        return self::cleanTypes($types) ?: null;
    }

    /** Règles de validation pour un jeu de réglages (null = revenir à la valeur héritée). */
    public static function rules(): array
    {
        return [
            'inventory_simple' => 'sometimes|nullable|boolean',
            'inventory_full' => 'sometimes|nullable|boolean',
            'vehicle_types' => 'sometimes|nullable|array',
            'vehicle_types.*' => 'in:'.implode(',', self::TYPES),
        ];
    }
}
