<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Équipe (binôme) d'une campagne, avec ses zones. */
class InventoryTeam extends Model
{
    protected $guarded = ['id'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'inventory_team_members', 'team_id', 'user_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(InventoryTeamZone::class, 'team_id');
    }

    public function toApi(): array
    {
        $this->loadMissing(['members', 'assignments.zone', 'assignments.location', 'assignments.garage']);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'members' => $this->members->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'assignments' => $this->assignments->map->toApi()->values(),
        ];
    }
}
