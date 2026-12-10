<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Garage;
use Illuminate\Database\Eloquent\Model;

/** Écrit dans le journal. Ne bloque jamais l'action en cas d'erreur. */
class Activity
{
    public const LABELS = [
        'vehicle.created' => 'Véhicule ajouté',
        'vehicle.updated' => 'Véhicule modifié',
        'vehicle.type_changed' => 'Type du véhicule changé',
        'vehicle.showroom_added' => 'Ajouté au showroom',
        'vehicle.showroom_removed' => 'Retiré du showroom',
        'vehicle.deleted' => 'Véhicule supprimé',
        'vehicle.sold' => 'Marqué comme vendu',
        'vehicle.imported' => 'Mis à jour par l\'import du stock',
        'inventory.started' => 'Inventaire commencé',
        'inventory.reads' => 'Lectures reçues',
        'inventory.frame' => 'Photo d\'inventaire reçue',
        'inventory.finished' => 'Inventaire terminé',
        'inventory.plate_updated' => 'Lecture corrigée',
        'campaign.created' => 'Inventaire complet créé',
        'campaign.updated' => 'Inventaire complet modifié',
        'campaign.counting_started' => 'Comptage ouvert',
        'campaign.counting_closed' => 'Comptage clôturé',
        'campaign.reopened' => 'Inventaire rouvert',
        'campaign.deleted' => 'Inventaire complet supprimé',
        'campaign.attachment_added' => 'Document joint à une anomalie',
        'campaign.validated' => 'Inventaire validé',
        'campaign.import_previewed' => 'Fichier de stock lu',
        'campaign.import_applied' => 'Stock importé',
        'campaign.team_saved' => 'Équipe enregistrée',
        'campaign.team_deleted' => 'Équipe supprimée',
        'campaign.resolution_saved' => 'Anomalie signalée',
        'campaign.resolution_deleted' => 'Signalement retiré',
        'campaign.reference_imported' => 'Liste importée pour la validation',
        'campaign.exported' => 'Export téléchargé',
        'settings.group_updated' => 'Paramètres du groupe modifiés',
        'settings.garage_updated' => 'Paramètres du garage modifiés',
        'user.created' => 'Compte créé',
        'user.permissions_updated' => 'Droits modifiés',
        'user.role_updated' => 'Rôle modifié',
        'user.access_updated' => 'Accès aux garages modifiés',
        'location.created' => 'Lieu ajouté',
        'location.updated' => 'Lieu modifié',
        'location.deleted' => 'Lieu supprimé',
        'zone.created' => 'Zone ajoutée',
        'zone.updated' => 'Zone modifiée',
        'zone.deleted' => 'Zone supprimée',
        'dms_mapping.saved' => 'Correspondance de lieu DMS enregistrée',
        'group.created' => 'Groupe créé',
        'group.updated' => 'Groupe modifié',
    ];

    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? $action;
    }

    public static function log(string $action, ?Model $subject = null, array $data = [], ?Garage $garage = null): void
    {
        try {
            $garage ??= app()->bound('garage') ? app('garage') : null;
            ActivityLog::create([
                'user_id' => auth()->id(),
                'garage_id' => $garage?->id,
                'group_id' => $garage?->group_id,
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'data' => $data ?: null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Différences entre deux états (seulement les champs changés). */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $k => $v) {
            if (($before[$k] ?? null) != $v) {
                $out[$k] = ['from' => $before[$k] ?? null, 'to' => $v];
            }
        }

        return $out;
    }
}
