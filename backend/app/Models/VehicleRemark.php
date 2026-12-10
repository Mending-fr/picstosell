<?php

namespace App\Models;

use App\Support\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Remarque sur l'état d'un véhicule, notée pendant un inventaire : choix rapides, texte libre, photo facultative. */
class VehicleRemark extends Model
{
    /** Choix rapides proposés dans l'appli. */
    public const TAGS = [
        'windshield' => 'Pare-brise cassé',
        'tire' => 'Pneu crevé',
        'body' => 'Carrosserie abîmée',
        'battery' => 'Batterie à plat',
        'keys' => 'Clés absentes',
        'dirty' => 'Véhicule sale',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tags' => 'array', 'noted_at' => 'datetime'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function garage(): BelongsTo
    {
        return $this->belongsTo(Garage::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(InventoryZone::class, 'zone_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(InventoryCampaign::class, 'campaign_id');
    }

    /** « Pare-brise cassé, Pneu crevé · texte libre » : pour l'export et le PV. */
    public function summary(): string
    {
        $tags = collect($this->tags ?? [])->map(fn ($t) => self::TAGS[$t] ?? $t)->implode(', ');

        return trim(implode(' · ', array_filter([$tags, $this->text])));
    }

    public function toApi(): array
    {
        $v = $this->vehicle;

        return [
            'id' => $this->id,
            'identifier' => $this->identifier,
            'vehicle' => $v ? ['id' => $v->id, 'plate' => $v->plate, 'vin' => $v->vin, 'type' => $v->type, 'label' => $v->label()] : null,
            'tags' => collect($this->tags ?? [])->map(fn ($t) => ['key' => $t, 'label' => self::TAGS[$t] ?? $t])->values(),
            'text' => $this->text,
            'photo_url' => $this->photo_path ? Media::url($this->photo_path) : null,
            'user' => $this->user?->name,
            'garage_id' => $this->garage_id,
            'garage' => $this->garage?->name,
            'location' => $this->location?->name,
            'zone' => $this->zone?->name,
            'inventory_id' => $this->inventory_id,
            'campaign_id' => $this->campaign_id,
            'campaign' => $this->campaign?->name,
            'noted_at' => $this->noted_at?->toIso8601String(),
        ];
    }
}
