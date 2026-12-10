<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Inventaire complet : préparation, comptage, validation, sur un ou plusieurs garages d'un groupe. */
class InventoryCampaign extends Model
{
    public const STATUSES = ['draft', 'counting', 'validating', 'validated'];

    public const STATUS_LABELS = ['draft' => 'En préparation', 'counting' => 'Comptage en cours', 'validating' => 'Validation en cours', 'validated' => 'Validé'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scheduled_on' => 'date',
            'counting_started_at' => 'datetime',
            'counting_closed_at' => 'datetime',
            'validated_at' => 'datetime',
            'with_reserves' => 'boolean',
        ];
    }

    public function garages(): BelongsToMany
    {
        return $this->belongsToMany(Garage::class, 'inventory_campaign_garage', 'campaign_id', 'garage_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function expected(): HasMany
    {
        return $this->hasMany(InventoryExpected::class, 'campaign_id');
    }

    public function imports(): HasMany
    {
        return $this->hasMany(InventoryImport::class, 'campaign_id');
    }

    public function teams(): HasMany
    {
        return $this->hasMany(InventoryTeam::class, 'campaign_id');
    }

    public function tours(): HasMany
    {
        return $this->hasMany(Inventory::class, 'campaign_id');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(InventoryRead::class, 'campaign_id');
    }

    public function anomalies(): HasMany
    {
        return $this->hasMany(InventoryAnomaly::class, 'campaign_id');
    }

    public function referenceLists(): HasMany
    {
        return $this->hasMany(InventoryReferenceList::class, 'campaign_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counting_closed_by');
    }

    public function garageIds(): array
    {
        return $this->garages()->pluck('garages.id')->all();
    }

    public function isLocked(): bool
    {
        return $this->status === 'validated';
    }

    /** La personne fait-elle partie d'une équipe de la campagne ? */
    public function hasMember(User $user): bool
    {
        return InventoryTeamMember::whereIn('team_id', $this->teams()->pluck('id'))->where('user_id', $user->id)->exists();
    }

    public function summary(): array
    {
        $this->loadMissing('garages');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'status_label' => self::STATUS_LABELS[$this->status] ?? $this->status,
            'scheduled_on' => $this->scheduled_on?->toDateString(),
            'group_id' => $this->group_id,
            'garages' => $this->garages->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values(),
            'expected_count' => $this->expected()->count(),
            'teams_count' => $this->teams()->count(),
            'reads_count' => $this->reads()->count(),
            'anomalies_count' => $this->anomalies()->count(),
            'remarks_count' => VehicleRemark::where('campaign_id', $this->id)->count(),
            'unresolved_count' => $this->anomalies()->whereDoesntHave('resolution')->count(),
            'counting_started_at' => $this->counting_started_at?->toIso8601String(),
            'counting_closed_at' => $this->counting_closed_at?->toIso8601String(),
            'counting_closed_by' => $this->closer?->name,
            'validated_at' => $this->validated_at?->toIso8601String(),
            'validated_by' => $this->validator?->name,
            'with_reserves' => $this->with_reserves,
            'reserves' => $this->reserves,
            'created_by' => $this->creator?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
