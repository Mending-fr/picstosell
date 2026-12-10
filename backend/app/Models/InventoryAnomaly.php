<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Anomalie relevée à la fin du comptage. */
class InventoryAnomaly extends Model
{
    public const KINDS = ['missing', 'other_site', 'not_in_stock', 'wrong_zone', 'id_mismatch', 'uncertain'];

    public const KIND_LABELS = [
        'missing' => 'Manquant',
        'other_site' => 'Compté sur un autre site',
        'not_in_stock' => 'Hors stock',
        'wrong_zone' => 'Hors zone',
        'id_mismatch' => 'Plaque et VIN discordants',
        'uncertain' => 'Lecture incertaine',
    ];

    /** Signalements possibles pour chaque type d'anomalie. */
    public const OUTCOMES = [
        'missing' => ['repair_order', 'workshop', 'bodyshop', 'prep_area', 'customer_rental', 'employee', 'other_site', 'storage', 'sold_or_stock_error', 'still_missing'],
        'other_site' => ['transfer_confirmed', 'sold_or_stock_error', 'accepted'],
        'not_in_stock' => ['customer_vehicle', 'group_vehicle', 'not_ours', 'read_error', 'add_to_stock'],
        'wrong_zone' => ['accepted', 'moved'],
        'id_mismatch' => ['plate_correct', 'vin_correct', 'read_error'],
        'uncertain' => ['read_error', 'confirmed', 'not_ours'],
    ];

    public const OUTCOME_LABELS = [
        'repair_order' => 'OR en cours',
        'workshop' => 'À l\'atelier',
        'bodyshop' => 'En carrosserie',
        'prep_area' => 'Sur l\'aire de préparation',
        'customer_rental' => 'VR chez un client',
        'employee' => 'VD chez un collaborateur',
        'other_site' => 'Sur un autre site du groupe',
        'storage' => 'Dans le local de stockage',
        'sold_or_stock_error' => 'Vendu / erreur du stock théorique',
        'still_missing' => 'Toujours manquant',
        'transfer_confirmed' => 'Transfert confirmé',
        'accepted' => 'Accepté tel quel',
        'customer_vehicle' => 'Véhicule client (atelier)',
        'group_vehicle' => 'Véhicule d\'un autre site du groupe',
        'not_ours' => 'Pas à nous',
        'read_error' => 'Erreur de lecture (ignorer)',
        'add_to_stock' => 'À ajouter au stock',
        'moved' => 'Déplacé dans la bonne zone',
        'plate_correct' => 'La plaque est juste',
        'vin_correct' => 'Le VIN est juste',
        'confirmed' => 'Lecture confirmée',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function resolution(): HasOne
    {
        return $this->hasOne(InventoryResolution::class, 'anomaly_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    public function toApi(): array
    {
        $this->loadMissing(['resolution.user', 'resolution.attachments', 'vehicle', 'garage']);
        $v = $this->vehicle;

        return [
            'id' => $this->id,
            'key' => $this->key,
            'kind' => $this->kind,
            'kind_label' => self::KIND_LABELS[$this->kind] ?? $this->kind,
            'identifier' => $this->identifier,
            'garage_id' => $this->garage_id,
            'garage' => $this->garage?->name,
            'vehicle' => $v ? ['id' => $v->id, 'plate' => $v->plate, 'vin' => $v->vin, 'type' => $v->type, 'label' => $v->label(), 'dms_dossier' => $v->dms_dossier] : null,
            'details' => $this->details ?? (object) [],
            'outcomes' => collect(self::OUTCOMES[$this->kind] ?? [])->map(fn ($o) => ['key' => $o, 'label' => self::OUTCOME_LABELS[$o]])->values(),
            'resolution' => $this->resolution?->toApi(),
        ];
    }
}
